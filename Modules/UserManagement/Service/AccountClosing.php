<?php

namespace Modules\UserManagement\Service;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Modules\BusManagement\Entities\BusBooking;
use Modules\MarketManagement\Entities\MarketAuction;
use Modules\MarketManagement\Entities\MarketBooking;
use Modules\MarketManagement\Entities\MarketOrder;
use Modules\PlaceManagement\Entities\ListingReservation;
use Modules\StoreManagement\Entities\StoreOrder;
use Modules\StoreManagement\Entities\StoreRefund;
use Modules\TripManagement\Entities\DepositCase;
use Modules\TripManagement\Entities\MoneyBack;
use Modules\TripManagement\Service\DepositCases;
use Modules\UserManagement\Entities\AccountClosure;
use Modules\UserManagement\Entities\User;
use Modules\UserManagement\Lib\AccountEraser;
use Throwable;

/**
 * Closing an account, from the app, the website or the admin panel. The person is signed out everywhere
 * and disappears from every page at once. Then, as set in the admin panel (Closed accounts, Settings):
 *  - erase: after some days, in which the account can still be kept, AccountEraser removes everything
 *    that says who the person is. It waits while money is still to be sent or something is not settled.
 *  - hide: the details stay in E-Ride's system, seen by staff only, and the account can be opened again.
 */
class AccountClosing
{
    public const ERASE = 'erase';
    public const HIDE = 'hide';
    public const MAX_DAYS = 30;

    /** What leaves the public pages with the person: table, statuses that show it, the status that does not. */
    private const TAKE_OFF = [
        'market_shops' => ['status', ['live'], 'closed'],
        'market_items' => ['status', ['live', 'sold_out'], 'hidden'],
        'listings' => ['status', ['live', 'pending', 'changes'], 'paused'],
        'job_posts' => ['status', ['live', 'review', 'sent_back'], 'closed'],
        'store_resellers' => ['status', ['active'], 'paused'],
        'move_directory_listings' => ['is_active', [1], 0],
    ];

    public static function settings(): array
    {
        $mode = businessConfig('account_closing_mode', 'account_closing')?->value;
        $days = businessConfig('account_closing_days', 'account_closing')?->value;
        return [
            'mode' => $mode === self::ERASE ? self::ERASE : self::HIDE,
            'days' => is_numeric($days) ? max(0, min(self::MAX_DAYS, (int)$days)) : 14,
        ];
    }

    public static function saveSettings(string $mode, int $days): void
    {
        updateBusinessSetting(keyName: 'account_closing_mode', settingType: 'account_closing', value: $mode === self::ERASE ? self::ERASE : self::HIDE);
        updateBusinessSetting(keyName: 'account_closing_days', settingType: 'account_closing', value: (string)max(0, min(self::MAX_DAYS, $days)));
        Cache::forget(CACHE_BUSINESS_SETTINGS);
    }

    /** What the person has to finish first, in their language. Empty: the account can be closed now. */
    public function stops(User $user): array
    {
        $id = $user->id;
        $running = [ACCEPTED, OUT_FOR_PICKUP, ONGOING, RETURNING];
        $has = [];
        if ($user->user_type === DRIVER) {
            if (DB::table('trip_requests')->where('driver_id', $id)->whereIn('current_status', $running)->exists()) {
                $has[] = translate('A trip is not finished.');
            }
            $a = $user->userAccount;
            if ($a && ($a->payable_balance > 0 || $a->pending_balance > 0 || $a->receivable_balance > 0)) {
                $has[] = translate('Money is still due between you and E-Ride.');
            }
        } elseif (DB::table('trip_requests')->where('customer_id', $id)->whereIn('current_status', [PENDING, ...$running])->exists()) {
            $has[] = translate('A trip is not finished.');
        } elseif ($user->getCustomerUnpaidParcelAndTrips()->isNotEmpty()) {
            $has[] = translate('A trip is not paid yet.');
        }
        if (StoreOrder::where('customer_id', $id)->whereIn('status', StoreOrder::ACTIVE)->exists()) {
            $has[] = translate('A food or shop order is not finished.');
        }
        if (MarketOrder::where(fn($q) => $q->where('buyer_id', $id)->orWhere('seller_id', $id))->whereIn('status', MarketOrder::HELD)->exists()
            || MarketBooking::where(fn($q) => $q->where('client_id', $id)->orWhere('provider_id', $id))->where('status', MarketBooking::CONFIRMED)->exists()
            || MarketAuction::where('status', MarketAuction::LIVE)->where(fn($q) => $q->where('leader_id', $id)->orWhere(fn($q) => $q->where('seller_id', $id)->where('bid_count', '>', 0)))->exists()) {
            $has[] = translate('Something you buy or sell in E-Ride Market is not finished.');
        }
        if (ListingReservation::where(fn($q) => $q->where('seeker_id', $id)->orWhere('owner_id', $id))->whereIn('status', ListingReservation::HOLDING)->exists()) {
            $has[] = translate('A home that was reserved is not settled.');
        }
        return $has;
    }

