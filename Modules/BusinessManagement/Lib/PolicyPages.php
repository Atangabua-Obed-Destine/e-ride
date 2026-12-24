<?php

namespace Modules\BusinessManagement\Lib;

/** The policy pages of the apps and the site, in the reader's language when the page has it. */
class PolicyPages
{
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
}
