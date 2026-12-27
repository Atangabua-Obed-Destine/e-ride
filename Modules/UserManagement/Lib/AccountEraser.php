<?php

namespace Modules\UserManagement\Lib;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use MatanYadaev\EloquentSpatial\Objects\Point;
use Modules\TripManagement\Entities\TripRequestCoordinate;
use Modules\UserManagement\Entities\User;

/**
 * Removes everything that says who a person is, for good. Rows that are only about them are deleted.
 * Rows other people or the accounts need (a trip, an order, a payment) stay, with the name, phone,
 * address, words and pictures taken out and positions kept only to about one kilometre.
 *
 * A new table with somebody's id in it belongs here or in KEPT: tests/Accounts/erase_test.php fails until it is.
 */
class AccountEraser
{
    /** What is written in a column that may not be empty. */
    public const GONE = 'Erased';

    /** Tables that name a person and are left as they are, and why. */
    public const KEPT = [
        'account_closures' => 'says that the account was erased, no detail of the person',
        'user_consents' => 'proof of what was agreed, no detail of the person',
        'user_accounts' => 'balances only',
        'transactions' => 'accounts',
        'loyalty_points_histories' => 'points only',
        'user_level_histories' => 'counts only',
        'referral_customers' => 'amounts only',
        'referral_drivers' => 'amounts only',
        'applied_coupons' => 'no detail of the person',
        'customer_coupon_setups' => 'no detail of the person',
        'customer_discount_setups' => 'no detail of the person',
        'milestone_setups' => 'no detail of the person',
        'bonus_setups' => 'no detail of the person',
        'trip_request_fees' => 'amounts only',
        'fare_biddings' => 'amounts only',
        'fare_bidding_logs' => 'amounts only',
        'money_backs' => 'proof of money sent back: the number it went to',
        'listing_payouts' => 'proof of money sent: the number it went to',
        'store_reseller_payouts' => 'accounts',
        'store_reseller_taps' => 'counts only',
        'store_link_referrals' => 'counts only',
        'market_referrals' => 'counts only',
        'market_auctions' => 'amounts only',
        'market_bids' => 'amounts only',
        'market_strikes' => 'fraud prevention, no detail of the person',
        'market_zama_deals' => 'amounts only',
        'market_zama_removed' => 'no detail of the person',
        'channel_users' => 'so the other person still finds the conversation',
        'store_staff_activity' => 'what was done in a store, no detail of the person',
    ];

    private string $id;
    private array $counts = [];
    /** @var array<int, array{0: string, 1: string}> disk, path */
    private array $files = [];

    /** @return array<string, int> rows per table, and files */
    public function erase(string $userId): array
    {
        $user = User::withTrashed()->findOrFail($userId);
        if (!in_array($user->user_type, [CUSTOMER, DRIVER], true)) {
            throw new \InvalidArgumentException('Only customers and drivers are erased here.');
        }
        $this->id = $user->id;
        $this->counts = $this->files = [];
        DB::transaction(function () use ($user) {
            $this->notices($user);
            $this->customerTrips();
            $this->driverTrips();
            $this->food();
            $this->travel();
            $this->market();
            $this->homes();
            $this->jobs();
            $this->messages();
            $this->driver();
            $this->person($user);
        });
        // Only once the rows are really gone.
        foreach ($this->files as [$disk, $path]) {
            if (Storage::disk($disk)->exists($path) && Storage::disk($disk)->delete($path)) {
                $this->count('files', 1);
            }
        }
        foreach (['id-verification/' . $this->id, 'driver-papers/' . $this->id] as $folder) {
            Storage::disk('local')->deleteDirectory($folder);
        }
        return array_filter($this->counts);
    }

