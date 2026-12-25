<?php

namespace Modules\ZoneManagement\Lib;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The admin panel, one city at a time.
 *
 * A city manager (staff with cities in employee_cities) only ever sees and changes what belongs to
 * those cities: the limit sits on the models themselves, so a page, an export, a badge or a total
 * cannot forget it, and another city's record answers "not found". Head office sees everything and
 * may look at one city with the picker in the top bar.
 *
 * Switched on by AdminMiddleware for one request. Commands, the apps and the partner portals never
 * have it; what runs after the answer (pushes) runs without it.
 */
class AdminCity
{
    public const PICKED = 'admin_city';

    /** What each kind of record belongs to. [column] of the ride area, of the city, or [column, parent model]. */
    private const ZONE = [
        \Modules\TripManagement\Entities\TripRequest::class => 'zone_id',
        \Modules\ZoneManagement\Entities\Zone::class => 'id',
        \Modules\FareManagement\Entities\TripFare::class => 'zone_id',
        \Modules\FareManagement\Entities\ParcelFare::class => 'zone_id',
    ];
    private const CITY = [
        \Modules\StoreManagement\Entities\Store::class,
        \Modules\PlaceManagement\Entities\Place::class,
        \Modules\PlaceManagement\Entities\Landmark::class,
        \Modules\PlaceManagement\Entities\Listing::class,
        \Modules\MarketManagement\Entities\MarketShop::class,
        \Modules\MarketManagement\Entities\MarketVenue::class,
        \Modules\MarketManagement\Entities\JobPost::class,
        \Modules\BusManagement\Entities\BusAgency::class,
        \Modules\AdminModule\Entities\AdminNotification::class,
    ];
    private const VIA = [
        \Modules\TripManagement\Entities\SafetyAlert::class => ['trip_request_id', \Modules\TripManagement\Entities\TripRequest::class],
        \Modules\TripManagement\Entities\TripReport::class => ['trip_request_id', \Modules\TripManagement\Entities\TripRequest::class],
        \Modules\TripManagement\Entities\LostItem::class => ['trip_request_id', \Modules\TripManagement\Entities\TripRequest::class],
        \Modules\TripManagement\Entities\ParcelRefund::class => ['trip_request_id', \Modules\TripManagement\Entities\TripRequest::class],
        \Modules\TripManagement\Entities\TripRequestFee::class => ['trip_request_id', \Modules\TripManagement\Entities\TripRequest::class],
        \Modules\TripManagement\Entities\TripDeposit::class => ['trip_request_id', \Modules\TripManagement\Entities\TripRequest::class],
        \Modules\TripManagement\Entities\DepositCase::class => ['trip_request_id', \Modules\TripManagement\Entities\TripRequest::class],
        \Modules\TripManagement\Entities\MoneyBack::class => ['trip_request_id', \Modules\TripManagement\Entities\TripRequest::class],
        \Modules\ReviewModule\Entities\Review::class => ['trip_request_id', \Modules\TripManagement\Entities\TripRequest::class],
        \Modules\StoreManagement\Entities\StoreOrder::class => ['store_id', \Modules\StoreManagement\Entities\Store::class],
        \Modules\StoreManagement\Entities\StoreStatement::class => ['store_id', \Modules\StoreManagement\Entities\Store::class],
        \Modules\StoreManagement\Entities\StoreRefund::class => ['store_id', \Modules\StoreManagement\Entities\Store::class],
        \Modules\StoreManagement\Entities\StorePayment::class => ['store_id', \Modules\StoreManagement\Entities\Store::class],
        \Modules\StoreManagement\Entities\StoreAdjustment::class => ['store_id', \Modules\StoreManagement\Entities\Store::class],
        \Modules\MarketManagement\Entities\MarketItem::class => ['shop_id', \Modules\MarketManagement\Entities\MarketShop::class],
        \Modules\MarketManagement\Entities\MarketOrder::class => ['shop_id', \Modules\MarketManagement\Entities\MarketShop::class],
        \Modules\MarketManagement\Entities\MarketBooking::class => ['shop_id', \Modules\MarketManagement\Entities\MarketShop::class],
        \Modules\MarketManagement\Entities\MarketAuction::class => ['item_id', \Modules\MarketManagement\Entities\MarketItem::class],
        \Modules\MarketManagement\Entities\MarketReport::class => ['shop_id', \Modules\MarketManagement\Entities\MarketShop::class],
        \Modules\MarketManagement\Entities\MarketZamaDeal::class => ['owner_shop_id', \Modules\MarketManagement\Entities\MarketShop::class],
        \Modules\MarketManagement\Entities\JobApplication::class => ['job_id', \Modules\MarketManagement\Entities\JobPost::class],
        \Modules\MarketManagement\Entities\JobReport::class => ['job_id', \Modules\MarketManagement\Entities\JobPost::class],
        \Modules\BusManagement\Entities\BusBooking::class => ['agency_id', \Modules\BusManagement\Entities\BusAgency::class],
        \Modules\BusManagement\Entities\BusDeparture::class => ['agency_id', \Modules\BusManagement\Entities\BusAgency::class],
        \Modules\BusManagement\Entities\BusTicket::class => ['departure_id', \Modules\BusManagement\Entities\BusDeparture::class],
        \Modules\BusManagement\Entities\BusStatement::class => ['agency_id', \Modules\BusManagement\Entities\BusAgency::class],
        \Modules\HotelManagement\Entities\Hotel::class => ['place_id', \Modules\PlaceManagement\Entities\Place::class],
        \Modules\HotelManagement\Entities\HotelInquiry::class => ['hotel_id', \Modules\HotelManagement\Entities\Hotel::class],
        \Modules\HotelManagement\Entities\HotelStay::class => ['hotel_id', \Modules\HotelManagement\Entities\Hotel::class],
        \Modules\PlaceManagement\Entities\ListingReservation::class => ['listing_id', \Modules\PlaceManagement\Entities\Listing::class],
        \Modules\PlaceManagement\Entities\ListingVisit::class => ['listing_id', \Modules\PlaceManagement\Entities\Listing::class],
        \Modules\PlaceManagement\Entities\ListingVerification::class => ['listing_id', \Modules\PlaceManagement\Entities\Listing::class],
        \Modules\PlaceManagement\Entities\ListingReport::class => ['listing_id', \Modules\PlaceManagement\Entities\Listing::class],
        \Modules\PlaceManagement\Entities\ListingPayout::class => ['reservation_id', \Modules\PlaceManagement\Entities\ListingReservation::class],
        \Modules\VehicleManagement\Entities\Vehicle::class => ['driver_id', \Modules\UserManagement\Entities\User::class],
        \Modules\UserManagement\Entities\IdVerification::class => ['user_id', \Modules\UserManagement\Entities\User::class],
        \Modules\UserManagement\Entities\WithdrawRequest::class => ['user_id', \Modules\UserManagement\Entities\User::class],
    ];

