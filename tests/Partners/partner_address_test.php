<?php
/*
 * Partner addresses ({slug}.{base}, App\Lib\PartnerAddresses): real requests through the HTTP
 * kernel on partner hosts. Front page, sign-in only for the partner's staff, other portals and the
 * admin sent back to E-Ride, manifest and icons, names. One transaction, rolled back.
 * Run from anywhere: php tests/Partners/partner_address_test.php
 */
putenv('CACHE_DRIVER=array');
$_ENV['CACHE_DRIVER'] = $_SERVER['CACHE_DRIVER'] = 'array';
chdir(dirname(__DIR__, 2));
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['cache.default' => 'array', 'broadcasting.default' => 'null', 'session.driver' => 'array']);
$app['env'] = 'testing'; // no CSRF token needed for the sign-in posts

use App\Lib\PartnerAddresses;
use App\Models\PartnerAddress;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Modules\BusManagement\Entities\BusAgency;
use Modules\BusManagement\Entities\BusCompany;
use Modules\BusManagement\Service\AgencyService;

$pass = 0;
$fail = 0;
function check(string $what, bool $ok, $detail = null): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? 'ok   ' : 'FAIL ') . $what . (!$ok && $detail !== null ? '  [' . json_encode($detail, JSON_UNESCAPED_SLASHES) . ']' : '') . "\n";
}

/** One request through the kernel, as a fresh visitor. */
function hit(string $method, string $url, array $data = [], $as = null)
{
    global $app;
    auth()->forgetGuards();
    if ($as) {
        auth()->setUser($as);
    }
    view()->share('hostPartner', null);
    $kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
    $request = Request::create($url, $method, $data);
    $response = $kernel->handle($request);
    $kernel->terminate($request, $response);
    return $response;
}

function setBase(string $base): void
{
    updateBusinessSetting(keyName: 'partner_address_base', settingType: PartnerAddresses::TYPE, value: $base);
    Cache::flush();
    \App\Lib\BusinessSettingCache::flush();
}

