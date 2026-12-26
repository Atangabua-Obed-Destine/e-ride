<?php

namespace Modules\MarketManagement\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Modules\MarketManagement\Entities\MarketItem;
use Modules\MarketManagement\Entities\MarketShop;
use Modules\MarketManagement\Lib\MarketSettings;
use Modules\MarketManagement\Service\ItemService;
use Modules\MarketManagement\Service\ShopService;
use Modules\MarketManagement\Transformers\MarketPresenter;

/** Customer app, E-Ride Market for sellers: my shop, my items, verification. */
class MarketSellerController extends Controller
{
    public function __construct(protected ShopService $shops, protected ItemService $items)
    {
    }

    public function myShop(Request $request): JsonResponse
    {
        $user = $request->user();
        $shop = $this->shops->mine($user);
        if (!$shop) {
            return response()->json(responseFormatter(DEFAULT_200, ['shop' => null, 'items' => [],
                'cannot_open_reason' => $this->shops->cannotOpenReason($user)]));
        }
        $items = MarketItem::with('photos')->where('shop_id', $shop->id)->where('status', '!=', MarketItem::REMOVED)->latest()->get();
        $shop->setRelation('items', $items);
        $data = MarketPresenter::shop($shop, $user->id, true);
        $staff = \Modules\MarketManagement\Lib\ShopTeam::acting($request);
        if ($staff && !$staff->can('stats')) {
            unset($data['stats'], $data['today']);
        }
        return response()->json(responseFormatter(DEFAULT_200, [
            'shop' => $data,
            'items' => $items->map(fn(MarketItem $i) => MarketPresenter::item($i->setRelation('shop', $shop), $user->id))->all(),
            'cannot_open_reason' => $this->shops->cannotOpenReason($user),
            // How the shop's share pictures look, and what the seller may change.
            'look' => \App\Lib\ShareLooks::present('market', $shop->id, true),
            // Working for the shop: what this person may do (the app hides the rest).
            'acting' => $staff ? ['role' => $staff->role, 'permissions' => array_values((array)$staff->permissions)] : null,
            'team_count' => $staff ? null : \Modules\MarketManagement\Entities\MarketShopStaff::where('shop_id', $shop->id)
                ->where('status', \Modules\MarketManagement\Entities\MarketShopStaff::ACTIVE)->count(),
        ]));
    }