    /** What the person should know before closing: nothing they can still get is lost in silence. */
    public function notes(User $user): array
    {
        $notes = [];
        $cases = app(DepositCases::class);
        $held = DepositCase::where('customer_id', $user->id)->where('status', DepositCase::OPEN)->whereNull('asked_at')->get()
            ->filter(fn($c) => $cases->askUntil($c)->isFuture())->sum('amount');
        if ($held > 0) {
            $notes[] = translate(key: 'E-Ride still holds {amount} from a ride that did not take place. Ask for it in that trip before you close your account.', replace: ['amount' => getCurrencyFormat($held)]);
        }
        if ($this->comingBus($user->id)->exists()) {
            $notes[] = translate('You have a bus ticket for a trip to come. Keep the ticket: you will not see it in the app any more.');
        }
        return $notes;
    }

    /** What closing does, for staff who are asked "are you sure". */
    public static function askWords(): string
    {
        $s = self::settings();
        return $s['mode'] === self::ERASE
            ? translate(key: 'The account is closed at once. After {days} days it is erased, and nobody can open it again. Until then you can open it in People, Closed accounts.', replace: ['days' => $s['days']])
            : translate('The account is closed and hidden at once. Its details stay: you can open it again in People, Closed accounts.');
    }

    /** For the page or the sheet that asks "are you sure". */
    public function info(User $user): array
    {
        $s = self::settings();
        return ['mode' => $s['mode'], 'days' => $s['days'], 'erase_on' => $s['mode'] === self::ERASE ? now()->addDays($s['days'])->toDateString() : null, 'stops' => $this->stops($user), 'notes' => $this->notes($user)];
    }

    public function close(User $user, string $source, ?string $by = null): AccountClosure
    {
        $s = self::settings();
        return DB::transaction(function () use ($user, $source, $by, $s) {
            $hid = $this->takeOff($user->id);
            DB::table('oauth_access_tokens')->where('user_id', $user->id)->update(['revoked' => 1]);
            if ($user->user_type === DRIVER) {
                DB::table('driver_details')->where('user_id', $user->id)->update(['is_online' => 0]);
                $user->driverIdentityVerification()->delete();
            }
            $user->forceFill(['fcm_token' => null, 'social_refresh_token' => null, 'remember_token' => null])->save();
            $user->delete();
            AccountClosure::where('user_id', $user->id)->whereIn('status', [AccountClosure::WAITING, AccountClosure::HIDDEN])->update(['status' => AccountClosure::KEPT]);
            $erase = $s['mode'] === self::ERASE;
            return AccountClosure::create(['user_id' => $user->id, 'user_type' => $user->user_type, 'status' => $erase ? AccountClosure::WAITING : AccountClosure::HIDDEN,
                'source' => $source, 'asked_by' => $by, 'erase_on' => $erase ? now()->addDays($s['days']) : null, 'hid' => $hid]);
        });
    }

    /** The account is opened again, with what it showed before. False when it was erased: nothing is left to open. */
    public function keep(User $user): bool
    {
        $closure = $this->latest($user->id);
        if ($closure?->status === AccountClosure::ERASED) {
            return false;
        }
        DB::transaction(function () use ($user, $closure) {
            $user->restore();
            foreach ((array)$closure?->hid as $table => $was) {
                if (!isset(self::TAKE_OFF[$table])) {
                    continue;
                }
                [$column, , $off] = self::TAKE_OFF[$table];
                foreach ((array)$was as $value => $ids) {
                    // Only what is still as we left it: staff may have decided something since.
                    DB::table($table)->whereIn('id', $ids)->where($column, $off)->update([$column => $value]);
                }
            }
            $closure?->update(['status' => AccountClosure::KEPT, 'erase_on' => null, 'waits_for' => null, 'hid' => null]);
        });
        return true;
    }

