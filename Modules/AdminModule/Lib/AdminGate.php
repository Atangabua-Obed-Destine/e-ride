<?php

namespace Modules\AdminModule\Lib;

use Illuminate\Support\Facades\Gate;
use Throwable;

/**
 * Which permission each admin address needs, checked for every request in AdminMiddleware.
 * The menu only hides pages; this refuses them. An address that is on no line below is for
 * the super-admin: a new page must be added here before staff can open it.
 * [to look, to change]; null = any member of staff; 'super-admin' = head office only.
 * The controllers' own finer checks (add, edit, delete) still run after this one.
 */
class AdminGate
{
    private const STAFF = [null, null];
    private const HEAD_OFFICE = ['super-admin', 'super-admin'];

    /** Longest matching start wins. Paths are without "admin/". */
    private const RULES = [
        // Everyone's own things.
        '' => self::STAFF,
        'settings' => self::STAFF,                 // one's own profile page
        'update-profile' => self::STAFF,           // one's own profile only (SettingController)
        'settings-center' => self::STAFF,
        'business-pulse' => self::STAFF,
        'activity' => self::STAFF,                 // each line is checked on its own (AdminPanel)
        'seen-notification' => self::STAFF,
        'get-notifications' => self::STAFF,
        'subscribe-topic' => self::STAFF,
        'design' => self::STAFF,
        'get-safety-alert' => ['trip', 'trip'],

        'heat-map' => ['dashboard', 'dashboard'],
        'heat-map-compare' => ['dashboard', 'dashboard'],
        'heat-map-overview-data' => ['dashboard', 'dashboard'],
        'fleet-map' => ['dashboard', 'dashboard'],
        'recent-trip-activity' => ['dashboard', 'dashboard'],
        'leader-board-driver' => ['dashboard', 'dashboard'],
        'leader-board-customer' => ['dashboard', 'dashboard'],
        'earning-statistics' => ['dashboard', 'dashboard'],
        'zone-wise-statistics' => ['dashboard', 'dashboard'],

        'trip' => ['trip', 'trip'],
        'health-rides' => ['trip', 'trip_edit'],
        'move' => ['trip', 'trip_edit'],
        'booking-deposit' => ['trip', 'trip_edit'],
        'payment-ways' => ['trip', 'trip_edit'],
        'safety-alert' => ['trip', 'trip'],
        'driver-report' => ['trip', 'trip_edit'],
        'lost-items' => ['trip', 'trip_edit'],
        'zone' => ['zone', 'zone'],
        // Cities: looking for whoever sees areas; opening, settings and papers are checked in CityAdminController.
        'cities' => ['zone', 'zone_edit'],
        'city' => self::STAFF,                     // the picker in the top bar
        'safety' => ['zone', 'zone_edit'],
        'parcel' => ['parcel', 'parcel'],

        'store-orders' => ['store', 'store_edit'],
        'stores' => ['store', 'store'],
        'store-refunds' => ['store', 'store_edit'],
        'store-money' => ['store', 'store_edit'],
        'store-resellers' => ['store_edit', 'store_edit'],
        'store-settings' => ['store_edit', 'store_edit'],

        'market' => ['place', 'place'],
        'jobs' => ['place', 'place'],
        'homes' => ['place', 'place'],
        'bus' => ['place', 'place_edit'],
        'hotel-partners' => ['place', 'place_edit'],
        'places' => ['place', 'place'],
        'place-settings' => ['place_edit', 'place_edit'],
        'landmarks' => ['place', 'place'],
        'share-looks' => ['place', 'place_edit'],
        'assistant' => ['place', 'place_edit'],
        'partner-addresses' => ['business', 'business_edit'],
        'activity-settings' => ['business', 'business_edit'],
        // Photos of people's identity papers: whoever may edit customers and drivers.
        'id-verification' => ['user_edit', 'user_edit'],

        'customer' => ['user', 'user'],
        'wallet-bonus' => ['user', 'user_edit'],
        'driver' => ['user', 'user'],
        'driver/cash' => ['transaction', 'user_edit'],
        'newsletter' => ['user', 'user'],
        // Opening again and erasing for good: head office.
        'closed-accounts' => ['user', 'super-admin'],
        'test-account' => ['user_edit', 'user_edit'],
        // Giving somebody rights is head office's: with it, one could give oneself any right.
        'employee' => self::HEAD_OFFICE,
        'vehicle' => ['vehicle', 'vehicle'],

        'transaction' => ['transaction', 'transaction'],
        'report' => ['transaction', 'transaction'],
        'revenue-share' => ['transaction', 'super-admin'],
        'fare' => ['fare', 'fare_add'],
        'drop-fares' => ['fare', 'fare_add'],

        'promotion' => ['promotion', 'promotion'],
        'blog' => ['blog', 'blog'],
        'ai' => ['blog', 'blog'],

        'chatting' => ['chatting_view', 'chatting_view'],
        'driver-conversation' => ['chatting_view', 'chatting_view'],
        'create-channel-with-admin' => ['chatting_view', 'chatting_view'],
        'search-drivers' => ['chatting_view', 'chatting_view'],
        'search-saved-topic-answers' => ['chatting_view', 'chatting_view'],
        'send-message-to-driver' => ['chatting_view', 'chatting_view'],

        'log' => ['super-admin', 'super-admin'],
        'system-health' => ['business', 'business'],
        'business' => ['business', 'business'],
        // Keys and passwords of outside services are on these pages.
        'business/configuration' => ['business_edit', 'business_edit'],
        'business/configuration/third-party/payment-method' => self::HEAD_OFFICE,
        'business/environment-setup' => self::HEAD_OFFICE,
        'business/clean-database' => self::HEAD_OFFICE,
        'business/external' => self::HEAD_OFFICE,
    ];

