<?php

namespace Modules\AdminModule\Http\Controllers\Web\Admin;

use App\Http\Controllers\Controller;
use App\Lib\PartnerAddresses;
use App\Models\PartnerAddress;
use Brian2694\Toastr\Facades\Toastr;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Modules\BusManagement\Entities\BusAgency;
use Modules\BusManagement\Entities\BusCompany;
use Modules\HotelManagement\Entities\Hotel;
use Modules\StoreManagement\Entities\Store;

/**
 * Admin > Partner addresses: every partner's own address ({slug}.{base}, App\Lib\PartnerAddresses),
 * the base itself (empty = off) and whether its DNS record is there.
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
