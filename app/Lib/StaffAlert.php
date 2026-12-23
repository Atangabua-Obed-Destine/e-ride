<?php

namespace App\Lib;

use Modules\ZoneManagement\Lib\AdminCity;
use Modules\ZoneManagement\Lib\Cities;

/**
 * An SOS or a danger rings the admin panel at once: head office always, and the staff of the city
 * it happens in. Each open panel listens to its own topics (topics()).
 */
class StaffAlert
{
    public const ALL = 'admin_safety_alert_notification';

    public static function ring(?array $city, string $title, ?string $text, ?string $type = null, ?string $sentBy = null, $tripRef = null, ?string $route = null, ?string $action = null): void
    {
        $area = Cities::area($city);
        foreach (array_filter([self::ALL, $area ? self::ofCity($area['id']) : null]) as $topic) {
            sendTopicNotification(topic: $topic, title: $title, description: $text, type: $type, sentBy: $sentBy, tripReferenceId: $tripRef, route: $route, action: $action);
        }
    }

    /** The city of a trip. */
    public static function cityOf($trip): ?array
    {
        return $trip ? Cities::ofZone($trip->zone_id) : null;
    }

    public static function ofCity(int $id): string
    {
        return 'admin_safety_alert_city_' . $id;
    }

    /** What this member of staff listens to, and what they must no longer. @return array{0:string[],1:string[]} */
    public static function topics($user): array
    {
        $own = AdminCity::cityIdsOf($user);
        $theirs = array_map(fn($id) => self::ofCity($id), $own);
        return $own ? [$theirs, [self::ALL]] : [[self::ALL], []];
    }
}
