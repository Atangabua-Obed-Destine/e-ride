<?php

namespace App\Lib;

use App\Models\PartnerAddress;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Modules\Gateways\Entities\PaymentRequest;
use Modules\Gateways\Library\Payer;
use Modules\Gateways\Library\Payment as PaymentInfo;
use Modules\Gateways\Library\Receiver;
use Modules\Gateways\Traits\Payment;
use Modules\MarketManagement\Entities\MarketShop;
use Modules\UserManagement\Entities\User;

/**
 * A partner's own domain (mamafons.cm) instead of its free address, as posinnova's custom domains:
 * for now E-Ride Verified Market shops, as a paid extra (fee and period in Admin > Partner addresses;
 * the admin can also give it free).
 *
 * The shop types its domain in the app and points it at the server (A records for the domain and
 * www). Once it is paid and the DNS points here, the server's script (deploy/eride-domain-certs,
 * every 10 minutes) gets its certificate and nginx site; the app then opens the website there and
 * the free address sends visitors to it. Not paid any more, or no longer verified: the domain sends
 * visitors back to the free address.
 */
class CustomDomains
{
    use Payment;

    public const TYPE = 'partner_address_settings';
    public const HOOK = 'marketDomainPaid';
    public const ATTRIBUTE = 'partner_domain';
    /** Hosts the server already serves for other sites: never a partner's. */
    private const OWN_ROOT = 'innovakickstarter.com';
    /** Longest domain the server takes (its www. name must fit nginx's name table too). */
    public const MAX_LENGTH = 42;

    // ---- settings ----------------------------------------------------------------------------

    /** on, the fee (FCFA, 0 = free for every verified shop) and how many months it pays for. */
    public static function settings(): array
    {
        $get = fn(string $key, $default) => businessConfig($key, self::TYPE)?->value ?? $default;
        return [
            'on' => (bool)(int)$get('custom_domain_status', 0),
            'fee' => max(0, (int)$get('custom_domain_fee', 10000)),
            'months' => max(1, min(36, (int)$get('custom_domain_months', 12))),
        ];
    }

    /** The server's address that A records must point to (E-Ride's own address resolves to it). */
    public static function serverIp(): string
    {
        return Cache::remember('custom_domains:server_ip', 3600, function () {
            $host = (string)parse_url(PartnerAddresses::mainUrl(), PHP_URL_HOST);
            $ip = gethostbyname($host);
            return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : (string)config('app.server_ip', '');
        });
    }

    // ---- names -------------------------------------------------------------------------------

    /** " https://www.MamaFons.cm/menu " → "mamafons.cm"; '' when it cannot be used. */
    public static function clean(string $value): string
    {
        $v = PartnerAddresses::cleanHost($value);
        if ($v === '' || filter_var($v, FILTER_VALIDATE_IP) || substr_count($v, '.') < 1) {
            return '';
        }
        return $v;
    }

    /** Why this domain cannot be used (a sentence), or null. */
    public static function problem(string $domain, ?int $exceptId = null): ?string
    {
        if ($domain === '') {
            return translate('Type a domain name like myshop.cm, without https:// or www.');
        }
        // The server's nginx holds names up to 46 characters (server_names_hash_bucket_size 64), www. included.
        if (strlen($domain) > self::MAX_LENGTH) {
            return translate('This domain is too long for E-Ride. Use one of up to :max characters.', ['max' => self::MAX_LENGTH]);
        }
        $base = PartnerAddresses::base();
        $main = (string)parse_url(PartnerAddresses::mainUrl(), PHP_URL_HOST);
        $ours = $domain === self::OWN_ROOT || str_ends_with($domain, '.' . self::OWN_ROOT) || $domain === $main;
        // Deeper names under the partner addresses (shop.name.eride...) are allowed: the wildcard already points here.
        $underBase = $base !== '' && str_ends_with($domain, '.' . $base) && substr_count(substr($domain, 0, -strlen($base) - 1), '.') >= 1;
        if ($ours && !$underBase) {
            return translate('This domain belongs to E-Ride. Use a domain you bought.');
        }
        if (PartnerAddress::where('custom_domain', $domain)->when($exceptId, fn($q) => $q->where('id', '!=', $exceptId))->exists()) {
            return translate('Another shop already uses this domain.');
        }
        return null;
    }

