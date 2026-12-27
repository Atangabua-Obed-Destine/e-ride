<?php
/*
 * The activity button of a hotel: guests waiting for an answer (and answering from any page), rooms kept
 * until a time, a guest on the way in an E-Ride, arrivals, departures, cleaning, an old rooms board, who of
 * the hotel sees what. Through the real app and portal requests. Rolled back.
 *   php tests/Activity/hotel_button_test.php
 */
require __DIR__ . '/../Support/boot.php';
app()['env'] = 'testing'; // no CSRF token needed for the posts

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Modules\HotelManagement\Entities\Hotel;
use Modules\HotelManagement\Entities\HotelInquiry;
use Modules\HotelManagement\Entities\HotelMessage;
use Modules\HotelManagement\Entities\HotelRoom;
use Modules\HotelManagement\Entities\HotelRoomType;
use Modules\HotelManagement\Entities\HotelStaff;
use Modules\HotelManagement\Entities\HotelStay;
use Modules\HotelManagement\Service\InquiryService;
use Modules\HotelManagement\Service\PartnerService;
use Modules\HotelManagement\Service\StayService;
use Modules\PlaceManagement\Entities\Place;
use Modules\TripManagement\Entities\TripRequest;
use Modules\UserManagement\Entities\User;

run(function () {
    Http::fake(fn() => Http::response(['access_token' => 't', 'expires_in' => 3600], 200));
    $manager = new Illuminate\Foundation\Testing\DatabaseTransactionsManager([DB::connection()->getName()]);
    app()->instance('db.transactions', $manager);
    DB::connection()->setTransactionManager($manager);
    $manager->begin(DB::connection()->getName(), 1);
    onlyTestZones();
    $zone = testZone('Bamenda', 5.96, 10.155, 14);
    DB::table('business_settings')->whereIn('settings_type', ['hotel_settings', \App\StaffActivity\Settings::TYPE])->delete();
    \App\Lib\BusinessSettingCache::flush();
    Carbon::setTestNow(today()->setTime(10, 0)); // guests leave by 11:00

    $makeHotel = function (string $name, array $numbers) use ($zone) {
        $place = Place::create(['name' => $name, 'category' => 'hotel', 'explore_category' => 'stay', 'latitude' => 5.955, 'longitude' => 10.15, 'zone_id' => $zone->id, 'address' => 'Up Station', 'phone' => '677000002', 'is_active' => 1]);
        [$hotel, $login] = app(PartnerService::class)->makePartner($place->fresh(), ['manager_name' => $name . ' boss', 'password' => 'secret-pass-1'], null);
        $boss = User::findOrFail(HotelStaff::where('hotel_id', $hotel->id)->value('user_id'));
        $type = HotelRoomType::create(['hotel_id' => $hotel->id, 'name' => 'Standard', 'beds' => '1 double', 'max_guests' => 2, 'price_from' => 15000, 'photos' => ['a.jpg'], 'active' => true, 'sort' => 1]);
        foreach ($numbers as $n) {
            HotelRoom::create(['hotel_id' => $hotel->id, 'room_type_id' => $type->id, 'number' => $n, 'state' => 'ready', 'active' => true]);
        }
        return [$hotel->fresh(), $boss, $type];
    };
    [$hotel, $boss, $type] = $makeHotel('Hilltop', ['1', '2', '3', '4', '5']);
    [$other, $otherBoss] = $makeHotel('Valley', ['1']);
    [$row] = app(PartnerService::class)->addStaff($hotel, ['name' => 'Mary', 'role' => HotelStaff::RECEPTION, 'password' => 'secret-pass-1']);
    $mary = User::findOrFail($row->user_id);
    $room = fn(string $n) => HotelRoom::where('hotel_id', $hotel->id)->where('number', $n)->first();

    $ask = function ($who, string $q = '') {
        Cache::flush();
        [$code, $body] = admin('GET', '/partner/hotel/activity' . $q, [], $who);
        $d = json_decode($body, true) ?? [];
        $d['code'] = $code;
        $d['lines'] = collect($d['groups'] ?? [])->flatMap(fn($rows, $g) => collect($rows)->map(fn($l) => $l + ['g' => $g]))->keyBy('id');
        return $d;
    };
    // A button of the panel, pressed as the browser presses it.
    $press = function (array $action, $who, array $more = []) {
        [$code, $body] = admin('POST', parse_url($action['url'], PHP_URL_PATH) ? preg_replace('#^.*?/partner/#', '/partner/', parse_url($action['url'], PHP_URL_PATH)) : '', (array)$action['body'] + $more, $who, true);
        return [$code, json_decode($body, true) ?? $body];
    };
    $guest = person('Ngwe', 'customer', ['last_name' => 'Marie', 'fcm_token' => 'tok', 'current_language_key' => 'en']);
    $late = person('Tabi', 'customer', ['last_name' => 'Paul', 'fcm_token' => 'tok', 'current_language_key' => 'en']);
    $question = fn($who, $in, $out, $text = null) => app(InquiryService::class)->ask($who, $hotel->fresh(), ['room_type_id' => $type->id, 'check_in' => $in->toDateString(), 'check_out' => $out->toDateString(), 'guests' => 2, 'rooms' => 1, 'question' => $text]);

    /* ---------------------------------------------------------------- 1. not open yet */
    $type->update(['photos' => []]);
    $d = $ask($boss);
    check('a hotel still setting up: the manager is told what is missing, the reception is not', $d['code'] === 200 && str_contains($d['lines']['setup:' . $hotel->id]['text'] ?? '', 'photo') && $ask($mary)['lines']->isEmpty(), $d);
    $type->update(['photos' => ['a.jpg']]);
    app(PartnerService::class)->refreshStatus($hotel);
    $hotel->refresh();
    check('the test hotel is open', $hotel->isLive(), $hotel->toArray());
    $d = $ask($mary);
    check('a quiet hotel: nothing', $d['count'] === 0 && $d['ring'] === [] && $d['lines']->isEmpty() && $d['marks']['inbox'] === 0, $d);

    /* ---------------------------------------------------------------- 2. a guest asks */
    $q = $question($guest, today(), today()->addDays(2), 'Is breakfast included?');
    $d = $ask($mary);
    $l = $d['lines']['guest_asks:' . $q->id] ?? null;
    check('a guest who asks for today rings, with the dates and their words', $l && $l['g'] === 'now' && $d['ring'] === ['guest_asks:' . $q->id] && str_contains($l['title'], 'Ngwe M.') && str_contains($l['text'], 'Is breakfast included?') && str_contains($l['text'], 'Standard'), $d);
    check('the inbox badge comes with it', $d['marks']['inbox'] === 1);
    check('the full name stays out of it', !str_contains(json_encode($d), 'Marie'), $l);
    check('another hotel does not see it', $ask($otherBoss)['lines']->isEmpty());
    $far = $question($late, today()->addDays(20), today()->addDays(22));
    $d = $ask($mary);
    check('a question for later sounds once and comes after today\'s', in_array('guest_asks:' . $far->id, $d['chime'], true) && $d['ring'] === ['guest_asks:' . $q->id] && $d['groups']['now'][0]['id'] === 'guest_asks:' . $q->id, $d);
    $hotel->forceFill(['answer_always' => false, 'answer_from' => '14:00', 'answer_until' => '22:00'])->save();
    check('outside the hours the hotel answers, one sound', $ask($mary)['ring'] === []);
    $hotel->forceFill(['answer_always' => true])->save();

    [$code, $r] = [admin('POST', '/partner/hotel/activity/claim', ['item' => 'guest_asks:' . $q->id, 'on' => 1], $mary)[0], null];
    $d = $ask($boss);
    check('Mary is on it: the manager sees her name and no ring', $code === 200 && $d['ring'] === [] && $d['lines']['guest_asks:' . $q->id]['taken']['by'] === 'Mary' && $d['lines']['guest_asks:' . $q->id]['g'] === 'progress', $d);

    $write = $l['actions'][0];
    check('the answer is written there, with ready ones to choose', $write['write']['name'] === 'body' && count($write['write']['quick']) === 3);
    [$code, $r] = $press($write, $mary, ['body' => '']);
    check('an empty answer is refused, with the reason', $code === 422 && ($r['message'] ?? '') !== '', $r);
    [$code, $r] = $press($write, $mary, ['body' => 'Yes, breakfast is included.']);
    $d = $ask($mary);
    $said = HotelMessage::where('inquiry_id', $q->id)->where('sender', 'hotel')->latest('id')->first();
    check('answered from the panel: the guest has it, and it is remembered as the first answer', $code === 200 && $said?->body === 'Yes, breakfast is included.' && $said->user_id === $mary->id && $q->fresh()->status === HotelInquiry::ANSWERED && $q->fresh()->first_answer_at !== null, $r);
    check('and it leaves the list for everyone', !isset($d['lines']['guest_asks:' . $q->id]) && !isset($ask($boss)['lines']['guest_writes:' . $q->id]), $d);
    app(InquiryService::class)->guestWrite($q->fresh(), $guest, 'Thank you, please keep one.');
    $d = $ask($mary);
    check('the guest writes again: one sound, not a new question', isset($d['lines']['guest_writes:' . $q->id]) && in_array('guest_writes:' . $q->id, $d['chime'], true), $d);

    /* ---------------------------------------------------------------- 3. a room kept, on the way, here */
    app(InquiryService::class)->keep($q->fresh(), $mary->id, ['room_type_id' => $type->id, 'room_id' => $room('1')->id, 'until' => now()->addHours(2)->format('Y-m-d H:i')]);
    app(InquiryService::class)->markReadByHotel($q->fresh());
    $stay = HotelStay::where('inquiry_id', $q->id)->first();
    $d = $ask($mary);
    $l = $d['lines']['kept:' . $stay->id] ?? null;
    check('the kept room, with the time left', $l && $l['g'] === 'progress' && str_contains($l['title'], '1') && Carbon::parse($l['by'])->eq($stay->kept_until), $d);
    $changed = $d['marks']['rooms'];
    Carbon::setTestNow(now()->addMinutes(100));
    $d = $ask($mary);
    check('twenty minutes before the end: now, one sound', $d['lines']['kept:' . $stay->id]['g'] === 'now' && in_array('kept:' . $stay->id, $d['chime'], true), $d['lines']['kept:' . $stay->id] ?? $d);
    $trip = new TripRequest;
    $trip->forceFill(['customer_id' => $guest->id, 'zone_id' => $zone->id, 'type' => RIDE_REQUEST, 'current_status' => ONGOING, 'payment_method' => 'fapshi', 'estimated_fare' => 800, 'actual_fare' => 800, 'estimated_distance' => 2])->save();
    $trip = TripRequest::where('customer_id', $guest->id)->latest()->first();
    $trip->coordinate()->create(['pickup_coordinates' => new \MatanYadaev\EloquentSpatial\Objects\Point(5.96, 10.16), 'destination_coordinates' => new \MatanYadaev\EloquentSpatial\Objects\Point(5.955, 10.15), 'start_coordinates' => new \MatanYadaev\EloquentSpatial\Objects\Point(5.96, 10.16), 'pickup_address' => 'A', 'destination_address' => 'Hilltop']);
    $d = $ask($mary);
    $l = $d['lines']['kept:' . $stay->id];
    check('the guest is on the way in an E-Ride: no alarm, it says so', $l['g'] === 'progress' && str_contains($l['title'], 'on the way') && !in_array($l['id'], $d['chime'], true) && !str_contains($l['text'], 'free again'), $l);
    [$code, $r] = $press($l['actions'][0], $mary);
    check('"The guest is here" from the panel: in the house', $code === 200 && $r['ok'] === true && $stay->fresh()->status === HotelStay::IN_HOUSE && $q->fresh()->status === HotelInquiry::ARRIVED, $r);
    [$code, $r] = $press($l['actions'][0], $boss);
    check('pressed again by a colleague: told why, nothing breaks', $code === 422 && ($r['message'] ?? '') !== '', $r);
    $d = $ask($mary);
    check('it is gone, and open rooms boards know they are old', !isset($d['lines']['kept:' . $stay->id]) && $d['marks']['rooms'] > $changed, $d['marks']);

    /* ---------------------------------------------------------------- 4. today at the desk */
    Carbon::setTestNow(today()->setTime(10, 0));
    $stays = app(StayService::class);
    $away = $stays->book($hotel, $room('2'), today(), today()->addDay(), 'phone', ['guest_name' => 'Mr Fon'], $boss->id);
    $leaves = $stays->walkIn($hotel, $room('3'), today()->addDay(), ['guest_name' => 'Bih'], $boss->id);
    $leaves->forceFill(['check_in' => today()->subDay()->toDateString(), 'check_out' => today()->toDateString()])->save();
    $d = $ask($mary);
    check('who arrives and who leaves today', ($d['lines']['arrives:' . $away->id]['g'] ?? null) === 'progress' && ($d['lines']['leaves:' . $leaves->id]['g'] ?? null) === 'progress' && $d['count'] === 1, $d);
    Carbon::setTestNow(today()->setTime(11, 30));
    $d = $ask($mary);
    check('past the hour to leave: now', $d['lines']['leaves:' . $leaves->id]['g'] === 'now' && str_contains($d['lines']['leaves:' . $leaves->id]['title'], 'should have left'), $d['lines']['leaves:' . $leaves->id]);
    [$code] = $press($d['lines']['leaves:' . $leaves->id]['actions'][0], $mary);
    $d = $ask($mary);
    $clean = $d['lines']['clean:' . $room('3')->id] ?? null;
    check('marked left: the room now waits for cleaning', $code === 200 && $clean && $clean['g'] === 'progress', $d);
    $room('2')->update(['state' => HotelRoom::TO_CLEAN, 'state_at' => now()]);
    $d = $ask($mary);
    check('the room of a guest who comes today is cleaned first', ($d['lines']['clean_first:' . $room('2')->id]['g'] ?? null) === 'now', $d);
    [$code] = $press($d['lines']['clean_first:' . $room('2')->id]['actions'][0], $mary);
    check('"It is clean" from the panel', $code === 200 && $room('2')->state === HotelRoom::READY && !isset($ask($mary)['lines']['clean_first:' . $room('2')->id]));

    /* ---------------------------------------------------------------- 5. an old board, a paused switch, a form */
    Hotel::whereKey($hotel->id)->update(['board_touched_at' => now()->subHours(20)]);
    $d = $ask($mary);
    $l = $d['lines']['board_old:' . $hotel->id] ?? null;
    check('nobody touched the board for hours: guests no longer see rooms', $l && $l['g'] === 'now', $d);
    [$code] = $press($l['actions'][0], $mary);
    check('"Yes, it is right": guests see them again', $code === 200 && $hotel->fresh()->isFresh() && !isset($ask($mary)['lines']['board_old:' . $hotel->id]));
    [$code, $body] = admin('GET', '/partner/hotel/rooms', [], $mary);
    check('the portal has the button, and its own feed no longer runs', $code === 200 && str_contains($body, 'data-sa') && !str_contains($body, "route('hotel-partner.feed')") && !str_contains($body, 'partner\/hotel\/feed'), $code);
    \App\StaffActivity\Settings::save(['admin' => 1, 'store' => 1], 15);
    [$code, $body] = admin('GET', '/partner/hotel/rooms', [], $mary);
    check('switched off for hotels: the bell and the feed are back', $code === 200 && !str_contains($body, 'data-sa"') && !str_contains($body, 'window.SA_CFG') && str_contains($body, 'partner\/hotel\/feed') && ($ask($mary)['off'] ?? false) === true);
    \App\StaffActivity\Settings::save(['admin' => 1, 'store' => 1, 'hotel' => 1], 15);

    /* ---------------------------------------------------------------- 6. what E-Ride noticed */
    foreach (range(1, 3) as $i) {
        $who = person('Guest ' . $i, 'customer');
        $x = $question($who, today()->addDays(5), today()->addDays(6));
        HotelInquiry::whereKey($x->id)->update(['status' => 'closed', 'close_reason' => $i === 3 ? 'full' : 'expired', 'unread_hotel' => 0]);
    }
    $d = $ask($boss);
    check('guests who never got an answer are pointed out', collect($d['tips'])->contains(fn($t) => str_starts_with($t['id'], 'unanswered:') && str_contains($t['text'], '3')), $d['tips']);
    app()->setLocale('en');
});
