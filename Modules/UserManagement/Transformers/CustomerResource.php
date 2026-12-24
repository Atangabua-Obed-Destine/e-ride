<?php

namespace Modules\UserManagement\Transformers;

use App\Lib\PrivateFiles;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\UserManagement\Lib\Consents;
use Modules\UserManagement\Lib\PersonCard;
use Modules\PromotionManagement\Service\AppliedCouponService;
use Modules\PromotionManagement\Transformers\AppliedCouponResource;

class CustomerResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @param  Request $request
     * @return array
     */
    public function toArray($request)
    {
        $answer = [
            'id' => $this->id,
            'first_name' => $this?->first_name,
            'last_name' => $this?->last_name,
            'level' => CustomerLevelResource::make($this->whenLoaded('level')),
            'email' => $this->email,
            'phone' => $this->phone,
            'identification_number' => $this->identification_number,
            'identification_type' => $this->identification_type,
            'identification_image' => $this->identification_image,
            'other_documents' => $this->other_documents,
            'identification_image_links' => PersonCard::mayReadAll($this->id) ? PrivateFiles::urls('customer/identity', $this->identification_image) : [],
            'other_document_links' => PersonCard::mayReadAll($this->id) ? PrivateFiles::urls('customer/document', $this->other_documents) : [],
            'date_of_birth' => $this->date_of_birth,
            'profile_image' => $this->profile_image,
            'phone_verified_at' => $this->phone_verified_at,
            'email_verified_at' => $this->email_verified_at,
            'user_type' => $this->user_type,
            'remember_token' => $this->remember_token,
            'is_active' => (int) $this->is_active,
            'loyalty_points' => $this->loyalty_points,
            'last_location' => $this->whenLoaded('lastLocations'),
            'is_profile_verified' => (bool) $this->is_phone_verified,
            'wallet' => UserAccountResource::make($this->whenLoaded('userAccount')),
            'user_rating' => round($this->received_reviews_avg_rating, 1),
            'total_ride_count' => $this->customer_trips_count,
            'completion_percent' => $this->completion_percent,
            'coupon' => AppliedCouponResource::make($this->appliedCoupon),
            'additional_data' => $this->whenLoaded('additionalInfo', fn () => $this->additionalInfo
                ? new AdditionalDataResource($this->additionalInfo, CUSTOMER)
                : []),
            'logged_in_via' => $this->logged_in_via,
        ];
        return PersonCard::mayReadAll($this->id) ? $answer + ['ask_terms' => Consents::stillToAsk($this->id), 'offers_ok' => $this->offers_ok === null ? null : (bool)$this->offers_ok] : PersonCard::hide($answer, ['email', 'identification_number', 'identification_type', 'date_of_birth', 'remember_token',
            'phone_verified_at', 'email_verified_at', 'loyalty_points', 'wallet', 'coupon', 'logged_in_via'], ['identification_image', 'other_documents', 'additional_data']);

    }
}