    /** Now, whatever the day says. A trip under way is the only thing that stops it. */
    public function eraseNow(User $user, ?string $by = null): AccountClosure
    {
        $closure = $this->latest($user->id);
        if (!$closure || $closure->status === AccountClosure::KEPT) {
            $closure = AccountClosure::create(['user_id' => $user->id, 'user_type' => $user->user_type, 'status' => AccountClosure::HIDDEN, 'source' => 'admin', 'asked_by' => $by]);
        }
        if ($closure->status !== AccountClosure::ERASED) {
            $counts = app(AccountEraser::class)->erase($user->id);
            $closure->update(['status' => AccountClosure::ERASED, 'erased_at' => now(), 'erased_by' => $by, 'waits_for' => null, 'hid' => null, 'counts' => $counts]);
        }
        return $closure;
    }

    /** Every hour: the accounts whose day has come. Returns how many were erased. */
    public function tick(): int
    {
        $done = 0;
        foreach (AccountClosure::where('status', AccountClosure::WAITING)->where('erase_on', '<=', now())->orderBy('erase_on')->limit(50)->get() as $closure) {
            try {
                $user = User::withTrashed()->find($closure->user_id);
                if (!$user || !$user->trashed()) {
                    $closure->update(['status' => AccountClosure::KEPT, 'waits_for' => null, 'hid' => null]);
                } elseif ($why = $this->waitsFor($user)) {
                    $closure->waits_for !== $why && $closure->update(['waits_for' => $why]);
                } else {
                    $this->eraseNow($user);
                    $done++;
                }
            } catch (Throwable $e) {
                // One account must not stop the others; the id says enough.
                Log::error('Account not erased', ['closure' => $closure->id, 'error' => $e->getMessage()]);
            }
        }
        return $done;
    }

    /** Why an account is not erased yet: the number is needed to send money, or something is still judged. */
    public function waitsFor(User $user): ?string
    {
        $id = $user->id;
        $mine = fn(string $a, string $b) => fn($q) => $q->where($a, $id)->orWhere($b, $id);
        $a = DB::table('user_accounts')->where('user_id', $id)->first();
        return match (true) {
            $this->stops($user) !== [] => 'unfinished',
            DepositCase::where($mine('customer_id', 'driver_id'))->where('status', DepositCase::OPEN)->whereNotNull('asked_at')->exists() => 'deposit',
            MoneyBack::where('customer_id', $id)->where('status', MoneyBack::PENDING)->exists() => 'money_back',
            DB::table('store_refunds')->where('customer_id', $id)->whereIn('status', StoreRefund::OPEN)->exists() => 'food_refund',
            DB::table('withdraw_requests')->where('user_id', $id)->whereIn('status', [PENDING, APPROVED])->exists() => 'withdraw',
            $a && ($a->wallet_balance > 0 || $a->receivable_balance > 0 || $a->pending_balance > 0) => 'balance',
            DB::table('listing_payouts')->where('user_id', $id)->whereNull('paid_at')->exists() => 'rent',
            DB::table('store_orders')->whereIn('reseller_id', DB::table('store_resellers')->where('user_id', $id)->select('id'))->where('status', StoreOrder::DELIVERED)->whereNull('reseller_payout_id')->where('reseller_commission', '>', 0)->exists() => 'reseller',
            $this->comingBus($id)->exists() => 'bus',
            DB::table('hotel_stays')->whereIn('inquiry_id', DB::table('hotel_inquiries')->where('customer_id', $id)->select('id'))->whereNull('left_at')->whereNull('ended_at')->where('check_out', '>=', today()->toDateString())->exists() => 'stay',
            DB::table('trip_reports')->where($mine('customer_id', 'driver_id'))->whereNull('handled_at')->exists()
                || DB::table('safety_alerts')->where('sent_by', $id)->where('status', PENDING)->exists()
                || DB::table('parcel_refunds')->whereIn('trip_request_id', DB::table('trip_requests')->where('customer_id', $id)->select('id'))->where('status', PENDING)->exists() => 'report',
            default => null,
        };
    }

