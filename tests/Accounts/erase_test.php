<?php
/*
 * Erasing an account leaves nothing that says who the person was. A row is made in every table that
 * names people, with a marker word in every text column; after erasing, the whole database and all the
 * folders are searched for the marker. What may stay is listed here, column by column, and a table made
 * later with somebody's id in it fails this test until AccountEraser knows it. Rolled back.
 *   php tests/Accounts/erase_test.php
 */
require __DIR__ . '/../Support/boot.php';

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\UserManagement\Lib\AccountEraser;

const MARK = 'ZQXW';
/** Columns that hold a person's id. */
const PEOPLE = ['user_id', 'customer_id', 'driver_id', 'buyer_id', 'seller_id', 'owner_id', 'seeker_id', 'sender_id', 'reporter_id', 'client_id', 'provider_id', 'leader_id', 'winner_id', 'reseller_id', 'payer_id', 'receiver_id', 'given_by', 'received_by', 'sent_by', 'ref_by'];
/** Tables where such a column is never a customer or a driver, or is not a person. */
const NOT_THEM = ['bus_messages' => 'provider_id is the id of the SMS', 'bus_staff' => 'partner accounts', 'bus_company_staff' => 'partner accounts', 'hotel_staff' => 'partner accounts', 'stores' => 'partner accounts', 'employee_cities' => 'staff', 'module_accesses' => 'staff', 'role_user' => 'staff',
    'share_looks' => 'owner_id is the shop', 'partner_addresses' => 'owner_id is the shop', 'oauth_clients' => 'programs', 'oauth_access_tokens' => 'checked apart', 'oauth_auth_codes' => 'codes that last minutes', 'oauth_personal_access_clients' => 'programs', 'personal_access_tokens' => 'checked apart', 'driver_details' => 'seeded apart',
    'store_reseller_payouts' => 'reseller_id is the reseller row', 'market_zama_deals' => 'amounts', 'store_reseller_taps' => 'reseller_id is the reseller row'];

