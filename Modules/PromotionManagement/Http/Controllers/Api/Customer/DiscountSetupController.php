<?php

namespace Modules\PromotionManagement\Http\Controllers\Api\Customer;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\PromotionManagement\Service\Interfaces\DiscountSetupServiceInterface;
use Modules\PromotionManagement\Transformers\DiscountResource;
use Modules\ZoneManagement\Lib\Cities;

class DiscountSetupController extends Controller
{
    protected $discountSetupService;
    public function __construct(DiscountSetupServiceInterface $discountSetupService)
    {
        $this->discountSetupService = $discountSetupService;
    }
    public function list(Request $request): JsonResponse
    {
        $user = auth('api')->user();
        $criteria = [
            'user_id' => $user->id,
            'level_id' => $user->user_level_id,
            'is_active' => 1,
            'zone_id' => Cities::area(Cities::forRequest($request))['zone_id'] ?? null,
            'date' => date('Y-m-d')
        ];
        $discounts = $this->discountSetupService->getUserDiscountList(data: $criteria, limit: $request->limit, offset: $request->offset);

        $data = DiscountResource::collection($discounts);

        return response()->json(responseFormatter(constant: DEFAULT_200, content: $data, limit: $request->limit, offset: $request->offset));
    }

}
