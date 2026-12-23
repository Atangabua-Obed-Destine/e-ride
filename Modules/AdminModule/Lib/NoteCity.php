<?php

namespace Modules\AdminModule\Lib;

use Illuminate\Support\Facades\DB;
use Modules\ZoneManagement\Lib\Cities;
use Throwable;

/** The city a note in the admin bell is about, from the record it points to. Null: not known, head office only. */
class NoteCity
{
    public static function of(string $model, string $id): ?int
    {
        if ($id === '') {
            return null;
        }
        try {
            $ofTrip = fn(?string $trip) => $trip ? (Cities::ofZone(DB::table('trip_requests')->where('id', $trip)->value('zone_id'))['id'] ?? null) : null;
            $city = match ($model) {
                'trip_request' => $ofTrip($id),
                'trip_report' => $ofTrip(DB::table('trip_reports')->where('id', $id)->value('trip_request_id')),
                'lost_item' => $ofTrip(DB::table('lost_items')->where('id', $id)->value('trip_request_id')),
                'store_order' => DB::table('store_orders')->join('stores', 'stores.id', '=', 'store_orders.store_id')->where('store_orders.id', $id)->value('stores.city_id'),
                'market_shop' => DB::table('market_shops')->where('id', $id)->value('city_id'),
                'market_item' => DB::table('market_items')->join('market_shops', 'market_shops.id', '=', 'market_items.shop_id')->where('market_items.id', $id)->value('market_shops.city_id'),
                'market_report' => DB::table('market_reports')->join('market_shops', 'market_shops.id', '=', 'market_reports.shop_id')->where('market_reports.id', $id)->value('market_shops.city_id'),
                'danger_report', 'safety_area' => self::onMap($model === 'danger_report' ? 'danger_reports' : 'safety_areas', $id),
                'demand_gap' => $id,
                'user', 'channel_conversation' => DB::table('users')->where('id', $id)->value('city_id'),
                default => null,
            };
            return Cities::get($city) ? (int)$city : null;
        } catch (Throwable) {
            return null;
        }
    }

    private static function onMap(string $table, string $id): ?int
    {
        $row = DB::table($table)->where('id', $id)->first(['zone_id', 'latitude', 'longitude']);
        return $row ? (Cities::ofZone($row->zone_id) ?? Cities::at($row->latitude, $row->longitude))['id'] ?? null : null;
    }
}
