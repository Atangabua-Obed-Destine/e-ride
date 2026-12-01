<?php

namespace Modules\VehicleManagement\Http\Controllers\Web\Admin;

use App\Http\Controllers\Controller;
use Brian2694\Toastr\Facades\Toastr;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Modules\VehicleManagement\Entities\Vehicle;

/**
 * The driver's own car as customers see it once the driver accepts: its colour and up to
 * 4 photos. Set on the admin vehicle page for now (the driver app uploads later).
 */
class VehicleLooksController extends Controller
{
    public const DIR = 'vehicle/photos/';
    public const MAX_PHOTOS = 4;

    public function update(Request $request, string $id): RedirectResponse
    {
        $this->authorize('vehicle_edit');
        $vehicle = Vehicle::findOrFail($id);
        $data = $request->validate([
            'color' => 'nullable|string|max:40',
            'photos' => 'nullable|array|max:' . self::MAX_PHOTOS,
            'photos.*' => 'image|mimes:jpg,jpeg,png,webp|max:5120',
            'remove' => 'nullable|array',
            'remove.*' => 'string',
        ]);
        $photos = array_values(array_filter((array)$vehicle->photos));
        foreach ((array)($data['remove'] ?? []) as $name) {
            if (in_array($name, $photos, true)) {
                fileRemover(self::DIR, $name);
                $photos = array_values(array_diff($photos, [$name]));
            }
        }
        foreach ((array)$request->file('photos', []) as $file) {
            if (count($photos) >= self::MAX_PHOTOS) {
                break;
            }
            $name = fileUploader(self::DIR, 'webp', $file);
            if ($name) {
                $photos[] = $name;
            }
        }
        $vehicle->color = trim((string)($data['color'] ?? '')) ?: null;
        $vehicle->photos = $photos ?: null;
        $vehicle->save();
        Toastr::success(translate('The car was saved.'));
        return back();
    }

    /** Full URLs of a vehicle's photos. */
    public static function urls(?array $photos): array
    {
        $base = dynamicStorage('storage/app/public/' . self::DIR);
        return array_values(array_map(fn($name) => rtrim($base, '/') . '/' . $name, array_filter((array)$photos)));
    }
}