    /** @var int[]|null cities of this request; null: no limit */
    private static ?array $ids = null;
    /** @var string[]|null ride areas of those cities */
    private static ?array $zones = null;
    private static bool $manager = false;
    private static bool $scoped = false;
    private static int $off = 0;

    /** Called for each admin request, once it is known who asks. */
    public static function start($user, Request $request): void
    {
        self::stop();
        $own = self::cityIdsOf($user);
        self::$manager = $own !== [];
        $picked = Cities::area(Cities::get($request->hasSession() ? $request->session()->get(self::PICKED) : null));
        if (self::$manager) {
            $picked = $picked && in_array($picked['id'], $own, true) ? [$picked['id']] : $own;
        } elseif ($picked && !self::aboutOneRecord($request)) {
            // Head office looking at one city: its lists and totals. A record it opens is always shown.
            $picked = [$picked['id']];
        } else {
            return;
        }
        self::limitTo($picked);
    }

    /** @param int[] $cities main cities; the towns served with them come along */
    public static function limitTo(array $cities, ?bool $manager = null): void
    {
        self::$manager = $manager ?? self::$manager;
        $ids = $zones = [];
        foreach ($cities as $id) {
            $area = Cities::area(Cities::get($id));
            if ($area) {
                array_push($ids, ...Cities::together($area));
                $area['zone_id'] && $zones[] = $area['zone_id'];
            }
        }
        self::$ids = array_values(array_unique($ids)) ?: [0];
        self::$zones = array_values(array_unique($zones)) ?: ['none'];
        self::scopeModels();
    }

    public static function stop(): void
    {
        self::$ids = self::$zones = null;
        self::$manager = false;
        self::$off = 0;
    }

    /** Work that is not for one city: what follows a decision (pushes, checks that a name is free). */
    public static function without(callable $work): mixed
    {
        self::$off++;
        try {
            return $work();
        } finally {
            self::$off = max(0, self::$off - 1);
        }
    }

