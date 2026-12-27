<?php
/*
 * The activity button of a bus agency and of its head office: seat requests (answered from any page when
 * nothing has to be looked at first), the paper sheets, boarding, departures without a bus, refunds,
 * paused sales, statements, who sees what. Through the real app and portal requests. Rolled back.
 *   php tests/Activity/bus_button_test.php
 */
require __DIR__ . '/../Support/boot.php';
app()['env'] = 'testing'; // no CSRF token needed for the posts

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Modules\BusManagement\Entities\BusAgency;
use Modules\BusManagement\Entities\BusBooking;
use Modules\BusManagement\Entities\BusCompanyStaff;
use Modules\BusManagement\Entities\BusCompanyStatement;
use Modules\BusManagement\Entities\BusDeparture;
use Modules\BusManagement\Entities\BusDestination;
use Modules\BusManagement\Entities\BusSeatClaim;
use Modules\BusManagement\Entities\BusStaff;
use Modules\BusManagement\Entities\BusStatement;
use Modules\BusManagement\Entities\BusTicket;
use Modules\BusManagement\Entities\BusVehicle;
use Modules\BusManagement\Entities\BusWaitlist;
use Modules\BusManagement\Service\CompanyService;

run(function () {
    Http::fake(fn() => Http::response(['access_token' => 't', 'expires_in' => 3600], 200));
    $manager = new Illuminate\Foundation\Testing\DatabaseTransactionsManager([DB::connection()->getName()]);
    app()->instance('db.transactions', $manager);
    DB::connection()->setTransactionManager($manager);
    $manager->begin(DB::connection()->getName(), 1);
    DB::table('business_settings')->whereIn('settings_type', ['bus_settings', \App\StaffActivity\Settings::TYPE])->delete();
    \App\Lib\BusinessSettingCache::flush();
    DB::table('safety_areas')->delete();
    Carbon::setTestNow(today()->setTime(9, 0));

    $agency = function (string $city, array $more = []) {
        return BusAgency::create($more + ['name' => 'Test Express ' . $city, 'slug' => 'test-' . Str::lower(Str::random(8)), 'google_place_id' => 'x' . Str::random(12), 'origin_city' => $city, 'lat' => 5.96, 'lng' => 10.15, 'phone' => '677000003',
            'status' => BusAgency::LIVE, 'fapshi_ok_at' => now(), 'webhook_code' => Str::lower(Str::random(12)), 'rules' => ['id_check' => 'number', 'paper_copy' => false], 'commission_app_pct' => 5, 'commission_counter_pct' => 2])->fresh();
    };
    $bamenda = $agency('Bamenda');
    $douala = $agency('Douala');
    $stranger = $agency('Buea');
    $worker = function (string $name, BusAgency $a, string $role) {
        $u = person($name, PARTNER_USER_TYPE);
        BusStaff::create(['agency_id' => $a->id, 'user_id' => $u->id, 'role' => $role, 'active' => true]);
        return $u;
    };
    $boss = $worker('Fru', $bamenda, BusStaff::MANAGER);
    $mary = $worker('Mary', $bamenda, BusStaff::COUNTER);
    $gate = $worker('Paul', $bamenda, BusStaff::BOARDING);
    $books = $worker('Awa', $bamenda, BusStaff::ACCOUNTANT);
    $other = $worker('Eto', $stranger, BusStaff::MANAGER);

    $bus = fn(BusAgency $a) => BusVehicle::create(['agency_id' => $a->id, 'registration' => 'NW ' . random_int(100, 999) . ' AB', 'class' => 'vip', 'status' => 'active', 'total_seats' => 30, 'seats_per_row' => 4, 'aisle_position' => 2]);
    $depart = function (BusAgency $a, Carbon $at, ?BusVehicle $v, string $to = 'Yaoundé') {
        $dest = BusDestination::firstOrCreate(['agency_id' => $a->id, 'city' => $to], ['duration_minutes' => 360, 'active' => true]);
        return BusDeparture::create(['agency_id' => $a->id, 'destination_id' => $dest->id, 'class' => 'vip', 'kind' => 'regular', 'date' => $at->toDateString(), 'time' => $at->format('H:i'), 'vehicle_id' => $v?->id, 'seat_plan' => ['seats' => array_map('strval', range(1, 30))], 'capacity' => 30, 'status' => BusDeparture::SCHEDULED])->fresh();
    };
    $book = function (BusDeparture $d, $who, string $status, array $seats, array $more = [], string $ticket = BusTicket::HELD) {
        $b = BusBooking::create($more + ['code' => Str::upper(Str::random(8)), 'agency_id' => $d->agency_id, 'departure_id' => $d->id, 'customer_id' => $who->id, 'source' => BusBooking::APP, 'status' => $status, 'amount' => 6000 * count($seats), 'phone' => $who->phone, 'respond_by' => now()->addMinutes(10)])->fresh();
        foreach ($seats as $s) {
            $t = BusTicket::create(['code' => Str::upper(Str::random(8)), 'booking_id' => $b->id, 'departure_id' => $d->id, 'seat' => (string)$s, 'passenger_name' => 'P ' . $s, 'fare' => 6000, 'status' => $ticket]);
            $ticket !== BusTicket::CANCELLED && BusSeatClaim::create(['departure_id' => $d->id, 'seat' => (string)$s, 'ticket_id' => $t->id]);
        }
        return $b;
    };
    $ask = function ($who, string $q = '', string $portal = 'bus-agency') {
        Cache::flush();
        [$code, $body] = admin('GET', '/partner/' . $portal . '/activity' . $q, [], $who, true);
        $d = json_decode($body, true) ?? [];
        $d['code'] = $code;
        $d['lines'] = collect($d['groups'] ?? [])->flatMap(fn($rows, $g) => collect($rows)->map(fn($l) => $l + ['g' => $g]))->keyBy('id');
        return $d;
    };
    $press = function (array $action, $who, array $more = []) {
        [$code, $body] = admin('POST', preg_replace('#^.*?/partner/#', '/partner/', parse_url($action['url'], PHP_URL_PATH)), (array)$action['body'] + $more, $who, true);
        return [$code, json_decode($body, true) ?? $body];
    };
    $eats = person('Ngwe', 'customer', ['fcm_token' => 'tok', 'current_language_key' => 'en']);
    $late = person('Tabi', 'customer', ['fcm_token' => 'tok', 'current_language_key' => 'en']);

    /* ---------------------------------------------------------------- 1. a seat request */
    $d = $ask($mary);
    check('a quiet agency: nothing', $d['code'] === 200 && $d['count'] === 0 && $d['lines']->isEmpty() && $d['marks']['requests'] === 0 && $d['paper']['on'] === false, $d);
    $v = $bus($bamenda);
    $noon = $depart($bamenda, today()->setTime(12, 0), $v);
    $b = $book($noon, $eats, BusBooking::REQUESTED, [4, 12]);
    $d = $ask($mary);
    $l = $d['lines']['seats:' . $b->id] ?? null;
    check('a seat request rings, with the minutes, the seats and the sum', $l && $l['g'] === 'now' && $d['ring'] === ['seats:' . $b->id] && Carbon::parse($l['by'])->eq($b->respond_by) && str_contains($l['text'], '4, 12') && str_contains($l['money_text'], '12,000') && str_contains($l['title'], '2 seat'), $d);
    check('the badge of Today comes with it', $d['marks']['requests'] === 1);
    check('the boarding agent and the accountant do not see it, another agency neither', !isset($ask($gate)['lines']['seats:' . $b->id]) && $ask($books)['lines']->isEmpty() && !isset($ask($other)['lines']['seats:' . $b->id]));
    check('nor do they get the counter\'s numbers', !isset($ask($gate)['paper']) && $ask($books)['marks'] === null);
    [$code] = admin('POST', '/partner/bus-agency/activity/claim', ['item' => 'seats:' . $b->id, 'on' => 1], $mary, true);
    $d = $ask($boss);
    check('Mary is on it: quiet for the manager, with her name', $code === 200 && $d['ring'] === [] && $d['lines']['seats:' . $b->id]['taken']['by'] === 'Mary Test', $d['lines']['seats:' . $b->id] ?? $d);
    [$code, $r] = $press($l['actions'][0], $mary);
    $d = $ask($mary);
    check('accepted from the panel: the passenger pays now, with their time', $code === 200 && $r['ok'] === true && $b->fresh()->status === BusBooking::ACCEPTED && ($d['lines']['paying:' . $b->id]['g'] ?? null) === 'progress' && $d['count'] === 0, $r);
    [$code, $r] = $press($l['actions'][0], $boss);
    check('a colleague a second later is told, nothing breaks', $code === 422 && ($r['message'] ?? '') !== '', $r);

    $bamenda->update(['rules' => ['id_check' => 'agents', 'paper_copy' => false]]);
    $id = $book($noon, $late, BusBooking::REQUESTED, [7], ['booker_verification_id' => (string)Str::uuid()]);
    $l = $ask($mary)['lines']['seats:' . $id->id];
    check('an ID to look at: no quick accept, the page instead', !isset($l['actions'][0]['url']) && isset($l['actions'][0]['href']) && str_contains($l['text'], 'ID'), $l['actions']);
    $id->update(['status' => BusBooking::DECLINED]);
    BusSeatClaim::where('seat', '7')->where('departure_id', $noon->id)->delete();

    /* ---------------------------------------------------------------- 2. the paper sheets */
    $bamenda->update(['rules' => ['id_check' => 'number', 'paper_copy' => true]]);
    $r2 = $book($noon, $late, BusBooking::REQUESTED, [9]);
    $d = $ask($mary);
    check('with a paper copy: pencil first, on the page', !isset($d['lines']['seats:' . $r2->id]['actions'][0]['url']) && str_contains($d['lines']['seats:' . $r2->id]['text'], 'Pencil'), $d['lines']['seats:' . $r2->id]);
    check('the alarm of the sheets gets its list from the same answer', $d['paper']['on'] === true && count($d['paper']['todo']) === 2 && ($d['lines']['paper:all']['count'] ?? 0) === 2 && $d['count'] === 3, $d['paper']);
    $v1 = $d['v'];
    [$code] = admin('POST', '/partner/bus-agency/paper/' . $noon->id . '/tick', ['seat' => '4', 'action' => 'pencil'], $mary, true);
    $d = $ask($mary, '?v=' . $v1);
    check('a seat ticked on the sheet changes the answer', $code === 200 && $d['v'] !== $v1 && count($d['paper']['todo']) === 1, $d['paper'] ?? $d);
    [$code, $body] = admin('GET', '/partner/bus-agency/departures', [], $mary);
    check('the portal has the button; the old badge feed is gone', $code === 200 && str_contains($body, 'window.SA_CFG') && !str_contains($body, 'today\/feed?count'), $code);
    [$code, $body] = admin('GET', '/partner/bus-agency/today/feed?av=x&fresh=1', [], $mary, true);
    $t = json_decode($body, true);
    check('Today\'s own answer carries the lines', $code === 200 && isset($t['activity']['groups']) && $t['count'] === 1);
    [, $body] = admin('GET', '/partner/bus-agency/today/feed', [], $mary, true);
    check('and an old page gets no more than before', array_key_exists('activity', json_decode($body, true)) && json_decode($body, true)['activity'] === null);
    $bamenda->update(['rules' => ['id_check' => 'number', 'paper_copy' => false]]);
    $r2->update(['status' => BusBooking::DECLINED]);

    /* ---------------------------------------------------------------- 3. the buses */
    $soon = $depart($bamenda, today()->setTime(9, 40), $v, 'Douala');
    $book($soon, $eats, BusBooking::PAID, [1, 2], ['paid_at' => now()], BusTicket::VALID);
    $noBus = $depart($bamenda, today()->setTime(15, 0), null, 'Buea');
    $d = $ask($gate);
    $l = $d['lines']['board:' . $soon->id] ?? null;
    check('the boarding agent sees the bus that leaves soon, and only that', $l && $l['g'] === 'progress' && str_contains($l['text'], '0 of 2') && $d['lines']->count() === 1, $d);
    [$code] = $press($l['actions'][0], $gate);
    check('"Start boarding" from the panel', $code === 200 && $soon->fresh()->status === BusDeparture::BOARDING);
    check('a departure without a bus is the manager\'s', $ask($boss)['lines']['no_bus:' . $noBus->id]['g'] === 'now' && !isset($ask($mary)['lines']['no_bus:' . $noBus->id]));
    Carbon::setTestNow(today()->setTime(9, 55));
    $d = $ask($gate);
    check('ten minutes after its time: it should have left', ($d['lines']['gone:' . $soon->id]['g'] ?? null) === 'now' && in_array('gone:' . $soon->id, $d['chime'], true) && !isset($d['lines']['gone:' . $soon->id]['actions'][0]['url']), $d);

    /* ---------------------------------------------------------------- 4. money and pauses */
    $back = $book($noon, $late, BusBooking::CANCELLED, [20], ['refund_status' => 'due', 'refund_amount' => 6000, 'refund_owed' => 6000, 'refund_due_by' => now()->addDay()], BusTicket::CANCELLED);
    BusStatement::create(['agency_id' => $bamenda->id, 'month' => today()->subMonth()->startOfMonth()->toDateString(), 'app_tickets' => 10, 'app_fares' => 60000, 'app_commission' => 3000, 'counter_tickets' => 0, 'counter_fares' => 0, 'counter_commission' => 0, 'total' => 3000, 'due_on' => today()->subDay()->toDateString(), 'status' => 'due']);
    $d = $ask($boss);
    $ref = $d['lines']['bus_refund:' . $back->id] ?? null;
    check('a refund to send: the manager\'s, opened on its page, no quick button', $ref && $ref['g'] === 'now' && $ref['actions'] === [] && !isset($ask($mary)['lines']['bus_refund:' . $back->id]), $ref);
    check('a late statement', $d['lines']->contains(fn($l) => str_starts_with($l['id'], 'bus_statement:') && $l['g'] === 'now' && str_contains($l['title'], 'late')), $d['lines']->keys());
    $bamenda->update(['online_paused_at' => now(), 'online_pause_auto' => true]);
    $l = $ask($mary)['lines']['app_paused:' . $bamenda->id] ?? null;
    [$code] = $press($l['actions'][0], $mary);
    check('app sales paused, and resumed from the panel', $l['g'] === 'now' && $code === 200 && $bamenda->fresh()->online_paused_at === null);

    foreach (range(1, 4) as $i) {
        BusWaitlist::create(['departure_id' => $noon->id, 'user_id' => person('W' . $i)->id]);
    }
    check('four people wait for a seat: an extra bus is suggested to the manager', collect($ask($boss)['tips'])->contains(fn($t) => str_starts_with($t['id'], 'waitlist:')) && !collect($ask($mary)['tips'])->contains(fn($t) => str_starts_with($t['id'], 'waitlist:')));

    /* ---------------------------------------------------------------- 5. the head office */
    $companies = app(CompanyService::class);
    $company = $companies->create(['name' => 'Test Express']);
    $bamenda->update(['company_id' => $company->id, 'region' => 'NW']);
    $douala->update(['company_id' => $company->id, 'region' => 'LT']);
    $head = function (string $name, string $role, ?array $only = null) use ($company) {
        $u = person($name, PARTNER_USER_TYPE);
        BusCompanyStaff::create(['company_id' => $company->id, 'user_id' => $u->id, 'role' => $role, 'agency_ids' => $only, 'active' => true]);
        return $u;
    };
    $director = $head('Director', BusCompanyStaff::DIRECTOR);
    $region = $head('Region', BusCompanyStaff::REGIONAL, [(string)$douala->id]);
    $accounts = $head('Accounts', BusCompanyStaff::ACCOUNTANT);
    $office = fn($who) => $ask($who, '', 'bus-company');
    $x = $book($noon, $late, BusBooking::REQUESTED, [25], ['respond_by' => now()->addMinutes(8)]);
    $d = $office($director);
    check('the head office sees that a branch has a request', $d['code'] === 200 && ($d['lines']['branch_requests:' . $bamenda->id]['g'] ?? null) === 'progress', $d);
    check('a regional manager only sees their branches', !isset($office($region)['lines']['branch_requests:' . $bamenda->id]));
    Carbon::setTestNow(now()->addMinutes(6));
    $d = $office($director);
    $l = $d['lines']['branch_requests:' . $bamenda->id];
    check('two minutes left and nobody answers: call the branch', $l['g'] === 'now' && ($l['actions'][0]['tel'] ?? '') !== '' && in_array($l['id'], $d['chime'], true), $l);
    Carbon::setTestNow(today()->setTime(10, 5));
    $d = $office($director);
    check('a bus that has not left, a departure without a bus, a refund waiting', isset($d['lines']['branch_gone:' . $soon->id], $d['lines']['branch_no_bus:' . $bamenda->id], $d['lines']['branch_refunds:' . $bamenda->id]), $d['lines']->keys());
    $douala->update(['online_paused_at' => now(), 'online_pause_auto' => true]);
    $l = $office($accounts)['lines']['branch_paused:' . $douala->id];
    check('the accountant sees a paused branch but cannot resume it', collect($l['actions'])->every(fn($a) => !isset($a['url'])), $l['actions']);
    $l = $office($region)['lines']['branch_paused:' . $douala->id];
    [$code] = $press($l['actions'][0], $region);
    check('the regional manager resumes it from the panel', $code === 200 && $douala->fresh()->online_paused_at === null);
    BusCompanyStatement::create(['company_id' => $company->id, 'month' => today()->subMonth()->startOfMonth()->toDateString(), 'total' => 9000, 'due_on' => today()->addDays(5)->toDateString(), 'status' => 'due']);
    $has = fn($d) => $d['lines']->contains(fn($l) => str_starts_with($l['id'], 'company_statement:'));
    check('the company\'s bill: the director and the accountant, not a regional manager', $has($office($director)) && $has($office($accounts)) && !$has($office($region)));
    [$code, $body] = admin('GET', '/partner/bus-company/overview', [], $director);
    check('the head office portal has the button', $code === 200 && str_contains($body, 'window.SA_CFG'), $code);

    $part = \App\StaffActivity\Board::answer('bus:gap', 'x', $mary, fn() => \App\StaffActivity\Board::gather(['ok' => fn() => [], 'broken' => fn() => throw new RuntimeException('test')]), fn() => true);
    check('a source that cannot be read is said, never "All clear"', $part['gap'] === true && $part['count'] === 0 && $ask($boss)['gap'] === false, $part);

    /* ---------------------------------------------------------------- 6. switched off */
    \App\StaffActivity\Settings::save(['admin' => 1, 'store' => 1, 'hotel' => 1], 15);
    [$code, $body] = admin('GET', '/partner/bus-agency/departures', [], $mary);
    check('switched off: the old badge feed is back', $code === 200 && !str_contains($body, 'window.SA_CFG') && str_contains($body, 'today\/feed?count') && ($ask($mary)['off'] ?? false) === true);
});
