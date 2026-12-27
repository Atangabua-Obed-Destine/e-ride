<?php

namespace Modules\PlaceManagement\Http\Controllers\Api\Customer;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Modules\PlaceManagement\Lib\GooglePlacesClient;
use Modules\PlaceManagement\Lib\PlaceSettings;
use Modules\PlaceManagement\Service\Interfaces\PlaceServiceInterface;
use Modules\ZoneManagement\Lib\Looking;

/** Customer app: places to stay near the customer, and the Google photo proxy. */
class StayController extends Controller
{
    public function __construct(protected PlaceServiceInterface $places)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'latitude' => 'nullable|numeric|between:-90,90',
            'longitude' => 'nullable|numeric|between:-180,180',
        ]);
        if (!PlaceSettings::enabled()) {
            return response()->json(responseFormatter(DEFAULT_200, ['enabled' => false, 'verified' => [], 'top_rated' => [], 'nearby' => [], 'google_available' => false]));
        }
        $lat = $request->filled('latitude') ? (float)$request->query('latitude') : null;
        $lng = $request->filled('longitude') ? (float)$request->query('longitude') : null;
        $language = substr((string)$request->header('X-Localization', 'en'), 0, 2);
        return response()->json(responseFormatter(DEFAULT_200, $this->places->stay($lat, $lng, $language)));
    }

    /** Explore Bamenda home: the active categories. */
    public function categories(Request $request): JsonResponse
    {
        $settings = PlaceSettings::all();
        $language = substr((string)$request->header('X-Localization', 'en'), 0, 2);
        // ?city=ID: another city, looked at before going there.
        $away = Looking::from($request, 'explore');
        $city = $away?->city ?? \Modules\ZoneManagement\Lib\Cities::forRequest($request);
        $categories = $settings['status'] ? $this->places->categories($language, $city) : [];
        if ($away) {
            $counts = $this->places->countsIn($city);
            $categories = array_map(fn($c) => $c + ['count' => $counts[$c['key']] ?? 0], $categories);
        }
        return response()->json(responseFormatter(DEFAULT_200, [
            'enabled' => $settings['status'],
            'label' => PlaceSettings::label($city, $language),
            'city' => \Modules\ZoneManagement\Lib\RideArea::city($city),
            'away' => $away !== null,
            'home' => $away ? \Modules\ZoneManagement\Lib\RideArea::city($away->home) : null,
            // The buses that go there.
            'travel' => $away?->travel(),
            'categories' => $categories,
            // Apps with the tour guide show these as one "Things to do" tile instead of one tile each.
            'things' => $settings['status'] ? \Modules\PlaceManagement\Entities\PlaceCategory::THINGS : [],
        ]));
    }

    /** One Explore category near the customer. */
    public function explore(Request $request, string $category): JsonResponse
    {
        $request->validate([
            'latitude' => 'nullable|numeric|between:-90,90',
            'longitude' => 'nullable|numeric|between:-180,180',
        ]);
        // Homes & spaces has its own screens (listings); an older app opening it here gets an empty list, not a Google search.
        if (!PlaceSettings::enabled() || $category === 'homes') {
            return response()->json(responseFormatter(DEFAULT_200, ['enabled' => $category === 'homes', 'verified' => [], 'top_rated' => [], 'nearby' => [], 'on_duty' => [], 'google_available' => false]));
        }
        $lat = $request->filled('latitude') ? (float)$request->query('latitude') : null;
        $lng = $request->filled('longitude') ? (float)$request->query('longitude') : null;
        $language = substr((string)$request->header('X-Localization', 'en'), 0, 2);
        // Another city: everything is measured from its centre, not from the person far away.
        $away = Looking::from($request, 'explore', $lat, $lng);
        if ($away) {
            [$lat, $lng] = [$away->city['lat'], $away->city['lng']];
        }
        $result = $this->places->explore($category, $lat, $lng, $language) + ['away' => $away !== null];
        if ($away && $category === 'stay' && !\Modules\ZoneManagement\Lib\CitySettings::on('hotels', $away->city)) {
            $result = array_merge($result, ['verified' => [], 'top_rated' => [], 'nearby' => []]);
        }
        // Places to stay: partner hotels come first, with their free rooms for the dates (HotelManagement).
        if ($category === 'stay' && class_exists(\Modules\HotelManagement\Http\Controllers\Api\HotelController::class)) {
            $result['verified'] = \Modules\HotelManagement\Http\Controllers\Api\HotelController::enrich($result['verified'] ?? [], $request, anywhere: $away !== null);
            $result['hotel_partners'] = \Modules\HotelManagement\Lib\HotelSettings::enabled();
        }
        // Things to do: riders' ratings and the team's guide facts on every card.
        if (in_array($category, \Modules\PlaceManagement\Entities\PlaceCategory::THINGS, true)) {
            $result = app(\Modules\PlaceManagement\Service\GuideService::class)->enrichExplore($result);
        }
        return response()->json(responseFormatter(DEFAULT_200, $result));
    }

    /**
     * Signed image link for a Google photo: the image bytes, fetched by the
     * server. Unsigned or tampered links get 403; expired, capped or failed
     * ones 404, and the app shows its placeholder.
     */
    public function photo(Request $request, GooglePlacesClient $google): Response
    {
        abort_unless($request->hasValidRelativeSignature(), 403);
        $name = (string)$request->query('name');
        abort_unless(preg_match('#^places/[A-Za-z0-9_-]+/photos/[A-Za-z0-9_-]+$#', $name) === 1, 404);
        $width = min(max((int)$request->query('w', 480), 100), 1600);
        $photo = $google->photo($name, $width);
        abort_unless($photo, 404);
        // The phone keeps it for the day (the signed link changes daily).
        return response($photo['body'], 200, [
            'Content-Type' => $photo['type'],
            'Cache-Control' => 'private, max-age=86400',
        ]);
    }
}
