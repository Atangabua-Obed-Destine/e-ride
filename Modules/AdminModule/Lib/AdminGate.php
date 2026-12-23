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
        'safety' => ['zone', 'zone_edit'],
        'parcel' => ['parcel', 'parcel'],

        'store-orders' => ['store', 'store_edit'],
        'stores' => ['store', 'store'],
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
        // Photos of people's identity papers: whoever may edit customers and drivers.
        'id-verification' => ['user_edit', 'user_edit'],

        'customer' => ['user', 'user'],
        'wallet-bonus' => ['user', 'user_edit'],
        'driver' => ['user', 'user'],
        'driver/cash' => ['transaction', 'user_edit'],
        'newsletter' => ['user', 'user'],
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
        'business' => ['business', 'business'],
        // Keys and passwords of outside services are on these pages.
        'business/configuration' => ['business_edit', 'business_edit'],
        'business/configuration/third-party/payment-method' => self::HEAD_OFFICE,
        'business/environment-setup' => self::HEAD_OFFICE,
        'business/clean-database' => self::HEAD_OFFICE,
        'business/external' => self::HEAD_OFFICE,
    ];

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
