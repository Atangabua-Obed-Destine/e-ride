<?php

namespace App\StaffActivity;

use Illuminate\Support\Carbon;

/** One line of the activity button. Money, refunds and refusals never get a button here: they open their page. */
class Line
{
    public const NOW = 'now';           // someone waits for us
    public const PROGRESS = 'progress'; // under way, or waiting for somebody else
    public const LATER = 'later';

    /** It rings until somebody takes it. / It sounds once. */
    public const RING = 2;
    public const CHIME = 1;

    /**
     * @param array{title:string, text?:?string, icon?:string, by?:?Carbon, by_text?:?string, since?:?Carbon, money?:float|null,
     *     url?:?string, ring?:int, weight?:int, count?:?int, actions?:array, tag?:?string, gate?:mixed, path?:?string} $d
     */
    public static function make(string $kind, string|int $id, string $group, array $d): array
    {
        return [
            'id' => $kind . ':' . $id,
            'kind' => $kind,
            'group' => $group,
            'title' => $d['title'],
            'text' => $d['text'] ?? null,
            'icon' => $d['icon'] ?? 'bi-bell',
            'by' => ($d['by'] ?? null)?->toIso8601String(),
            'by_text' => self::low($d['by_text'] ?? null),
            'since' => ($d['since'] ?? null)?->toIso8601String(),
            'money' => isset($d['money']) ? (float)$d['money'] : null,
            'money_text' => isset($d['money']) ? getCurrencyFormat((float)$d['money']) : null,
            'url' => $d['url'] ?? null,
            'ring' => $d['ring'] ?? 0,
            'weight' => $d['weight'] ?? 5,
            'count' => $d['count'] ?? null,
            'tag' => $d['tag'] ?? null,
            'actions' => array_values(array_filter($d['actions'] ?? [])),
            'gate' => $d['gate'] ?? null,
        ];
    }

    /** A button that does it here. $pick: one choice first, e.g. the minutes a dish takes. */
    public static function button(string $label, string $url, array $body = [], ?array $pick = null, bool $main = true): array
    {
        return ['label' => $label, 'url' => $url, 'body' => (object)$body, 'pick' => $pick, 'main' => $main];
    }

    /** A few words sent from here, e.g. an answer to a guest. $quick: ready answers to choose from. */
    public static function write(string $label, string $url, string $name, string $hint, array $quick = [], array $body = []): array
    {
        return ['label' => $label, 'url' => $url, 'body' => (object)$body, 'pick' => null, 'main' => true, 'write' => ['name' => $name, 'hint' => $hint, 'quick' => $quick]];
    }

    public static function call(string $label, ?string $phone): ?array
    {
        $phone = preg_replace('/[^\d+]/', '', (string)$phone);
        return $phone === '' ? null : ['label' => $label, 'tel' => $phone, 'main' => false];
    }

    public static function link(string $label, string $url): array
    {
        return ['label' => $label, 'href' => $url, 'main' => false];
    }

    /** Under a number ("3:52 to answer"): translations start with a capital. */
    public static function low(?string $text): ?string
    {
        return $text === null ? null : mb_strtolower(mb_substr($text, 0, 1)) . mb_substr($text, 1);
    }

    /** Somebody's name, short: "Ngwe Mary". */
    public static function name($user, string $else = ''): string
    {
        $name = trim(preg_replace('/\s+/', ' ', ($user?->first_name ?? '') . ' ' . ($user?->last_name ?? '')));
        return $name !== '' ? $name : $else;
    }

    /**
     * What matters most comes first: what it is, how little time is left, how long somebody has
     * waited, and the money in it.
     */
    public static function score(array $line, ?Carbon $now = null): float
    {
        $now ??= now();
        $score = $line['weight'] * 100;
        if ($line['by']) {
            $left = $now->diffInMinutes(Carbon::parse($line['by']), false);
            $score += $left <= 0 ? 150 : max(0, 120 - $left);
        }
        if ($line['since']) {
            $score += min(60, max(0, Carbon::parse($line['since'])->diffInMinutes($now, false)) / 3);
        }
        return $score + min(30, ($line['money'] ?? 0) / 2000);
    }
}
