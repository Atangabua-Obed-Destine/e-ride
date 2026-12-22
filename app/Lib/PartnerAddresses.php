<?php

namespace App\Lib;

use App\Models\PartnerAddress;
use Modules\UserManagement\Entities\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Modules\BusManagement\Entities\BusAgency;
use Modules\BusManagement\Entities\BusCompany;
use Modules\BusManagement\Entities\BusCompanyStaff;
use Modules\BusManagement\Entities\BusStaff;
use Modules\HotelManagement\Entities\Hotel;
use Modules\HotelManagement\Entities\HotelStaff;
use Modules\MarketManagement\Entities\MarketShop;
use Modules\MarketManagement\Lib\MarketSettings;
use Modules\StoreManagement\Entities\Store;
use Modules\StoreManagement\Lib\StoreTeam;
use Throwable;

/**
 * Each partner's own address, as posinnova gives each business: {slug}.{base}
 * (vatican-express.eride.innovakickstarter.com). On it the sign-in page shows the partner, only
 * its own staff can sign in, the front page is its public page, and phones install it as the
 * partner's own app (manifest and icon from App\Http\Controllers\PartnerAppController).
 *
 * The base is an admin setting (Admin > Partner addresses); empty switches addresses off. It needs
 * the DNS record *.{base} pointing to the server, and a certificate that covers the names.
 * Kinds: store (a Food & Shops brand; its branches sign in there too), bus (a bus agency or
 * branch), company (a bus head office; its branches' staff sign in there too), hotel, market (an E-Ride
 * Market shop: its address is the shop's own website, Modules\MarketManagement\Lib\MarketSite).
 */
class PartnerAddresses
{
    public const TYPE = 'partner_address_settings';
    public const KINDS = ['store', 'bus', 'company', 'hotel', 'market'];

    /** Names never given to a partner: E-Ride's own, and common service names. */
    public const RESERVED = ['www', 'api', 'admin', 'app', 'apps', 'mail', 'email', 'smtp', 'imap', 'pop', 'ftp', 'ns1', 'ns2',
        'cdn', 'static', 'assets', 'media', 'img', 'ws', 'wss', 'reverb', 'socket', 'push', 'eride', 'e-ride', 'innova', 'i-nnova',
        'partner', 'partners', 'portal', 'login', 'bus', 'buses', 'store', 'stores', 'shop', 'shops', 'food', 'hotel', 'hotels',
        'market', 'jobs', 'help', 'support', 'status', 'blog', 'docs', 'test', 'tests', 'dev', 'staging', 'demo', 'beta',
        'accounting', 'pos', 'pay', 'payment', 'payments', 'driver', 'drivers', 'customer', 'customers'];

    /** The login page of each kind's portal (route names). */
    public const LOGIN = ['store' => 'partner.login', 'bus' => 'bus-partner.login', 'company' => 'bus-company.login', 'hotel' => 'hotel-partner.login'];

    /** The portals a kind's address serves: a head office's address also signs in its branches' staff. */
    private const PORTALS = ['store' => ['store'], 'bus' => ['bus'], 'company' => ['company', 'bus'], 'hotel' => ['hotel'], 'market' => []];

    /** Which portal a path belongs to, most specific first ('partner' alone is Food & Shops). */
    private const PORTAL_PATHS = ['hotel' => 'partner/hotel', 'company' => 'partner/bus-company', 'bus' => 'partner/bus-agency', 'store' => 'partner'];

    private const DEFAULT_COLOR = '#141417';

    // ---- settings ----------------------------------------------------------------------------

    /** "eride.innovakickstarter.com", or '' when addresses are off. */
    public static function base(): string
    {
        return self::cleanHost((string)(businessConfig('partner_address_base', self::TYPE)?->value ?? ''));
    }

    public static function on(): bool
    {
        return self::base() !== '';
    }

    /** " https://Eride.Example.com/x " → "eride.example.com"; '' when it is not a domain name. */
    public static function cleanHost(string $value): string
    {
        $v = strtolower(trim($value));
        $v = preg_replace('#^[a-z]+://#', '', $v);
        $v = preg_replace('#[/?\#].*$#', '', $v);
        $v = preg_replace('#:\d+$#', '', $v);
        $v = trim($v, '.');
        if (str_starts_with($v, 'www.')) {
            $v = substr($v, 4);
        }
        return preg_match('/^(?=.{4,190}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,24}$/', $v) ? $v : '';
    }

    /** E-Ride's own address, where everything that is not a partner's goes. */
    public static function mainUrl(): string
    {
        return rtrim((string)config('app.url'), '/');
    }

    // ---- addresses ---------------------------------------------------------------------------

