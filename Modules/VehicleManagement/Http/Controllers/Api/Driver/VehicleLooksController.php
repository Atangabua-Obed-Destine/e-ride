<?php

namespace Modules\VehicleManagement\Http\Controllers\Api\Driver;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Validator;
use Modules\VehicleManagement\Entities\Vehicle;
use Modules\VehicleManagement\Http\Controllers\Web\Admin\VehicleLooksController as Looks;

/**
 * The driver sets their own car's colour and photos (what customers see once the
 * driver accepts). GET shows them; POST saves: color, photos[] (new files) and
 * remove[] (names of photos to take away).
 */
class VehicleLooksController extends Controller
{
    public function show(): JsonResponse
    {
        $vehicle = $this->vehicle();
        if (!$vehicle) {
            return response()->json(responseFormatter(DEFAULT_404), 403);
        }
        return response()->json(responseFormatter(DEFAULT_200, $this->present($vehicle)));
    }

    public function update(Request $request): JsonResponse
    {
        $vehicle = $this->vehicle();
        if (!$vehicle) {
            return response()->json(responseFormatter(DEFAULT_404), 403);
        }
        $validator = Validator::make($request->all(), Looks::rules());
        if ($validator->fails()) {
            return response()->json(responseFormatter(DEFAULT_400, errors: errorProcessor($validator)), 403);
        }
        $data = $validator->validated();
        Looks::apply($vehicle, $data['color'] ?? null, (array)$request->file('photos', []), (array)($data['remove'] ?? []));
        return response()->json(responseFormatter(DEFAULT_UPDATE_200, $this->present($vehicle->fresh())));
    }

    private function vehicle(): ?Vehicle
    {
        return Vehicle::where('driver_id', auth('api')->id())->latest()->first();
    }

    private function present(Vehicle $vehicle): array
    {
        $names = array_values(array_filter((array)$vehicle->photos));
        $urls = Looks::urls($names);
        return [
            'color' => $vehicle->color,
            'max_photos' => Looks::MAX_PHOTOS,
            'photos' => array_map(fn($name, $url) => ['name' => $name, 'url' => $url], $names, $urls),
        ];
    }
}