    // ---- one address's domain ----------------------------------------------------------------

    /** Whether this partner may have its own domain now: a live, E-Ride Verified Market shop, with the feature on. */
    public static function allowed(PartnerAddress $address, ?object $owner = null): bool
    {
        if (!self::settings()['on'] || $address->kind !== 'market') {
            return false;
        }
        $owner ??= PartnerAddresses::owner($address);
        return $owner instanceof MarketShop && $owner->isVerified() && $owner->isLive();
    }

    public static function paid(PartnerAddress $address): bool
    {
        return $address->domain_free || ($address->domain_paid_until && $address->domain_paid_until->isFuture())
            || self::settings()['fee'] === 0;
    }

    /** The domain works: allowed, paid, pointing here and covered by its certificate. */
    public static function active(PartnerAddress $address, ?object $owner = null): bool
    {
        return $address->custom_domain && self::allowed($address, $owner) && self::paid($address) && $address->domain_dns_ok_at
            && self::covered($address->custom_domain);
    }

    /**
     * Where it stands: none (no domain), not_allowed, pay, dns (point the domain here),
     * certificate (being set up, a few minutes), active.
     */
    public static function status(PartnerAddress $address): string
    {
        return match (true) {
            !$address->custom_domain => 'none',
            !self::allowed($address) => 'not_allowed',
            !self::paid($address) => 'pay',
            !$address->domain_dns_ok_at => 'dns',
            !self::covered($address->custom_domain) => 'certificate',
            default => 'active',
        };
    }

    /** Saves the shop's domain ('' removes it). Throws with the reason when it cannot be used. */
    public static function set(PartnerAddress $address, string $typed): PartnerAddress
    {
        $typed = trim($typed);
        if ($typed === '') {
            $old = $address->custom_domain;
            $address->update(['custom_domain' => null, 'domain_requested_at' => null, 'domain_dns_ok_at' => null, 'domain_checked_at' => null]);
            self::forget($old);
            return $address;
        }
        $domain = self::clean($typed);
        if ($problem = self::problem($domain, $address->id)) {
            throw ValidationException::withMessages(['domain' => $problem]);
        }
        if ($domain !== $address->custom_domain) {
            $old = $address->custom_domain;
            // The time paid for stays: it pays for the service, whatever the name.
            $address->update(['custom_domain' => $domain, 'domain_requested_at' => now(), 'domain_dns_ok_at' => null, 'domain_checked_at' => null]);
            self::forget($old);
            self::forget($domain);
        }
        self::checkDns($address);
        return $address->fresh();
    }

    /** Looks up the domain now: does it point to the server? Keeps when it last did. */
    public static function checkDns(PartnerAddress $address): bool
    {
        if (!$address->custom_domain) {
            return false;
        }
        $found = self::resolve($address->custom_domain);
        $ok = in_array(self::serverIp(), $found, true);
        if (!$found && $address->domain_dns_ok_at) {
            // No answer at all is a lookup that failed for a moment: a domain that worked keeps working.
            $address->update(['domain_checked_at' => now()]);
            return true;
        }
        $address->update(['domain_checked_at' => now(), 'domain_dns_ok_at' => $ok ? ($address->domain_dns_ok_at ?? now()) : null]);
        return $ok;
    }

    /** Whether www.{domain} points here too (the certificate covers it then). */
    public static function wwwPoints(string $domain): bool
    {
        return in_array(self::serverIp(), self::resolve('www.' . $domain), true);
    }

    /** @return string[] the IPv4 addresses of a name (a test can replace this). */
    public static function resolve(string $host): array
    {
        if (isset(self::$resolver)) {
            return (self::$resolver)($host);
        }
        return @gethostbynamel($host) ?: [];
    }

    /** For tests: fn(string $host): string[]. */
    public static $resolver = null;

    /** Whether the server's certificate script has set the domain up (it writes the list, like partner names). */
    public static function covered(string $domain): bool
    {
        $file = storage_path('app/custom_domains_covered.txt');
        if (!is_file($file)) {
            return false;
        }
        return in_array($domain, array_map('trim', (array)@file($file)), true);
    }

    // ---- paying ------------------------------------------------------------------------------