    /** The full address of a partner: https://{slug}.{base}{path}; null when addresses are off. */
    public static function url(PartnerAddress $address, string $path = '/'): ?string
    {
        $base = self::base();
        if ($base === '') {
            return null;
        }
        $scheme = app()->environment('local') && request()?->getScheme() === 'http' ? 'http' : 'https';
        return $scheme . '://' . $address->slug . '.' . $base . '/' . ltrim($path, '/');
    }

    public static function hostOf(PartnerAddress $address): ?string
    {
        $base = self::base();
        return $base === '' ? null : $address->slug . '.' . $base;
    }

    /**
     * Whether the server's certificate already covers this address (the certificate script writes
     * the names it covers, as posinnova's domains_covered.txt). No list yet = not managed here: true.
     */
    public static function covered(PartnerAddress $address): bool
    {
        static $names = null;
        $file = storage_path('app/partner_names_covered.txt');
        if (!is_file($file)) {
            return true;
        }
        $names ??= array_flip(array_filter(array_map('trim', (array)@file($file))));
        return isset($names[self::hostOf($address)]);
    }

    /**
     * The partner whose address this host is. null: not a partner address (E-Ride's own, or
     * addresses off). false: a name under the base that no partner has (or whose partner is gone).
     */
    public static function fromHost(string $host): PartnerAddress|false|null
    {
        $base = self::base();
        $host = strtolower(rtrim($host, '.'));
        if ($base === '' || !str_ends_with($host, '.' . $base)) {
            return null;
        }
        $label = substr($host, 0, -strlen($base) - 1);
        if ($label === '' || $label === 'www' || str_contains($label, '.')) {
            return null;
        }
        $id = Cache::remember(self::cacheKey($label), 300, fn() => PartnerAddress::where('slug', $label)->value('id') ?? 0);
        return $id ? (PartnerAddress::find($id) ?? false) : false;
    }

    private static function cacheKey(string $slug): string
    {
        return 'partner_address:' . $slug;
    }

    /** The partner's address, made the first time it is needed. Null for a branch store (its brand has one). */
    public static function for(string $kind, Model $owner): ?PartnerAddress
    {
        if ($kind === 'store' && $owner->parent_id) {
            $owner = $owner->brand();
        }
        try {
            $row = PartnerAddress::where('kind', $kind)->where('owner_id', $owner->getKey())->first();
            if ($row) {
                return $row;
            }
            return PartnerAddress::create(['kind' => $kind, 'owner_id' => $owner->getKey(), 'slug' => self::freeSlug(self::wanted($kind, $owner), $kind)]);
        } catch (Throwable) {
            // Two first visits at once: the other one made it.
            return PartnerAddress::where('kind', $kind)->where('owner_id', $owner->getKey())->first();
        }
    }

    /** Gives every partner that has none its address (the migration and the admin page). Returns how many were made. */
    public static function ensureAll(): int
    {
        if (!Schema::hasTable('partner_addresses')) {
            return 0;
        }
        $have = PartnerAddress::get(['kind', 'owner_id'])->groupBy('kind')->map(fn($rows) => $rows->pluck('owner_id')->flip());
        $made = 0;
        foreach (self::owners() as $kind => $query) {
            foreach ($query->get() as $owner) {
                if (!isset($have[$kind][$owner->getKey()]) && self::for($kind, $owner)) {
                    $made++;
                }
            }
        }
        return $made;
    }

    /** Every partner of each kind (queries). */
    private static function owners(): array
    {
        $out = [];
        if (Schema::hasTable('stores')) {
            $out['store'] = Store::whereNull('parent_id');
        }
        if (Schema::hasTable('bus_agencies')) {
            $out['bus'] = BusAgency::where('status', '!=', BusAgency::CHECKING);
        }
        if (Schema::hasTable('bus_companies')) {
            $out['company'] = BusCompany::query();
        }
        if (Schema::hasTable('hotels')) {
            $out['hotel'] = Hotel::query();
        }
        if (Schema::hasTable('market_shops')) {
            // Shops get a website; a person selling their own things does not.
            $out['market'] = MarketShop::where('kind', '!=', MarketShop::KIND_PRIVATE)->where('status', MarketShop::LIVE);
        }
        return $out;
    }

    /** The name the partner would like: its own slug where it has one, else from its name. */
    private static function wanted(string $kind, Model $owner): string
    {
        $from = in_array($kind, ['store', 'bus', 'company', 'market'], true) && $owner->slug ? $owner->slug : $owner->name;
        return self::slugify((string)$from) ?: $kind;
    }