    /** What staff read next to an account that waits. */
    public static function waitWords(string $why): string
    {
        return translate([
            'unfinished' => 'A trip or an order is not finished',
            'deposit' => 'A deposit is to be decided',
            'money_back' => 'A deposit is to be sent back',
            'food_refund' => 'Money for a food order is not settled',
            'withdraw' => 'A withdrawal is not settled',
            'balance' => 'There is still money in the account',
            'rent' => 'Rent money is to be sent',
            'reseller' => 'Reseller commission is to be paid',
            'bus' => 'Their bus has not left yet',
            'stay' => 'Their hotel stay is not over',
            'report' => 'A report about a trip is not settled',
        ][$why] ?? $why);
    }

    /** Somebody signs up with, or types, the number of a closed account: said as it is. Null: no such account. */
    public static function aboutNumber(?string $phone): ?string
    {
        $user = filled($phone) ? User::onlyTrashed()->where('phone', $phone)->first(['id']) : null;
        return $user ? self::words($user->id) : null;
    }

    /** Signing in to a closed account, with the right password. */
    public static function aboutSignIn(?string $phone, ?string $password, string $type): ?string
    {
        $user = filled($phone) && filled($password) ? User::onlyTrashed()->where('phone', $phone)->where('user_type', $type)->first(['id', 'password']) : null;
        return $user?->password && Hash::check($password, $user->password) ? self::words($user->id) : null;
    }

    public function latest(string $userId): ?AccountClosure
    {
        return AccountClosure::where('user_id', $userId)->latest('id')->first();
    }

    /** The closing of each of these people, for a page of the admin panel. */
    public function latestOf(array $userIds): Collection
    {
        return AccountClosure::whereIn('user_id', $userIds)->orderBy('id')->get()->keyBy('user_id');
    }

    private static function words(string $userId): string
    {
        $c = AccountClosure::where('user_id', $userId)->latest('id')->first();
        $support = trim((string)(businessConfig('business_support_phone')?->value ?? ''));
        return $c?->status === AccountClosure::WAITING && $c->erase_on?->isFuture()
            ? translate(key: 'The account with this number was closed and will be erased on {date}. To keep it, write to E-Ride support: {phone}', replace: ['date' => Carbon::parse($c->erase_on)->format('d/m/Y'), 'phone' => $support])
            : translate(key: 'The account with this number was closed. To open it again, write to E-Ride support: {phone}', replace: ['phone' => $support]);
    }

    private function comingBus(string $userId): \Illuminate\Database\Eloquent\Builder
    {
        return BusBooking::where('customer_id', $userId)->whereIn('status', [BusBooking::ACCEPTED, BusBooking::PAID])
            ->whereIn('departure_id', DB::table('bus_departures')->whereNull('departed_at')->whereNull('cancelled_at')->where('date', '>=', today()->toDateString())->select('id'));
    }

    /** @return array<string, array<string, array>> what was shown, to put it back */
    private function takeOff(string $userId): array
    {
        $shops = DB::table('market_shops')->where('user_id', $userId)->pluck('id');
        $rows = [
            'market_shops' => fn() => DB::table('market_shops')->whereIn('id', $shops),
            'market_items' => fn() => DB::table('market_items')->whereIn('shop_id', $shops)->whereNull('deleted_at'),
            'listings' => fn() => DB::table('listings')->where('owner_id', $userId)->whereNull('deleted_at'),
            'job_posts' => fn() => DB::table('job_posts')->whereIn('employer_id', DB::table('job_employers')->where('user_id', $userId)->select('id')),
            'store_resellers' => fn() => DB::table('store_resellers')->where('user_id', $userId),
            'move_directory_listings' => fn() => DB::table('move_directory_listings')->where('user_id', $userId),
        ];
        $hid = [];
        foreach (self::TAKE_OFF as $table => [$column, $shown, $off]) {
            foreach ($rows[$table]()->whereIn($column, $shown)->get(['id', $column]) as $row) {
                $hid[$table][$row->$column][] = $row->id;
            }
            foreach ($hid[$table] ?? [] as $ids) {
                DB::table($table)->whereIn('id', $ids)->update([$column => $off]);
            }
        }
        return $hid;
    }
}