    private function customerTrips(): void
    {
        $trips = DB::table('trip_requests')->where('customer_id', $this->id);
        foreach ((clone $trips)->get(['voice_note', 'map_screenshot', 'move_photos']) as $t) {
            $this->file('public', 'trip/voice/', $t->voice_note);
            $this->file('public', 'trip/screenshots/', $t->map_screenshot);
            $this->file('public', 'trip/move/', $t->move_photos);
        }
        $this->blank('trip_requests', $trips, ['note' => null, 'pickup_note' => null, 'voice_note' => null, 'voice_note_seconds' => null, 'voice_note_text' => null, 'entrance' => null,
            'encoded_polyline' => null, 'map_screenshot' => null, 'move_photos' => null, 'share_token' => null, 'rider_name' => null, 'rider_phone' => null]);
        $mine = fn() => DB::table('trip_requests')->where('customer_id', $this->id)->select('id');

        TripRequestCoordinate::whereIn('trip_request_id', $mine())->chunkById(200, function ($rows) {
            foreach ($rows as $row) {
                foreach (['pickup_coordinates', 'destination_coordinates', 'start_coordinates', 'drop_coordinates', 'driver_accept_coordinates', 'customer_request_coordinates', 'int_coordinate_1', 'int_coordinate_2'] as $c) {
                    if ($row->$c instanceof Point) {
                        $row->$c = new Point(round($row->$c->latitude, 2), round($row->$c->longitude, 2), $row->$c->srid);
                    }
                }
                foreach (['pickup_address' => self::GONE, 'destination_address' => self::GONE, 'intermediate_addresses' => null, 'intermediate_coordinates' => null] as $c => $v) {
                    $row->getRawOriginal($c) !== null && $row->$c = $v;
                }
                $row->saveQuietly();
                $this->count('trip_request_coordinates', 1);
            }
        });
        foreach (['trip_routes', 'trip_navigations', 'trip_watches'] as $table) {
            $this->drop($table, DB::table($table)->whereIn('trip_request_id', $mine()));
        }
        $proofs = fn() => DB::table('trip_proof_images')->whereIn('trip_id', $mine());
        foreach ($proofs()->get(['pickup_proof_images', 'delivery_proof_images']) as $p) {
            $this->file('public', 'trip/parcel/proof/pickup/', $p->pickup_proof_images);
            $this->file('public', 'trip/parcel/proof/delivery/', $p->delivery_proof_images);
        }
        $this->drop('trip_proof_images', $proofs());
        $this->blank('parcel_user_infomations', DB::table('parcel_user_infomations')->whereIn('trip_request_id', $mine()), ['contact_number' => '', 'name' => self::GONE, 'address' => null]);
        $this->blank('parcels', DB::table('parcels')->whereIn('trip_request_id', $mine()), ['sender_person_name' => null, 'sender_person_phone' => null, 'sender_address' => null,
            'receiver_person_name' => null, 'receiver_person_phone' => null, 'receiver_address' => null]);
        $refunds = fn() => DB::table('parcel_refund_proofs')->whereIn('parcel_refund_id', DB::table('parcel_refunds')->whereIn('trip_request_id', $mine())->select('id'));
        foreach ($refunds()->pluck('attachment') as $file) {
            $this->file('public', 'parcel/proof/', $file);
        }
        $this->drop('parcel_refund_proofs', $refunds());
        $this->blank('parcel_refunds', DB::table('parcel_refunds')->whereIn('trip_request_id', $mine()), ['customer_note' => null, 'note' => null]);
        $this->blank('trip_status', DB::table('trip_status')->where('customer_id', $this->id), ['note' => null]);
        $this->blank('trip_deposits', DB::table('trip_deposits')->where('customer_id', $this->id), ['note' => null]);
        $this->blank('deposit_cases', DB::table('deposit_cases')->where('customer_id', $this->id), ['comment' => null, 'phone' => null, 'note' => null]);
        $this->blank('trip_checkins', DB::table('trip_checkins')->where('customer_id', $this->id), ['latitude' => null, 'longitude' => null]);
        $this->blank('trip_reports', DB::table('trip_reports')->where('customer_id', $this->id), ['comment' => null]);
        foreach (DB::table('lost_items')->where('customer_id', $this->id)->pluck('photo') as $photo) {
            $this->file('public', 'lost-item/', $photo);
        }
        $this->blank('lost_items', DB::table('lost_items')->where('customer_id', $this->id), ['description' => self::GONE, 'photo' => null]);
        $this->blank('payment_requests', DB::table('payment_requests')->where('payer_id', $this->id)->orWhere('receiver_id', $this->id), ['payer_information' => null, 'receiver_information' => null]);
    }