    /** "Mama Fon's Kitchen" → "mama-fons-kitchen" (one DNS label, at most 40 characters). */
    public static function slugify(string $text): string
    {
        $s = Str::slug(str_replace("'", '', $text));
        return trim(substr($s, 0, 40), '-');
    }

    /** $wanted if free, else $wanted-bus / -hotel / -shop, then -2, -3… */
    private static function freeSlug(string $wanted, string $kind): string
    {
        $suffix = ['store' => 'shop', 'bus' => 'bus', 'company' => 'travel', 'hotel' => 'hotel', 'market' => 'market'][$kind];
        $tries = [$wanted, $wanted . '-' . $suffix];
        for ($i = 2; $i < 50; $i++) {
            $tries[] = $wanted . '-' . $i;
        }
        foreach ($tries as $try) {
            if (self::slugProblem($try) === null) {
                return $try;
            }
        }
        return $wanted . '-' . Str::lower(Str::random(5));
    }

    /** Why a name cannot be used (a sentence), or null when it can. */
    public static function slugProblem(string $slug, ?int $exceptId = null): ?string
    {
        if (!preg_match('/^[a-z0-9]([a-z0-9-]{0,38}[a-z0-9])?$/', $slug) || strlen($slug) < 3 || str_contains($slug, '--')) {
            return translate('Use 3 to 40 small letters, numbers and single dashes, not at the start or end.');
        }
        if (in_array($slug, self::RESERVED, true)) {
            return translate('This name is kept for E-Ride.');
        }
        if (PartnerAddress::where('slug', $slug)->when($exceptId, fn($q) => $q->where('id', '!=', $exceptId))->exists()) {
            return translate('Another partner already has this name.');
        }
        return null;
    }

    /** Admin: gives a partner another name. Returns the problem, or null when saved. */
    public static function rename(PartnerAddress $address, string $slug): ?string
    {
        $slug = strtolower(trim($slug));
        if ($slug === $address->slug) {
            return null;
        }
        if ($problem = self::slugProblem($slug, $address->id)) {
            return $problem;
        }
        $old = $address->slug;
        $address->update(['slug' => $slug]);
        Cache::forget(self::cacheKey($old));
        Cache::forget(self::cacheKey($slug));
        return null;
    }

    // ---- the partner behind an address -------------------------------------------------------

