<?php

namespace App\Http\Controllers;

use App\Lib\PartnerAddresses;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

/**
 * The partner's own app (posinnova's PwaController): on a partner's address, the manifest and the
 * icon make the phone install it under the partner's name and logo. Elsewhere: 404.
 */
class PartnerAppController extends Controller
{
    private const SIZES = [192, 512];

    public function manifest(Request $request): JsonResponse
    {
        $brand = $this->brand($request);
        $icons = [];
        foreach (self::SIZES as $size) {
            $icons[] = ['src' => url("app-icon/$size.png"), 'sizes' => "{$size}x$size", 'type' => 'image/png', 'purpose' => 'any'];
            $icons[] = ['src' => url("app-icon/$size.png?mask=1"), 'sizes' => "{$size}x$size", 'type' => 'image/png', 'purpose' => 'maskable'];
        }
        return response()->json([
            'id' => url('/') . '/',
            'name' => $brand['name'],
            'short_name' => $brand['short'],
            'description' => translate('The :name app for its staff, on E-Ride.', ['name' => $brand['name']]),
            'lang' => app()->getLocale(),
            'start_url' => url('login') . '?source=app',
            'scope' => url('/') . '/',
            'display' => 'standalone',
            'orientation' => 'any',
            'background_color' => '#f4f5f6',
            'theme_color' => $brand['color'],
            'icons' => $icons,
        ], 200, ['Content-Type' => 'application/manifest+json', 'Cache-Control' => 'public, max-age=3600'],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    public function icon(Request $request, int $size): BinaryFileResponse
    {
        abort_unless(in_array($size, self::SIZES, true), 404);
        $brand = $this->brand($request);
        $mask = $request->boolean('mask');
        $logoStamp = $brand['logo_file'] ? (string)@filemtime($brand['logo_file']) . $brand['logo_file'] : '';
        $dir = storage_path('app/partner-icons');
        $file = $dir . '/' . $brand['slug'] . "-$size-" . ($mask ? 'm' : 'a') . '-' . substr(md5($brand['color'] . $brand['initials'] . $logoStamp), 0, 10) . '.png';
        if (!is_file($file)) {
            if (!is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
            foreach (glob($dir . '/' . $brand['slug'] . "-$size-" . ($mask ? 'm' : 'a') . '-*.png') ?: [] as $old) {
                @unlink($old);
            }
            imagepng($this->draw($brand, $size, $mask), $file);
        }
        return response()->file($file, ['Content-Type' => 'image/png', 'Cache-Control' => 'public, max-age=86400']);
    }

    private function brand(Request $request): array
    {
        $brand = $request->attributes->get('partnerBrand');
        abort_unless(is_array($brand), 404);
        return $brand;
    }

    /** The logo on white, or the initials on the partner's colour. Maskable icons keep the middle 60%. */
    private function draw(array $brand, int $size, bool $mask)
    {
        $img = imagecreatetruecolor($size, $size);
        $logo = null;
        if ($brand['logo_file']) {
            try {
                $logo = @imagecreatefromstring((string)file_get_contents($brand['logo_file'])) ?: null;
            } catch (Throwable) {
                $logo = null;
            }
        }
        [$r, $g, $b] = sscanf($logo ? '#FFFFFF' : $brand['color'], '#%02x%02x%02x');
        imagefill($img, 0, 0, imagecolorallocate($img, $r, $g, $b));
        $box = (int)round($size * ($mask ? 0.6 : 0.82));
        if ($logo) {
            $w = imagesx($logo);
            $h = imagesy($logo);
            $scale = min($box / $w, $box / $h);
            $dw = max(1, (int)round($w * $scale));
            $dh = max(1, (int)round($h * $scale));
            imagecopyresampled($img, $logo, intdiv($size - $dw, 2), intdiv($size - $dh, 2), 0, 0, $dw, $dh, $w, $h);
            imagedestroy($logo);
            return $img;
        }
        [$r, $g, $b] = sscanf($brand['ink'], '#%02x%02x%02x');
        $ink = imagecolorallocate($img, $r, $g, $b);
        $font = resource_path('fonts/DejaVuSans-Bold.ttf');
        $text = $brand['initials'];
        if (function_exists('imagettftext') && is_file($font)) {
            $pt = $size * ($mask ? 0.26 : 0.36);
            $bb = imagettfbbox($pt, 0, $font, $text);
            $tw = $bb[2] - $bb[0];
            $th = $bb[1] - $bb[7];
            imagettftext($img, $pt, 0, (int)(($size - $tw) / 2 - $bb[0]), (int)(($size + $th) / 2 - $bb[1]), $ink, $font, $text);
        } else {
            imagestring($img, 5, intdiv($size, 2) - 9, intdiv($size, 2) - 8, $text, $ink);
        }
        return $img;
    }
}