    /** @return int[]|null the cities to show; null: all */
    public static function ids(): ?array
    {
        return self::$off ? null : self::$ids;
    }

    /** @return string[]|null their ride areas */
    public static function zones(): ?array
    {
        return self::$off ? null : self::$zones;
    }

    /** Is this member of staff limited to some cities? */
    public static function isManager(): bool
    {
        return self::$manager;
    }

    /** For cached numbers: each view of the panel keeps its own. */
    public static function key(): string
    {
        $ids = self::ids();
        return $ids === null ? '' : '_c' . implode('-', $ids);
    }

    /** @return int[] main cities this member of staff is limited to; []: none, sees all */
    public static function cityIdsOf($user): array
    {
        if (!$user || $user->user_type === 'super-admin') {
            return [];
        }
        return DB::table('employee_cities')->where('user_id', $user->id)->pluck('city_id')->map(fn($id) => (int)$id)->all();
    }

    /** What the picker offers this member of staff: [id, name, status]. */
    public static function choices($user): array
    {
        $own = self::cityIdsOf($user);
        return array_values(array_filter(array_map(fn($c) => ['id' => $c['id'], 'name' => Cities::label($c), 'status' => $c['status']],
            array_filter(Cities::all(), fn($c) => $c['area_id'] === $c['id'] && ($own ? in_array($c['id'], $own, true) : $c['status'] !== 'listed')))));
    }

    /** Where a map or a search starts: the city looked at, else the first open one. @return array{0:float,1:float} */
    public static function centre(): array
    {
        $city = Cities::get(self::ids()[0] ?? null) ?? Cities::open()[0] ?? null;
        return $city ? [$city['lat'], $city['lng']] : [5.9597, 10.1460];
    }

    /** Its name, for a sentence. */
    public static function name(): string
    {
        return Cities::label(Cities::get(self::ids()[0] ?? null) ?? Cities::open()[0] ?? null) ?? 'Bamenda';
    }

    /** For a query written by hand on a table with a city column. */
    public static function where($query, string $column)
    {
        $ids = self::ids();
        return $ids === null ? $query : $query->whereIn($column, $ids);
    }

    public static function whereZone($query, string $column)
    {
        $zones = self::zones();
        return $zones === null ? $query : $query->whereIn($column, $zones);
    }

    /**
     * May a manager ask for this? The records in the address were found before the limit was on, so
     * they are looked up again; and people, which the models let through by id, must be of these
     * cities wherever the request names them (the address, the form).
     */
    public static function mayAsk(Request $request): bool
    {
        if (!self::$manager || self::ids() === null) {
            return true;
        }
        $ids = [];
        foreach ($request->route()?->parameters() ?? [] as $v) {
            if ($v instanceof \Illuminate\Database\Eloquent\Model) {
                if (!$v->newQuery()->whereKey($v->getKey())->exists()) {
                    return false;
                }
                $v = (string)$v->getKey();
            }
            $ids[] = $v;
        }
        $found = [];
        $values = array_merge($ids, $request->all());
        array_walk_recursive($values, function ($v) use (&$found) {
            if (is_string($v) && Str::isUuid($v)) {
                $found[$v] = true;
            }
        });
        if (!$found) {
            return true;
        }
        $people = DB::table('users')->whereIn('id', array_keys($found))->whereIn('user_type', [CUSTOMER, DRIVER])->pluck('id')->all();
        return !$people || self::people(DB::table('users'))->whereIn('id', $people)->count() === count($people);
    }

    /** Customers and drivers of these cities: seen there last, a driver whose home it is, or who had a trip there. Staff are never hidden. */
    private static function people($query)
    {
        $ids = self::ids();
        $zones = self::zones();
        return $query->where(fn($q) => $q
            ->whereNotIn('users.user_type', [CUSTOMER, DRIVER])
            ->orWhereIn('users.city_id', $ids)
            ->orWhereExists(fn($e) => $e->selectRaw('1')->from('driver_details')->whereColumn('driver_details.user_id', 'users.id')->whereIn('driver_details.home_city_id', $ids))
            ->orWhereExists(fn($e) => $e->selectRaw('1')->from('trip_requests')->whereColumn('trip_requests.customer_id', 'users.id')->whereIn('trip_requests.zone_id', $zones))
            ->orWhereExists(fn($e) => $e->selectRaw('1')->from('trip_requests')->whereColumn('trip_requests.driver_id', 'users.id')->whereIn('trip_requests.zone_id', $zones)));
    }

