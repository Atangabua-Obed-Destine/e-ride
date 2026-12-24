<?php
/*
 * Papers of people (ID pictures, licences, papers of a car, face checks, extra sign-up files) are on
 * a disk no web address reaches. They open only through a signed address that ends after two hours,
 * given to the person and to staff. Rolled back; files go to temporary folders.
 *   php tests/Security/private_papers_test.php
 */
require __DIR__ . '/../Support/boot.php';

use App\Lib\PrivateFiles;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

run(function () {
    Storage::fake('papers');
    Storage::fake('public');
    app()->bind(\Illuminate\Routing\Middleware\ThrottleRequests::class, fn() => new class { public function handle($r, $n, ...$x) { return $n($r); } });
    testZone('Bamenda', 5.96, 10.155, 14);
    $driver = driverAt('Fon', 5.961, 10.151);
    $rider = person('Ngwe');
    $boss = person('Boss', 'super-admin');

    // What each upload does.
    foreach (PrivateFiles::FOLDERS as $folder) {
        $name = fileUploader($folder . '/', APPLICATION_IMAGE_FORMAT, UploadedFile::fake()->image('id.png', 60, 40));
        check("a picture in $folder goes to the private disk", Storage::disk('papers')->exists("$folder/$name") && !Storage::disk('public')->exists("$folder/$name"), $name);
    }
    $pdf = fileUploader('driver/document/', 'pdf', UploadedFile::fake()->create('licence.pdf', 20, 'application/pdf'));
    check('a PDF too', Storage::disk('papers')->exists("driver/document/$pdf"));
    $photo = fileUploader('driver/profile/', APPLICATION_IMAGE_FORMAT, UploadedFile::fake()->image('me.png', 60, 40));
    check('a profile photo stays where the apps show it', Storage::disk('public')->exists("driver/profile/$photo"));
    check('names cannot be guessed', preg_match('/^\d{4}-\d\d-\d\d-[a-z0-9]{24}\.pdf$/', $pdf) === 1, $pdf);

    $id = fileUploader('driver/identity/', APPLICATION_IMAGE_FORMAT, UploadedFile::fake()->image('id.png', 60, 40));
    $car = fileUploader('vehicle/document/', 'pdf', UploadedFile::fake()->create('car.pdf', 20, 'application/pdf'));
    $riderId = fileUploader('customer/identity/', APPLICATION_IMAGE_FORMAT, UploadedFile::fake()->image('id.png', 60, 40));
    DB::table('users')->where('id', $driver->id)->update(['identification_image' => json_encode([$id]), 'other_documents' => json_encode([$pdf])]);
    DB::table('vehicles')->where('driver_id', $driver->id)->update(['documents' => json_encode([$car])]);
    DB::table('users')->where('id', $rider->id)->update(['identification_image' => json_encode([$riderId])]);

    $open = fn(string $url) => admin('GET', $url);
    [$code] = $open('/papers/driver/identity/' . $id);
    check('without a signature: refused', $code === 403, $code);
    $good = PrivateFiles::url('driver/identity', $id);
    [$code, , $answer] = $open($good);
    check('with the signed address it opens', $code === 200, $code);
    check('and is not kept by a cache', str_contains((string)$answer->headers->get('Cache-Control'), 'no-store'));
    check('one paper\'s address does not open another', $open(str_replace($id, $riderId, $good))[0] === 403);
    check('a missing paper: not found', $open(PrivateFiles::url('driver/identity', 'none.png'))[0] === 404);
    check('a signed address outside the private folders: not found', $open(PrivateFiles::url('driver/profile', $photo))[0] === 404);
    check('nor above them', $open(PrivateFiles::url('driver/identity', '../../../../.env'))[0] !== 200);
    \Illuminate\Support\Carbon::setTestNow(now()->addMinutes(121));
    check('two hours later it is closed', $open($good)[0] === 403);
    \Illuminate\Support\Carbon::setTestNow();

    // The apps: names as before, and addresses that open.
    [$code, $b] = api('GET', '/api/driver/info', [], $driver->fresh());
    $links = [$b['data']['identification_image_links'][0] ?? '', $b['data']['other_document_links'][0] ?? '', $b['data']['vehicle']['document_links'][0] ?? ''];
    check('the driver gets the addresses of their own papers', $code === 200 && ($b['data']['identification_image'] ?? null) === [$id] && count(array_filter($links)) === 3, [$code, $links]);
    foreach ($links as $i => $link) {
        check('and it opens (' . ['ID', 'document', 'car'][$i] . ')', $link && $open($link)[0] === 200, $link);
    }
    [, $b] = api('GET', '/api/customer/info', [], $rider->fresh());
    check('the customer too', $open($b['data']['identification_image_links'][0] ?? '/x')[0] === 200, $b['data']['identification_image_links'] ?? null);
    foreach (['customer', 'driver'] as $side) {
        [, $b] = api('GET', "/api/$side/configuration");
        check("the open configuration of the $side app says nothing about where papers are", ($b['image_base_url']['identity_image'] ?? null) === '' && ($b['image_base_url']['documents'] ?? null) === '', $b['image_base_url'] ?? $b);
    }

    // Staff pages carry signed links only, and they open.
    foreach (["/admin/driver/show/{$driver->id}" => 1, "/admin/driver/show/{$driver->id}?tab=vehicle" => 1, "/admin/driver/edit/{$driver->id}" => 1, "/admin/customer/edit/{$rider->id}" => 1] as $page => $n) {
        [$code, $html, $answer] = admin('GET', $page, [], $boss);
        $code !== 200 && $code = [$code, $answer->headers->get('Location')];
        preg_match_all('~https?://[^"\'\s]+/papers/[^"\'\s]+~', $html, $m);
        $all = array_map(fn($u) => html_entity_decode($u), $m[0]);
        check("$page shows papers by signed links (" . count($all) . ')', $code === 200 && count($all) >= $n && collect($all)->every(fn($u) => $open($u)[0] === 200), [$code, array_slice($all, 0, 2)]);
        check('and none by an open one', !preg_match('~storage/(app/public/)?(driver|customer|employee)/(identity|document)|vehicle/document/20~', preg_replace('~papers/\S+~', '', $html)));
    }

    // No page may link to a private folder directly again.
    $bad = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator('Modules', FilesystemIterator::SKIP_DOTS)) as $f) {
        if ($f->getExtension() === 'php' && preg_match('~dynamicStorage\([^)]*(' . implode('|', PrivateFiles::FOLDERS) . ')|app/public/(' . implode('|', PrivateFiles::FOLDERS) . ')~', file_get_contents($f->getPathname()))) {
            $bad[] = $f->getPathname();
        }
    }
    check('no code makes an open address of a private folder', $bad === [], $bad);

    // Old files move, and a second run is harmless.
    Storage::disk('public')->put('driver/identity/old.png', 'x1');
    Storage::disk('public')->put('driver/face-verification/verified/old.jpeg', 'x2');
    check('old papers move to the private disk', PrivateFiles::moveOld() === 2 && Storage::disk('papers')->get('driver/identity/old.png') === 'x1' && Storage::disk('papers')->get('driver/face-verification/verified/old.jpeg') === 'x2'
        && !Storage::disk('public')->exists('driver/identity/old.png') && Storage::disk('public')->exists("driver/profile/$photo"));
    check('once', PrivateFiles::moveOld() === 0);
    fileRemover('driver/identity/', 'old.png');
    check('and are deleted there', !Storage::disk('papers')->exists('driver/identity/old.png'));
});