    /** E-Ride's Fapshi link for one period of the fee. */
    public function payLink(PartnerAddress $address, User $owner, string $back): string
    {
        $s = self::settings();
        if (!$address->custom_domain || !self::allowed($address)) {
            throw ValidationException::withMessages(['domain' => translate('Your own domain is for E-Ride Verified shops.')]);
        }
        if ($s['fee'] <= 0 || $address->domain_free) {
            throw ValidationException::withMessages(['domain' => translate('There is nothing to pay.')]);
        }
        $info = new PaymentInfo(
            hook: self::HOOK,
            currencyCode: businessConfig('currency_code')?->value ?? 'XAF',
            paymentMethod: 'fapshi',
            paymentPlatform: 'web',
            payerId: $owner->id,
            receiverId: '100',
            additionalData: [
                'business_name' => businessConfig('business_name')?->value,
                'business_logo' => dynamicStorage('storage/app/public/business') . '/' . businessConfig('header_logo')?->value,
            ],
            paymentAmount: (float)$s['fee'],
            externalRedirectLink: $back,
            attribute: self::ATTRIBUTE,
            attributeId: (string)$address->id,
        );
        $payer = new Payer(name: (string)$owner->first_name, email: (string)$owner->email, phone: $owner->phone ?? '', address: '');
        $link = $this->generate_link($payer, $info, new Receiver('receiver_name', 'example.png'));
        if (!$link) {
            throw ValidationException::withMessages(['domain' => translate('Mobile Money is not available right now. Try again later.')]);
        }
        return $link;
    }

    /** The payment hook, once E-Ride's Fapshi confirmed the money: one more period from today or from the end of the paid one. */
    public static function onGatewayPaid(PaymentRequest $paymentRequest): void
    {
        if (!(int)$paymentRequest->is_paid || $paymentRequest->attribute !== self::ATTRIBUTE) {
            return;
        }
        $s = self::settings();
        $address = PartnerAddress::find((int)$paymentRequest->attribute_id);
        if (!$address || (float)$paymentRequest->payment_amount + 0.5 < (float)$s['fee']) {
            return;
        }
        // The gateway may call the hook twice for one payment: count each payment once.
        if (!Cache::add('custom_domain_paid:' . $paymentRequest->id, 1, now()->addDays(2))) {
            return;
        }
        $from = $address->domain_paid_until && $address->domain_paid_until->isFuture() ? $address->domain_paid_until : now();
        $address->update(['domain_paid_until' => $from->copy()->addMonths($s['months'])]);
        self::forget($address->custom_domain);
    }

    // ---- the requests on a domain ------------------------------------------------------------

    /** The partner whose domain this host is (www. or not), active or not; null when none. */
    public static function match(string $host): ?PartnerAddress
    {
        $host = strtolower(rtrim($host, '.'));
        $bare = str_starts_with($host, 'www.') ? substr($host, 4) : $host;
        if ($bare === '' || !str_contains($bare, '.')) {
            return null;
        }
        $id = Cache::remember('custom_domain:' . $bare, 300, fn() => PartnerAddress::where('custom_domain', $bare)->value('id') ?? 0);
        return $id ? PartnerAddress::find($id) : null;
    }

    /** The https address of a working domain. */
    public static function url(PartnerAddress $address, string $path = '/'): string
    {
        return 'https://' . $address->custom_domain . '/' . ltrim($path, '/');
    }

    /** Every domain the server should serve now: [domain, www points here too, free address] (for the certificate script). */
    public static function forServer(): array
    {
        $out = [];
        foreach (PartnerAddress::whereNotNull('custom_domain')->orderBy('id')->get() as $address) {
            $owner = PartnerAddresses::owner($address);
            if (!$owner || !self::allowed($address, $owner) || !self::paid($address)) {
                continue;
            }
            if (!self::checkDns($address)) {
                continue;
            }
            $free = PartnerAddresses::hostOf($address);
            if ($free) {
                $out[] = [$address->custom_domain, self::wwwPoints($address->custom_domain), $free];
            }
        }
        return $out;
    }

    public static function forget(?string $domain): void
    {
        if ($domain) {
            Cache::forget('custom_domain:' . $domain);
        }
    }
}
