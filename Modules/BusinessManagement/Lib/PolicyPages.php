<?php

namespace Modules\BusinessManagement\Lib;

use Illuminate\Support\Facades\DB;

/**
 * The policy pages of the apps and the site, in the reader's language when the page has it.
 * A page can have a draft beside it: only the team sees it, until it is published. A draft with
 * yellow marks (<mark>: something still to fill in or to confirm) cannot be published.
 */
class PolicyPages
{
    public const KEYS = ['about_us', 'privacy_policy', 'terms_and_conditions', 'refund_policy', 'legal'];

    public static function in(mixed $page, ?string $lang = null): mixed
    {
        $lang ??= app()->getLocale();
        if (!is_array($page) || $lang === 'en') {
            return $page;
        }
        foreach (['short_description', 'long_description'] as $key) {
            if (trim(strip_tags((string)($page[$key . '_' . $lang] ?? ''))) !== '') {
                $page[$key] = $page[$key . '_' . $lang];
            }
        }
        return $page;
    }

    /** For the apps: the text alone, with the day it starts to apply when that is still to come. */
    public static function forApp(mixed $page): mixed
    {
        $page = self::in($page);
        if (is_array($page) && self::untilThen($page)) {
            $day = \Illuminate\Support\Carbon::parse($page['applies_on'])->locale(app()->getLocale())->isoFormat('D MMMM YYYY');
            $page['long_description'] = '<p><b>' . e(translate(key: 'This text applies from {date}.', replace: ['date' => $day])) . '</b></p>' . $page['long_description'];
        }
        return is_array($page) ? \Illuminate\Support\Arr::except($page, ['previous']) : $page;
    }

    /** The text that still applies while the new one waits for its day; null when the new one applies. */
    public static function untilThen(array $page): ?array
    {
        return !empty($page['previous']) && !empty($page['applies_on']) && $page['applies_on'] > now()->toDateString() ? $page['previous'] : null;
    }

    /** What people read now; null when nothing is written. */
    public static function published(string $key): ?array
    {
        $page = businessConfig($key, PAGES_SETTINGS)?->value;
        return is_array($page) && self::written($page) ? $page : null;
    }

    public static function draft(string $key): ?array
    {
        $page = json_decode((string)DB::table('policy_drafts')->where('page', $key)->value('value'), true);
        return is_array($page) ? $page : null;
    }

    public static function saveDraft(string $key, array $page, ?string $by = null): void
    {
        DB::table('policy_drafts')->updateOrInsert(['page' => $key], ['value' => json_encode($page, JSON_UNESCAPED_UNICODE), 'saved_by' => $by, 'created_at' => now(), 'updated_at' => now()]);
    }

    public static function dropDraft(string $key): void
    {
        DB::table('policy_drafts')->where('page', $key)->delete();
    }

    /** Which text people agreed to: the day and time it was published; "first" for a page older than drafts. */
    public static function version(string $key): ?string
    {
        $page = self::published($key);
        return $page ? (string)($page['version'] ?? 'first') : null;
    }

    public static function written(array $page): bool
    {
        return trim(html_entity_decode(strip_tags((string)($page['long_description'] ?? '')))) !== '';
    }

    /** What is still marked in yellow, as text. */
    public static function marks(array $page): array
    {
        $found = [];
        foreach (['short_description', 'long_description', 'short_description_fr', 'long_description_fr'] as $key) {
            preg_match_all('/<mark\b[^>]*>(.*?)<\/mark>/is', (string)($page[$key] ?? ''), $m);
            $found = [...$found, ...array_map(fn($x) => trim(html_entity_decode(strip_tags($x))), $m[1])];
        }
        return array_values(array_filter($found, fn($x) => $x !== ''));
    }
}