    /**
     * Opens the rider's shop, or saves its details. kind=private: "Sell something I own" (a person,
     * no shop to set up). A private seller sending kind=shop and a name turns into a shop.
     */
    public function saveShop(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'kind' => 'nullable|in:shop,private',
            'name' => 'required_unless:kind,private|nullable|string|min:3|max:80',
            'map_visible' => 'nullable|boolean',
            'address_note' => 'nullable|string|max:191',
            'category' => ['nullable', Rule::in(MarketSettings::CATEGORIES)],
            // Several categories: "fashion,beauty" or a list.
            'categories' => 'nullable',
            'about' => 'nullable|string|max:600',
            'area_label' => 'nullable|string|max:80',
            'pickup_lat' => 'nullable|numeric|between:-90,90',
            'pickup_lng' => 'nullable|numeric|between:-180,180',
            'pickup_address' => 'nullable|string|max:191',
            'logo' => 'nullable|image|max:' . convertBytesToKiloBytes(maxUploadSize('image')),
            'agree_rules' => 'nullable|boolean',
            // In a market: which one ("" leaves it), the shed, what the shop sells, the shopfront.
            'venue_id' => 'nullable|string|max:40',
            'shed_number' => 'nullable|string|max:30',
            'shed_block' => 'nullable|string|max:40',
            'shed_building' => 'nullable|string|max:60',
            'shed_floor' => 'nullable',
            'sells' => 'nullable',
            'shopfront' => 'nullable|image|max:' . convertBytesToKiloBytes(maxUploadSize('image')),
        ]);
        if ($validator->fails()) {
            return response()->json(responseFormatter(DEFAULT_400, errors: errorProcessor($validator)), 403);
        }
        $user = $request->user();
        $existing = $this->shops->mine($user);
        if (!$existing && !$request->boolean('agree_rules')) {
            return $this->fail('agree_rules', translate('Agree to the E-Ride Market rules to open a shop.'));
        }
        $data = $validator->validated();
        // "venue_id" sent empty means "not in a market": keep the key.
        if ($request->has('venue_id')) {
            $data['venue_id'] = (string)$request->input('venue_id', '');
        }
        if (array_key_exists('map_visible', $data)) {
            $data['map_visible'] = $request->boolean('map_visible');
        }
        $kind = $request->input('kind');
        if ($kind === 'private' && !$existing) {
            $shop = $this->shops->openPrivate($user);
            $rest = array_intersect_key($data, array_flip(['about', 'area_label', 'pickup_lat', 'pickup_lng', 'pickup_address']));
            if ($rest) {
                $shop = $this->shops->update($shop, $rest);
            }
        } elseif ($existing && $existing->isPrivate() && $kind === 'shop') {
            $shop = $this->shops->turnIntoShop($existing, $data, $request->file('logo'), $request->file('shopfront'));
        } elseif ($existing) {
            if ($existing->isPrivate()) {
                unset($data['name']);
            }
            $shop = $this->shops->update($existing, $data, $request->file('logo'), $request->file('shopfront'));
        } else {
            $shop = $this->shops->open($user, $data, $request->file('logo'), $request->file('shopfront'));
        }
        return response()->json(responseFormatter(DEFAULT_STORE_200, MarketPresenter::shop($shop, $user->id, true)));
    }

    /** How the shop takes orders (also the quick "Taking orders" switch). */
    public function orderSettings(Request $request): JsonResponse
    {
        $shop = $this->shops->mine($request->user());
        if (!$shop) {
            return $this->fail('shop', translate('Open your shop first.'));
        }
        $validator = Validator::make($request->all(), [
            'taking_orders' => 'nullable|boolean',
            'fulfilment' => 'nullable',
            'pay_methods' => 'nullable',
            'open_from' => 'nullable|string|max:5',
            'open_to' => 'nullable|string|max:5',
            'min_order' => 'nullable|numeric|min:0|max:100000000',
        ]);
        if ($validator->fails()) {
            return response()->json(responseFormatter(DEFAULT_400, errors: errorProcessor($validator)), 403);
        }
        $data = array_intersect_key($request->all(), array_flip(['taking_orders', 'fulfilment', 'pay_methods', 'open_from', 'open_to', 'min_order']));
        if (array_key_exists('taking_orders', $data)) {
            $data['taking_orders'] = $request->boolean('taking_orders');
        }
        $shop = $this->shops->saveOrderSettings($shop, $data);
        return response()->json(responseFormatter(DEFAULT_200, MarketPresenter::shop($shop, $request->user()->id, true)));
    }

    /** The other cities the shop sends to: how, the price, the days, and when buyers there pay. */
    public function sending(Request $request): JsonResponse
    {
        $shop = $this->shops->mine($request->user());
        if (!$shop) {
            return $this->fail('shop', translate('Open your shop first.'));
        }
        $validator = Validator::make($request->all(), [
            'on' => 'required|boolean',
            'pay' => 'nullable|in:before,arrival,both',
            // [{"city_id":12,"way":"bus","agency":"Vatican","price":2000,"collect":0,"days":2}, {"city_id":null,...}]
            'cities' => 'nullable',
        ]);
        if ($validator->fails()) {
            return response()->json(responseFormatter(DEFAULT_400, errors: errorProcessor($validator)), 403);
        }
        $cities = $request->input('cities');
        $cities = is_array($cities) ? $cities : (json_decode((string)$cities, true) ?: []);
        $shop = \Modules\MarketManagement\Lib\OtherCities::save($shop, ['on' => $request->boolean('on'), 'pay' => $request->input('pay'), 'cities' => $cities]);
        return response()->json(responseFormatter(DEFAULT_200, MarketPresenter::shop($shop, $request->user()->id, true)));
    }

    /** Services: when the shop takes bookings, clients at a time, notice, how far ahead, auto-confirm, pause. */
    public function serviceSettings(Request $request): JsonResponse
    {
        $shop = $this->shops->mine($request->user());
        if (!$shop) {
            return $this->fail('shop', translate('Open your shop first.'));
        }
        $validator = Validator::make($request->all(), [
            // {"mon":["08:00","18:00"],"sun":null}
            'service_hours' => 'nullable',
            'service_capacity' => 'nullable|integer|min:1|max:20',
            'service_notice_minutes' => 'nullable|integer|min:0|max:10080',
            'service_ahead_days' => 'nullable|integer|min:1|max:90',
            'service_auto_confirm' => 'nullable|boolean',
            'taking_bookings' => 'nullable|boolean',
            'service_areas' => 'nullable|string|max:300',
            'travel_fee' => 'nullable|numeric|min:0|max:10000000',
        ]);
        if ($validator->fails()) {
            return response()->json(responseFormatter(DEFAULT_400, errors: errorProcessor($validator)), 403);
        }
        $data = array_intersect_key($request->all(), array_flip(['service_hours', 'service_capacity', 'service_notice_minutes', 'service_ahead_days',
            'service_auto_confirm', 'taking_bookings', 'service_areas', 'travel_fee']));
        foreach (['service_auto_confirm', 'taking_bookings'] as $flag) {
            if (array_key_exists($flag, $data)) {
                $data[$flag] = $request->boolean($flag);
            }
        }
        if (array_key_exists('service_hours', $data)) {
            $hours = is_array($data['service_hours']) ? $data['service_hours'] : (json_decode((string)$data['service_hours'], true) ?: []);
            $clean = [];
            foreach (\Modules\MarketManagement\Entities\MarketShop::DAYS as $day) {
                $h = $hours[$day] ?? null;
                $clean[$day] = is_array($h) && count($h) === 2 && preg_match('/^\d{2}:\d{2}$/', (string)$h[0]) && preg_match('/^\d{2}:\d{2}$/', (string)$h[1]) && $h[0] < $h[1]
                    ? [(string)$h[0], (string)$h[1]] : null;
            }
            $data['service_hours'] = $clean;
        }
        if (array_key_exists('travel_fee', $data) && ($data['travel_fee'] === '' || $data['travel_fee'] === null)) {
            $data['travel_fee'] = null;
        }
        $shop->update($data);
        return response()->json(responseFormatter(DEFAULT_200, MarketPresenter::shop($shop->fresh(), $request->user()->id, true)));
    }

    public function requestVerification(Request $request): JsonResponse
    {
        $shop = $this->shops->mine($request->user());
        if (!$shop) {
            return $this->fail('shop', translate('Open your shop first.'));
        }
        return response()->json(responseFormatter(DEFAULT_200, MarketPresenter::shop($this->shops->requestVerification($shop), $request->user()->id, true)));
    }

    public function storeItem(Request $request): JsonResponse
    {
        $shop = $this->shops->mine($request->user());
        if (!$shop) {
            return $this->fail('shop', translate('Open your shop first.'));
        }
        $validator = Validator::make($request->all(), $this->rules(true));
        if ($validator->fails()) {
            return response()->json(responseFormatter(DEFAULT_400, errors: errorProcessor($validator)), 403);
        }
        $item = $this->items->create($shop, $validator->validated(), $request->file('photos', []), $request->file('previews', []));
        return response()->json(responseFormatter(DEFAULT_STORE_200, MarketPresenter::item($item, $request->user()->id, true)));
    }

    public function updateItem(Request $request, string $code): JsonResponse
    {
        $item = $this->ownItem($request, $code);
        if ($item instanceof JsonResponse) {
            return $item;
        }
        $validator = Validator::make($request->all(), $this->rules(false));
        if ($validator->fails()) {
            return response()->json(responseFormatter(DEFAULT_400, errors: errorProcessor($validator)), 403);
        }
        $item = $this->items->update($item, $validator->validated(), $request->file('photos', []),
            array_map('intval', (array)$request->input('remove_photo_ids', [])), $request->file('previews', []));
        return response()->json(responseFormatter(DEFAULT_200, MarketPresenter::item($item, $request->user()->id, true)));
    }

    public function soldOut(Request $request, string $code): JsonResponse
    {
        $item = $this->ownItem($request, $code);
        if ($item instanceof JsonResponse) {
            return $item;
        }
        $item = $this->items->setSoldOut($item, $request->boolean('sold_out', true));
        return response()->json(responseFormatter(DEFAULT_200, MarketPresenter::item($item, $request->user()->id, true)));
    }

    public function destroyItem(Request $request, string $code): JsonResponse
    {
        $item = $this->ownItem($request, $code);
        if ($item instanceof JsonResponse) {
            return $item;
        }
        $this->items->delete($item);
        return response()->json(responseFormatter(DEFAULT_200, ['deleted' => true]));
    }

    private function ownItem(Request $request, string $code): MarketItem|JsonResponse
    {
        $item = MarketItem::with(['photos', 'shop'])->where('code', $code)->first();
        if (!$item || $item->shop?->user_id !== $request->user()->id) {
            return $this->fail('item', translate('This item is not yours.'));
        }
        return $item;
    }

    private function rules(bool $creating): array
    {
        $image = 'image|max:' . convertBytesToKiloBytes(maxUploadSize('image'));
        return [
            'title' => ($creating ? 'required' : 'sometimes') . '|string|min:3|max:120',
            'description' => 'nullable|string|max:3000',
            'price' => 'nullable|numeric|min:0|max:100000000',
            'negotiable' => 'nullable|boolean',
            'condition' => [$creating ? 'required' : 'sometimes', Rule::in(MarketItem::CONDITIONS)],
            'digital_kind' => ['nullable', Rule::in(MarketSettings::DIGITAL_KINDS)],
            'category' => ['nullable', Rule::in(MarketSettings::CATEGORIES)],
            // Tags: an array, or "a, b, c". Cleaned and cut to 8 by MarketTags.
            'tags' => 'nullable',
            'quantity' => 'nullable|integer|min:0|max:100000',
            'pickup' => 'nullable|boolean',
            'eride_delivery' => 'nullable|boolean',
            'seller_delivers' => 'nullable|boolean',
            'owns_rights' => 'nullable|boolean',
            'photos' => 'nullable|array|max:' . MarketItem::MAX_PHOTOS,
            'photos.*' => $image,
            'previews' => 'nullable|array|max:' . MarketItem::MAX_PREVIEWS,
            'previews.*' => $image,
            'remove_photo_ids' => 'nullable|array',
            // {"colours":[{"name":"Purple","photo_id":12} or {"name":"Red","photo_index":0}],"sizes":["40","41"]}
            'options' => 'nullable|string|max:6000',
            // {"Purple|40": 2, ...}
            'stock' => 'nullable|string|max:20000',
            'wholesale_price' => 'nullable|numeric|min:0|max:100000000',
            'wholesale_min' => 'nullable|integer|min:0|max:100000',
            'sale_type' => ['nullable', Rule::in(MarketItem::SALE_TYPES)],
            'used_grade' => ['nullable', Rule::in(MarketItem::USED_GRADES)],
            'auction_start' => 'nullable|numeric|min:1|max:100000000',
            'auction_step' => 'nullable|numeric|min:0|max:10000000',
            'auction_days' => 'nullable|integer|min:1|max:30',
            'auction_hours' => 'nullable|integer|min:1|max:720',
            'auction_reserve' => 'nullable|numeric|min:0|max:100000000',
            // Services.
            'price_type' => ['nullable', Rule::in(MarketItem::PRICE_TYPES)],
            'duration_minutes' => 'nullable|integer|min:15|max:1440',
            // "place,client" or a list
            'service_where' => 'nullable',
            // [{"name":"Long","price":2000}]
            'extras' => 'nullable',
            'service_kind' => ['nullable', Rule::in(MarketItem::SERVICE_KINDS)],
            // Zama: resellers may sell it; the owner's price for them; not on the public Market.
            'zama_open' => 'nullable|boolean',
            'zama_price' => 'nullable|numeric|min:0|max:100000000',
            'zama_only' => 'nullable|boolean',
            // Can be sent to a buyer in another city.
            'far' => 'nullable|boolean',
        ];
    }

    /** The look of the shop's share pictures: colour, layout, item shown big, E-Ride strip. */
    public function saveLook(Request $request): JsonResponse
    {
        $shop = $this->shops->mine($request->user());
        if (!$shop) {
            return $this->fail('shop', translate('Open your shop first.'));
        }
        $validator = Validator::make($request->all(), [
            'color' => 'nullable|string|max:7',
            'layout' => 'nullable|string|max:20',
            'item' => 'nullable|string|max:64',
            'items' => 'nullable|array|max:8',
            'items.*' => 'string|max:64',
            'strip' => 'nullable|boolean',
        ]);
        if ($validator->fails()) {
            return response()->json(responseFormatter(DEFAULT_400, errors: errorProcessor($validator)), 403);
        }
        $data = $validator->validated();
        if (!empty($data['item']) && !MarketItem::where('shop_id', $shop->id)->where('code', $data['item'])->exists()) {
            $data['item'] = null;
        }
        if ($request->has('items')) {
            // Only the shop's own items, in the order chosen. An empty list: the picture chooses.
            $own = MarketItem::where('shop_id', $shop->id)->whereIn('code', (array)($data['items'] ?? []))->pluck('code')->all();
            $data['items'] = array_values(array_filter((array)($data['items'] ?? []), fn($c) => in_array($c, $own, true)));
        }
        return $this->lookResult(fn() => \App\Lib\ShareLooks::save('market', $shop->id, $data), $shop->id);
    }

    /** A picture the seller designed, shared instead of the one the app draws. */
    public function saveLookDesign(Request $request): JsonResponse
    {
        $shop = $this->shops->mine($request->user());
        if (!$shop) {
            return $this->fail('shop', translate('Open your shop first.'));
        }
        if (!$request->hasFile('design')) {
            return $this->fail('design', translate('Choose a picture.'));
        }
        return $this->lookResult(fn() => \App\Lib\ShareLooks::saveDesign('market', $shop->id, $request->file('design')), $shop->id);
    }

    public function removeLookDesign(Request $request): JsonResponse
    {
        $shop = $this->shops->mine($request->user());
        if (!$shop) {
            return $this->fail('shop', translate('Open your shop first.'));
        }
        return $this->lookResult(fn() => \App\Lib\ShareLooks::removeDesign('market', $shop->id), $shop->id);
    }

    private function lookResult(callable $change, string $shopId): JsonResponse
    {
        try {
            $change();
        } catch (\Illuminate\Validation\ValidationException $e) {
            $errors = $e->errors();
            return $this->fail((string)array_key_first($errors), (string)(reset($errors)[0] ?? translate('Could not save. Try again.')));
        }
        return response()->json(responseFormatter(DEFAULT_200, ['look' => \App\Lib\ShareLooks::present('market', $shopId, true)]));
    }

    private function fail(string $code, string $message): JsonResponse
    {
        return response()->json(responseFormatter(DEFAULT_400, errors: [['error_code' => $code, 'message' => $message]]), 403);
    }
}