    /** A driver's side of their trips. The customer's addresses stay: they are the customer's. */
    private function driverTrips(): void
    {
        $mine = fn() => DB::table('trip_requests')->where('driver_id', $this->id)->select('id');
        foreach (['trip_routes', 'trip_watches'] as $table) {
            $this->drop($table, DB::table($table)->whereIn('trip_request_id', $mine()));
        }
        $this->blank('trip_request_coordinates', DB::table('trip_request_coordinates')->whereIn('trip_request_id', $mine()), ['driver_accept_coordinates' => null]);
        $this->blank('trip_checkins', DB::table('trip_checkins')->where('driver_id', $this->id), ['latitude' => null, 'longitude' => null]);
        $this->blank('lost_items', DB::table('lost_items')->where('driver_id', $this->id), ['driver_note' => null]);
        // The name of the driver who had a trip before, in what staff read about a deposit.
        foreach (DB::table('deposit_cases')->where('facts', 'like', '%' . $this->id . '%')->get(['id', 'facts']) as $case) {
            $facts = json_decode((string)$case->facts, true) ?: [];
            unset($facts['before']['driver']);
            DB::table('deposit_cases')->where('id', $case->id)->update(['facts' => json_encode($facts)]);
        }
    }

    private function food(): void
    {
        $this->blank('store_orders', DB::table('store_orders')->where('customer_id', $this->id), ['drop_address' => self::GONE, 'drop_latitude' => DB::raw('ROUND(drop_latitude, 2)'), 'drop_longitude' => DB::raw('ROUND(drop_longitude, 2)'),
            'receiver_name' => self::GONE, 'receiver_phone' => '', 'note' => null, 'delivery_quote' => null, 'proposal' => null]);
        // Money given back stays proven: how much, when, to which number. What was said and shown goes.
        $refunds = fn() => DB::table('store_refunds')->where('customer_id', $this->id);
        foreach ($refunds()->pluck('photos') as $photos) {
            $this->file('papers', 'store/refund/', $photos);
        }
        $this->blank('store_refund_events', DB::table('store_refund_events')->whereIn('store_refund_id', $refunds()->select('id'))->where('event', '!=', 'sent'), ['words' => null]);
        $this->blank('store_refunds', $refunds()->whereNull('sent_at'), ['phone' => null, 'phone_name' => null]);
        $this->blank('store_refunds', $refunds(), ['comment' => null, 'photos' => null, 'note' => null, 'store_words' => null, 'not_received_words' => null]);
        $this->blank('store_reviews', DB::table('store_reviews')->where('customer_id', $this->id), ['comment' => null]);
        $this->blank('store_resellers', DB::table('store_resellers')->where('user_id', $this->id), ['momo_phone' => '', 'momo_name' => self::GONE, 'status' => 'paused', 'pause_reason' => null]);
        $this->drop('store_staff', DB::table('store_staff')->where('user_id', $this->id));
        // Who is on what in the activity button: minutes old, but it carries a name.
        $this->drop('staff_activity_claims', DB::table('staff_activity_claims')->where('user_id', $this->id));
        $this->drop('store_riders', DB::table('store_riders')->where('driver_id', $this->id));
    }

    /** Bus tickets and hotels. */
    private function travel(): void
    {
        $bookings = fn() => DB::table('bus_bookings')->where('customer_id', $this->id)->select('id');
        $this->blank('bus_tickets', DB::table('bus_tickets')->whereIn('booking_id', $bookings()), ['passenger_name' => self::GONE, 'phone' => null, 'id_number' => null]);
        $this->blank('bus_messages', DB::table('bus_messages')->whereIn('booking_id', $bookings()), ['to' => '', 'body' => null]);
        $this->blank('bus_bookings', DB::table('bus_bookings')->where('customer_id', $this->id), ['phone' => null, 'booker_id_number' => null, 'booker_verification_id' => null]);
        $this->drop('bus_waitlist', DB::table('bus_waitlist')->where('user_id', $this->id));

        $inquiries = fn() => DB::table('hotel_inquiries')->where('customer_id', $this->id)->select('id');
        $this->drop('hotel_messages', DB::table('hotel_messages')->whereIn('inquiry_id', $inquiries())->orWhere('user_id', $this->id));
        $this->blank('hotel_stays', DB::table('hotel_stays')->whereIn('inquiry_id', $inquiries()), ['guest_name' => self::GONE]);
        $this->blank('hotel_inquiries', DB::table('hotel_inquiries')->where('customer_id', $this->id), ['close_reason' => null, 'unread_hotel' => 0, 'unread_guest' => 0]);
    }

