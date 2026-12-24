<?php

namespace Modules\VehicleManagement\Transformers;

use Illuminate\Http\Resources\Json\JsonResource;
use Modules\UserManagement\Transformers\DriverResource;

class VehicleResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @param  \Illuminate\Http\Request
     * @return array
     */
    public function toArray($request)
    {
        // The papers of the car are for its driver and E-Ride's staff, not for the customer of a trip.
        $papers = \Modules\UserManagement\Lib\PersonCard::mayReadAll($this->driver_id);
        return [
            'brand' => VehicleBrandResource::make($this->whenLoaded('brand')),
            'model' => VehicleModelResource::make($this->whenLoaded('model')),
            'category' => VehicleCategoryResource::make($this->whenLoaded('category')),
            'licence_plate_number' => $this->licence_plate_number,
            // The car as the customer sees it once the driver accepts.
            'color' => $this->color,
            'photos' => \Modules\VehicleManagement\Http\Controllers\Web\Admin\VehicleLooksController::urls($this->photos),
            'licence_expire_date' => $papers ? $this->licence_expire_date : null,
            'vin_number' => $papers ? $this->vin_number : null,
            'transmission' => $this->transmission,
            'parcel_weight_capacity' => $this->parcel_weight_capacity,
            'fuel_type' => $this->fuel_type,
            'ownership' => $this->ownership,
            'driver' => (new DriverResource($this->whenLoaded('driver'))),
            'documents' => $papers ? $this->documents : [],
            'document_links' => $papers ? \App\Lib\PrivateFiles::urls('vehicle/document', $this->documents) : [],
            'is_active' => $this->is_active,
            'vehicle_request_status' => $this->vehicle_request_status,
            'deny_note' => $papers ? $this->deny_note : null,
            'created_at' => $this->created_at,

        ];
    }
}
