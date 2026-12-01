<?php

namespace Modules\VehicleManagement\Http\Controllers\Web\Admin;

use App\Http\Controllers\Controller;
use Brian2694\Toastr\Facades\Toastr;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Modules\VehicleManagement\Entities\Vehicle;

/**
 * The driver's own car as customers see it once the driver accepts: its colour and up to
 * 4 photos. Set on the admin vehicle page, or by the driver in the driver app
 * (Api\Driver\VehicleLooksController), both through apply().
 */
class VehicleLooksController extends Controller
{
    public const DIR = 'vehicle/photos/';
    public const MAX_PHOTOS = 4;

    /** The validation rules, shared with the driver app endpoint. */
    public static function rules(): array
    {
        return [
            'color' => 'nullable|string|max:40',
            'photos' => 'nullable|array|max:' . self::MAX_PHOTOS,
            'photos.*' => 'image|mimes:jpg,jpeg,png,webp|max:5120',
            'remove' => 'nullable|array',
            'remove.*' => 'string',
        ];
    }

    public function update(Request $request, string $id): RedirectResponse
    {
        $this->authorize('vehicle_edit');
        $vehicle = Vehicle::findOrFail($id);
        $data = $request->validate(self::rules());
        self::apply($vehicle, $data['color'] ?? null, (array)$request->file('photos', []), (array)($data['remove'] ?? []));
        Toastr::success(translate('The car was saved.'));
        return back();
    }

    /** Removes the named photos, adds the new ones (up to MAX_PHOTOS in all) and sets the colour. */
    public static function apply(Vehicle $vehicle, ?string $color, array $files, array $remove): Vehicle
    {
        $photos = array_values(array_filter((array)$vehicle->photos));
        foreach ($remove as $name) {
            if (in_array($name, $photos, true)) {
                fileRemover(self::DIR, $name);
                $photos = array_values(array_diff($photos, [$name]));
            }
        }
        foreach ($files as $file) {
            if (count($photos) >= self::MAX_PHOTOS) {
                break;
            }
            $name = fileUploader(self::DIR, 'webp', $file);
            if ($name) {
                $photos[] = $name;
            }
        }
        $vehicle->color = trim((string)$color) ?: null;
        $vehicle->photos = $photos ?: null;
        $vehicle->save();
        return $vehicle;
    }

    /** Full URLs of a vehicle's photos. */
    public static function urls(?array $photos): array
    {
        $base = dynamicStorage('storage/app/public/' . self::DIR);
        return array_values(array_map(fn($name) => rtrim($base, '/') . '/' . $name, array_filter((array)$photos)));
    }
}