    private function market(): void
    {
        $shops = DB::table('market_shops')->where('user_id', $this->id)->get(['id', 'logo', 'shopfront']);
        $shopIds = $shops->pluck('id')->all();
        $items = fn() => DB::table('market_items')->whereIn('shop_id', $shopIds)->select('id');
        foreach (DB::table('market_item_photos')->whereIn('item_id', $items())->pluck('file') as $photo) {
            $this->file('public', 'market/photo/', $photo);
            $this->file('public', 'market/og/', pathinfo((string)$photo, PATHINFO_FILENAME) . '.jpg');
        }
        $this->drop('market_item_photos', DB::table('market_item_photos')->whereIn('item_id', $items()));
        $this->drop('admin_notifications', DB::table('admin_notifications')->whereIn('model_id', $shopIds)->orWhereIn('model_id', $items()));
        $this->blank('market_items', DB::table('market_items')->whereIn('shop_id', $shopIds), ['title' => self::GONE, 'description' => null, 'tags' => null, 'tags_search' => null, 'options' => null, 'extras' => null,
            'service_where' => null, 'status' => 'removed', 'status_note' => null, 'deleted_at' => now()]);
        foreach ($shops as $s) {
            $this->file('public', 'market/shop/', $s->logo);
            $this->file('public', 'market/shopfront/', $s->shopfront);
            $this->blank('market_shops', DB::table('market_shops')->where('id', $s->id), ['name' => self::GONE, 'slug' => 'erased-' . Str::lower(Str::random(12)), 'about' => null, 'logo' => null, 'shopfront' => null, 'shed_building' => null, 'shed_number' => null,
                'shed_block' => null, 'sells' => null, 'sells_search' => null, 'area_label' => null, 'pickup_lat' => null, 'pickup_lng' => null, 'pickup_address' => null, 'address_note' => null, 'service_areas' => null, 'status' => 'closed', 'closed_reason' => null]);
        }
        foreach (['market_shop_activity', 'market_shop_staff', 'market_follows', 'market_blocks'] as $table) {
            $this->drop($table, DB::table($table)->whereIn('shop_id', $shopIds)->orWhere('user_id', $this->id));
        }
        $looks = fn() => DB::table('share_looks')->where('kind', 'market')->whereIn('owner_id', $shopIds);
        foreach ($looks()->pluck('design') as $design) {
            $this->file('public', 'share-design/', $design);
        }
        $this->drop('share_looks', $looks());
        $this->drop('partner_addresses', DB::table('partner_addresses')->where('kind', 'market')->whereIn('owner_id', $shopIds));

        foreach (DB::table('market_messages')->where('sender_id', $this->id)->pluck('photo') as $photo) {
            $this->file('public', 'market/chat/', $photo);
        }
        $this->drop('market_messages', DB::table('market_messages')->where('sender_id', $this->id));
        $this->blank('market_conversations', DB::table('market_conversations')->where('buyer_id', $this->id)->orWhere('seller_id', $this->id), ['last_message' => null, 'buyer_unread' => 0, 'seller_unread' => 0]);
        $this->blank('market_orders', DB::table('market_orders')->where('buyer_id', $this->id), ['drop_lat' => null, 'drop_lng' => null, 'drop_address' => null, 'note' => null, 'parcel_ref' => null, 'missing_note' => null]);
        $this->blank('market_orders', DB::table('market_orders')->where('seller_id', $this->id), ['decline_note' => null, 'parcel_ref' => null, 'missing_note' => null]);
        foreach (DB::table('market_bookings')->where('client_id', $this->id)->pluck('photos') as $photos) {
            $this->file('public', 'market/booking/', $photos);
        }
        $this->blank('market_bookings', DB::table('market_bookings')->where('client_id', $this->id), ['lat' => null, 'lng' => null, 'address' => null, 'note' => null, 'photos' => null, 'when_text' => null]);
        $this->blank('market_bookings', DB::table('market_bookings')->where('provider_id', $this->id), ['quote_note' => null]);
        $this->blank('market_reviews', DB::table('market_reviews')->where('buyer_id', $this->id)->orWhereIn('shop_id', $shopIds), ['comment' => null]);
        $this->blank('market_reports', DB::table('market_reports')->where('reporter_id', $this->id), ['note' => null]);
    }