    /**
     * What staff limited to some cities may open, on top of their role: only pages whose every
     * number and record is their cities' (ZoneManagement\Lib\AdminCity). Longest start wins;
     * not on the list: head office. Prices, settings and lists shared by all cities stay there.
     */
    private const CITY = [
        '' => true, 'settings' => true, 'update-profile' => true, 'business-pulse' => true, 'activity' => true, 'seen-notification' => true, 'get-notifications' => true,
        'subscribe-topic' => true, 'get-safety-alert' => true, 'city' => true, 'cities' => true, 'cities/setup' => false,
        'heat-map' => true, 'heat-map-compare' => true, 'heat-map-overview-data' => true, 'fleet-map' => true, 'recent-trip-activity' => true,
        'leader-board-driver' => true, 'leader-board-customer' => true, 'earning-statistics' => true, 'zone-wise-statistics' => true,
        'trip' => true, 'health-rides' => true, 'move' => true, 'move/settings' => false, 'move/directory' => false, 'move/deposits' => false, 'booking-deposit' => true, 'booking-deposit/settings' => false,
        'safety-alert' => true, 'driver-report' => true, 'lost-items' => true, 'lost-items/settings' => false,
        'safety' => true, 'safety/settings' => false, 'safety/checkin-settings' => false, 'safety/support-desk' => false,
        'store-orders' => true, 'stores' => true, 'store-refunds' => true, 'store-money' => true,
        'market' => true, 'market/settings' => false, 'jobs' => true, 'jobs/settings' => false, 'homes' => true, 'homes/settings' => false,
        'bus' => true, 'bus/settings' => false, 'bus/companies' => false, 'hotel-partners' => true, 'hotel-partners/settings' => false,
        'places' => true, 'places/categories' => false, 'landmarks' => true, 'id-verification' => true,
        'customer' => true, 'customer/level' => false, 'customer/wallet' => false,
        'driver' => true, 'driver/level' => false, 'driver/withdraw-method' => false, 'driver/cash' => false,
        'vehicle' => true, 'vehicle/attribute-setup' => false,
        'transaction' => true, 'report' => true,
        'chatting' => true, 'driver-conversation' => true, 'create-channel-with-admin' => true, 'search-drivers' => true, 'search-saved-topic-answers' => true, 'send-message-to-driver' => true,
    ];

    /** May staff limited to some cities open this address (a path or a full link)? */
    public static function inCity(string $path): bool
    {
        $path = (string)parse_url($path, PHP_URL_PATH);
        $path = preg_match('#(?:^|/)admin(?:/(.*))?$#', trim($path, '/'), $m) ? trim($m[1] ?? '', '/') : trim($path, '/');
        // Rules of a service are the same in every city: head office.
        if (preg_match('#/(settings|web-settings|checkin-settings|support-desk|google|import|[a-z]+-rules)(/|$)#', '/' . $path) && $path !== 'settings') {
            return false;
        }
        $ok = false;
        $length = -1;
        foreach (self::CITY as $start => $yes) {
            $match = $start === '' ? $path === '' : ($path === $start || str_starts_with($path, $start . '/') || ($start === 'fleet-map' && str_starts_with($path, 'fleet-map-')));
            if ($match && strlen($start) > $length) {
                [$ok, $length] = [$yes, strlen($start)];
            }
        }
        return $ok;
    }

    private const ACTIONS = ['view', 'add', 'edit', 'delete', 'log', 'export'];
    private const CHANGES = ['add', 'edit', 'delete'];

    /** @return array{0:?string,1:?string} */
    public static function ruleFor(string $path): array
    {
        $path = trim(preg_replace('#^admin(/|$)#', '', trim($path, '/')), '/');
        $best = null;
        $length = -1;
        foreach (self::RULES as $start => $rule) {
            // "fleet-map" also covers "fleet-map-driver-list/…".
            $match = $start === '' ? $path === '' : ($path === $start || str_starts_with($path, $start . '/')
                || ($start === 'fleet-map' && str_starts_with($path, 'fleet-map-')));
            if ($match && strlen($start) > $length) {
                $best = $rule;
                $length = strlen($start);
            }
        }
        return $best ?? self::HEAD_OFFICE;
    }

    /** May the signed-in member of staff open (or change) this admin address? */
    public static function allows(string $path, bool $changes): bool
    {
        $need = self::ruleFor($path)[$changes ? 1 : 0];
        if ($need === null) {
            return true;
        }
        $abilities = $need === 'super-admin' || $need === 'dashboard' || str_contains($need, '_')
            ? [$need]
            : array_values(array_filter(
                array_map(fn($a) => $need . '_' . $a, $changes ? self::CHANGES : self::ACTIONS),
                fn($a) => Gate::has($a)));
        if ($changes && $abilities === []) {
            $abilities = [$need . '_view'];
        }
        try {
            return Gate::any($abilities);
        } catch (Throwable) {
            // No role yet, or a role without modules.
            return false;
        }
    }
}
