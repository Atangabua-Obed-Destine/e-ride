<?php

namespace Modules\ZoneManagement\Service;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Modules\ZoneManagement\Entities\City;
use Modules\ZoneManagement\Lib\Cities;

/**
 * How each city does, side by side: how many asked, how many got a driver and how fast, who came
 * back, who waits for E-Ride; and inside one city, where and when drivers are missing.
 * Test accounts are left out.
 */
class CityPulse
{
    /** @param int[]|null $only main cities; null: every city being worked on, and those people wait for */
    public function rows(?array $only = null, int $days = 7): Collection
    {
        return Cache::remember('city_pulse:' . ($only === null ? 'all' : implode('-', $only)) . ':' . $days, 60, fn() => $this->count($only, $days));
    }

    private function count(?array $only, int $days): Collection
    {
        $from = now()->subDays($days)->startOfDay();
        $month = now()->subDays(30);
        $testers = DB::table('users')->where('is_test_account', 1)->select('id');
        $cities = collect(Cities::all())->filter(fn($c) => $c['area_id'] === $c['id'] && ($only === null || in_array($c['id'], $only, true)));
        $trips = DB::table('trip_requests')->whereNotNull('zone_id')->where(fn($q) => $q->whereNull('customer_id')->orWhereNotIn('customer_id', $testers));

        $asked = (clone $trips)->where('created_at', '>=', $from)->groupBy('zone_id')
            ->selectRaw("zone_id, COUNT(*) n, SUM(CASE WHEN driver_id IS NOT NULL THEN 1 ELSE 0 END) got, SUM(CASE WHEN current_status = 'completed' THEN 1 ELSE 0 END) done, SUM(CASE WHEN current_status = 'completed' THEN paid_fare ELSE 0 END) money")->get()->keyBy('zone_id');
        $earned = DB::table('trip_request_fees')->join('trip_requests', 'trip_requests.id', '=', 'trip_request_fees.trip_request_id')->where('trip_requests.current_status', COMPLETED)->where('trip_requests.created_at', '>=', $from)
            ->whereNotIn('trip_requests.customer_id', $testers)->groupBy('trip_requests.zone_id')->selectRaw('trip_requests.zone_id, SUM(trip_request_fees.admin_commission) n')->pluck('n', 'zone_id');
        $waits = DB::table('trip_requests as t')->join('trip_status as s', 's.trip_request_id', '=', 't.id')->whereNotNull('s.accepted')->where('t.created_at', '>=', $from)
            ->where(fn($q) => $q->whereNull('t.ride_request_type')->orWhere('t.ride_request_type', 'regular'))->whereNotIn('t.customer_id', $testers)->orderByDesc('t.created_at')->limit(5000)
            ->selectRaw('t.zone_id, TIMESTAMPDIFF(SECOND, t.created_at, s.accepted) sec')->get()->filter(fn($r) => $r->sec >= 0 && $r->sec < 7200)->groupBy('zone_id')->map(fn($g) => (int)$g->median('sec'));
        $riders = (clone $trips)->where('current_status', COMPLETED)->where('created_at', '>=', $month)->whereNotNull('customer_id')->groupBy('zone_id', 'customer_id')->selectRaw('zone_id, customer_id, COUNT(*) n')->get()->groupBy('zone_id');
        $gaps = DB::table('demand_gaps')->where('created_at', '>=', $from)->groupBy('city_id', 'kind')->selectRaw('city_id, kind, COUNT(*) n')->get()->groupBy('city_id');
        $waiting = DB::table('city_waitlist')->whereNull('told_at')->groupBy('city_id', 'role')->selectRaw('city_id, role, COUNT(*) n')->get()->groupBy('city_id');
        $people = DB::table('users')->whereIn('user_type', [CUSTOMER, DRIVER])->where('is_active', 1)->whereNull('deleted_at')->whereNotNull('city_id')->groupBy('city_id', 'user_type')->selectRaw('city_id, user_type, COUNT(*) n')->get()->groupBy('city_id');
        $shops = collect(['stores', 'market_shops', 'bus_agencies'])->flatMap(fn($t) => DB::table($t)->whereNotNull('city_id')->when($t === 'stores', fn($q) => $q->where('is_active', 1)->whereNull('deleted_at'), fn($q) => $q->where('status', 'live'))
            ->groupBy('city_id')->selectRaw('city_id, COUNT(*) n')->get())->groupBy('city_id')->map(fn($g) => $g->sum('n'));
        $opening = app(CityOpening::class);

        return $cities->map(function (array $c) use ($asked, $earned, $waits, $riders, $gaps, $waiting, $people, $shops, $opening) {
            $ids = Cities::together($c);
            $sum = fn(Collection $by, callable $pick) => (int)collect($ids)->sum(fn($id) => collect($by[$id] ?? [])->filter($pick)->sum('n'));
            $a = $asked[$c['zone_id']] ?? null;
            $r = $riders[$c['zone_id']] ?? collect();
            return [
                'id' => $c['id'], 'name' => $c['name'], 'status' => $c['status'], 'with' => collect($ids)->reject(fn($id) => $id === $c['id'])->map(fn($id) => Cities::get($id)['name'])->values()->all(),
                'asked' => (int)($a->n ?? 0), 'done' => (int)($a->done ?? 0), 'served' => $a && $a->n ? (int)round(100 * $a->got / $a->n) : null,
                'wait' => $waits[$c['zone_id']] ?? null, 'money' => (float)($a->money ?? 0), 'earned' => (float)($earned[$c['zone_id']] ?? 0),
                'riders' => $r->count(), 'back' => $r->count() ? (int)round(100 * $r->where('n', '>', 1)->count() / $r->count()) : null,
                'no_driver' => $sum($gaps, fn($g) => $g->kind === 'no_driver'), 'not_open' => $sum($gaps, fn($g) => $g->kind === 'not_open'),
                'customers' => $sum($people, fn($p) => $p->user_type === CUSTOMER), 'drivers' => $opening->drivers($ids),
                'waiting' => $sum($waiting, fn($w) => $w->role === 'customer'), 'waiting_drivers' => $sum($waiting, fn($w) => $w->role === 'driver'),
                'partners' => (int)collect($ids)->sum(fn($id) => $shops[$id] ?? 0),
            ];
        })->filter(fn($r) => $r['status'] !== City::LISTED || $r['waiting'] + $r['waiting_drivers'] + $r['not_open'] > 0 || $r['customers'] >= 5)
            ->sortBy(fn($r) => [array_search($r['status'], [City::OPEN, City::PAUSED, City::SOON, City::PREPARING, City::LISTED], true), -$r['asked'], -$r['waiting'], $r['name']])->values();
    }

