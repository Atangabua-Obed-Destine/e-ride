<?php

namespace App\StaffActivity;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The activity button of one team (the admin, a restaurant, ...): its lines in three groups, who of
 * the team is on what, and what rings. Light on purpose, since every open page of every portal reads it:
 * colleagues share the same few seconds of answer, a browser asks from one tab only, and a page that
 * already knows the answer gets "same".
 */
class Board
{
    /** Taken by a colleague, but this close to its time it rings for everyone again. */
    public const LAST_CALL_SECONDS = 90;
    /** Stands among the lines for a source that could not be read. */
    private const GAP = ['gap' => true];

    /**
     * @param string $scope the team, e.g. "admin" or "store:ID"
     * @param string $cacheKey what makes the lines differ inside a team (city, language)
     * @param callable(): array $lines the lines (Line::make), before anybody's rights
     * @param callable(array): bool $may whether this person may see a line
     * @param ?callable(): array $tips what E-Ride noticed; read every two minutes
     */
    public static function answer(string $scope, string $cacheKey, object $who, callable $lines, callable $may, ?callable $tips = null, ?string $seen = null, bool $fresh = false, int $seconds = 5, array $extra = []): array
    {
        $key = 'staff_activity:' . $scope . ':' . $cacheKey . ':' . app()->getLocale();
        if ($fresh) {
            cache()->forget($key);
            cache()->forget($key . ':tips');
        }
        $all = cache()->remember($key, $seconds, $lines);
        // Part of it could not be read: said openly, never "All clear".
        $gap = in_array(self::GAP, $all, true);
        $all = array_values(array_filter($all, fn($l) => $l !== self::GAP && $may($l)));
        $all = self::withClaims($scope, $all, (string)$who->id);

        $now = now();
        $groups = [Line::NOW => [], Line::PROGRESS => [], Line::LATER => []];
        foreach ($all as $line) {
            $line['score'] = Line::score($line, $now);
            $groups[$line['group']][] = $line;
        }
        $ring = $chime = [];
        foreach ($groups as $group => &$rows) {
            usort($rows, fn($a, $b) => $b['score'] <=> $a['score'] ?: strcmp((string)$a['since'], (string)$b['since']));
            foreach ($rows as &$r) {
                $r['ring'] === Line::RING && $ring[] = $r['id'];
                $r['ring'] === Line::CHIME && $chime[] = $r['id'];
                unset($r['score'], $r['weight'], $r['gate'], $r['money'], $r['ring'], $r['group'], $r['kind']);
            }
            unset($r);
        }
        unset($rows);

        $noticed = [];
        if ($tips) {
            $noticed = cache()->remember($key . ':tips', 120, function () use ($tips, $scope) {
                try {
                    return $tips();
                } catch (Throwable $e) {
                    Log::warning('Activity button: tips', ['scope' => $scope, 'error' => $e->getMessage()]);
                    return [];
                }
            });
            $noticed = array_values(array_filter($noticed, $may));
            $noticed = array_map(fn($t) => array_diff_key($t, ['gate' => 1]), $noticed);
        }

        $count = array_sum(array_map(fn($l) => $l['count'] ?? 1, $groups[Line::NOW]));
        $payload = $extra + ['count' => $count, 'ring' => $ring, 'chime' => $chime, 'groups' => $groups, 'tips' => $noticed, 'gap' => $gap];
        $version = substr(sha1(json_encode($payload)), 0, 16);
        if ($seen !== null && hash_equals($version, $seen)) {
            return ['v' => $version, 'same' => true, 'time' => $now->toIso8601String()];
        }
        return ['v' => $version, 'time' => $now->toIso8601String()] + $payload;
    }

    /** Lines from several sources; one that fails leaves a gap, never the whole button. */
    public static function gather(array $sources): array
    {
        $out = [];
        foreach ($sources as $name => $read) {
            try {
                array_push($out, ...array_values($read()));
            } catch (Throwable $e) {
                $out[] = self::GAP;
                Log::warning('Activity button: ' . $name, ['error' => $e->getMessage(), 'at' => $e->getFile() . ':' . $e->getLine()]);
            }
        }
        return $out;
    }

    // ------------------------------------------------------------ "I'm on it"

    /**
     * Take a line, or let it go. One person at a time: the first tap wins, a colleague can take it over.
     *
     * @return array{ok: bool, by: ?string}
     */
    public static function claim(string $scope, string $item, object $who, bool $on, bool $over = false): array
    {
        $name = mb_substr(Line::name($who, (string)($who->email ?? '')), 0, 80);
        return DB::transaction(function () use ($scope, $item, $who, $on, $over, $name) {
            $table = fn() => DB::table('staff_activity_claims')->where(['scope' => $scope, 'item' => $item]);
            if (!$on) {
                $table()->where('user_id', $who->id)->delete();
                return ['ok' => true, 'by' => null];
            }
            $mine = ['user_id' => $who->id, 'name' => $name, 'until' => now()->addMinutes(Settings::claimMinutes()), 'updated_at' => now()];
            if (DB::table('staff_activity_claims')->insertOrIgnore(['scope' => $scope, 'item' => $item, 'created_at' => now()] + $mine)) {
                return ['ok' => true, 'by' => $name];
            }
            $held = $table()->lockForUpdate()->first();
            if ($held && $held->user_id !== (string)$who->id && Carbon::parse($held->until)->isFuture() && !$over) {
                return ['ok' => false, 'by' => $held->name];
            }
            $table()->update($mine);
            return ['ok' => true, 'by' => $name];
        });
    }

    /** Lines taken by a colleague go to "In progress" and stop ringing, until their last minute. */
    private static function withClaims(string $scope, array $lines, string $me): array
    {
        if (!$lines) {
            return $lines;
        }
        $held = DB::table('staff_activity_claims')->where('scope', $scope)->where('until', '>', now())->get()->keyBy('item');
        foreach ($lines as &$line) {
            $line['can_take'] = $line['group'] === Line::NOW && $line['count'] === null;
            $line['taken'] = null;
            $c = $line['can_take'] ? $held->get($line['id']) : null;
            if (!$c) {
                continue;
            }
            $mine = $c->user_id === $me;
            $lastCall = $line['by'] && Carbon::parse($line['by'])->lte(now()->addSeconds(self::LAST_CALL_SECONDS));
            $line['taken'] = ['by' => $c->name, 'mine' => $mine];
            if ($mine || !$lastCall) {
                $line['ring'] = 0;
            }
            if (!$mine && !$lastCall) {
                $line['group'] = Line::PROGRESS;
            }
        }
        return $lines;
    }
}