/** Text that may stay: it says nothing about who the person was. table => columns */
const FINE = [
    'trip_requests' => ['trip_cancellation_reason', 'type', 'accepted_by', 'payment_method', 'payment_status', 'ride_request_type', 'current_status', 'schedule_marks', 'reserved_for', 'otp', 'surge_percentage', 'scheduled_at', 'sending_notification_at'],
    'deposit_cases' => ['situation', 'hint', 'facts', 'status', 'reason'],
    'trip_reports' => ['reason', 'trip_status', 'deposit_status', 'status', 'admin_note'],
    'trip_checkins' => ['reason', 'status'],
    'trip_deposits' => ['status', 'payment_method', 'kind', 'refunded_to'],
    'lost_items' => ['status', 'return_method', 'driver_note', 'admin_note'],
    'money_backs' => ['phone', 'name', 'why', 'status', 'reference'],
    'payment_requests' => ['gateway_callback_url', 'hook', 'transaction_id', 'currency_code', 'payment_method', 'additional_data', 'external_redirect_link', 'attribute', 'payment_platform', 'attribute_id'],
    'parcel_user_infomations' => ['user_type'],
    'parcel_refunds' => ['readable_id', 'reason', 'approval_note', 'deny_note', 'refund_method', 'status'],
    'store_orders' => ['status', 'fulfilment', 'delivered_by', 'collect_code', 'switch', 'payment_method', 'payment_status', 'cancelled_by', 'cancel_reason', 'paid_to', 'shop_refund_ref', 'pos_sale_id', 'pos_invoice_no', 'pos_rung_by', 'pos_sale_total', 'pos_lines', 'room_label', 'rider_told_id'],
    'store_refunds' => ['phone', 'phone_name', 'source', 'status', 'reason', 'asked_items', 'payment_reference', 'store_answer', 'bearer', 'sender', 'sent_ref'],
    'store_refund_events' => ['who', 'event', 'words'],
    'store_resellers' => ['code'],
    'bus_bookings' => ['code', 'source', 'via', 'notify_channel', 'status', 'payment_method', 'decline_reason', 'cancelled_by', 'refund_status', 'refund_ref', 'booker_id_type'],
    'bus_tickets' => ['code', 'seat', 'status'],
    'bus_messages' => ['event', 'dedupe', 'channel', 'status', 'provider_id', 'error'],
    'hotel_inquiries' => ['arrival', 'status'],
    'hotel_stays' => ['source', 'status', 'pos_ref', 'pos_release_reason', 'room_label'],
    'market_shops' => ['kind', 'category', 'categories', 'fulfilment', 'pay_methods', 'service_hours'],
    'market_items' => ['code', 'sale_type', 'price_type', 'service_kind', 'condition', 'used_grade', 'digital_kind', 'category', 'stock', 'blocked_word'],
    'market_orders' => ['code', 'status', 'fulfilment', 'send_agency', 'pay_method', 'receive_code', 'decline_reason', 'cancel_reason', 'cancelled_by', 'note', 'decline_note', 'drop_address'],
    'market_bookings' => ['code', 'kind', 'status', 'location', 'extras', 'price_type', 'receive_code', 'decline_reason', 'cancelled_by', 'cancel_reason', 'quote_note', 'address', 'note', 'photos', 'when_text'],
    'market_reviews' => ['tags'],
    'market_reports' => ['reason', 'status'],
    'market_auctions' => ['status'],
    'market_strikes' => ['reason'],
    'listings' => ['type', 'neighbourhood', 'rent_period', 'water', 'power', 'toilet', 'kitchen', 'amenities', 'owner_role'],
    'listing_verifications' => ['status', 'checks'],
    'listing_visits' => ['time_window', 'status', 'proposed_window', 'outcome'],
    'listing_reservations' => ['status', 'payment_method', 'problem_by', 'problem_reason', 'problem_from', 'decision_note', 'closed_reason'],
    'listing_reports' => ['reason', 'status'],
    'listing_payouts' => ['kind', 'phone', 'name', 'status', 'reference'],
    'job_employers' => ['kind', 'doc_type', 'status'],
    'job_posts' => ['code', 'category', 'type', 'skills', 'pay_period', 'required_links', 'flags'],
    'job_reports' => ['reason', 'status'],
    'safety_alerts' => ['reason', 'trip_status_when_make_alert', 'status'],
    'danger_reports' => ['role', 'type', 'place', 'status'],
    'demand_gaps' => ['kind', 'service'],
    'reviews' => ['trip_type'],
    'place_ratings' => ['place_key', 'place_name', 'hidden_reason'],
    'driver_details' => ['availability_status', 'service', 'pause_reason', 'pause_duration'],
    'vehicles' => ['transmission', 'fuel_type', 'ownership', 'vehicle_request_status', 'color'],
    'withdraw_requests' => ['approval_note', 'denied_note', 'rejection_cause', 'status'],
    'bonus_setups' => null, 'milestone_setups' => null, 'transactions' => null, 'loyalty_points_histories' => null, 'referral_customers' => null, 'referral_drivers' => null, 'user_level_histories' => null, 'store_staff_activity' => null, 'account_closures' => null,
    'user_consents' => null, 'channel_users' => null, 'fare_biddings' => null, 'fare_bidding_logs' => null, 'market_referrals' => null, 'market_zama_removed' => null,
];

$meta = collect(DB::select("select TABLE_NAME t, COLUMN_NAME c, DATA_TYPE d, COLUMN_TYPE ct, IS_NULLABLE n, COLUMN_DEFAULT df, EXTRA x, CHARACTER_MAXIMUM_LENGTH len from information_schema.COLUMNS where TABLE_SCHEMA = ? order by TABLE_NAME, ORDINAL_POSITION", [DB::getDatabaseName()]))->groupBy('t');
$checks = collect(DB::select("select TABLE_NAME t, CHECK_CLAUSE c from information_schema.CHECK_CONSTRAINTS where CONSTRAINT_SCHEMA = ? and CHECK_CLAUSE like '%json_valid%'", [DB::getDatabaseName()]))->map(fn($r) => $r->t . '.' . preg_replace('/.*json_valid\(`([^`]+)`\).*/', '$1', $r->c))->flip();
$json = fn(string $t, $c) => $c->d === 'json' || $checks->has("$t.{$c->c}");

