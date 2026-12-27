<?php

namespace App\StaffActivity;

/** The activity button of the admin and the partner portals: a switch each, and how long "I'm on it" counts. */
class Settings
{
    public const TYPE = 'staff_activity';
    /** Panel => its name in the settings. */
    public const PANELS = [
        'admin' => 'Admin panel',
        'store' => 'Restaurants and shops',
        'hotel' => 'Hotels',
        'bus' => 'Bus agencies',
        'company' => 'Bus companies (head office)',
    ];
    /** Panels that have the button already. */
    public const READY = ['admin', 'store', 'hotel', 'bus', 'company'];

    public static function on(string $panel): bool
    {
        return in_array($panel, self::READY, true) && (string)(businessConfig('activity_' . $panel, self::TYPE)?->value ?? '1') === '1';
    }

    /** Minutes "I'm on it" counts before the line rings for everyone again. */
    public static function claimMinutes(): int
    {
        return min(120, max(2, (int)(businessConfig('activity_claim_minutes', self::TYPE)?->value ?? 15)));
    }

    public static function save(array $panels, int $claimMinutes): void
    {
        foreach (self::READY as $panel) {
            updateBusinessSetting(keyName: 'activity_' . $panel, settingType: self::TYPE, value: !empty($panels[$panel]) ? '1' : '0');
        }
        updateBusinessSetting(keyName: 'activity_claim_minutes', settingType: self::TYPE, value: (string)min(120, max(2, $claimMinutes)));
        \App\Lib\BusinessSettingCache::flush();
    }
}
