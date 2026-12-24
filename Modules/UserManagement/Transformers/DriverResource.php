<?php

namespace Modules\UserManagement\Transformers;

use App\Lib\PrivateFiles;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\DB;
use Modules\UserManagement\Lib\Consents;
use Modules\UserManagement\Lib\PersonCard;
use Modules\VehicleManagement\Transformers\VehicleResource;

class DriverResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @param Request $request
     * @return array
     */
    public function toArray($request)
    {
        $mine = PersonCard::mayReadAll($this->id);
        // Added up by the database, and only for the driver's own page: this read every trip of the
        // driver, one by one, each time a customer looked at theirs.
        $sums = $mine ? DB::table('trip_requests as t')->leftJoin('trip_request_fees as f', 'f.trip_request_id', '=', 't.id')
            ->where('t.driver_id', $this->id)->where('t.payment_status', PAID)->whereNull('t.deleted_at')
            ->selectRaw('SUM(t.tips) tips, SUM(t.paid_fare) fares, SUM(f.admin_commission) commission')->first() : null;
        $moved = fn(string $attribute, string $column, ?string $account = null) => $mine ? (float)DB::table('transactions')->where('user_id', $this->id)
            ->where('attribute', $attribute)->when($account, fn($q) => $q->where('account', $account))->sum($column) : 0;
        $tips = (float)($sums->tips ?? 0);
        $totalEarning = (float)($sums->fares ?? 0);
        $totalCommission = (float)($sums->commission ?? 0);
        $paidAmount = $moved('admin_cash_collect', 'debit', 'payable_balance');
        $levelUpRewardAmount = $moved('level_reward', 'credit');
        $answer = [
            'id' => $this->id,
            'first_name' => $this?->first_name,
            'last_name' => $this?->last_name,
            'level' => DriverLevelResource::make($this->whenLoaded('level')),
            'vehicle' => VehicleResource::make($this->whenLoaded('vehicle')),
            'email' => $this->email,
            'phone' => $this->phone,
            'gender' => $this->gender,
            'identification_number' => $this->identification_number,
            'identification_type' => $this->identification_type,
            'identification_image' => $this->identification_image,
            'old_identification_image' => $this->old_identification_image,
            'other_documents' => $this->other_documents,
            // Private papers open only through these addresses, for two hours (App\Lib\PrivateFiles).
            'identification_image_links' => $mine ? PrivateFiles::urls('driver/identity', $this->identification_image) : [],
            'old_identification_image_links' => $mine ? PrivateFiles::urls('driver/identity', $this->old_identification_image) : [],
            'other_document_links' => $mine ? PrivateFiles::urls('driver/document', $this->other_documents) : [],
            'date_of_birth' => $this->date_of_birth,
            'profile_image' => $this->profile_image,
            'phone_verified_at' => $this->phone_verified_at,
            'email_verified_at' => $this->email_verified_at,
            'user_type' => $this->user_type,
            'remember_token' => $this->remember_token,
            'is_active' => (int) $this->is_active,
            'is_online' => $this->is_online,
            'details' => $this->whenLoaded('driverDetails'),
            'time_track' => TimeTrackResource::make($this->whenLoaded('latestTrack')),
            'last_location' => $this->whenLoaded('lastLocations'),
            'loyalty_points' => $this->loyalty_points,
            'wallet' => UserAccountResource::make($this->whenLoaded('userAccount')),
            'rating' => round($this->received_reviews_avg_rating, 1),
            'total_review' => (int)($this->received_reviews_count),
            'trip_income' => ($totalEarning - $totalCommission - $tips),
            'total_commission' => $totalCommission,
            'total_earning' => $totalEarning,
            'total_tips' => $tips,
            'paid_amount' => $paidAmount,
            'level_up_reward_amount' => $levelUpRewardAmount,
            'is_verified' => (int) ($this->driverDetails?->is_verified ?? 0),
            'is_paused' => (int) ($this->driverDetails?->isCurrentlyPaused() ?? 0),
            'pause_reason' => $this->driverDetails?->pause_reason ?? null,
            'pause_duration' => $this->driverDetails?->pause_duration ?? null,
            'paused_until' => $this->driverDetails?->paused_until ?? null,
            'trigger_verification_at' => $this->driverDetails?->trigger_verification_at ?? null,
            'need_verification' => (bool) $this->driverIdentityVerification,
            'additional_data' => $this->whenLoaded('additionalInfo', fn () => $this->additionalInfo
                ? new AdditionalDataResource($this->additionalInfo, DRIVER)
                : []),
            'logged_in_via' => $this->logged_in_via,
            'availability_schedule' => $this->when(isset($this->availability_schedule), fn () => $this->availability_schedule),
        ];
        return $mine ? $answer + ['ask_terms' => Consents::stillToAsk($this->id), 'offers_ok' => $this->offers_ok === null ? null : (bool)$this->offers_ok] : PersonCard::hide($answer, ['email', 'identification_number', 'identification_type', 'date_of_birth', 'remember_token', 'phone_verified_at', 'email_verified_at',
            'details', 'time_track', 'loyalty_points', 'wallet', 'pause_reason', 'pause_duration', 'paused_until', 'trigger_verification_at', 'logged_in_via', 'availability_schedule'],
            ['identification_image', 'old_identification_image', 'other_documents', 'additional_data']);
    }
}