    /** Homes and spaces to rent. */
    private function homes(): void
    {
        $homes = fn() => DB::table('listings')->where('owner_id', $this->id)->select('id');
        foreach (DB::table('listing_photos')->whereIn('listing_id', $homes())->pluck('file') as $photo) {
            $this->file('public', 'listing/photo/', $photo);
        }
        $this->drop('listing_photos', DB::table('listing_photos')->whereIn('listing_id', $homes()));
        $this->blank('listing_verifications', DB::table('listing_verifications')->whereIn('listing_id', $homes()), ['latitude' => null, 'longitude' => null, 'note' => null]);
        $this->blank('listings', DB::table('listings')->where('owner_id', $this->id), ['title' => self::GONE, 'description' => null, 'address' => null, 'latitude' => DB::raw('ROUND(latitude, 2)'), 'longitude' => DB::raw('ROUND(longitude, 2)'),
            'payout_phone' => null, 'payout_name' => null, 'review_note' => null, 'status' => 'removed', 'deleted_at' => now()]);
        $this->drop('listing_owners', DB::table('listing_owners')->where('owner_id', $this->id));
        $this->drop('listing_alerts', DB::table('listing_alerts')->where('user_id', $this->id));
        $this->blank('listing_visits', DB::table('listing_visits')->where('seeker_id', $this->id)->orWhere('owner_id', $this->id), ['outcome_note' => null]);
        $this->blank('listing_reservations', DB::table('listing_reservations')->where('seeker_id', $this->id)->orWhere('owner_id', $this->id), ['problem_note' => null]);
        $this->blank('listing_reports', DB::table('listing_reports')->where('reporter_id', $this->id), ['note' => null]);
    }

    private function jobs(): void
    {
        foreach (DB::table('job_work_cards')->where('user_id', $this->id)->get(['cv_file', 'voice_file']) as $card) {
            $this->file('local', 'jobs/cv/', $card->cv_file);
            $this->file('local', 'jobs/voice/', $card->voice_file);
        }
        foreach (['job_work_cards', 'job_alerts', 'job_saves', 'job_applications'] as $table) {
            $this->drop($table, DB::table($table)->where('user_id', $this->id));
        }
        foreach (DB::table('job_employers')->where('user_id', $this->id)->get(['id', 'logo', 'doc_file']) as $e) {
            $this->file('public', 'jobs/logo/', $e->logo);
            $this->file('local', 'jobs/doc/', $e->doc_file);
            $this->blank('job_posts', DB::table('job_posts')->where('employer_id', $e->id), ['title' => self::GONE, 'description' => self::GONE, 'requirements' => null, 'lat' => null, 'lng' => null, 'address' => null, 'area_label' => null, 'schedule' => null,
                'questions' => null, 'review_note' => null, 'status' => 'closed', 'closed_reason' => null]);
        }
        $this->blank('job_employers', DB::table('job_employers')->where('user_id', $this->id), ['name' => self::GONE, 'about' => null, 'logo' => null, 'lat' => null, 'lng' => null, 'area_label' => null, 'address' => null, 'doc_file' => null, 'review_note' => null]);
        $this->blank('job_reports', DB::table('job_reports')->where('reporter_id', $this->id), ['note' => null]);
    }

    /** Conversations, reviews, reports: their own words. */
    private function messages(): void
    {
        $said = fn() => DB::table('channel_conversations')->where('user_id', $this->id)->select('id');
        foreach (DB::table('conversation_files')->whereIn('conversation_id', $said())->pluck('file_name') as $file) {
            $this->file('public', 'conversation/', $file);
        }
        $this->drop('conversation_files', DB::table('conversation_files')->whereIn('conversation_id', $said()));
        $this->drop('channel_conversations', DB::table('channel_conversations')->where('user_id', $this->id));
        $this->blank('reviews', DB::table('reviews')->where('given_by', $this->id)->orWhere('received_by', $this->id), ['feedback' => null, 'images' => null]);
        $this->blank('place_ratings', DB::table('place_ratings')->where('user_id', $this->id), ['comment' => null]);
        $this->blank('safety_alerts', DB::table('safety_alerts')->where('sent_by', $this->id), ['comment' => null, 'alert_location' => self::GONE, 'resolved_location' => null]);
        $this->blank('danger_reports', DB::table('danger_reports')->where('user_id', $this->id), ['note' => null, 'latitude' => DB::raw('ROUND(latitude, 2)'), 'longitude' => DB::raw('ROUND(longitude, 2)')]);
        $this->blank('demand_gaps', DB::table('demand_gaps')->where('user_id', $this->id), ['user_id' => null, 'latitude' => DB::raw('ROUND(latitude, 2)'), 'longitude' => DB::raw('ROUND(longitude, 2)')]);
        $this->drop('assistant_questions', DB::table('assistant_questions')->where('user_id', $this->id));
    }

