<?php

namespace Modules\PromotionManagement\Repository\Eloquent;

use App\Repository\Eloquent\BaseRepository;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Modules\PromotionManagement\Entities\AppliedCoupon;
use Modules\PromotionManagement\Entities\CouponSetup;
use Modules\PromotionManagement\Entities\DiscountSetup;
use Modules\PromotionManagement\Repository\AppliedCouponRepositoryInterface;
use Modules\PromotionManagement\Repository\CouponSetupRepositoryInterface;
use Modules\PromotionManagement\Repository\DiscountSetupRepositoryInterface;
use Modules\UserManagement\Entities\User;

class DiscountSetupRepository extends BaseRepository implements DiscountSetupRepositoryInterface
{
    public function __construct(DiscountSetup $model)
    {
        parent::__construct($model);
    }

    public function getUserDiscountList(array $data, $limit = null, $offset = null)
    {
        $query = $this->model
            ->withCount(['trips as used_count' => function ($query) use ($data) {
                $query->where('customer_id', $data['user_id']);
            }])
            ->where(fn($query) => $query->where('customer_discount_type', ALL)
                ->orWhereHas('customers', function ($query1) use ($data) {
                    $query1->where('id', $data['user_id']);
                }))
            ->where(fn($query) => $query->where('customer_level_discount_type', ALL)
                ->orWhereHas('customerLevels', function ($query1) use ($data) {
                    $query1->where('id', $data['level_id']);
                }))
            // Not one that only works in another city.
            ->when($data['zone_id'] ?? null, fn($query, $zone) => $query->where(fn($q) => $q->where('zone_discount_type', ALL)->orWhereHas('zones', fn($z) => $z->where('zones.id', $zone))))
            ->where('is_active', $data['is_active'])
            ->whereDate('start_date', '<=', $data['date'])
            ->whereDate('end_date', '>=', $data['date']);

        if ($limit) {
            $paginated = $query->paginate(perPage: $limit, page: $offset);

            $filtered = $paginated->getCollection()->filter(function ($item) {
                return $item->used_count < $item->limit_per_user;
            })->values();

            $paginated->setCollection($filtered);
            return $paginated;
        }

        return $query->get()->filter(function ($item) {
            return $item->used_count < $item->limit_per_user;
        })->values();
    }

    public function getUserTripApplicableDiscountList($tripType, $vehicleCategoryId, array $data, $limit = null, $offset = null)
    {
        $model = $this->model
            ->where(fn($query) => $query->where('customer_discount_type', ALL)
                ->orWhereHas('customers', function ($query1) use ($data) {
                    $query1->where('id', $data['user_id']);
                }))
            ->where(fn($query) => $query->where('customer_level_discount_type', ALL)
                ->orWhereHas('customerLevels', function ($query1) use ($data) {
                    $query1->where('id', $data['level_id']);
                }))
            ->where(fn($query) => $query->where('zone_discount_type', ALL)
                ->orWhereHas('zones', function ($query1) use ($data) {
                    $query1->where('id', $data['zone_id']);
                }))
            ->where(function ($query) use ($tripType, $vehicleCategoryId) {
                $query->whereRaw("JSON_CONTAINS(module_discount_type, '\"all\"')")
                    ->orWhereRaw("JSON_CONTAINS(module_discount_type, '\"$tripType\"')");

                if ($tripType != 'parcel' && $vehicleCategoryId != null) {
                    $query->orWhereHas('vehicleCategories', function ($query1) use ($vehicleCategoryId) {
                        $query1->where('id', $vehicleCategoryId);
                    });
                }
            })
            ->where('min_trip_amount', '<=', $data['fare'])
            ->where('is_active', $data['is_active'])
            ->whereDate('start_date', '<=', $data['date'])
            ->whereDate('end_date', '>=', $data['date']);
        if ($limit) {
            return $model->paginate(perPage: $limit, page: $offset);
        }
        return $model->get();
    }

}