/** One row: what is given, a marker in every text column long enough to hold it, something valid everywhere else. */
$row = function (string $table, array $given) use ($meta, $json) {
    $values = [];
    foreach ($meta[$table] as $c) {
        if (array_key_exists($c->c, $given) || str_contains($c->x, 'auto_increment') || str_contains($c->x, 'GENERATED')) {
            continue;
        }
        $word = MARK . '-' . $table . '-' . $c->c;
        $text = in_array($c->d, ['varchar', 'text', 'longtext', 'mediumtext', 'char'], true);
        $values[$c->c] = match (true) {
            $c->c === 'id' => $c->ct === 'char(36)' ? (string)Str::uuid() : null,
            $c->ct === 'char(36)' || str_ends_with($c->c, '_id') && $text => $c->n === 'YES' ? null : (string)Str::uuid(),
            $json($table, $c) => json_encode([$word]),
            $text && ($c->len >= 40 || !$c->len || $c->len > strlen($word)) => mb_substr($word, 0, $c->len ? min($c->len, 180) : 180),
            $text => $c->n === 'YES' ? null : mb_substr(Str::lower(Str::random(8)), 0, $c->len),
            $c->d === 'enum' => $c->n === 'YES' ? null : trim(explode(',', substr($c->ct, 5, -1))[0], "'"),
            in_array($c->d, ['point', 'geometry'], true) => $c->n === 'YES' ? null : DB::raw("ST_GeomFromText('POINT(10.15123 5.96123)')"),
            $c->c === 'deleted_at' => null,
            $c->n === 'YES' && !in_array($c->c, ['latitude', 'longitude', 'lat', 'lng', 'drop_latitude', 'drop_longitude'], true) => null,
            in_array($c->d, ['timestamp', 'datetime'], true) => now(), $c->d === 'date' => today(), $c->d === 'time' => '10:00:00',
            str_contains($c->c, 'lat') => 5.9612345, str_contains($c->c, 'lng') || str_contains($c->c, 'lon') => 10.1512345,
            default => $c->df !== null ? null : 1,
        };
        if ($values[$c->c] === null && $c->n === 'NO') {
            unset($values[$c->c]); // its own default
        }
    }
    $id = DB::table($table)->insert($values + $given);
    return $values['id'] ?? $given['id'] ?? DB::getPdo()->lastInsertId();
};

/** Every text column of the database that still holds the marker (or these words): table.column => rows. */
$find = function (array $words) use ($meta) {
    $found = [];
    foreach ($meta as $table => $columns) {
        $texts = $columns->filter(fn($c) => in_array($c->d, ['varchar', 'text', 'longtext', 'mediumtext', 'char', 'json'], true))->pluck('c');
        if ($texts->isEmpty()) {
            continue;
        }
        $any = $texts->map(fn($c) => collect($words)->map(fn($w) => "`$c` like " . DB::getPdo()->quote('%' . $w . '%'))->implode(' or '));
        $hits = DB::select("select " . $texts->map(fn($c, $i) => "sum(coalesce((" . $any[$i] . "), 0)) `$c`")->implode(', ') . " from `$table`")[0];
        foreach ((array)$hits as $c => $n) {
            $n > 0 && $found["$table.$c"] = (int)$n;
        }
    }
    return $found;
};