    private function driver(): void
    {
        foreach (DB::table('driver_details')->where('user_id', $this->id)->get(['base_image', 'verified_image']) as $d) {
            $this->file('papers', 'driver/face-verification/', $d->base_image);
            $this->file('papers', 'driver/face-verification/verified/', $d->verified_image);
        }
        $this->blank('driver_details', DB::table('driver_details')->where('user_id', $this->id), ['is_online' => 0, 'base_image' => null, 'verified_image' => null, 'home_city_id' => null]);
        foreach (DB::table('vehicles')->where('driver_id', $this->id)->get(['documents', 'photos', 'draft']) as $v) {
            $this->file('papers', 'vehicle/document/', $v->documents);
            $this->file('public', 'vehicle/photos/', $v->photos);
            $this->file('papers', 'vehicle/document/', json_decode((string)$v->draft, true)['documents'] ?? null);
        }
        $this->blank('vehicles', DB::table('vehicles')->where('driver_id', $this->id), ['licence_plate_number' => self::GONE, 'vin_number' => null, 'documents' => '[]', 'draft' => null, 'photos' => null, 'deny_note' => null, 'is_active' => 0, 'deleted_at' => now()]);
        foreach (DB::table('driver_city_permits')->where('driver_id', $this->id)->pluck('papers') as $papers) {
            $this->file('local', '', array_values(json_decode((string)$papers, true) ?: []));
        }
        foreach (['driver_city_permits' => 'driver_id', 'driver_identity_verifications' => 'driver_id', 'driver_time_logs' => 'driver_id', 'driver_availability_schedules' => 'user_id', 'temp_trip_notifications' => 'user_id', 'rejected_driver_requests' => 'user_id'] as $table => $column) {
            $this->drop($table, DB::table($table)->where($column, $this->id));
        }
        $this->drop('time_logs', DB::table('time_logs')->whereIn('time_track_id', DB::table('time_tracks')->where('user_id', $this->id)->select('id')));
        $this->drop('time_tracks', DB::table('time_tracks')->where('user_id', $this->id));
        // Money already sent keeps where it went; a refused request does not need it.
        $this->blank('withdraw_requests', DB::table('withdraw_requests')->where('user_id', $this->id)->where('status', '!=', SETTLED), ['method_fields' => '{}', 'driver_note' => null, 'note' => null]);
        $movers = DB::table('move_directory_listings')->where('user_id', $this->id)->get(['id', 'photo']);
        foreach ($movers as $m) {
            $this->file('public', 'move/directory/', $m->photo);
        }
        $this->drop('move_directory_contacts', DB::table('move_directory_contacts')->whereIn('listing_id', $movers->pluck('id'))->orWhere('customer_id', $this->id));
        $this->drop('move_directory_listings', DB::table('move_directory_listings')->where('user_id', $this->id));
    }

    /** What was written about them to others, and to staff. */
    private function notices(User $user): void
    {
        $name = trim($user->first_name . ' ' . $user->last_name);
        $about = DB::table('app_notifications')->where('user_id', $this->id)
            ->orWhereIn('ride_request_id', DB::table('trip_requests')->where('customer_id', $this->id)->orWhere('driver_id', $this->id)->select('id'));
        foreach (array_filter([mb_strlen($name) > 4 ? $name : null, $user->phone]) as $word) {
            $like = '%' . addcslashes($word, '%_\\') . '%';
            $about->orWhere('title', 'like', $like)->orWhere('description', 'like', $like);
        }
        $this->drop('app_notifications', $about);
        $this->drop('admin_notifications', DB::table('admin_notifications')->where('model_id', $this->id));
        // The history of changes holds the old and the new values.
        $this->drop('activity_logs', DB::table('activity_logs')->where('logable_id', $this->id)
            ->orWhereIn('logable_id', DB::table('vehicles')->where('driver_id', $this->id)->select('id'))
            ->orWhereIn('logable_id', DB::table('trip_requests')->where('customer_id', $this->id)->select('id')));
    }