    /** Where and when nobody came, in the last 30 days: [places: [name, n], hours: 24 numbers]. */
    public function gaps(array $city, int $days = 30): array
    {
        $rows = DB::table('demand_gaps')->whereIn('city_id', Cities::together($city))->whereIn('kind', ['no_driver', 'not_open'])->where('created_at', '>=', now()->subDays($days))->orderByDesc('id')->limit(2000)->get(['latitude', 'longitude', 'created_at']);
        $marks = DB::table('landmarks')->where('is_active', 1)->whereIn('city_id', Cities::together($city))->get(['name', 'area', 'latitude', 'longitude']);
        $hours = array_fill(0, 24, 0);
        $places = [];
        foreach ($rows as $r) {
            $hours[(int)date('G', strtotime($r->created_at))]++;
            $near = $marks->sortBy(fn($m) => Cities::km($m->latitude, $m->longitude, $r->latitude, $r->longitude))->first();
            $name = $near && Cities::km($near->latitude, $near->longitude, $r->latitude, $r->longitude) <= 2 ? ($near->area ?: $near->name) : round($r->latitude, 2) . ', ' . round($r->longitude, 2);
            $places[$name] = ($places[$name] ?? 0) + 1;
        }
        arsort($places);
        return ['total' => $rows->count(), 'places' => array_slice($places, 0, 8, true), 'hours' => $hours];
    }
}