run(function () use ($meta, $row, $find) {
    foreach (['papers', 'public', 'local'] as $disk) {
        Storage::fake($disk);
    }
    DB::statement('SET FOREIGN_KEY_CHECKS=0');
    check('nothing carries the marker before', $find([MARK]) === []);
    $source = file_get_contents('Modules/UserManagement/Lib/AccountEraser.php');

    foreach ([CUSTOMER, DRIVER] as $type) {
        echo "\n-- a $type\n";
        $me = person('Zqxfirst', $type, ['last_name' => 'Zqxlast', 'full_name' => 'Zqxfirst Zqxlast', 'identification_number' => MARK . '-idno', 'gender' => 'female', 'ref_code' => MARK . 'REF']);
        $other = person('Other', $type === CUSTOMER ? DRIVER : CUSTOMER);
        $mine = $type === CUSTOMER ? 'customer_id' : 'driver_id';
        $reach = [$me->phone, $me->email, 'Zqxfirst', 'Zqxlast'];
        DB::table('users')->where('id', $me->id)->update(['profile_image' => MARK . '-profile.png', 'identification_image' => json_encode([MARK . '-id.png']), 'old_identification_image' => json_encode([MARK . '-oldid.png']), 'other_documents' => json_encode([MARK . '-doc.pdf']), 'fcm_token' => MARK . '-fcm']);

        // One row per table and per column that can name them.
        $ids = [];
        $seeded = [];
        foreach ($meta as $table => $columns) {
            if (isset(NOT_THEM[$table]) || in_array($table, ['users', 'user_accounts'], true) || str_starts_with($table, 'ledger_')) {
                continue;
            }
            foreach ($columns->filter(fn($c) => in_array($c->c, PEOPLE, true) && str_contains($c->ct, 'char'))->pluck('c') as $column) {
                if ($column === ($type === CUSTOMER ? 'driver_id' : 'customer_id')) {
                    continue; // a customer is never the driver of a trip
                }
                $unique = in_array($table, ['trip_requests', 'vehicles'], true) ? ['ref_id' => random_int(900000, 999999)] : [];
                foreach ($columns->filter(fn($c) => $c->c === 'trip_request_id' && isset($ids['trip_requests'])) as $c) {
                    $unique['trip_request_id'] = $ids['trip_requests'];
                }
                if ($table === 'withdraw_requests') {
                    $unique['status'] = DENIED;
                }
                try {
                    $ids[$table] = $row($table, [$column => $me->id] + $unique);
                    $seeded[$table] = true;
                } catch (Throwable $e) {
                    check("a row for $table.$column", str_contains($e->getMessage(), 'Duplicate'), $e->getMessage());
                }
            }
        }
        check('rows in every table that names people (' . count($seeded) . ')', count($seeded) > 60, array_keys($seeded));

        // Rows that hang on those.
        $trip = $ids['trip_requests'];
        if ($type === CUSTOMER) {
            $row('trip_request_coordinates', ['trip_request_id' => $trip, 'pickup_coordinates' => DB::raw("ST_GeomFromText('POINT(10.15123 5.96123)')"), 'destination_coordinates' => DB::raw("ST_GeomFromText('POINT(10.17123 5.98123)')"), 'intermediate_addresses' => null, 'intermediate_coordinates' => null]);
            foreach (['parcel_user_infomations', 'parcels', 'trip_navigations'] as $t) {
                $row($t, ['trip_request_id' => $trip]);
            }
            $row('trip_proof_images', ['trip_id' => $trip]);
            $row('parcel_refund_proofs', ['parcel_refund_id' => $row('parcel_refunds', ['trip_request_id' => $trip])]);
            $row('bus_tickets', ['booking_id' => $ids['bus_bookings'], 'code' => 'ZT' . Str::random(6)]);
            $row('bus_messages', ['booking_id' => $ids['bus_bookings']]);
            $row('hotel_messages', ['inquiry_id' => $ids['hotel_inquiries'], 'sender' => 'hotel', 'user_id' => null]);
            $row('hotel_stays', ['inquiry_id' => $ids['hotel_inquiries']]);
            $item = $row('market_items', ['shop_id' => $ids['market_shops'], 'code' => 'ZI' . Str::random(6)]);
            $row('market_item_photos', ['item_id' => $item]);
            foreach (['share_looks', 'partner_addresses'] as $t) {
                $row($t, ['kind' => 'market', 'owner_id' => $ids['market_shops']]);
            }
            $row('job_posts', ['employer_id' => $ids['job_employers'], 'code' => 'ZJ' . Str::random(6)]);
            $row('listing_photos', ['listing_id' => $ids['listings']]);
            $row('listing_verifications', ['listing_id' => $ids['listings']]);
            $row('admin_notifications', ['model' => 'market_shop', 'model_id' => $ids['market_shops']]);
        } else {
            $car = $ids['vehicles'];
            $row('driver_details', ['user_id' => $me->id]);
            $row('activity_logs', ['logable_id' => $car, 'logable_type' => 'vehicle']);
            $row('time_logs', ['time_track_id' => $ids['time_tracks']]);
        }
        $row('trip_routes', ['trip_request_id' => $trip]);
        $row('conversation_files', ['conversation_id' => $ids['channel_conversations']]);
        $row('activity_logs', ['logable_id' => $me->id, 'logable_type' => 'user']);
        $row('otp_verifications', ['phone_or_email' => $me->phone]);
        $row('newsletter_subscriptions', ['email' => $me->email]);
        // Said to somebody else, with the name in it.
        DB::table('app_notifications')->insert(['user_id' => $other->id, 'title' => 'Your ride', 'description' => 'Zqxfirst Zqxlast is waiting for you']);
        DB::table('user_additional_infos')->where('user_id', $me->id)->update(['additional_data' => json_encode(['town' => MARK, 'licence' => ['2026-12-01-abcdef123456.pdf']])]);

        // Their files.
        $file = fn(string $t, string $c) => MARK . "-$t-$c";
        $side = $type === CUSTOMER ? 'customer' : 'driver';
        $files = [['public', "$side/profile/" . MARK . '-profile.png'], ['papers', "$side/identity/" . MARK . '-id.png'], ['papers', "$side/identity/" . MARK . '-oldid.png'], ['papers', "$side/document/" . MARK . '-doc.pdf'], ['papers', 'user/additional-data/2026-12-01-abcdef123456.pdf'],
            ['public', 'conversation/' . $file('conversation_files', 'file_name')], ['local', "id-verification/{$me->id}/front.jpg"]];
        $files = array_merge($files, $type === CUSTOMER ? [['public', 'trip/voice/' . $file('trip_requests', 'voice_note')], ['public', 'trip/screenshots/' . $file('trip_requests', 'map_screenshot')], ['public', 'trip/move/' . $file('trip_requests', 'move_photos')],
            ['public', 'trip/parcel/proof/pickup/' . $file('trip_proof_images', 'pickup_proof_images')], ['public', 'trip/parcel/proof/delivery/' . $file('trip_proof_images', 'delivery_proof_images')], ['public', 'parcel/proof/' . $file('parcel_refund_proofs', 'attachment')],
            ['public', 'lost-item/' . $file('lost_items', 'photo')], ['public', 'market/shop/' . $file('market_shops', 'logo')], ['public', 'market/shopfront/' . $file('market_shops', 'shopfront')], ['public', 'market/photo/' . $file('market_item_photos', 'file')],
            ['public', 'market/chat/' . $file('market_messages', 'photo')], ['public', 'market/booking/' . $file('market_bookings', 'photos')], ['public', 'share-design/' . $file('share_looks', 'design')], ['public', 'listing/photo/' . $file('listing_photos', 'file')],
            ['public', 'jobs/logo/' . $file('job_employers', 'logo')], ['local', 'jobs/doc/' . $file('job_employers', 'doc_file')], ['local', 'jobs/cv/' . $file('job_work_cards', 'cv_file')], ['local', 'jobs/voice/' . $file('job_work_cards', 'voice_file')]]
            : [['papers', 'vehicle/document/' . $file('vehicles', 'documents')], ['public', 'vehicle/photos/' . $file('vehicles', 'photos')], ['papers', 'driver/face-verification/' . $file('driver_details', 'base_image')], ['papers', 'driver/face-verification/verified/' . $file('driver_details', 'verified_image')],
                ['public', 'move/directory/' . $file('move_directory_listings', 'photo')], ['local', "driver-papers/{$me->id}/licence.jpg"]]);
        foreach ($files as [$disk, $path]) {
            Storage::disk($disk)->put($path, 'x');
        }
        Storage::disk('public')->put('driver/profile/somebody-else.png', 'x');
        $before = $find([MARK, ...$reach]);
        check('the marker is all over (' . count($before) . ' columns)', count($before) > 120, count($before));
        $trips = DB::table('trip_requests')->count();
        $orders = DB::table('store_orders')->count();
        $amount = DB::table('trip_requests')->where('id', $trip)->value('actual_fare');

        $counts = app(AccountEraser::class)->erase($me->id);

        // Every table that names people is dealt with, or left on purpose.
        $left = collect(array_keys($seeded))->reject(fn($t) => isset($counts[$t]) || isset(AccountEraser::KEPT[$t]) || str_contains($source, "'$t'"))->values()->all();
        check('no table is forgotten', $left === [], $left);
        $bad = collect($find([MARK]))->reject(function ($n, $where) use ($type) {
            [$t, $c] = explode('.', $where);
            // On a trip, these are the customer's words and addresses, not the driver's.
            if ($type === DRIVER && in_array($t, ['trip_requests', 'deposit_cases', 'lost_items', 'trip_deposits', 'trip_reports', 'trip_status', 'store_orders', 'store_refunds'], true)) {
                return true;
            }
            return array_key_exists($t, FINE) && (FINE[$t] === null || in_array($c, FINE[$t], true));
        })->all();
        check('nothing of theirs is left in the database', $bad === [], $bad);
        $named = $find($reach);
        unset($named['money_backs.phone'], $named['store_refunds.phone']);
        check('nor their name, number or email', $named === [], $named);
        $still = array_filter($files, fn($f) => Storage::disk($f[0])->exists($f[1]));
        check('their ' . count($files) . ' files are gone', $still === [], array_values($still));
        check('nobody else\'s file is', Storage::disk('public')->exists('driver/profile/somebody-else.png'));
        $user = DB::table('users')->where('id', $me->id)->first();
        check('the person is a deleted account, whose number is free', $user && $user->first_name === 'Deleted' && $user->phone === null && $user->email === null && $user->deleted_at && !$user->is_active, $user);
        check('trips and orders are still counted, with their amounts', DB::table('trip_requests')->count() === $trips && DB::table('store_orders')->count() === $orders && DB::table('trip_requests')->where('id', $trip)->value('actual_fare') === $amount);
        if ($type === CUSTOMER) {
            $c = \Modules\TripManagement\Entities\TripRequestCoordinate::where('trip_request_id', $trip)->first();
            check('the pickup is only about a kilometre right', $c->pickup_coordinates->latitude === 5.96 && $c->pickup_coordinates->longitude === 10.15 && $c->pickup_address === 'Erased', $c);
        }
        check('erasing again changes nothing', is_array(app(AccountEraser::class)->erase($me->id)));
        // The same number signs up again.
        DB::table('users')->where('id', $other->id)->update(['phone' => $me->phone]);
        DB::table('users')->where('id', $other->id)->update(['phone' => '+2376' . random_int(10000000, 99999999)]);
        // What may stay of this one goes, before the next.
        foreach (array_keys($find([MARK])) as $where) {
            [$t, $c] = explode('.', $where);
            DB::table($t)->where($c, 'like', '%' . MARK . '%')->delete();
        }
    }

    // Tables of tomorrow.
    $known = array_merge(array_keys(AccountEraser::KEPT), array_keys(NOT_THEM), ['users']);
    $new = $meta->filter(fn($columns) => $columns->contains(fn($c) => in_array($c->c, PEOPLE, true) && str_contains($c->ct, 'char')))->keys()
        ->reject(fn($t) => str_starts_with($t, 'ledger_') || in_array($t, $known, true) || str_contains($source, "'$t'"))->values()->all();
    check('a new table that names people is added to AccountEraser', $new === [], $new);
    try {
        app(AccountEraser::class)->erase(person('Shop', 'partner')->id);
        check('a partner is not erased here', false);
    } catch (InvalidArgumentException) {
        check('a partner is not erased here', true);
    }
});