DB::beginTransaction();
try {
    // A branch of a head office and an agency on its own; made here (rolled back) when the data has none.
    $agency = BusAgency::where('status', BusAgency::LIVE)->whereNotNull('company_id')->first();
    $other = BusAgency::where('status', BusAgency::LIVE)->whereNull('company_id')->when($agency, fn($q) => $q->where('id', '!=', $agency->id))->first();
    $copy = function (BusAgency $from, array $set): BusAgency {
        $new = $from->replicate();
        $new->forceFill($set + ['slug' => 'addr-test-' . Illuminate\Support\Str::lower(Illuminate\Support\Str::random(6)),
            'webhook_code' => Illuminate\Support\Str::lower(Illuminate\Support\Str::random(16)), 'google_place_id' => null, 'status' => BusAgency::LIVE])->save();
        return $new;
    };
    if (!$agency) {
        $company = BusCompany::create(['name' => 'Addr Test Company', 'slug' => 'addr-test-company-' . Illuminate\Support\Str::lower(Illuminate\Support\Str::random(5)),
            'status' => BusCompany::ACTIVE, 'webhook_code' => Illuminate\Support\Str::lower(Illuminate\Support\Str::random(16))]);
        $agency = $copy($other, ['company_id' => $company->id, 'name' => 'Addr Test Branch']);
    }
    $other ??= $copy($agency, ['company_id' => null, 'name' => 'Addr Test Solo']);
    $company = BusCompany::find($agency->company_id);
    check('local data: a branch agency, an agency on its own, a company', $agency && $other && $company);

    setBase('eride.test');
    check('base read back', PartnerAddresses::base() === 'eride.test', PartnerAddresses::base());
    $a = PartnerAddresses::for('bus', $agency);
    $c = PartnerAddresses::for('company', $company);
    $o = PartnerAddresses::for('bus', $other);
    $host = 'http://' . $a->slug . '.eride.test';
    $chost = 'http://' . $c->slug . '.eride.test';

    $svc = app(AgencyService::class);
    [, $loginA] = $svc->addStaff($agency, ['name' => 'Addr Test A', 'role' => 'manager', 'password' => 'secret-pass-1']);
    [, $loginB] = $svc->addStaff($other, ['name' => 'Addr Test B', 'role' => 'manager', 'password' => 'secret-pass-2']);

    // Host → partner
    check('fromHost: own address', PartnerAddresses::fromHost($a->slug . '.eride.test')?->id === $a->id);
    check('fromHost: unknown name = false', PartnerAddresses::fromHost('nobody-zz.eride.test') === false);
    check('fromHost: base itself and www = not a partner', PartnerAddresses::fromHost('eride.test') === null && PartnerAddresses::fromHost('www.eride.test') === null);
    check('fromHost: deeper name = not a partner', PartnerAddresses::fromHost('x.' . $a->slug . '.eride.test') === null);
    check('fromHost: other domain = not a partner', PartnerAddresses::fromHost('example.com') === null);

    $r = hit('GET', 'http://nobody-zz.eride.test/partner/bus-agency/login');
    check('unknown name goes to E-Ride', $r->getStatusCode() === 302 && str_starts_with($r->headers->get('Location'), PartnerAddresses::mainUrl()), $r->headers->get('Location'));

    $r = hit('GET', $host . '/');
    check('front page = the agency bus page', $r->getStatusCode() === 302 && $r->headers->get('Location') === $host . '/bus/a/' . $agency->slug, $r->headers->get('Location'));
    $r = hit('GET', $host . '/login?install=1');
    check('/login = the agency sign-in, query kept', $r->getStatusCode() === 302 && $r->headers->get('Location') === $host . '/partner/bus-agency/login?install=1', $r->headers->get('Location'));

    $r = hit('GET', $host . '/partner/bus-agency/login');
    $html = $r->getContent();
    check('sign-in page opens', $r->getStatusCode() === 200, $r->getStatusCode());
    check('sign-in shows the agency name', str_contains($html, e($agency->displayName())));
    check('sign-in links the manifest', str_contains($html, $host . '/app.webmanifest'));
    check('sign-in has the install button', str_contains($html, 'data-pi-install'));
    check('sign-in hides the other portals', !str_contains($html, '/partner/hotel/login') && !str_contains($html, $host . '/partner/login"'));

    $r = hit('GET', $host . '/partner/hotel/login');
    check('another portal goes to E-Ride', $r->getStatusCode() === 302 && $r->headers->get('Location') === PartnerAddresses::mainUrl() . '/partner/hotel/login', $r->headers->get('Location'));
    $r = hit('GET', $host . '/admin/auth/login');
    check('admin goes to E-Ride', $r->getStatusCode() === 302 && str_starts_with($r->headers->get('Location'), PartnerAddresses::mainUrl() . '/admin'), $r->headers->get('Location'));
    $r = hit('POST', $host . '/partner/hotel/login', ['login' => 'x', 'password' => 'y']);
    check('posting to another portal: 404', $r->getStatusCode() === 404, $r->getStatusCode());

    // The app
    $r = hit('GET', $host . '/app.webmanifest');
    $m = json_decode($r->getContent(), true);
    check('manifest: 200 and JSON', $r->getStatusCode() === 200 && is_array($m), $r->getStatusCode());
    check('manifest: the agency name', ($m['name'] ?? null) === $agency->displayName(), $m['name'] ?? null);
    check('manifest: starts at the sign-in of this address', ($m['start_url'] ?? '') === $host . '/login?source=app', $m['start_url'] ?? null);
    check('manifest: scope and standalone', ($m['scope'] ?? '') === $host . '/' && ($m['display'] ?? '') === 'standalone');
    check('manifest: 4 icons (any + maskable)', count($m['icons'] ?? []) === 4);
    check('manifest type', str_contains((string)$r->headers->get('Content-Type'), 'manifest+json'));
    foreach (['/app-icon/192.png' => 192, '/app-icon/512.png?mask=1' => 512] as $path => $size) {
        $r = hit('GET', $host . $path);
        $file = $r instanceof Symfony\Component\HttpFoundation\BinaryFileResponse ? $r->getFile()->getPathname() : null;
        $info = $file ? getimagesize($file) : null;
        check("icon $path is a {$size}px PNG", $r->getStatusCode() === 200 && $info && $info[0] === $size && $info[1] === $size && $info['mime'] === 'image/png', [$r->getStatusCode(), $info]);
    }
    $r = hit('GET', 'http://eride.test/app.webmanifest');
    check('no manifest on E-Ride itself', $r->getStatusCode() === 404, $r->getStatusCode());

    // Signing in
    $r = hit('POST', $host . '/partner/bus-agency/login', ['login' => $loginB, 'password' => 'secret-pass-2']);
    check('staff of another agency refused here', !auth()->check() && $r->getStatusCode() === 302 && !str_contains((string)$r->headers->get('Location'), 'today'), $r->headers->get('Location'));
    $r = hit('POST', $host . '/partner/bus-agency/login', ['login' => $loginA, 'password' => 'secret-pass-1']);
    check('own staff signs in', auth()->check() && str_ends_with((string)$r->headers->get('Location'), '/partner/bus-agency/today'), $r->headers->get('Location'));
    $r = hit('POST', 'http://eride.test/partner/bus-agency/login', ['login' => $loginB, 'password' => 'secret-pass-2']);
    check('E-Ride own address: any agency staff signs in as before', auth()->check(), $r->headers->get('Location'));

    // Inside the portal: the phone icon
    $userA = Modules\UserManagement\Entities\User::where('email', AgencyService::emailFor($loginA))->first();
    $r = hit('GET', 'http://eride.test/partner/bus-agency/today', [], $userA);
    check('portal on E-Ride: icon opens the own address to install', $r->getStatusCode() === 200 && str_contains($r->getContent(), 'https://' . $a->slug . '.eride.test/login?install=1'), $r->getStatusCode());
    $r = hit('GET', $host . '/partner/bus-agency/today', [], $userA);
    check('portal on own address: install button and manifest', $r->getStatusCode() === 200 && str_contains($r->getContent(), 'data-pi-install') && str_contains($r->getContent(), $host . '/app.webmanifest'), $r->getStatusCode());

    // Head office address: its own sign-in, and its branches' staff
    $r = hit('GET', $chost . '/login');
    check('company /login = head office sign-in', $r->headers->get('Location') === $chost . '/partner/bus-company/login', $r->headers->get('Location'));
    $r = hit('GET', $chost . '/');
    check('company front page = sign-in (no public page yet)', $r->headers->get('Location') === $chost . '/partner/bus-company/login', $r->headers->get('Location'));
    $r = hit('GET', $chost . '/partner/bus-company/login');
    check('company sign-in links branch sign-in', $r->getStatusCode() === 200 && str_contains($r->getContent(), $chost . '/partner/bus-agency/login'));
    $r = hit('POST', $chost . '/partner/bus-agency/login', ['login' => $loginA, 'password' => 'secret-pass-1']);
    check('branch staff signs in on the company address', auth()->check(), $r->headers->get('Location'));
    $r = hit('POST', $chost . '/partner/bus-agency/login', ['login' => $loginB, 'password' => 'secret-pass-2']);
    check('staff of an agency outside the company refused', !auth()->check(), $r->headers->get('Location'));

    // Food & Shops and hotels
    $store = Modules\StoreManagement\Entities\Store::whereNull('parent_id')->where('is_active', 1)->first();
    $hotel = Modules\HotelManagement\Entities\Hotel::first();
    if ($store) {
        $s = PartnerAddresses::for('store', $store);
        $shost = 'http://' . $s->slug . '.eride.test';
        $r = hit('GET', $shost . '/');
        $front = Modules\StoreManagement\Lib\StoreSettings::enabled() ? $shost . '/f/' . $store->slug : $shost . '/partner/login';
        check('store front page = its menu page (sign-in when ordering is off)', $r->headers->get('Location') === $front, $r->headers->get('Location'));
        $r = hit('GET', $shost . '/login');
        check('store /login = Food & Shops sign-in', $r->headers->get('Location') === $shost . '/partner/login', $r->headers->get('Location'));
        $r = hit('GET', $shost . '/partner/login');
        check('store sign-in shows the store', $r->getStatusCode() === 200 && str_contains($r->getContent(), e($store->name)), $r->getStatusCode());
        $r = hit('GET', $shost . '/partner/bus-agency/login');
        check('bus sign-in not on a store address', $r->getStatusCode() === 302, $r->getStatusCode());
        $branch = Modules\StoreManagement\Entities\Store::where('parent_id', $store->id)->first();
        if ($branch) {
            check('a branch uses its brand address', PartnerAddresses::for('store', $branch)?->id === $s->id);
        }
    }
    if ($hotel) {
        $h = PartnerAddresses::for('hotel', $hotel);
        $hhost = 'http://' . $h->slug . '.eride.test';
        $r = hit('GET', $hhost . '/');
        check('hotel front page = sign-in', $r->headers->get('Location') === $hhost . '/partner/hotel/login', $r->headers->get('Location'));
        $r = hit('GET', $hhost . '/partner/hotel/login');
        check('hotel sign-in shows the hotel', $r->getStatusCode() === 200 && str_contains($r->getContent(), e($hotel->name)), $r->getStatusCode());
        $r = hit('GET', $hhost . '/app-icon/192.png');
        check('hotel icon (initials)', $r->getStatusCode() === 200, $r->getStatusCode());
    }

    // Paths, names
    check('pathAllowed', PartnerAddresses::pathAllowed('store', 'partner/orders') && !PartnerAddresses::pathAllowed('store', 'partner/bus-agency/today')
        && PartnerAddresses::pathAllowed('company', 'partner/bus-agency/today') && !PartnerAddresses::pathAllowed('bus', 'partner/bus-company/overview')
        && !PartnerAddresses::pathAllowed('hotel', 'partner') && PartnerAddresses::pathAllowed('hotel', 'accounting/x') && !PartnerAddresses::pathAllowed('bus', 'admin'));
    check('names: reserved, too short, bad dashes refused', PartnerAddresses::slugProblem('admin') && PartnerAddresses::slugProblem('ab') && PartnerAddresses::slugProblem('-abc') && PartnerAddresses::slugProblem('a--b'));
    check('names: a name already used refused', PartnerAddresses::slugProblem($o->slug, $a->id) !== null);
    check('slugify', PartnerAddresses::slugify("Mama Fon's Kitchen") === 'mama-fons-kitchen', PartnerAddresses::slugify("Mama Fon's Kitchen"));
    $old = $a->slug;
    check('rename', PartnerAddresses::rename($a, 'addr-test-renamed') === null);
    check('old name no longer opens, new one does', PartnerAddresses::fromHost($old . '.eride.test') === false && PartnerAddresses::fromHost('addr-test-renamed.eride.test')?->id === $a->id);
    $made = PartnerAddresses::ensureAll();
    check('ensureAll: nothing missing', $made === 0, $made);
    check('one address per partner', PartnerAddress::where('kind', 'bus')->where('owner_id', $agency->id)->count() === 1);

    // Admin page
    $admin = Modules\UserManagement\Entities\User::where('user_type', 'super-admin')->first();
    if ($admin) {
        $r = hit('GET', 'http://eride.test/admin/partner-addresses', [], $admin);
        check('admin page lists the addresses', $r->getStatusCode() === 200 && str_contains($r->getContent(), 'addr-test-renamed.eride.test'), $r->getStatusCode());
        check('admin page says DNS not ready (no *.eride.test record)', str_contains($r->getContent(), '*.eride.test'));
    }

    // Off
    setBase('');
    check('off: no partner hosts', PartnerAddresses::fromHost('addr-test-renamed.eride.test') === null);
    $r = hit('GET', 'http://addr-test-renamed.eride.test/partner/bus-agency/login');
    check('off: plain E-Ride sign-in, no manifest', $r->getStatusCode() === 200 && !str_contains($r->getContent(), 'app.webmanifest'), [$r->getStatusCode(), $r->headers->get('Location')]);
    check('cleanHost', PartnerAddresses::cleanHost(' https://Eride.Example.com:443/x ') === 'eride.example.com' && PartnerAddresses::cleanHost('localhost') === '' && PartnerAddresses::cleanHost('www.a.cm') === 'a.cm');
} catch (Throwable $e) {
    check('no exception', false, $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
} finally {
    DB::rollBack();
    Cache::flush();
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
