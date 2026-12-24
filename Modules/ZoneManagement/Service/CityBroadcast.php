<?php

namespace Modules\ZoneManagement\Service;

use App\Lib\AfterAnswer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\ZoneManagement\Lib\Cities;
use Throwable;

/**
 * An announcement to the people of some cities: each phone gets its own push, by the city its
 * owner was last seen in. Topics (one push to every phone in the country) only when the message
 * is for everywhere. An offer or news goes only to people who said yes to them, one push each.
 */
class CityBroadcast
{
    /**
     * @param int[]|null $cityIds null or []: everywhere
     * @param string[] $audience customers, drivers
     */
    public static function send(?array $cityIds, array $audience, string $title, ?string $text, ?string $image = null, string $type = 'send_notification', ?string $action = null, int $status = 1, bool $offer = false): void
    {
        $asked = array_values(array_filter($cityIds ?? []));
        if (!$asked && !$offer) {
            foreach (['customers' => 'customers_send_notification', 'drivers' => 'drivers_send_notification'] as $who => $topic) {
                if (in_array($who, $audience, true)) {
                    try {
                        sendTopicNotification(topic: $topic, title: $title, description: $text, image: $image, type: $type, action: $action, status: $status);
                    } catch (Throwable $e) {
                        Log::warning('Announcement not sent: ' . $e->getMessage());
                    }
                }
            }
            return;
        }
        // Cities were chosen: never the whole country, even if one of them was removed since.
        $ids = collect($asked)->flatMap(fn($id) => Cities::together(Cities::get($id)))->unique()->values()->all();
        $types = array_values(array_filter([in_array('customers', $audience, true) ? CUSTOMER : null, in_array('drivers', $audience, true) ? DRIVER : null]));
        if (($asked && !$ids) || !$types || ($offer && !$status)) {
            return;
        }
        $who = fn() => DB::table('users')->whereIn('user_type', $types)->when($asked, fn($q) => $q->whereIn('city_id', $ids))->when($offer, fn($q) => $q->where('offers_ok', 1));
        AfterAnswer::run(fn() => self::people($who(), fn() => [$title, (string)$text], $action ?? $type, $image, $type));
    }

    /** One push each, 200 at a time. $words(lang, user type): [title, text] */
    public static function people($query, callable $words, string $action, ?string $image = null, string $type = 'send_notification'): int
    {
        $n = 0;
        $query->where('is_active', 1)->whereNull('deleted_at')->whereNotNull('fcm_token')->where('fcm_token', '!=', '@')
            ->select(['id', 'fcm_token', 'current_language_key', 'user_type'])->orderBy('id')->chunk(200, function ($people) use ($words, $action, $image, $type, &$n) {
                $batch = [];
                foreach ($people as $p) {
                    [$title, $text] = $words($p->current_language_key, $p->user_type);
                    $batch[] = ['fcm_token' => $p->fcm_token, 'title' => $title, 'description' => $text, 'status' => 1, 'image' => $image,
                        'type' => $type, 'notification_type' => 'others', 'action' => $action, 'user_id' => $p->id];
                }
                try {
                    sendBatchDeviceNotification($batch);
                    $n += count($batch);
                } catch (Throwable $e) {
                    Log::warning('City push not sent: ' . $e->getMessage());
                }
            });
        return $n;
    }
}