    /** The limit, on the models. Added once per process; without a city it does nothing. */
    private static function scopeModels(): void
    {
        if (self::$scoped) {
            return;
        }
        self::$scoped = true;
        $on = function (string $model, callable $rule) {
            class_exists($model) && $model::addGlobalScope('admin_city', function (Builder $q) use ($rule) {
                self::ids() !== null && $rule($q);
            });
        };
        foreach (self::ZONE as $model => $column) {
            $on($model, fn(Builder $q) => $q->whereIn($q->qualifyColumn($column), self::zones()));
        }
        foreach (self::CITY as $model) {
            $on($model, fn(Builder $q) => $q->whereIn($q->qualifyColumn('city_id'), self::ids()));
        }
        foreach (self::VIA as $model => [$column, $parent]) {
            $on($model, fn(Builder $q) => $q->whereIn($q->qualifyColumn($column), $parent::query()->select((new $parent)->getTable() . '.id')));
        }
        // A person named by their id is let through: a trip still shows its rider from another town.
        // What a manager may ask about a person is checked before the page runs (mayAsk).
        $on(\Modules\UserManagement\Entities\User::class, function (Builder $q) {
            self::byId($q) || self::people($q);
        });
        // An employer: from here, or with a job here.
        $on(\Modules\MarketManagement\Entities\JobEmployer::class, fn(Builder $q) => $q->where(fn($w) => $w
            ->whereIn($q->qualifyColumn('user_id'), \Modules\UserManagement\Entities\User::query()->select('users.id'))
            ->orWhereIn($q->qualifyColumn('id'), DB::table('job_posts')->whereIn('city_id', self::ids())->select('employer_id'))));
        // Money: what a trip of these cities moved, and what their people did.
        $on(\Modules\TransactionManagement\Entities\Transaction::class, fn(Builder $q) => $q->where(fn($w) => $w
            ->whereIn($q->qualifyColumn('attribute_id'), DB::table('trip_requests')->whereIn('zone_id', self::zones())->select('id'))
            ->orWhereIn($q->qualifyColumn('user_id'), DB::table('users')->whereIn('user_type', [CUSTOMER, DRIVER])->whereIn('city_id', self::ids())->select('id'))));
        // A head office of a bus company: when one of its branches is here.
        $on(\Modules\BusManagement\Entities\BusCompany::class, fn(Builder $q) => $q->whereIn($q->qualifyColumn('id'), DB::table('bus_agencies')->whereIn('city_id', self::ids())->whereNotNull('company_id')->select('company_id')));
        // On the map: a whole ride area, or a point near one of the cities.
        foreach ([\Modules\ZoneManagement\Entities\SafetyArea::class, \Modules\ZoneManagement\Entities\DangerReport::class] as $model) {
            $on($model, fn(Builder $q) => $q->where(function ($w) use ($q) {
                $w->whereIn($q->qualifyColumn('zone_id'), self::zones());
                foreach (self::ids() as $id) {
                    if ($c = Cities::get($id)) {
                        $lat = ($c['reach_km'] ?: 10) / 110.5;
                        $lng = ($c['reach_km'] ?: 10) / 108;
                        $w->orWhere(fn($b) => $b->whereNull($q->qualifyColumn('zone_id'))->whereBetween($q->qualifyColumn('latitude'), [$c['lat'] - $lat, $c['lat'] + $lat])->whereBetween($q->qualifyColumn('longitude'), [$c['lng'] - $lng, $c['lng'] + $lng]));
                    }
                }
            }));
        }
    }

    /** Is this query for given records (a relation, a find), not a list? */
    private static function byId(Builder $q): bool
    {
        $key = $q->getModel()->getKeyName();
        $names = [$key, $q->getModel()->getTable() . '.' . $key];
        foreach ($q->getQuery()->wheres as $w) {
            if (in_array($w['type'] ?? '', ['Basic', 'In', 'InRaw'], true) && in_array($w['column'] ?? '', $names, true) && ($w['operator'] ?? '=') === '=') {
                return true;
            }
        }
        return false;
    }

    /** The page of one record (an id in its address), or a change to one. */
    private static function aboutOneRecord(Request $request): bool
    {
        if (!in_array($request->method(), ['GET', 'HEAD'], true)) {
            return true;
        }
        foreach ($request->route()?->parameters() ?? [] as $v) {
            if (is_object($v) || Str::isUuid((string)$v) || ctype_digit((string)$v)) {
                return true;
            }
        }
        return false;
    }
}