    /** The partner, or null when it is gone or not open on E-Ride. */
    public static function owner(PartnerAddress $address): ?Model
    {
        try {
            return match ($address->kind) {
                'store' => Store::whereNull('parent_id')->where('is_active', 1)->find($address->owner_id),
                'bus' => BusAgency::where('status', '!=', BusAgency::CHECKING)->find($address->owner_id),
                'company' => BusCompany::find($address->owner_id),
                'hotel' => Hotel::find($address->owner_id),
                'market' => MarketSettings::enabled()
                    ? MarketShop::where('kind', '!=', MarketShop::KIND_PRIVATE)->where('status', MarketShop::LIVE)->find($address->owner_id) : null,
                default => null,
            };
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * What the sign-in page, manifest and icon show: name, short name, logo (URL and file),
     * initials, colour and its ink, the portal sign-in and the public page (null when none).
     */
    public static function brand(PartnerAddress $address, Model $owner): array
    {
        $name = match ($address->kind) {
            'bus' => $owner->displayName(),
            default => (string)$owner->name,
        };
        [$logoUrl, $logoFile] = self::logo($address->kind, $owner);
        $look = match ($address->kind) {
            'store' => ShareLooks::page('store', $owner->getKey()),
            'bus' => ShareLooks::page('bus', $owner->getKey()),
            'market' => ShareLooks::page('market', $owner->getKey()),
            default => null,
        };
        $color = $look['color'] ?? self::DEFAULT_COLOR;
        $home = match ($address->kind) {
            'store' => \Modules\StoreManagement\Lib\StoreSettings::enabled() ? route('store.page', $owner->slug) : null,
            'bus' => in_array($owner->status, [BusAgency::LIVE, BusAgency::PAUSED], true) ? route('bus.web.agency', $owner->slug) : null,
            'market' => self::url($address, '/'),
            default => null,
        };
        // Each word once: "Vatican · Vatican Sonac Street" → VS, not VV.
        $words = array_values(array_unique(array_filter(preg_split('/\s+/', trim(preg_replace('/[^\p{L}\p{N}\s]/u', ' ', $name))) ?: []),
            SORT_REGULAR));
        $first = $words[0] ?? 'ER';
        $initials = Str::upper(isset($words[1]) ? Str::substr($first, 0, 1) . Str::substr($words[1], 0, 1) : Str::substr($first, 0, 2));
        return [
            'kind' => $address->kind,
            'slug' => $address->slug,
            'name' => $name,
            'short' => self::shortName($name),
            'logo' => $logoUrl,
            'logo_file' => $logoFile,
            'initials' => $initials,
            'color' => $color,
            'ink' => ShareLooks::ink($color),
            // A shop's website signs in its customers, not staff.
            'login' => isset(self::LOGIN[$address->kind]) ? route(self::LOGIN[$address->kind]) : self::url($address, 'signin'),
            'home' => $home,
        ];
    }

    /** The name under the home screen icon: whole words, at most 12 characters ("Vatican Express · Bamenda" → "Vatican"). */
    public static function shortName(string $name): string
    {
        $name = trim(preg_replace('/\s*[·(].*$/u', '', $name)) ?: trim($name);
        if (mb_strlen($name) <= 12) {
            return $name;
        }
        $out = '';
        foreach (preg_split('/\s+/', $name) as $word) {
            $next = $out === '' ? $word : $out . ' ' . $word;
            if (mb_strlen($next) > 12) {
                break;
            }
            $out = $next;
        }
        return $out !== '' ? $out : mb_substr($name, 0, 12);
    }

    /** [url, file on disk] of the partner's logo; [null, null] when it has none. */
    private static function logo(string $kind, Model $owner): array
    {
        $file = match ($kind) {
            'store' => $owner->logo ? 'store/logo/' . $owner->logo : null,
            'bus' => $owner->logo ? 'bus/logo/' . $owner->logo : ($owner->company_id && $owner->company?->logo ? 'bus/logo/' . $owner->company->logo : null),
            'company' => $owner->logo ? 'bus/logo/' . $owner->logo : null,
            'market' => $owner->logo ? MarketShop::LOGO_DIR . $owner->logo : null,
            default => null,
        };
        if (!$file || !is_file($path = storage_path('app/public/' . $file))) {
            return [null, null];
        }
        return [dynamicStorage('storage/app/public/' . $file), $path];
    }

    // ---- on a partner's address --------------------------------------------------------------

    /** The address of the current request, when it is a partner's (set by App\Http\Middleware\PartnerHost). */
    public static function current(?Request $request = null): ?PartnerAddress
    {
        $a = ($request ?? request())?->attributes->get('partnerAddress');
        return $a instanceof PartnerAddress ? $a : null;
    }

    /** Whether $path (no leading slash) may be opened on an address of this kind. */
    public static function pathAllowed(string $kind, string $path): bool
    {
        $path = trim($path, '/');
        if ($path === 'admin' || str_starts_with($path, 'admin/')) {
            return false;
        }
        foreach (self::PORTAL_PATHS as $portal => $prefix) {
            if ($path === $prefix || str_starts_with($path, $prefix . '/')) {
                return in_array($portal, self::PORTALS[$kind] ?? [], true);
            }
        }
        return true;
    }

    /** The portals whose sign-in this address shows (for "other portals" links). */
    public static function portals(string $kind): array
    {
        return self::PORTALS[$kind] ?? [];
    }

    /** Whether this user works for the partner behind the address. */
    public static function belongs(PartnerAddress $address, User $user): bool
    {
        $id = $user->id;
        return match ($address->kind) {
            'store' => Store::where('user_id', $id)->where(fn($q) => $q->where('id', $address->owner_id)->orWhere('parent_id', $address->owner_id))->exists()
                || (($staff = StoreTeam::forUser($user)) && $staff->store && $staff->store->brand()->getKey() === $address->owner_id),
            'bus' => BusStaff::where('user_id', $id)->where('active', true)->where('agency_id', $address->owner_id)->exists(),
            'company' => BusCompanyStaff::where('user_id', $id)->where('active', true)->where('company_id', $address->owner_id)->exists()
                || BusStaff::where('user_id', $id)->where('active', true)->whereHas('agency', fn($q) => $q->where('company_id', $address->owner_id))->exists(),
            'hotel' => HotelStaff::where('user_id', $id)->where('active', true)->where('hotel_id', $address->owner_id)->exists(),
            'market' => MarketShop::whereKey($address->owner_id)->where('user_id', $id)->exists(),
            default => false,
        };
    }

    /**
     * After a sign-in on a partner's address: null when this person works there, else the
     * message to show (the caller signs them out).
     */
    public static function refuseSignIn(Request $request): ?string
    {
        $address = self::current($request);
        $user = auth()->user();
        if (!$address || !$user || self::belongs($address, $user)) {
            return null;
        }
        $brand = $request->attributes->get('partnerBrand');
        return translate('This sign-in is only for the staff of :name.', ['name' => $brand['name'] ?? $address->slug]);
    }
}