    private function person(User $user): void
    {
        $side = $user->user_type === DRIVER ? 'driver' : 'customer';
        $this->file('public', "$side/profile/", $user->profile_image);
        $this->file('papers', "$side/identity/", $user->identification_image);
        $this->file('papers', "$side/identity/", $user->old_identification_image);
        $this->file('papers', "$side/document/", $user->other_documents);
        foreach (DB::table('user_additional_infos')->where('user_id', $this->id)->pluck('additional_data') as $extra) {
            // Which answers are files is decided by the form of the day: any answer that looks like a stored file goes.
            $answers = json_decode((string)$extra, true) ?: [];
            array_walk_recursive($answers, fn($v) => is_string($v) && preg_match('/^\d{4}-\d\d-\d\d-[a-z0-9]+\.[a-z0-9]{2,5}$/i', $v) && $this->file('papers', AdditionalDataForm::STORAGE_PATH, $v));
        }
        foreach (['user_additional_infos', 'id_verifications', 'user_address', 'recent_addresses', 'user_last_locations', 'trusted_contacts', 'user_withdraw_method_infos', 'city_waitlist'] as $table) {
            $this->drop($table, DB::table($table)->where('user_id', $this->id));
        }
        DB::table('oauth_refresh_tokens')->whereIn('access_token_id', DB::table('oauth_access_tokens')->where('user_id', $this->id)->select('id'))->delete();
        DB::table('oauth_access_tokens')->where('user_id', $this->id)->delete();
        // Number columns in these two, where MySQL refuses to compare it with our ids.
        DB::table('oauth_auth_codes')->whereRaw('CAST(user_id AS CHAR) = ?', [$this->id])->delete();
        DB::table('personal_access_tokens')->whereRaw('CAST(tokenable_id AS CHAR) = ?', [$this->id])->delete();
        $this->drop('otp_verifications', DB::table('otp_verifications')->whereIn('phone_or_email', array_values(array_filter([$user->phone, $user->email]))));
        $user->email && $this->drop('newsletter_subscriptions', DB::table('newsletter_subscriptions')->where('email', $user->email));

        $this->blank('users', DB::table('users')->where('id', $this->id), ['first_name' => 'Deleted', 'last_name' => 'account', 'full_name' => 'Deleted account', 'gender' => null, 'email' => null, 'phone' => null, 'identification_number' => null, 'identification_type' => null,
            'identification_image' => null, 'old_identification_image' => null, 'other_documents' => null, 'date_of_birth' => null, 'profile_image' => null, 'fcm_token' => null, 'password' => Hash::make(Str::random(40)), 'ref_code' => null, 'remember_token' => null,
            'social_refresh_token' => null, 'phone_verified_at' => null, 'email_verified_at' => null, 'city_id' => null, 'is_active' => 0, 'deleted_at' => $user->deleted_at ?? now()]);
    }

    private function drop(string $table, Builder $rows): void
    {
        $this->count($table, $rows->delete());
    }

    /** Only the columns this database has: a column of a later version does not stop the erasing. */
    private function blank(string $table, Builder $rows, array $values): void
    {
        static $columns = [];
        $columns[$table] ??= array_flip(Schema::getColumnListing($table));
        $this->count($table, $rows->update(array_intersect_key($values, $columns[$table])));
    }

    private function count(string $table, int $n): void
    {
        $this->counts[$table] = ($this->counts[$table] ?? 0) + $n;
    }

    /** One file name, a list of them, or a JSON list as stored. Deleted when all rows are done. */
    private function file(string $disk, string $folder, mixed $names): void
    {
        if (is_string($names) && $names !== '' && in_array($names[0], ['[', '{'], true)) {
            $names = json_decode($names, true);
        }
        foreach ((array)$names as $name) {
            $name = is_array($name) ? (string)($name['file'] ?? '') : (string)$name;
            if ($name !== '' && !str_contains($name, '..')) {
                $this->files[] = [$disk, $folder . $name];
            }
        }
    }
}
