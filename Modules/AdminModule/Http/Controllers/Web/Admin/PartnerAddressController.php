<?php

namespace Modules\AdminModule\Http\Controllers\Web\Admin;

use App\Http\Controllers\Controller;
use App\Lib\CustomDomains;
use App\Lib\PartnerAddresses;
use App\Models\PartnerAddress;
use Brian2694\Toastr\Facades\Toastr;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Modules\BusManagement\Entities\BusAgency;
use Modules\BusManagement\Entities\BusCompany;
use Modules\HotelManagement\Entities\Hotel;
use Modules\StoreManagement\Entities\Store;

/**
 * Admin > Partner addresses: every partner's own address ({slug}.{base}, App\Lib\PartnerAddresses),
 * the base itself (empty = off) and whether its DNS record is there; and Market shops' own domains
 * (App\Lib\CustomDomains): on or off, the fee and what it pays for, every domain and where it stands.
 */
class PartnerAddressController extends Controller
{
    public function index(Request $request): View
    {
        PartnerAddresses::ensureAll();
        $kind = in_array($request->query('kind'), PartnerAddresses::KINDS, true) ? $request->query('kind') : null;
        $q = trim((string)$request->query('q'));
        $names = $this->names();
        $rows = PartnerAddress::when($kind, fn($w) => $w->where('kind', $kind))->orderBy('slug')->get()
            ->map(fn(PartnerAddress $a) => ['address' => $a, 'name' => $names[$a->kind][$a->owner_id] ?? null])
            ->filter(fn($r) => $r['name'] !== null)
            ->filter(fn($r) => $q === '' || Str::contains(Str::lower($r['name'] . ' ' . $r['address']->slug), Str::lower($q)))
            ->values();
        $base = PartnerAddresses::base();
        return view('adminmodule::partner-addresses', [
            'base' => $base,
            'dns' => $base !== '' ? $this->dns($base) : null,
            'rows' => $rows,
            'kind' => $kind,
            'q' => $q,
            'counts' => PartnerAddress::selectRaw('kind, count(*) n')->groupBy('kind')->pluck('n', 'kind'),
            'domains' => CustomDomains::settings(),
            'serverIp' => CustomDomains::serverIp(),
            'domainRows' => PartnerAddress::whereNotNull('custom_domain')->orderBy('custom_domain')->get()
                ->map(fn(PartnerAddress $a) => ['address' => $a, 'name' => $names[$a->kind][$a->owner_id] ?? '?', 'status' => CustomDomains::status($a)]),
            'marketShops' => collect($names['market'])->sort()->all(),
        ]);
    }

    public function save(Request $request): RedirectResponse
    {
        $raw = (string)$request->input('base', '');
        $base = PartnerAddresses::cleanHost($raw);
        if (trim($raw) !== '' && $base === '') {
            return back()->withErrors(['base' => translate('Write a domain name, like eride.innovakickstarter.com.')])->withInput();
        }
        updateBusinessSetting(keyName: 'partner_address_base', settingType: PartnerAddresses::TYPE, value: $base);
        Cache::forget(CACHE_BUSINESS_SETTINGS);
        Toastr::success($base === '' ? translate('Partner addresses are off.') : translate('Partner addresses saved.'));
        return back();
    }

    public function rename(Request $request, PartnerAddress $address): RedirectResponse
    {
        $request->validate(['slug' => 'required|string|max:40']);
        if ($problem = PartnerAddresses::rename($address, (string)$request->input('slug'))) {
            return back()->withErrors(['slug' => $problem]);
        }
        Toastr::success(translate('Address changed. The old one no longer opens.'));
        return back();
    }

    /** Own domains: on or off, the fee (0 = free) and the months one payment covers. */
    public function saveDomains(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'fee' => 'required|integer|min:0|max:10000000',
            'months' => 'required|integer|min:1|max:36',
        ]);
        updateBusinessSetting(keyName: 'custom_domain_status', settingType: CustomDomains::TYPE, value: $request->boolean('on') ? 1 : 0);
        updateBusinessSetting(keyName: 'custom_domain_fee', settingType: CustomDomains::TYPE, value: (int)$data['fee']);
        updateBusinessSetting(keyName: 'custom_domain_months', settingType: CustomDomains::TYPE, value: (int)$data['months']);
        Cache::forget(CACHE_BUSINESS_SETTINGS);
        Toastr::success(translate('Own domain settings saved.'));
        return back();
    }

    /** Gives a Market shop a domain (for a shop the team helps), or changes the one it has. */
    public function setDomain(Request $request): RedirectResponse
    {
        $request->validate(['shop' => 'required|string', 'domain' => 'required|string|max:190']);
        $shop = \Modules\MarketManagement\Entities\MarketShop::find($request->input('shop'));
        $address = $shop ? PartnerAddresses::for('market', $shop) : null;
        if (!$address) {
            return back()->withErrors(['domain' => translate('This shop has no website address (private seller, or not live).')])->withInput();
        }
        try {
            CustomDomains::set($address, (string)$request->input('domain'));
        } catch (ValidationException $e) {
            return back()->withErrors($e->errors())->withInput();
        }
        Toastr::success(translate('Domain saved.'));
        return back();
    }

    /** One domain: give it free or stop, check its DNS now, or remove it. */
    public function domain(Request $request, PartnerAddress $address): RedirectResponse
    {
        $action = (string)$request->input('action');
        if (!$address->custom_domain) {
            return back();
        }
        switch ($action) {
            case 'free':
                $address->update(['domain_free' => true]);
                Toastr::success(translate('This shop has its own domain without paying.'));
                break;
            case 'unfree':
                $address->update(['domain_free' => false]);
                Toastr::success(translate('This shop pays for its own domain again.'));
                break;
            case 'check':
                CustomDomains::checkDns($address)
                    ? Toastr::success(translate('The domain points to this server.'))
                    : Toastr::warning(translate('The domain does not point to this server yet.'));
                break;
            case 'remove':
                CustomDomains::set($address, '');
                Toastr::success(translate('Domain removed. The shop keeps its free address.'));
                break;
        }
        CustomDomains::forget($address->custom_domain);
        return back();
    }

    /** kind → owner id → name shown. */
    private function names(): array
    {
        return [
            'store' => Store::whereNull('parent_id')->pluck('name', 'id')->all(),
            'bus' => BusAgency::with('company')->where('status', '!=', BusAgency::CHECKING)->get()->mapWithKeys(fn($a) => [$a->id => $a->displayName()])->all(),
            'company' => BusCompany::pluck('name', 'id')->all(),
            'hotel' => Hotel::pluck('name', 'id')->all(),
            'market' => \Modules\MarketManagement\Entities\MarketShop::pluck('name', 'id')->all(),
        ];
    }

    /** Whether any name under the base reaches this server (the *.base record). */
    private function dns(string $base): array
    {
        $server = gethostbyname((string)parse_url(PartnerAddresses::mainUrl(), PHP_URL_HOST));
        $probe = 'check-' . Str::lower(Str::random(6)) . '.' . $base;
        $found = @gethostbynamel($probe) ?: [];
        return ['ok' => in_array($server, $found, true), 'server' => $server, 'found' => $found];
    }
}
