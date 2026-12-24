<?php

namespace Modules\TripManagement\Service;

use App\Events\RideRequestEvent;
use App\Jobs\ProcessPushNotifications;
use App\Jobs\SendPushNotificationJob;
use App\Service\BaseService;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Carbon\CarbonPeriod;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Database\Eloquent\Collection;
use MatanYadaev\EloquentSpatial\Objects\Point;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Modules\BusinessManagement\Repository\SettingRepositoryInterface;
use Modules\Gateways\Traits\SmsGateway;
use Modules\PromotionManagement\Service\Interfaces\CouponSetupServiceInterface;
use Modules\ReviewModule\Repository\ReviewRepositoryInterface;
use Modules\ReviewModule\Service\Interfaces\ReviewServiceInterface;
use Modules\TransactionManagement\Traits\TransactionTrait;
use Modules\TripManagement\Repository\TripRequestRepositoryInterface;
use Modules\TripManagement\Repository\TripRequestTimeRepositoryInterface;
use Modules\TripManagement\Repository\TripStatusRepositoryInterface;
use Modules\TripManagement\Service\Interfaces\RejectedDriverRequestServiceInterface;
use Modules\TripManagement\Service\Interfaces\TempTripNotificationServiceInterface;
use Modules\TripManagement\Service\Interfaces\TripRequestFeeServiceInterface;
use Modules\TripManagement\Service\Interfaces\TripRequestServiceInterface;
use Modules\TripManagement\Transformers\TripRequestResource;
use Modules\UserManagement\Entities\User;
use Modules\UserManagement\Lib\LevelHistoryManagerTrait;
use Modules\UserManagement\Lib\LevelUpdateCheckerTrait;
use Modules\UserManagement\Repository\UserLastLocationRepositoryInterface;
use Modules\TripManagement\Lib\HealthRideSettings;
use Modules\UserManagement\Repository\UserRepositoryInterface;
use Modules\UserManagement\Service\Interfaces\DriverDetailServiceInterface;
use Modules\ZoneManagement\Repository\ZoneRepositoryInterface;
use Modules\TripManagement\Lib\SearchSettings;
use Modules\UserManagement\Service\DriverPresence;
use Modules\ZoneManagement\Lib\Cities;

class TripRequestService extends BaseService implements TripRequestServiceInterface
{

    use LevelHistoryManagerTrait, SmsGateway, TransactionTrait, LevelUpdateCheckerTrait;

    protected $tripRequestRepository;
    protected $zoneRepository;
    protected $tripStatusRepository;
    protected $reviewRepository;

    protected $tripRequestFeeService;
    protected $tempTripNotificationService;
    protected $driverDetailService;
    protected $couponService;
    protected $reviewService;
    protected $rejectedDriverRequestService;
    protected $userRepository;
    protected $settingRepository;
    protected $tripRequestTimeRepository;

    protected $userLastLocationRepository;

    public function __construct(
        TripRequestRepositoryInterface        $tripRequestRepository,
        ZoneRepositoryInterface               $zoneRepository,
        TripStatusRepositoryInterface         $tripStatusRepository,
        ReviewRepositoryInterface             $reviewRepository,
        TripRequestFeeServiceInterface        $tripRequestFeeService,
        TempTripNotificationServiceInterface  $tempTripNotificationService,
        DriverDetailServiceInterface          $driverDetailService,
        CouponSetupServiceInterface           $couponService,
        ReviewServiceInterface                $reviewService,
        RejectedDriverRequestServiceInterface $rejectedDriverRequestService,
        UserRepositoryInterface               $userRepository,
        SettingRepositoryInterface            $settingRepository,
        TripRequestTimeRepositoryInterface    $tripRequestTimeRepository,
        UserLastLocationRepositoryInterface   $userLastLocationRepository
    )
    {
        parent::__construct($tripRequestRepository);
        $this->tripRequestRepository = $tripRequestRepository;
        $this->zoneRepository = $zoneRepository;
        $this->tripStatusRepository = $tripStatusRepository;
        $this->reviewRepository = $reviewRepository;
        $this->tripRequestFeeService = $tripRequestFeeService;
        $this->tempTripNotificationService = $tempTripNotificationService;
        $this->driverDetailService = $driverDetailService;
        $this->couponService = $couponService;
        $this->reviewService = $reviewService;
        $this->rejectedDriverRequestService = $rejectedDriverRequestService;
        $this->userRepository = $userRepository;
        $this->settingRepository = $settingRepository;
        $this->tripRequestTimeRepository = $tripRequestTimeRepository;
        $this->userLastLocationRepository = $userLastLocationRepository;
    }

    public function index(array $criteria = [], array $relations = [], array $whereHasRelations = [], array $orderBy = [], ?int $limit = null, ?int $offset = null, array $withCountQuery = [], array $appends = [], array $groupBy = []): Collection|LengthAwarePaginator
    {
        $data = [];
        $whereInCriteria = [];
        if (array_key_exists('customer_id', $criteria)) {
            $data = array_merge($data, [
                'customer_id' => $criteria['customer_id']
            ]);
        }
        if (array_key_exists('driver_id', $criteria)) {
            $data = array_merge($data, [
                'driver_id' => $criteria['driver_id']
            ]);
        }
        if (array_key_exists('type', $criteria)) {
            $data = array_merge($data, [
                'type' => $criteria['type']
            ]);
        }
        if (array_key_exists('current_status', $criteria)) {
            if ($criteria['current_status'] == SCHEDULED) {
                $data = array_merge($data, [
                    'current_status' => PENDING,
                    'ride_request_type' => SCHEDULED
                ]);
            } else if ($criteria['current_status'] == PENDING) {
                $data = array_merge($data, [
                    'current_status' => $criteria['current_status']
                ]);
                $whereInCriteria = array_merge($whereInCriteria, [
                    'ride_request_type' => ['regular', null]
                ]);
            } else if ($criteria['current_status'] == ACCEPTED) {
                $whereInCriteria = array_merge($whereInCriteria, [
                    'current_status' => [OUT_FOR_PICKUP, ACCEPTED]
                ]);
            } else {
                $data = array_merge($data, [
                    'current_status' => $criteria['current_status']
                ]);
            }
        }
        if (array_key_exists('payment_status', $criteria)) {
            $data = array_merge($data, [
                'payment_status' => $criteria['payment_status']
            ]);
        }
        $searchData = [];
        if (array_key_exists('search', $criteria) && $criteria['search'] != '') {
            $searchData['fields'] = ['ref_id'];
            $searchData['relations'] = [
                'customer' => ['full_name', 'first_name', 'last_name', 'email', 'phone'],
                'driver' => ['full_name', 'first_name', 'last_name', 'email', 'phone'],
            ];
            $searchData['value'] = $criteria['search'];
        }

        $whereBetweenCriteria = [];
        if (array_key_exists('filter_date', $criteria)) {
            $whereBetweenCriteria = ['created_at' => $criteria['filter_date']];
        }

        return $this->tripRequestRepository->getBy(criteria: $data, searchCriteria: $searchData, whereInCriteria: $whereInCriteria, whereBetweenCriteria: $whereBetweenCriteria, whereHasRelations: $whereHasRelations, relations: $relations, orderBy: $orderBy, limit: $limit, offset: $offset, withCountQuery: $withCountQuery, appends: $appends, groupBy: $groupBy);
    }

    public function getAnalytics($dateRange): mixed
    {
        $monthlyOrder = [];
        $label = [];

        switch ($dateRange) {
            case THIS_WEEK:
                $weekStartDate = now()->startOfWeek();
                for ($i = 1; $i <= 7; $i++) {
                    $monthlyOrder[$i] = $this->tripRequestRepository->calculateCouponAmount(startDate: $weekStartDate, endDate: $weekStartDate);
                    $label[] = $weekStartDate->format('"D"');
                    $weekStartDate = $weekStartDate->addDays(1);
                }
                break;

            case THIS_MONTH:
                $label = [
                    '"Day 1-7"',
                    '"Day 8-14"',
                    '"Day 15-21"',
                    '"Day 22-' . now()->daysInMonth . '"',
                ];

                $start = now()->startOfMonth();
                $end = now()->startOfMonth()->addDays(6);
                $remainingDays = now()->daysInMonth - 28;

                for ($i = 1; $i <= 4; $i++) {
                    $monthlyOrder[$i] = $this->tripRequestRepository->calculateCouponAmount(startDate: $start, endDate: $end);
                    $start = $start->addDays(7);
                    $end = $i == 3 ? $end->addDays(7 + $remainingDays) : $end->addDays(7);
                }
                break;

            case THIS_YEAR:
                $label = [
                    '"Jan"',
                    '"Feb"',
                    '"Mar"',
                    '"Apr"',
                    '"May"',
                    '"Jun"',
                    '"Jul"',
                    '"Aug"',
                    '"Sep"',
                    '"Oct"',
                    '"Nov"',
                    '"Dec"'
                ];

                for ($i = 1; $i <= 12; $i++) {
                    $monthlyOrder[$i - 1] = $this->tripRequestRepository->calculateCouponAmount(month: $i);
                }
                break;

            case TODAY:
                $label = [
                    '"6:00 am"',
                    '"8:00 am"',
                    '"10:00 am"',
                    '"12:00 pm"',
                    '"2:00 pm"',
                    '"4:00 pm"',
                    '"6:00 pm"',
                    '"8:00 pm"',
                    '"10:00 pm"',
                    '"12:00 am"',
                    '"2:00 am"',
                    '"4:00 am"'
                ];

                $startTime = strtotime('6:00 AM');

                for ($i = 0; $i < 12; $i++) {
                    $monthlyOrder[$i] = $this->tripRequestRepository->calculateCouponAmount(startTime: $startTime);
                    $startTime = strtotime('+2 hours', $startTime);
                }
                break;
            default:
                $businessStartDate = Carbon::parse(BUSINESS_START_DATE);
                $today = Carbon::today();
                if ($businessStartDate?->year < $today->year) {
                    for ($i = $businessStartDate?->year; $i <= $today->year; $i++) {
                        $label[] = '"' . $i . '"';
                        $monthlyOrder[] = $this->tripRequestRepository->calculateCouponAmount(year: $i);
                    }
                } else {
                    $label = [
                        '"Jan"',
                        '"Feb"',
                        '"Mar"',
                        '"Apr"',
                        '"May"',
                        '"Jun"',
                        '"Jul"',
                        '"Aug"',
                        '"Sep"',
                        '"Oct"',
                        '"Nov"',
                        '"Dec"'
                    ];

                    for ($i = 1; $i <= 12; $i++) {
                        $monthlyOrder[$i - 1] = $this->tripRequestRepository->calculateCouponAmount(month: $i);
                    }
                }
        }
        return [$label, $monthlyOrder];
    }

    public function couponRuleValidate($coupon, $pickupCoordinates, $vehicleCategoryId): ?array
    {
        $startDate = Carbon::parse($coupon->start_date);
        $endDate = Carbon::parse($coupon->end_date);
        $today = Carbon::now()->startOfDay();

        if ($startDate->gt($today) || $endDate->lt($today)) {
            return null; //coupon expire
        }
        if ($coupon->rules == 'area_wise') {
            $pickupCoordinates = json_decode($pickupCoordinates, true);
            $checkArea = $coupon->areas->filter(function ($area) use ($pickupCoordinates) {
                return haversineDistance(
                        latitudeFrom: $area->latitude,
                        longitudeFrom: $area->longitude,
                        latitudeTo: $pickupCoordinates[0],
                        longitudeTo: $pickupCoordinates[1]
                    ) < $area->radius && $area->is_active == 1;
            });
            if ($checkArea->isEmpty()) {
                return COUPON_AREA_NOT_VALID_403;
            }
        } elseif ($coupon->rules == 'vehicle_category_wise') {
            $checkCategory = $coupon->categories->filter(function ($query) use ($vehicleCategoryId) {
                return $query->id == $vehicleCategoryId && $query->is_active == 1;
            });

            if ($checkCategory->isEmpty()) {
                return COUPON_VEHICLE_CATEGORY_NOT_VALID_403;
            }
        }

        return null;
    }

    public function statusWiseTotalTripRecords(array $attributes)
    {
        return $this->tripRequestRepository->statusWiseTotalTripRecords(attributes: $attributes);
    }

    public function export(array $criteria = [], array $relations = [], array $orderBy = [], ?int $limit = null, ?int $offset = null, array $withCountQuery = [])
    {
        return $this->index(criteria: $criteria, relations: $relations, orderBy: $orderBy)->map(function ($item) {
            return [
                'id' => $item['id'],
                'trip_ID' => $item['ref_id'],
                'date' => date('d F Y', strtotime($item['created_at'])) . ' ' . date('h:i a', strtotime($item['created_at'])),
                'customer' => $item['customer']?->first_name . ' ' . $item['customer']?->last_name,
                'driver' => $item['driver'] ? $item['driver']?->first_name . ' ' . $item['driver']?->last_name : 'no driver assigned',
                'trip_cost' => $item['current_status'] == 'completed' ? $item['actual_fare'] : $item['estimated_fare'],
                'coupon_discount' => $item['coupon_amount'],
                'additional_fee' => $item['fee'] ? ($item['fee']->waiting_fee + $item['fee']->delay_fee + $item['fee']->idle_fee + $item['fee']->cancellation_fee + $item['fee']->vat_tax) : 0,
                'total_trip_cost' => $item['paid_fare'] - $item['tips'],
                'admin_commission' => $item['fee'] ? $item['fee']->admin_commission : 0,
                'trip_status' => $item['current_status']
            ];
        });
    }

    public function getAdminZoneWiseStatistics(array $data)
    {

        $whereBetweenCriteria = [];
        if (array_key_exists('date', $data)) {
            $date = getDateRange($data['date']);
            $whereBetweenCriteria = [
                'created_at' => [$date['start'], $date['end']],
            ];
        }
        $zones = $this->zoneRepository->getBy(criteria: ['is_active' => 1]);
        $zoneTripsByDate = $zones->map(function ($zone) use ($whereBetweenCriteria) {
            $completedCriteria = [
                'zone_id' => $zone->id,
                'current_status' => COMPLETED,
            ];
            $cancelledCriteria = [
                'zone_id' => $zone->id,
                'current_status' => CANCELLED,
            ];
            $ongoingCriteria = [
                'zone_id' => $zone->id,
            ];
            $whereInCriteria = [
                'current_status' => [PENDING, ACCEPTED, ONGOING],
            ];
            $completedTrips = $this->tripRequestRepository->getBy(criteria: $completedCriteria, whereBetweenCriteria: $whereBetweenCriteria);
            $cancelledTrips = $this->tripRequestRepository->getBy(criteria: $cancelledCriteria, whereBetweenCriteria: $whereBetweenCriteria);
            $ongoingTrips = $this->tripRequestRepository->getBy(criteria: $ongoingCriteria, whereInCriteria: $whereInCriteria, whereBetweenCriteria: $whereBetweenCriteria);


            return [
                'zone_id' => $zone->id,
                'zone_name' => $zone->name,
                'completed_trips' => $completedTrips->count(),
                'cancelled_trips' => $cancelledTrips->count(),
                'ongoing_trips' => $ongoingTrips->count(),
                'total_trips' => $completedTrips->count() + $cancelledTrips->count() + $ongoingTrips->count(),
            ];
        });
        $totalTrips = $this->tripRequestRepository->getBy(whereInCriteria: ['zone_id' => $zones->pluck('id')], whereBetweenCriteria: $whereBetweenCriteria)->count();

        return [
            'totalTrips' => $totalTrips,
            'zoneTripsByDate' => $zoneTripsByDate,
        ];
    }

    public function getAdminZoneWiseEarning(array $data)
    {
        $criteria = [];
        if (array_key_exists('zone', $data) && $data['zone'] != 'all') {
            $criteria = [
                'zone_id' => $data['zone']
            ];
        }
        $date = getDateRange($data['date'] ?? ALL_TIME);
        $whereBetweenCriteria = [
            'created_at' => [$date['start'], $date['end']],
        ];
        $criteriaForCommission = array_merge($criteria, [
            'payment_status' => PAID
        ]);
        $rideCriteria = array_merge(['type' => RIDE_REQUEST], $criteria);
        $parcelCriteria = array_merge(['type' => PARCEL], $criteria);
        $totalTripRequest = [];
        $totalAdminCommission = [];
        $label = [];
        $points = (int)getSession('currency_decimal_point') ?? 0;
        switch ($data['date']) {
            case TODAY:
                $label = [
                    '"6:00 am"',
                    '"8:00 am"',
                    '"10:00 am"',
                    '"12:00 pm"',
                    '"2:00 pm"',
                    '"4:00 pm"',
                    '"6:00 pm"',
                    '"8:00 pm"',
                    '"10:00 pm"',
                    '"12:00 am"',
                    '"2:00 am"',
                    '"4:00 am"'
                ];

                $startTime = strtotime('6:00 AM');
                $startDate = Carbon::parse(now())->startOfDay();

                for ($i = 0; $i < 12; $i++) {
                    $totalTripRequest[$i] = $this->tripRequestRepository->getZoneWiseEarning(criteria: $criteria, whereBetweenCriteria: $whereBetweenCriteria, startDate: $startDate, startTime: $startTime)->count();
                    $totalRideCount[$i] = $this->tripRequestRepository->getZoneWiseEarning(criteria: $rideCriteria, whereBetweenCriteria: $whereBetweenCriteria, startDate: $startDate, startTime: $startTime)->count();
                    $totalParcelCount[$i] = $this->tripRequestRepository->getZoneWiseEarning(criteria: $parcelCriteria, whereBetweenCriteria: $whereBetweenCriteria, startDate: $startDate, startTime: $startTime)->count();
                    $adminCommission = $this->tripRequestRepository->getZoneWiseEarning(criteria: $criteriaForCommission, whereBetweenCriteria: $whereBetweenCriteria, relations: ['fee'], startDate: $startDate, startTime: $startTime)->sum('fee.admin_commission');
                    $totalAdminCommission[$i] = number_format($adminCommission, $points, '.', '');
                    $startTime = strtotime('+2 hours', $startTime);
                }
                break;
            case PREVIOUS_DAY:
                $label = [
                    '"6:00 am"',
                    '"8:00 am"',
                    '"10:00 am"',
                    '"12:00 pm"',
                    '"2:00 pm"',
                    '"4:00 pm"',
                    '"6:00 pm"',
                    '"8:00 pm"',
                    '"10:00 pm"',
                    '"12:00 am"',
                    '"2:00 am"',
                    '"4:00 am"'
                ];

                $startTime = strtotime('6:00 AM');
                $startDate = Carbon::yesterday()->startOfDay();
                for ($i = 0; $i < 12; $i++) {
                    $totalTripRequest[$i] = $this->tripRequestRepository->getZoneWiseEarning(criteria: $criteria, whereBetweenCriteria: $whereBetweenCriteria, startDate: $startDate, startTime: $startTime)->count();
                    $totalRideCount[$i] = $this->tripRequestRepository->getZoneWiseEarning(criteria: $rideCriteria, whereBetweenCriteria: $whereBetweenCriteria, startDate: $startDate, startTime: $startTime)->count();
                    $totalParcelCount[$i] = $this->tripRequestRepository->getZoneWiseEarning(criteria: $parcelCriteria, whereBetweenCriteria: $whereBetweenCriteria, startDate: $startDate, startTime: $startTime)->count();
                    $adminCommission = $this->tripRequestRepository->getZoneWiseEarning(criteria: $criteriaForCommission, whereBetweenCriteria: $whereBetweenCriteria, relations: ['fee'], startDate: $startDate, startTime: $startTime)->sum('fee.admin_commission');
                    $totalAdminCommission[$i] = number_format($adminCommission, $points, '.', '');
                    $startTime = strtotime('+2 hours', $startTime);
                }
                break;

            case THIS_WEEK:
                $weekStartDate = now()->startOfWeek();
                for ($i = 1; $i <= 7; $i++) {
                    $totalTripRequest[$i] = $this->tripRequestRepository->getZoneWiseEarning(criteria: $criteria, whereBetweenCriteria: $whereBetweenCriteria, startDate: $weekStartDate, endDate: $weekStartDate)->count();
                    $totalRideCount[$i] = $this->tripRequestRepository->getZoneWiseEarning(criteria: $rideCriteria, whereBetweenCriteria: $whereBetweenCriteria, startDate: $weekStartDate, endDate: $weekStartDate)->count();
                    $totalParcelCount[$i] = $this->tripRequestRepository->getZoneWiseEarning(criteria: $parcelCriteria, whereBetweenCriteria: $whereBetweenCriteria, startDate: $weekStartDate, endDate: $weekStartDate)->count();
                    $adminCommission = $this->tripRequestRepository->getZoneWiseEarning(criteria: $criteriaForCommission, whereBetweenCriteria: $whereBetweenCriteria, relations: ['fee'], startDate: $weekStartDate, endDate: $weekStartDate)->sum('fee.admin_commission');
                    $totalAdminCommission[$i] = number_format($adminCommission, $points, '.', '');
                    $label[] = $weekStartDate->format('"D"');
                    $weekStartDate = $weekStartDate->addDays(1);
                }
                break;
            case LAST_7_DAYS:
                $lastStartDate = now()->subDays(7)->startOfDay();
                for ($i = 1; $i <= 7; $i++) {
                    $totalTripRequest[$i] = $this->tripRequestRepository->getZoneWiseEarning(criteria: $criteria, whereBetweenCriteria: $whereBetweenCriteria, startDate: $lastStartDate, endDate: $lastStartDate)->count();
                    $totalRideCount[$i] = $this->tripRequestRepository->getZoneWiseEarning(criteria: $rideCriteria, whereBetweenCriteria: $whereBetweenCriteria, startDate: $lastStartDate, endDate: $lastStartDate)->count();
                    $totalParcelCount[$i] = $this->tripRequestRepository->getZoneWiseEarning(criteria: $parcelCriteria, whereBetweenCriteria: $whereBetweenCriteria, startDate: $lastStartDate, endDate: $lastStartDate)->count();
                    $adminCommission = $this->tripRequestRepository->getZoneWiseEarning(criteria: $criteriaForCommission, whereBetweenCriteria: $whereBetweenCriteria, relations: ['fee'], startDate: $lastStartDate, endDate: $lastStartDate)->sum('fee.admin_commission');
                    $totalAdminCommission[$i] = number_format($adminCommission, $points, '.', '');
                    $label[] = $lastStartDate->format('"D"');
                    $lastStartDate = $lastStartDate->addDays(1);
                }
                break;

            case THIS_MONTH:
                $label = [
                    '"Day 1-7"',
                    '"Day 8-14"',
                    '"Day 15-21"',
                    '"Day 22-' . now()->daysInMonth . '"',
                ];

                $start = now()->startOfMonth();
                $end = now()->startOfMonth()->addDays(6);
                $remainingDays = now()->daysInMonth - 28;

                for ($i = 1; $i <= 4; $i++) {
                    $totalTripRequest[$i] = $this->tripRequestRepository->getZoneWiseEarning(criteria: $criteria, whereBetweenCriteria: $whereBetweenCriteria, startDate: $start, endDate: $end)->count();
                    $totalRideCount[$i] = $this->tripRequestRepository->getZoneWiseEarning(criteria: $rideCriteria, whereBetweenCriteria: $whereBetweenCriteria, startDate: $start, endDate: $end)->count();
                    $totalParcelCount[$i] = $this->tripRequestRepository->getZoneWiseEarning(criteria: $parcelCriteria, whereBetweenCriteria: $whereBetweenCriteria, startDate: $start, endDate: $end)->count();
                    $adminCommission = $this->tripRequestRepository->getZoneWiseEarning(criteria: $criteriaForCommission, whereBetweenCriteria: $whereBetweenCriteria, relations: ['fee'], startDate: $start, endDate: $end)->sum('fee.admin_commission');
                    $totalAdminCommission[$i] = number_format($adminCommission, $points, '.', '');
                    $start = $start->addDays(7);
                    $end = $i == 3 ? $end->addDays(7 + $remainingDays) : $end->addDays(7);
                }
                break;
            case LAST_MONTH:
                $label = [
                    '"Day 1-7"',
                    '"Day 8-14"',
                    '"Day 15-21"',
                    '"Day 22-' . now()->subMonth()->daysInMonth . '"',
                ];

                $start = now()->subMonth()->startOfMonth();
                $end = now()->subMonth()->startOfMonth()->addDays(6);
                $remainingDays = now()->subMonth()->daysInMonth - 28;

                for ($i = 1; $i <= 4; $i++) {
                    $totalTripRequest[$i] = $this->tripRequestRepository->getZoneWiseEarning(criteria: $criteria, whereBetweenCriteria: $whereBetweenCriteria, startDate: $start, endDate: $end)->count();
                    $totalRideCount[$i] = $this->tripRequestRepository->getZoneWiseEarning(criteria: $rideCriteria, whereBetweenCriteria: $whereBetweenCriteria, startDate: $start, endDate: $end)->count();
                    $totalParcelCount[$i] = $this->tripRequestRepository->getZoneWiseEarning(criteria: $parcelCriteria, whereBetweenCriteria: $whereBetweenCriteria, startDate: $start, endDate: $end)->count();
                    $adminCommission = $this->tripRequestRepository->getZoneWiseEarning(criteria: $criteriaForCommission, whereBetweenCriteria: $whereBetweenCriteria, relations: ['fee'], startDate: $start, endDate: $end)->sum('fee.admin_commission');
                    $totalAdminCommission[$i] = number_format($adminCommission, $points, '.', '');
                    $start = $start->addDays(7);
                    $end = $i == 3 ? $end->addDays(7 + $remainingDays) : $end->addDays(7);
                }
                break;

            case THIS_YEAR:
                $label = [
                    '"Jan"',
                    '"Feb"',
                    '"Mar"',
                    '"Apr"',
                    '"May"',
                    '"Jun"',
                    '"Jul"',
                    '"Aug"',
                    '"Sep"',
                    '"Oct"',
                    '"Nov"',
                    '"Dec"'
                ];

                for ($i = 1; $i <= 12; $i++) {
                    $totalTripRequest[$i] = $this->tripRequestRepository->getZoneWiseEarning(criteria: $criteria, whereBetweenCriteria: $whereBetweenCriteria, month: $i)->count();
                    $totalRideCount[$i] = $this->tripRequestRepository->getZoneWiseEarning(criteria: $rideCriteria, whereBetweenCriteria: $whereBetweenCriteria, month: $i)->count();
                    $totalParcelCount[$i] = $this->tripRequestRepository->getZoneWiseEarning(criteria: $parcelCriteria, whereBetweenCriteria: $whereBetweenCriteria, month: $i)->count();
                    $adminCommission = $this->tripRequestRepository->getZoneWiseEarning(criteria: $criteriaForCommission, whereBetweenCriteria: $whereBetweenCriteria, relations: ['fee'], month: $i)->sum('fee.admin_commission');
                    $totalAdminCommission[$i] = number_format($adminCommission, $points, '.', '');
                }
                break;
            default:
                $businessStartDate = Carbon::parse(BUSINESS_START_DATE);
                $today = Carbon::today();
                if ($businessStartDate?->year < $today->year) {
                    for ($i = $businessStartDate?->year; $i <= $today->year; $i++) {
                        $label[] = '"' . $i . '"';
                        $totalTripRequest[$i] = $this->tripRequestRepository->getZoneWiseEarning(criteria: $criteria, whereBetweenCriteria: $whereBetweenCriteria, year: $i)->count();
                        $totalRideCount[$i] = $this->tripRequestRepository->getZoneWiseEarning(criteria: $rideCriteria, whereBetweenCriteria: $whereBetweenCriteria, year: $i)->count();
                        $totalParcelCount[$i] = $this->tripRequestRepository->getZoneWiseEarning(criteria: $parcelCriteria, whereBetweenCriteria: $whereBetweenCriteria, year: $i)->count();
                        $adminCommission = $this->tripRequestRepository->getZoneWiseEarning(criteria: $criteriaForCommission, whereBetweenCriteria: $whereBetweenCriteria, relations: ['fee'], year: $i)->sum('fee.admin_commission');
                        $totalAdminCommission[$i] = number_format($adminCommission, $points, '.', '');
                    }
                } else {
                    $label = [
                        '"Jan"',
                        '"Feb"',
                        '"Mar"',
                        '"Apr"',
                        '"May"',
                        '"Jun"',
                        '"Jul"',
                        '"Aug"',
                        '"Sep"',
                        '"Oct"',
                        '"Nov"',
                        '"Dec"'
                    ];

                    for ($i = 1; $i <= 12; $i++) {
                        $totalTripRequest[$i] = $this->tripRequestRepository->getZoneWiseEarning(criteria: $criteria, whereBetweenCriteria: $whereBetweenCriteria, month: $i)->count();
                        $totalRideCount[$i] = $this->tripRequestRepository->getZoneWiseEarning(criteria: $rideCriteria, whereBetweenCriteria: $whereBetweenCriteria, month: $i)->count();
                        $totalParcelCount[$i] = $this->tripRequestRepository->getZoneWiseEarning(criteria: $parcelCriteria, whereBetweenCriteria: $whereBetweenCriteria, month: $i)->count();
                        $adminCommission = $this->tripRequestRepository->getZoneWiseEarning(criteria: $criteriaForCommission, whereBetweenCriteria: $whereBetweenCriteria, relations: ['fee'], month: $i)->sum('fee.admin_commission');
                        $totalAdminCommission[$i] = number_format($adminCommission, $points, '.', '');
                    }
                }
        }
        return [
            'label' => $label,
            'totalTripRequest' => $totalTripRequest,
            'totalRideCount' => $totalRideCount,
            'totalParcelCount' => $totalParcelCount,
            'totalAdminCommission' => $totalAdminCommission
        ];
    }

    public function getDateZoneWiseEarningStatistics(array $data)
    {
        $zones = $this->zoneRepository->getBy(withTrashed: true);

        $totalTripRequest = [];
        $totalAdminCommission = [];
        $totalTax = [];
        $points = (int)getSession('currency_decimal_point') ?? 0;
        $date = getDateRange($data['date'] ?? ALL_TIME);
        $whereBetweenCriteria = [
            'created_at' => [$date['start'], $date['end']],
        ];
        foreach ($zones as $zone) {
            $criteria = [
                'zone_id' => $zone->id
            ];
            $criteriaForStatistics = [
                'zone_id' => $zone->id,
                'payment_status' => PAID
            ];
            $whereHasRelations = [];

            // Add criteria for the `fee` relationship to filter by `cancelled_by` being either `null` or `CUSTOMER`
            $whereHasRelations['fee'] = function ($query) {
                $query->whereNull('cancelled_by')
                    ->orWhere('cancelled_by', '=', 'CUSTOMER'); // Handle `null` or `CUSTOMER`
            };
            $totalTripRequest[$zone->name] = $this->tripRequestRepository->getBy(criteria: $criteria, whereBetweenCriteria: $whereBetweenCriteria, whereHasRelations: $whereHasRelations)->count();
            $adminCommission = $this->tripRequestRepository->getBy(criteria: $criteriaForStatistics, whereBetweenCriteria: $whereBetweenCriteria, whereHasRelations: $whereHasRelations, relations: ['fee'])->sum('fee.admin_commission');
            $vatTax = $this->tripRequestRepository->getBy(criteria: $criteriaForStatistics, whereBetweenCriteria: $whereBetweenCriteria, whereHasRelations: $whereHasRelations, relations: ['fee'])->sum('fee.vat_tax');
            $totalAdminCommission[$zone->name] = number_format($adminCommission - $vatTax, $points, '.', '');
            $totalTax[$zone->name] = number_format($vatTax, $points, '.', '');
        }
        return [
            'label' => $zones->pluck('name')->toArray(),
            'totalTripRequest' => $totalTripRequest,
            'totalAdminCommission' => $totalAdminCommission,
            'totalVatTax' => $totalTax
        ];
    }

    public function getDateRideTypeWiseEarningStatistics(array $data)
    {
        $totalAdminCommission = [];
        $points = (int)getSession('currency_decimal_point') ?? 0;
        $date = getDateRange($data['date'] ?? ALL_TIME);
        $whereBetweenCriteria = [
            'created_at' => [$date['start'], $date['end']],
        ];
        $type = [PARCEL, RIDE_REQUEST, RIDE_REQUEST];
        $rideType = [PARCEL, RIDE_REQUEST, SCHEDULED];
        $rideRequestType = ['regular', 'scheduled'];
        for ($i = 0; $i <= count($type) - 1; $i++) {
            $adminCommission = $this->tripRequestRepository->getRidesBy(data: ['type' => $type[$i], 'ride_request_type' => $type[$i] != PARCEL ? $rideRequestType[$i - 1] : null, 'payment_status' => true, 'whereHasRelation' => true], whereBetweenCriteria: $whereBetweenCriteria)->sum('fee.admin_commission');
            $vatTax = $this->tripRequestRepository->getRidesBy(data: ['type' => $type[$i], 'ride_request_type' => $type[$i] != PARCEL ? $rideRequestType[$i - 1] : null, 'payment_status' => true, 'whereHasRelation' => true], whereBetweenCriteria: $whereBetweenCriteria)->sum('fee.vat_tax');
            $totalAdminCommission[$rideType[$i]] = number_format($adminCommission, $points, '.', '');
        }
        return [
            'label' => $rideType,
            'totalAdminCommission' => $totalAdminCommission,
        ];
    }

    public function getDateZoneWiseExpenseStatistics(array $data)
    {
        $zones = $this->zoneRepository->getBy(withTrashed: true);
        $totalExpense = [];
        $totalTripRequest = [];
        $points = (int)getSession('currency_decimal_point') ?? 0;
        $date = getDateRange($data['date'] ?? ALL_TIME);
        $whereBetweenCriteria = [
            'created_at' => [$date['start'], $date['end']],
        ];
        foreach ($zones as $zone) {
            $criteria = [
                'zone_id' => $zone->id
            ];
            $criteriaForStatistics = [
                'zone_id' => $zone->id,
                'payment_status' => PAID
            ];
            $whereHasRelations = [];

            // Add criteria for the `fee` relationship to filter by `cancelled_by` being either `null` or `CUSTOMER`
            $whereHasRelations['fee'] = function ($query) {
                $query->whereNull('cancelled_by')
                    ->orWhere('cancelled_by', '=', 'CUSTOMER'); // Handle `null` or `CUSTOMER`
            };
            $totalTripRequest[$zone->name] = $this->tripRequestRepository->getBy(criteria: $criteria, whereBetweenCriteria: $whereBetweenCriteria, whereHasRelations: $whereHasRelations)->count();
            $adminCouponExpense = $this->tripRequestRepository->getBy(criteria: $criteriaForStatistics, whereBetweenCriteria: $whereBetweenCriteria, whereHasRelations: $whereHasRelations)->sum('coupon_amount');
            $adminDiscountExpense = $this->tripRequestRepository->getBy(criteria: $criteriaForStatistics, whereBetweenCriteria: $whereBetweenCriteria, whereHasRelations: $whereHasRelations)->sum('discount_amount');
            $totalExpense[$zone->name] = number_format($adminCouponExpense + $adminDiscountExpense, $points, '.', '');
        }
        return [
            'label' => $zones->pluck('name')->toArray(),
            'totalTripRequest' => $totalTripRequest,
            'totalExpense' => $totalExpense,
        ];
    }

    public function getDateRideTypeWiseExpenseStatistics(array $data)
    {
        $totalExpense = [];
        $points = (int)getSession('currency_decimal_point') ?? 0;
        $date = getDateRange($data['date'] ?? ALL_TIME);
        $whereBetweenCriteria = [
            'created_at' => [$date['start'], $date['end']],
        ];
        $type = [PARCEL, RIDE_REQUEST, RIDE_REQUEST];
        $rideType = [PARCEL, RIDE_REQUEST, SCHEDULED];
        $rideRequestType = ['regular', 'scheduled'];
        for ($i = 0; $i <= count($type) - 1; $i++) {

            $adminCouponExpense = $this->tripRequestRepository->getRidesBy(data: ['type' => $type[$i], 'ride_request_type' => $type[$i] != PARCEL ? $rideRequestType[$i - 1] : null, 'payment_status' => true, 'whereHasRelation' => true], whereBetweenCriteria: $whereBetweenCriteria)->sum('coupon_amount');
            $adminDiscountExpense = $this->tripRequestRepository->getRidesBy(data: ['type' => $type[$i], 'ride_request_type' => $type[$i] != PARCEL ? $rideRequestType[$i - 1] : null, 'payment_status' => true, 'whereHasRelation' => true], whereBetweenCriteria: $whereBetweenCriteria)->sum('discount_amount');
            $totalExpense[$rideType[$i]] = number_format($adminCouponExpense + $adminDiscountExpense, $points, '.', '');
        }
        return [
            'label' => $rideType,
            'totalExpense' => $totalExpense,
        ];
    }

    public function getLeaderBoard(array $data, $limit = null, $offset = null)
    {
        if ($data['user_type'] == CUSTOMER) {
            $userIdColumn = 'customer_id';
        } else {
            $userIdColumn = 'driver_id';
        }
        $criteria = [];
        if (array_key_exists('zone', $data) && $data['zone'] != 'all') {
            $criteria = array_merge($criteria, ['zone_id' => $data['zone']]);
        }
        if (array_key_exists('driver_id', $data)) {
            $criteria = array_merge($criteria, ['driver_id' => $data['driver_id']]);

        }
        $whereBetweenCriteria = [];
        if (array_key_exists('data', $data) && $data['data'] != ALL_TIME) {
            $date = getDateRange($data['data']);
            $whereBetweenCriteria = [
                'created_at' => [$date['start'], $date['end']],
            ];
        }
        return $this->tripRequestRepository->getLeaderBoard(userType: $userIdColumn, criteria: $criteria, whereBetweenCriteria: $whereBetweenCriteria, relations: [$data['user_type']], limit: $limit, offset: $offset);
    }


    public function storeTrip(array $attributes): Model
    {
        try {

            DB::beginTransaction();
            $tripData = [];
            $tripData['customer_id'] = $attributes['customer_id'] ?? null;
            $tripData['vehicle_category_id'] = $attributes['vehicle_category_id'] ?? null;
            $tripData['zone_id'] = $attributes['zone_id'] ?? null;
            $tripData['area_id'] = $attributes['area_id'] ?? null;
            $tripData['actual_fare'] = $attributes['estimated_fare'];
            $tripData['estimated_fare'] = $attributes['estimated_fare'] ?? 0;
            $tripData['estimated_distance'] = $attributes['estimated_distance'] ?? null;
            $tripData['payment_method'] = $attributes['payment_method'] ?? null;
            $tripData['note'] = $attributes['note'] ?? null;
            $tripData['type'] = $attributes['type'];
            $tripData['entrance'] = $attributes['entrance'] ?? null;
            $tripData['encoded_polyline'] = $attributes['encoded_polyline'] ?? null;
            $trip = $this->tripRequestRepository->create($tripData);

            $trip->tripStatus()->create([
                'customer_id' => $attributes['customer_id'],
                'pending' => now()
            ]);

            $coordinates = [
                'pickup_coordinates' => $attributes['pickup_coordinates'],
                'start_coordinates' => $attributes['pickup_coordinates'],
                'destination_coordinates' => $attributes['destination_coordinates'],
                'pickup_address' => $attributes['pickup_address'],
                'destination_address' => $attributes['destination_address'],
                'customer_request_coordinates' => $attributes['customer_request_coordinates']
            ];
            $int_coordinates = null;

            if (!is_null($int_coordinates)) {
                foreach ($int_coordinates as $key => $ic) {
                    if ($key == 0) {
                        $coordinates['int_coordinate_1'] = new Point($ic[0], $ic[1]);
                    } elseif ($key == 1) {
                        $coordinates['int_coordinate_2'] = new Point($ic[0], $ic[1]);
                    }
                }
            }
            $coordinates['intermediate_coordinates'] = $attributes['intermediate_coordinates'] ?? null;
            $coordinates['intermediate_addresses'] = $attributes['intermediate_addresses'] ?? null;

            $trip->coordinate()->create($coordinates);
            $trip->fee()->create();
            $delay_time = $trip->time()->create([
                'estimated_time' => $attributes['estimated_time']
            ]);

            if ($attributes['type'] == 'parcel') {
                $trip->parcel()->create([
                    'payer' => $attributes['payer'],
                    'weight' => $attributes['weight'],
                    'parcel_category_id' => $attributes['parcel_category_id'],
                ]);

                $sender = [
                    'name' => $attributes['sender_name'],
                    'contact_number' => $attributes['sender_phone'],
                    'address' => $attributes['sender_address'],
                    'user_type' => 'sender'
                ];
                $receiver = [
                    'name' => $attributes['receiver_name'],
                    'contact_number' => $attributes['receiver_phone'],
                    'address' => $attributes['receiver_address'],
                    'user_type' => 'receiver'
                ];
                $trip->parcelUserInfo()->createMany([$sender, $receiver]);
            }

            DB::commit();
        } catch (\Exception $e) {
            //throw $th;
            DB::rollback();
            abort(403, message: $e->getMessage());
        }

        return $trip;
    }


    public function pendingParcelList(array $attributes)
    {
        return $this->tripRequestRepository->pendingParcelList($attributes);
    }

    public function updateRelationalTable($attributes)
    {
        return $this->tripRequestRepository->updateRelationalTable($attributes);
    }


    public function findOneWithAvg(array $criteria = [], array $relations = [], array $withCountQuery = [], bool $withTrashed = false, bool $onlyTrashed = false, array $withAvgRelation = []): ?Model
    {

        return $this->tripRequestRepository->findOneWithAvg($criteria, $relations, $withCountQuery, $withTrashed, $onlyTrashed, $withAvgRelation);
    }


    public function getWithAvg(array $criteria = [], array $searchCriteria = [], array $whereInCriteria = [], array $relations = [], array $orderBy = [], ?int $limit = null, ?int $offset = null, bool $onlyTrashed = false, bool $withTrashed = false, array $withCountQuery = [], array $withAvgRelation = [], array $whereBetweenCriteria = [], array $whereNotNullCriteria = []): Collection|LengthAwarePaginator
    {
        return $this->tripRequestRepository->getWithAvg($criteria, $searchCriteria, $whereInCriteria, $relations, $orderBy, $limit, $offset, $onlyTrashed, $withTrashed, $withCountQuery, $withAvgRelation, $whereBetweenCriteria, $whereNotNullCriteria);
    }

    public function getPendingRides($attributes): mixed
    {
        return $this->tripRequestRepository->getPendingRides($attributes);
    }


    public function makeRideRequest($request, $pickupCoordinates): mixed
    {
        $save_trip = $this->storeTrip(attributes: $request->request->all());

        $search_radius = (float)get_cache('search_radius') ?? (float)5;
        // Find drivers list based on pickup locations
        $find_drivers = $this->findNearestDrivers(
            latitude: $pickupCoordinates[0],
            longitude: $pickupCoordinates[1],
            zoneId: $request->header('zoneId'),
            radius: $search_radius,
            vehicleCategoryId: $request->vehicle_category_id
        );
        $saveTripType = $save_trip->type == RIDE_REQUEST ? RIDE_REQUEST : 'parcel_request';
        //Send notifications to drivers
        if (!empty($find_drivers)) {
            $push = getNotification('new_' . $saveTripType);
            $notification = [
                'title' => translate($push['title']),
                'description' => translate($push['description']),
                'status' => $push['status'],
                'ride_request_id' => $save_trip->id,
                'type' => $save_trip->type,
                'action' => $push['action'],
                // Shown on the driver's ringing request alert.
                'pickup_address' => (string)($save_trip->coordinate?->pickup_address ?? ''),
                'estimated_fare' => getCurrencyFormat((float)($save_trip->estimated_fare ?? 0)),
            ];
            $notify = [];
            foreach ($find_drivers as $key => $value) {
                broadcast(new RideRequestEvent(user: $value, data: $notification));
                if ($value->user?->fcm_token) {
                    $notify[$key]['user_id'] = $value->user->id;
                    $notify[$key]['trip_request_id'] = $save_trip->id;
                }
            }

            if (!empty($notify)) {

                dispatch(new SendPushNotificationJob($notification, $find_drivers))->onQueue('high');
                $this->tempTripNotificationService->create(['data' => $notify]);
            }
        }
        //Send notifications to admins
        if (!is_null(businessConfig('server_key', NOTIFICATION_SETTINGS))) {
            sendTopicNotification(
                'admin_notification',
                translate('new_request_notification'),
                translate('new_request_has_been_placed'),
                'null',
                $save_trip->id,
                $request->type
            );
        }

        $trip = new TripRequestResource($save_trip);
        return $trip;
    }


    public function allNearestDrivers($latitude, $longitude, $zoneId = null, $radius = 5, $vehicleCategoryId = null): mixed
    {
        /*
         * replace 6371000 with 6371 for kilometer and 3956 for miles
         */
        $attributes = [
            'latitude' => $latitude,
            'longitude' => $longitude,
            'radius' => $radius,
            'zone_id' => $zoneId,
        ];
        if ($vehicleCategoryId) {
            $attributes['vehicle_category_id'] = $vehicleCategoryId;
        }
        return $this->userLastLocationRepository->getNearestDrivers($attributes);
    }


    public function validateDiscount($trip, $response, $tripId, $cuponId)
    {
        $admin_trip_commission = \Modules\TripManagement\Lib\TripCommission::forTrip($trip);
        $vat_percent = (float)get_cache('vat_percent') ?? 1;
        $final_fare_without_tax = ($trip->paid_fare - $trip->fee->vat_tax - $trip->fee->tips) - $response['discount'];
        $vat = ($vat_percent * $final_fare_without_tax) / 100;
        $admin_commission = (($final_fare_without_tax * $admin_trip_commission) / 100) + $vat;
        $updateTrip = $this->findOne(id: $tripId);
        $updateTrip->coupon_id = $cuponId;
        $updateTrip->coupon_amount = $response['discount'];
        $updateTrip->paid_fare = $final_fare_without_tax + $vat + $trip->fee->tips;
        $updateTrip->fee()->update([
            'vat_tax' => $vat,
            'admin_commission' => $admin_commission
        ]);
        $updateTrip->save();

        $push = getNotification('coupon_applied');
        sendDeviceNotification(
            fcm_token: $trip->driver->fcm_token,
            title: translate(key: $push['title'], locale: $trip?->driver?->current_language_key),
            description: textVariableDataFormat(value: $push['description'], approximateAmount: set_currency_symbol($response['discount']), locale: $trip?->driver?->current_language_key),
            status: $push['status'],
            ride_request_id: $trip->id,
            type: $trip->type,
            notification_type: 'coupon',
            action: $push['action'],
            user_id: $trip->driver->id
        );

        $trip = new TripRequestResource($trip->append('distance_wise_fare'));

        return $trip;
    }


    public function handleCancelledTrip($trip, $attributes, $tripId)
    {
        $data = $this->tempTripNotificationService->findOneBy(criteria: [
            'trip_request_id' => $tripId
        ], relations: ['user']);
        $push = getNotification('trip_canceled');
        if (!empty($data)) {
            if ($trip->driver_id) {
                if (!is_null($trip->driver->fcm_token)) {
                    sendDeviceNotification(
                        fcm_token: $trip->driver->fcm_token,
                        title: translate($push['title']),
                        description: translate(textVariableDataFormat(value: $push['description'])),
                        status: $push['status'],
                        ride_request_id: $tripId,
                        type: $trip->type,
                        action: $push['action'],
                        user_id: $trip->driver->id
                    );
                }
                $this->driverDetailService->updatedBy(criteria: ['user_id' => $trip->driver_id], data: ['availability_status' => 'available']);
                $attributes['driver_id'] = $trip->driver_id;
            } else {
                $notification = [
                    'title' => translate($push['title']),
                    'description' => translate($push['description']),
                    'status' => $push['status'],
                    'ride_request_id' => $trip->id,
                    'type' => $trip->type,
                    'action' => $push['action']
                ];
                \App\Lib\AfterAnswer::tell($notification, $data);
            }
            $this->tempTripNotificationService->delete(id: $trip->id);
        }
    }


    public function handleCompletedTrip($trip, $request, $attributes)
    {
        if ($request->status == 'cancelled') {
            $attributes['fee']['cancelled_by'] = 'customer';
        }
        $attributes['coordinate']['drop_coordinates'] = tripDropPoint($trip, $request->status == 'completed');

        $this->driverDetailService->updatedBy(criteria: ['user_id' => $trip->driver_id], data: ['availability_status' => 'available']);
        //Get status wise notification message
        $push = getNotification('trip_' . $request->status);
        if (!is_null($trip->driver->fcm_token)) {
            sendDeviceNotification(
                fcm_token: $trip->driver->fcm_token,
                title: translate($push['title']),
                description: translate(textVariableDataFormat(value: $push['description'])),
                status: $push['status'],
                ride_request_id: $request['trip_request_id'],
                type: $trip->type,
                action: $push['action'],
                user_id: $trip->driver->id
            );
        }
    }


    public function handleCustomerRideStatusUpdate($trip, $request, $attributes)
    {
        DB::beginTransaction();
        if ($request->status == 'cancelled' && $trip->driver_id && $trip->current_status == ONGOING) {
            $this->updateRelationalTable($attributes);
            $this->cancellationPercentChecker(auth('api')->user());
            $this->completedRideChecker($trip->driver);
        } elseif ($request->status == 'completed' && $trip->driver_id && $trip->current_status == ONGOING) {
            $this->updateRelationalTable($attributes);
            $this->completedRideChecker(auth('api')->user());
            $this->completedRideChecker($trip->driver);
        } else {
            $this->updateRelationalTable($attributes);
        }
        DB::commit();
        return $trip;
    }


    public function removeCouponData($trip)
    {
        $coupon = $this->couponService->findOne(id: $trip->coupon_id);
        $coupon->decrement('total_used');
        $coupon->total_amount -= $trip->coupon_amount;
        $coupon->save();


        $trip = $this->findOne(id: $trip->id);
        $vat_percent = (float)get_cache('vat_percent') ?? 1;
        $final_fare_without_tax = ($trip->paid_fare - $trip->fee->vat_tax - $trip->fee->tips) + $trip->coupon_amount;
        $vat = ($vat_percent * $final_fare_without_tax) / 100;
        $trip->coupon_id = null;
        $trip->coupon_amount = 0;
        $trip->paid_fare = $final_fare_without_tax + $vat + $trip->fee->tips;
        $trip->fee()->update([
            'vat_tax' => $vat
        ]);
        $trip->save();
    }


    public function getCustomerIncompleteRide(): mixed
    {
        $trip = $this->tripRequestRepository->findOneBy(criteria: ['customer_id' => auth('api')->id(), 'type' => RIDE_REQUEST], relations: [
            'customer', 'driver', 'vehicleCategory', 'vehicleCategory.tripFares', 'vehicle', 'coupon', 'time',
            'coordinate', 'fee', 'tripStatus', 'zone', 'vehicle.model', 'fare_biddings', 'parcel', 'parcelUserInfo'
        ]);
        if (
            !$trip ||
            ($trip->current_status == CANCELLED) ||
            ($trip->current_status == COMPLETED) ||
            ($trip->driver_id && $trip->fee->cancelled_by == 'customer') ||
            ($trip->driver_id && ($trip->current_status == COMPLETED || $trip->current_status == CANCELLED) && $trip->payment_status == PAID)
        ) {
            return null;
        }

        return $trip;
    }


    public function getDriverIncompleteRide(): mixed
    {
        $trip = $this->findOneWithAvg(criteria: ['driver_id' => auth()->guard('api')->id()], relations: ['tripStatus', 'customer', 'driver', 'time', 'coordinate', 'time', 'fee'], withAvgRelation: ['customerReceivedReviews', 'rating']);

        if (
            !$trip || $trip->fee->cancelled_by == 'driver' ||
            (!$trip->driver_id && $trip->current_status == 'cancelled') ||
            ($trip->driver_id && $trip->payment_status == PAID)
        ) {
            return null;
        }
        return $trip;
    }

    public function revokeSuspendedDriverAccess(int|string $driverId): void
    {
        $suspendedDriver = $this->userRepository->findOneBy(criteria: ['id' => $driverId, 'is_active' => 0]);
        if (!$suspendedDriver || $this->tripRequestRepository->hasUnsettledTripForDriver($driverId)) {
            return;
        }

        foreach ($suspendedDriver->tokens as $token) {
            $token->revoke();
        }

        $this->driverDetailService->suspendOffline($driverId);

        if ($suspendedDriver->fcm_token) {
            $push = getNotification('driver_suspended', 'driver');
            sendDeviceNotification(
                fcm_token: $suspendedDriver->fcm_token,
                title: translate(key: $push['title'], locale: $suspendedDriver->current_language_key),
                description: textVariableDataFormat(value: $push['description'], userName: $suspendedDriver->first_name . ' ' . $suspendedDriver->last_name, sentTime: pushSentTime($suspendedDriver->updated_at), locale: $suspendedDriver->current_language_key),
                status: $push['status'],
                notification_type: 'driver',
                action: $push['action'],
                user_id: $suspendedDriver->id
            );
        }
    }


    public function handleDriverStatusUpdate($request, $trip)
    {
        $attributes = [
            'column' => 'id',
            'value' => $request['trip_request_id'],
            'trip_status' => $request['status']
        ];
        DB::beginTransaction();
        if ($request->status == 'completed' || $request->status == 'cancelled') {
            if ($request->status == 'cancelled') {
                $attributes['fee']['cancelled_by'] = 'driver';
            }
            $attributes['coordinate']['drop_coordinates'] = tripDropPoint($trip, $request->status == 'completed');

            $this->driverDetailService->updatedBy(criteria: ['user_id' => auth('api')->id()], data: ['availability_status' => 'available']);
        }

        $data = $this->updateRelationalTable($attributes);


        if ($request->status == 'cancelled') {
            $this->cancellationPercentChecker(auth('api')->user());
            $this->completedRideChecker($trip->customer);
        } elseif ($request->status == 'completed') {
            $this->completedRideChecker(auth('api')->user());
            $this->completedRideChecker($trip->customer);
        }

        DB::commit();
        //Get status wise notification message
        if ($trip->type == 'parcel') {
            $action = 'parcel_' . $request->status;
        } else {
            $action = 'ride_' . $request->status;
        }
        $push = getNotification($action);
        sendDeviceNotification(
            fcm_token: $trip->customer->fcm_token,
            title: translate($push['title']),
            description: translate(textVariableDataFormat(value: $push['description'])),
            status: $push['status'],
            ride_request_id: $request['trip_request_id'],
            type: $trip->type,
            action: $action,
            user_id: $trip->customer->id
        );


        return $data;
    }


    public function getTripOverview($data)
    {

        if ($data['filter'] == THIS_WEEK) {
            $dateRange = THIS_WEEK;
        }
        if ($data['filter'] == LAST_WEEK) {
            $dateRange = LAST_WEEK;
        }

        switch ($dateRange) {
            case LAST_WEEK:
                $startDate = Carbon::now()->startOfWeek();
                $endDate = Carbon::now()->endOfWeek();
                break;
            default:
                $startDate = Carbon::now()->subWeek()->startOfWeek();
                $endDate = Carbon::now()->subWeek()->endOfWeek();
        }
        $period = CarbonPeriod::create($startDate, $endDate);

        $whereBetweenCriteria = [
            'created_at' => [$startDate, $endDate],
        ];
        $trips = $this->tripRequestRepository->getBy(criteria: ['driver_id' => auth('api')->id()], whereBetweenCriteria: $whereBetweenCriteria);
        $day = ['Mon', 'Tues', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];

        $incomeStat = [];
        foreach ($period as $key => $p) {
            $incomeStat[$day[$key]] = $trips
                ->whereBetween('created_at', [$p->copy()->startOfDay(), $p->copy()->endOfDay()])
                ->sum('estimated_fare');
        }
        $totalReviews = $this->reviewRepository->getBy(whereBetweenCriteria: $whereBetweenCriteria);
        return [
            'totalReviews' => $totalReviews,
            'trips' => $trips,
            'incomeStat' => $incomeStat
        ];

    }

    public function getPopularTips()
    {
        // Counts every trip with a tip, and the app asks on every launch: once an hour is plenty.
        // 0 stands for "no tips yet": the cache does not keep null.
        $tips = \Illuminate\Support\Facades\Cache::remember('customer_popular_tips', 3600,
            fn () => $this->tripRequestRepository->getPopularTips()?->tips ?? 0);
        return $tips ? (object)['tips' => $tips] : null;
    }

    public function sendParcelTrackingLinkToReceiver($user, $message): bool
    {
        $dataValues = $this->settingRepository->getBy(criteria: ['settings_type' => SMS_CONFIG]);
        if ($dataValues->where('live_values.status', 1)->isNotEmpty()) {
            try {
                self::send($user->phone, $message);
                return true;
            } catch (\Exception $exception) {
                return false;
            }
        }
        return false;
    }

    public function getTripHeatMapCompareDataBy(array $data)
    {
        $criteria = [
            'zone_id' => $data['zone_id']
        ];

        $date = getCustomDateRange($data['date_range']);
        $startDate = $date['start'];
        $endDate = $date['end'];
        $whereBetweenCriteria = [
            'created_at' => [$date['start'], $date['end']],
        ];

        return $this->tripRequestRepository->getTripHeatMapCompareDataBy(criteria: $criteria, whereBetweenCriteria: $whereBetweenCriteria, startDate: $startDate, endDate: $endDate);
    }


    public function getTripHeatMapCompareZoneDateWiseEarningStatistics(array $data)
    {
        $criteria = [
            'zone_id' => $data['zone_id']
        ];
        $date = getCustomDateRange($data['date_range']);
        $startDate = $date['start'];
        $endDate = $date['end'];
        $whereBetweenCriteria = [
            'created_at' => [$date['start'], $date['end']],
        ];
        $criteriaForCommission = array_merge($criteria, [
            'payment_status' => PAID
        ]);

        $totalTripRequest = [];
        $totalAdminCommission = [];
        $label = [];
        $points = (int)getSession('currency_decimal_point') ?? 0;
        // Adjust to the beginning of the week (Monday)
        $startOfWeek = $startDate->copy()->startOfWeek(Carbon::MONDAY);
        $endOfWeek = $endDate->copy()->startOfWeek(Carbon::MONDAY);
        // Determine if the custom date range is for today, this month, or this year
        if ($startDate->isSameDay($endDate)) {
            // Logic for TODAY
            $label = [
                "6:00 am",
                "8:00 am",
                "10:00 am",
                "12:00 pm",
                "2:00 pm",
                "4:00 pm",
                "6:00 pm",
                "8:00 pm",
                "10:00 pm",
                "12:00 am",
                "2:00 am",
                "4:00 am"
            ];
            $startTime = strtotime('6:00 AM');
            for ($i = 0; $i < 12; $i++) {
                $totalTripRequest[$i] = $this->tripRequestRepository->getZoneWiseEarning(criteria: $criteria, whereBetweenCriteria: $whereBetweenCriteria, startDate: $startDate, startTime: $startTime)->count();
                $adminCommission = $this->tripRequestRepository->getZoneWiseEarning(criteria: $criteriaForCommission, whereBetweenCriteria: $whereBetweenCriteria, relations: ['fee'], startDate: $startDate, startTime: $startTime)->sum('fee.admin_commission');
                $totalAdminCommission[$i] = number_format($adminCommission, $points, '.', '');
                $startTime = strtotime('+2 hours', $startTime);
            }
        } elseif ($startOfWeek->isSameWeek($endOfWeek)) {
            $start = $startOfWeek->copy()->startOfWeek(CarbonInterface::MONDAY);
            for ($i = 1; $i <= 7; $i++) {
                if ($start >= $startDate && $start <= $endDate) {
                    $totalTripRequest[$i] = $this->tripRequestRepository->getZoneWiseEarning(criteria: $criteria, whereBetweenCriteria: $whereBetweenCriteria, startDate: $start, endDate: $start)->count();
                    $adminCommission = $this->tripRequestRepository->getZoneWiseEarning(criteria: $criteriaForCommission, whereBetweenCriteria: $whereBetweenCriteria, relations: ['fee'], startDate: $start, endDate: $start)->sum('fee.admin_commission');
                    $totalAdminCommission[$i] = number_format($adminCommission, $points, '.', '');
                } else {
                    $totalTripRequest[$i] = 0;
                    $totalAdminCommission[$i] = 0;
                }

                $label[] = $start->format("D");
                $start = $start->addDays(1);
            }
        } elseif ($startDate->isSameMonth($endDate)) {
            // Logic for THIS_MONTH
            $label = [
                "Day 1-7",
                "Day 8-14",
                "Day 15-21",
                "Day 22-" . now()->daysInMonth . "",
            ];
            $start = $startDate->copy()->startOfMonth();
            $end = $start->copy()->addDays(6);
            $remainingDays = $startDate->daysInMonth - 28;
            for ($i = 1; $i <= 4; $i++) {
                if ($start < $startDate && $end <= $endDate) {
                    // Current range starts before and ends within the given range
                    $totalTripRequest[$i] = $this->tripRequestRepository->getZoneWiseEarning(criteria: $criteria, whereBetweenCriteria: $whereBetweenCriteria, startDate: $startDate, endDate: $end)->count();
                    $adminCommission = $this->tripRequestRepository->getZoneWiseEarning(criteria: $criteriaForCommission, whereBetweenCriteria: $whereBetweenCriteria, relations: ['fee'], startDate: $startDate, endDate: $end)->sum('fee.admin_commission');
                    $totalAdminCommission[$i] = number_format($adminCommission, $points, '.', '');
                } elseif ($start >= $startDate && $end > $endDate) {
                    // Current range starts within and ends after the given range
                    $totalTripRequest[$i] = $this->tripRequestRepository->getZoneWiseEarning(criteria: $criteria, whereBetweenCriteria: $whereBetweenCriteria, startDate: $start, endDate: $endDate)->count();
                    $adminCommission = $this->tripRequestRepository->getZoneWiseEarning(criteria: $criteriaForCommission, whereBetweenCriteria: $whereBetweenCriteria, relations: ['fee'], startDate: $start, endDate: $endDate)->sum('fee.admin_commission');
                    $totalAdminCommission[$i] = number_format($adminCommission, $points, '.', '');
                } elseif ($start >= $startDate && $end <= $endDate) {
                    // Current range is completely within the given range
                    $totalTripRequest[$i] = $this->tripRequestRepository->getZoneWiseEarning(criteria: $criteria, whereBetweenCriteria: $whereBetweenCriteria, startDate: $start, endDate: $end)->count();
                    $adminCommission = $this->tripRequestRepository->getZoneWiseEarning(criteria: $criteriaForCommission, whereBetweenCriteria: $whereBetweenCriteria, relations: ['fee'], startDate: $start, endDate: $end)->sum('fee.admin_commission');
                    $totalAdminCommission[$i] = number_format($adminCommission, $points, '.', '');
                } elseif ($start < $startDate && $end > $startDate) {
                    // Current range overlaps the start of the given range
                    $totalTripRequest[$i] = $this->tripRequestRepository->getZoneWiseEarning(criteria: $criteria, whereBetweenCriteria: $whereBetweenCriteria, startDate: $startDate, endDate: $end)->count();
                    $adminCommission = $this->tripRequestRepository->getZoneWiseEarning(criteria: $criteriaForCommission, whereBetweenCriteria: $whereBetweenCriteria, relations: ['fee'], startDate: $startDate, endDate: $end)->sum('fee.admin_commission');
                    $totalAdminCommission[$i] = number_format($adminCommission, $points, '.', '');
                } elseif ($start < $endDate && $end > $endDate) {
                    // Current range overlaps the end of the given range
                    $totalTripRequest[$i] = $this->tripRequestRepository->getZoneWiseEarning(criteria: $criteria, whereBetweenCriteria: $whereBetweenCriteria, startDate: $start, endDate: $endDate)->count();
                    $adminCommission = $this->tripRequestRepository->getZoneWiseEarning(criteria: $criteriaForCommission, whereBetweenCriteria: $whereBetweenCriteria, relations: ['fee'], startDate: $start, endDate: $endDate)->sum('fee.admin_commission');
                    $totalAdminCommission[$i] = number_format($adminCommission, $points, '.', '');
                } else {
                    // If none of the conditions are met, set totals to zero
                    $totalTripRequest[$i] = 0;
                    $totalAdminCommission[$i] = 0;
                }
                $start = $start->addDays(7);
                $end = $i == 3 ? $end->addDays(7 + $remainingDays) : $end->addDays(7);
            }
        } elseif ($startDate->isSameYear($endDate)) {
            $year = $startDate->year;
            $startDateMonth = $startDate->month;
            $endDateMonth = $endDate->month;
            $label = [
                "Jan", "Feb", "Mar", "Apr", "May", "Jun",
                "Jul", "Aug", "Sep", "Oct", "Nov", "Dec"
            ];
            for ($i = 1; $i <= 12; $i++) {
                if ($i >= $startDateMonth && $i <= $endDateMonth) {
                    if ($startDateMonth == $i && $endDateMonth == $i) {
                        $totalTripRequest[$i] = $this->tripRequestRepository->getZoneWiseEarning(
                            criteria: $criteria,
                            whereBetweenCriteria: $whereBetweenCriteria,
                            startDate: $startDate,
                            endDate: $endDate,
                            month: $i,
                            year: $year
                        )->count();
                        $adminCommission = $this->tripRequestRepository->getZoneWiseEarning(
                            criteria: $criteriaForCommission,
                            whereBetweenCriteria: $whereBetweenCriteria,
                            relations: ['fee'],
                            startDate: $startDate,
                            endDate: $endDate,
                            month: $i,
                            year: $year
                        )->sum('fee.admin_commission');
                        $totalAdminCommission[$i] = number_format($adminCommission, $points, '.', '');
                    } elseif ($startDateMonth == $i && $endDateMonth > $i) {
                        $endDateOfMonth = Carbon::create($year, $i, 1)->endOfMonth();
                        $totalTripRequest[$i] = $this->tripRequestRepository->getZoneWiseEarning(
                            criteria: $criteria,
                            whereBetweenCriteria: $whereBetweenCriteria,
                            startDate: $startDate,
                            endDate: $endDateOfMonth,
                            month: $i,
                            year: $year
                        )->count();
                        $adminCommission = $this->tripRequestRepository->getZoneWiseEarning(
                            criteria: $criteriaForCommission,
                            whereBetweenCriteria: $whereBetweenCriteria,
                            relations: ['fee'],
                            startDate: $startDate,
                            endDate: $endDateOfMonth,
                            month: $i,
                            year: $year
                        )->sum('fee.admin_commission');
                        $totalAdminCommission[$i] = number_format($adminCommission, $points, '.', '');
                    } elseif ($startDateMonth < $i && $endDateMonth > $i) {
                        $startDateOfMonth = Carbon::create($year, $i, 1)->startOfMonth();
                        $endDateOfMonth = Carbon::create($year, $i, 1)->endOfMonth();
                        $totalTripRequest[$i] = $this->tripRequestRepository->getZoneWiseEarning(
                            criteria: $criteria,
                            whereBetweenCriteria: $whereBetweenCriteria,
                            startDate: $startDateOfMonth,
                            endDate: $endDateOfMonth,
                            month: $i,
                            year: $year
                        )->count();
                        $adminCommission = $this->tripRequestRepository->getZoneWiseEarning(
                            criteria: $criteriaForCommission,
                            whereBetweenCriteria: $whereBetweenCriteria,
                            relations: ['fee'],
                            startDate: $startDateOfMonth,
                            endDate: $endDateOfMonth,
                            month: $i,
                            year: $year
                        )->sum('fee.admin_commission');
                        $totalAdminCommission[$i] = number_format($adminCommission, $points, '.', '');
                    } elseif ($startDateMonth < $i && $endDateMonth == $i) {
                        $startDateOfMonth = Carbon::create($year, $i, 1)->startOfMonth();
                        $totalTripRequest[$i] = $this->tripRequestRepository->getZoneWiseEarning(
                            criteria: $criteria,
                            whereBetweenCriteria: $whereBetweenCriteria,
                            startDate: $startDateOfMonth,
                            endDate: $endDate,
                            month: $i,
                            year: $year
                        )->count();
                        $adminCommission = $this->tripRequestRepository->getZoneWiseEarning(
                            criteria: $criteriaForCommission,
                            whereBetweenCriteria: $whereBetweenCriteria,
                            relations: ['fee'],
                            startDate: $startDateOfMonth,
                            endDate: $endDate,
                            month: $i,
                            year: $year
                        )->sum('fee.admin_commission');
                        $totalAdminCommission[$i] = number_format($adminCommission, $points, '.', '');
                    }

                } else {
                    $totalTripRequest[$i] = 0;
                    $totalAdminCommission[$i] = 0;
                }
            }
        } elseif ($startDate->year <= $endDate->year) {
            $startYear = $startDate->year;
            $endYear = $endDate->year;
            for ($i = $startYear; $i <= $endYear; $i++) {
                $label[] = $i;
                if ($i == $startYear && $i == $endYear) {
                    $totalTripRequest[$i] = $this->tripRequestRepository->getZoneWiseEarning(criteria: $criteria, whereBetweenCriteria: $whereBetweenCriteria, startDate: $startDate, endDate: $endDate, year: $i)->count();
                    $adminCommission = $this->tripRequestRepository->getZoneWiseEarning(criteria: $criteriaForCommission, whereBetweenCriteria: $whereBetweenCriteria, relations: ['fee'], startDate: $startDate, endDate: $endDate, year: $i)->sum('fee.admin_commission');
                    $totalAdminCommission[$i] = number_format($adminCommission, $points, '.', '');
                } elseif ($i == $startYear && $i < $endYear) {
                    $endDay = Carbon::create($i, 12, 31)->endOfDay();
                    $totalTripRequest[$i] = $this->tripRequestRepository->getZoneWiseEarning(criteria: $criteria, whereBetweenCriteria: $whereBetweenCriteria, startDate: $startDate, endDate: $endDay, year: $i)->count();
                    $adminCommission = $this->tripRequestRepository->getZoneWiseEarning(criteria: $criteriaForCommission, whereBetweenCriteria: $whereBetweenCriteria, relations: ['fee'], startDate: $startDate, endDate: $endDay, year: $i)->sum('fee.admin_commission');
                    $totalAdminCommission[$i] = number_format($adminCommission, $points, '.', '');
                } elseif ($i > $startYear && $i < $endYear) {
                    $startDay = Carbon::create($i, 11, 11)->startOfDay();
                    $endDay = Carbon::create($i, 12, 31)->endOfDay();
                    $totalTripRequest[$i] = $this->tripRequestRepository->getZoneWiseEarning(criteria: $criteria, whereBetweenCriteria: $whereBetweenCriteria, startDate: $startDay, endDate: $endDay, year: $i)->count();
                    $adminCommission = $this->tripRequestRepository->getZoneWiseEarning(criteria: $criteriaForCommission, whereBetweenCriteria: $whereBetweenCriteria, relations: ['fee'], startDate: $startDay, endDate: $endDay, year: $i)->sum('fee.admin_commission');
                    $totalAdminCommission[$i] = number_format($adminCommission, $points, '.', '');
                } elseif ($i > $startYear && $i == $endYear) {
                    $startDay = Carbon::create($i, 1, 1)->startOfDay();
                    $totalTripRequest[$i] = $this->tripRequestRepository->getZoneWiseEarning(criteria: $criteria, whereBetweenCriteria: $whereBetweenCriteria, startDate: $startDay, endDate: $endDate, year: $i)->count();
                    $adminCommission = $this->tripRequestRepository->getZoneWiseEarning(criteria: $criteriaForCommission, whereBetweenCriteria: $whereBetweenCriteria, relations: ['fee'], startDate: $startDay, endDate: $endDate, year: $i)->sum('fee.admin_commission');
                    $totalAdminCommission[$i] = number_format($adminCommission, $points, '.', '');
                } else {
                    $totalTripRequest[$i] = 0;
                    $totalAdminCommission[$i] = 0;
                }
            }

        }


        return [
            'label' => $label,
            'totalTripRequest' => $totalTripRequest,
            'totalAdminCommission' => $totalAdminCommission
        ];
    }

    public function allRideList(): mixed
    {
        $criteria = ['driver_id' => auth('api')->id(), 'type' => RIDE_REQUEST];
        $relations = ['fee', 'customer'];
        $orderBy = ['created_at' => 'desc'];
        return $this->tripRequestRepository->allRideList($criteria, $relations, $orderBy);
    }

    public function rideWaiting(Model $trip, Model $time): void
    {
        $this->setRidePaused($trip, $time, !$trip->is_paused);
    }

    /**
     * Pauses or resumes a running trip (paid waiting). Idempotent: asking for
     * the state the trip is already in changes nothing and returns false, so
     * a double tap or a retried request can no longer flip it the wrong way.
     * Resuming adds the paused minutes to the trip's idle time, which the
     * final fare charges at the zone's idle fee per minute.
     */
    public function setRidePaused(Model $trip, Model $time, bool $pause): bool
    {
        if ((bool)$trip->is_paused === $pause) {
            return false;
        }
        $now = now();
        $updateTime = ['idle_timestamp' => $now];
        if (!$pause) {
            $updateTime['idle_time'] = (double)$time->idle_time + $this->openPauseMinutes($time, $now);
        }

        $this->tripRequestRepository->update(id: $trip->id, data: ['is_paused' => $pause]);
        $this->tripRequestTimeRepository->update(id: $time->id, data: $updateTime);
        $trip->is_paused = $pause;
        return true;
    }

    /**
     * Ends a pause that is still running (the driver completes or cancels
     * the trip without tapping Resume), so those minutes are charged too.
     */
    public function closeOpenPause(Model $trip): void
    {
        if (!$trip->is_paused) {
            return;
        }
        $time = $this->tripRequestTimeRepository->findOneBy(criteria: ['trip_request_id' => $trip->id]);
        if ($time) {
            $this->setRidePaused($trip, $time, false);
        } else {
            $this->tripRequestRepository->update(id: $trip->id, data: ['is_paused' => false]);
            $trip->is_paused = false;
        }
    }

    private function openPauseMinutes(Model $time, $now): float
    {
        if (!$time->idle_timestamp) {
            return 0;
        }
        return max(0, (float)Carbon::parse($time->idle_timestamp)->diffInMinutes($now));
    }

    public function rideList(array $data = [])
    {
        if (!is_null($data['filter']) && $data['filter'] != CUSTOM_DATE) {
            $date = getDateRange($data['filter']);
        } elseif (!is_null($data['filter'])) {
            $date = getDateRange([
                'start' => $data['start'],
                'end' => $data['end']
            ]);
        }

        $whereBetweenCriteria = [
            'created_at' => [$date['start'], $date['end']],
        ];

        $criteria = [
            'driver_id' => auth('api')->id(),
        ];
        $whereInCriteria = [];
        if (!is_null($data['status']) && $data['status'] != ALL && $data['status'] != SCHEDULED && $data['status'] != ACCEPTED) {
            $whereInCriteria = [
                'current_status' => [$data['status']],
            ];
        }
        if (!is_null($data['status']) && $data['status'] == SCHEDULED) {
            $criteria = array_merge($criteria, ['ride_request_type' => SCHEDULED]);
            $whereInCriteria = [
                'current_status' => [ACCEPTED],
            ];
        } else if (!is_null($data['status']) && $data['status'] == ACCEPTED) {
            $criteria = array_merge(['get_upcoming_trips' => true], $criteria);
        } else if (!is_null($data['status']) && $data['status'] == PENDING) {
            $criteria = array_merge($criteria, [['ride_request_type', '!=', SCHEDULED]]);
        }

        $relations = ['customer', 'vehicle.model', 'vehicleCategory', 'time', 'coordinate', 'fee', 'parcel.parcelCategory', 'parcelRefund'];
        $withAvgRelations = [
            ['relation' => 'driverReceivedReviews', 'column' => 'rating'],
        ];
        $orderBy = ['created_at' => 'desc'];
        return $this->tripRequestRepository->getBy(criteria: $criteria, whereInCriteria: $whereInCriteria, whereBetweenCriteria: $whereBetweenCriteria, withAvgRelations: $withAvgRelations, relations: $relations, orderBy: $orderBy, limit: $data['limit'], offset: $data['offset']);
    }

    public function getPendingParcel(array $data = []): mixed
    {
        $criteria = [
            $data['user_column'] => auth('api')->id(),
            [$data['user_column'], '!=', NULL],
            'type' => PARCEL
        ];

        $relations = ['customer', 'driver', 'vehicleCategory', 'vehicleCategory.tripFares', 'vehicle', 'coupon', 'time',
            'coordinate', 'fee', 'tripStatus', 'zone', 'vehicle.model', 'fare_biddings', 'parcel', 'parcelUserInfo'];
        $orderBy = ['created_at' => 'desc'];

        $limit = $data['limit'];
        $offset = $data['offset'];

        return $this->tripRequestRepository->getPendingParcel(criteria: $criteria, relations: $relations, orderBy: $orderBy, limit: $limit, offset: $offset);
    }

    public function getPendingRide(array $data = []): mixed
    {
        // By where the driver is, not by the area their phone names: every request that has
        // reached this far (Service\DriverSearch), in cities where they may work.
        $criteria = [
            'current_status' => PENDING,
            'is_notification_sent' => 1
        ];
        if (isset($data['no_more_regular_ride'])) {
            $criteria = array_merge($criteria, ['ride_request_type' => SCHEDULED]);
        }
        $reach = SearchSettings::maxKm(Cities::zoneAt($data['driver_locations']->latitude, $data['driver_locations']->longitude)['id'] ?? null);
        $relations = [
            'driver.driverDetails' => [], 'customer' => [], 'ignoredRequests' => [], 'time' => [], 'fee' => [],
            'parcel' => [], 'parcelRefund' => [],
            'fare_biddings' => [['driver_id', '=', auth('api')->id()]],
            'coordinate' => [],
        ];

        $femaleOnlyRideServiceEnabled = (bool)(businessConfig('female_only_ride_service', TRIP_SETTINGS)?->value ?? false);
        if ($femaleOnlyRideServiceEnabled && auth('api')->user()?->gender !== GENDER_FEMALE) {
            $criteria = array_merge($criteria, ['is_female_driver_requested' => 0]);
        }

        $whereHasRelations = [];

        $lat = (float)$data['driver_locations']->latitude;
        $lng = (float)$data['driver_locations']->longitude;
        $whereHasRelations['coordinate'] = fn($query) => $query->whereRaw(
            'ST_Distance_Sphere(pickup_coordinates, POINT(?, ?)) <= COALESCE(trip_requests.search_km, ?) * 1000', [$lng, $lat, $reach]);
        $data['closed_areas'] = DriverPresence::closedAreas((string)auth('api')->id());
        $orderBy = ['created_at' => 'desc'];
        $withAvgRelations = [['customerReceivedReviews', 'rating']];
        return $this->tripRequestRepository->getPendingRide(criteria: $criteria, relations: $relations, whereHasRelations: $whereHasRelations, withAvgRelations: $withAvgRelations, orderBy: $orderBy, attributes: $data);
    }

    public function tripOverview(array $data = []): mixed
    {
        if ($data['filter'] == THIS_WEEK) {
            $start = now()->startOfWeek();
            $end = now()->endOfWeek();
            $day = ['Mon', 'Tues', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];
        }
        if ($data['filter'] == LAST_WEEK) {
            $start = Carbon::now()->subWeek()->startOfWeek();
            $end = Carbon::now()->subWeek()->endOfWeek();
            $day = ['Mon', 'Tues', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];
        }
        if ($data['filter'] == TODAY) {
            $start = Carbon::today()->startOfDay();
            $end = Carbon::today()->endOfDay();
            $day = [
                '6:00 am',
                '10:00 am',
                '2:00 pm',
                '6:00 pm',
                '10:00 pm',
                '2:00 am',
            ];
        }
        $whereBetweenCriteria = [
            'created_at' => [$start, $end],
        ];
        $trips = $this->tripRequestRepository->getBy(criteria: ['driver_id' => auth('api')->id()], whereBetweenCriteria: $whereBetweenCriteria);

        if ($data['filter'] == TODAY) {
            $incomeStat = [];
            $startTime = strtotime('6:00 AM');

            for ($i = 0; $i < 6; $i++) {
                $incomeStat[$day[$i]] = $trips
                    ->whereBetween('created_at', [
                        date('Y-m-d', strtotime(TODAY)) . ' ' . date('H:i:s', $startTime),
                        date('Y-m-d', strtotime(TODAY)) . ' ' . date('H:i:s', strtotime('+4 hours', $startTime))
                    ])
                    ->sum('paid_fare');
                $startTime = strtotime('+4 hours', $startTime);
            }
        } else {
            $period = CarbonPeriod::create($start, $end);
            $whereBetweenCriteria = [
                'created_at' => [$start, $end],
            ];
            $trips = $this->tripRequestRepository->getBy(criteria: ['driver_id' => auth('api')->id()], whereBetweenCriteria: $whereBetweenCriteria);
            $incomeStat = [];
            foreach ($period as $key => $p) {
                $incomeStat[$day[$key]] = $trips
                    ->whereBetween('created_at', [$p->copy()->startOfDay(), $p->copy()->endOfDay()])
                    ->sum('paid_fare');
            }
        }
        $reviewCriteria = [
            'received_by' => auth('api')->id(),
        ];
        $whereBetweenCriteria = [
            'created_at' => [$start, $end],
        ];
        $totalReviews = $this->reviewService->getBy(criteria: $reviewCriteria, whereBetweenCriteria: $whereBetweenCriteria, orderBy: ['created_at' => 'desc']);
        $totalReviews = $totalReviews->count();
        $totalTrips = $trips->count();
        if ($totalTrips == 0) {
            $fallback = 1;
        } else {
            $fallback = $totalTrips;
        }
        $successTrips = $trips->where('current_status', 'completed')->count();
        $cancelTrips = $trips->where('current_status', 'cancelled')->count();
        $totalEarn = $trips->sum('paid_fare');

        return [
            'success_rate' => ($successTrips / $fallback) * 100,
            'total_trips' => $totalTrips,
            'total_earn' => $totalEarn,
            'total_cancel' => $cancelTrips,
            'total_reviews' => $totalReviews,
            'income_stat' => $incomeStat
        ];
    }

    public function updateRideStatus(array $data = []): mixed
    {
        $trip = $data['trip'];
        DB::beginTransaction();
        if ($data['status'] == 'completed' || $data['status'] == 'cancelled') {
            $trip?->tripNavigation()->delete();
            if ($data['status'] == 'cancelled') {
                $data['fee']['cancelled_by'] = 'driver';
                if ($trip->customer->referralCustomerDetails && $trip->customer->referralCustomerDetails->is_used == 0) {
                    $trip->customer->referralCustomerDetails()->update([
                        'is_used' => 1
                    ]);
                    if ($trip->customer?->referralCustomerDetails?->ref_by_earning_amount && $trip->customer?->referralCustomerDetails?->ref_by_earning_amount > 0) {
                        $shareReferralUser = $trip->customer?->referralCustomerDetails?->shareRefferalCustomer;
                        $this->customerReferralEarningTransaction($shareReferralUser, $trip->customer?->referralCustomerDetails?->ref_by_earning_amount);
                        $push = getNotification('referral_reward_received');
                        sendDeviceNotification(fcm_token: $shareReferralUser?->fcm_token,
                            title: translate(key: $push['title'], locale: $shareReferralUser?->current_language_key),
                            description: textVariableDataFormat(value: $push['description'], referralRewardAmount: getCurrencyFormat($trip->customer?->referralCustomerDetails?->ref_by_earning_amount), locale: $shareReferralUser?->current_language_key),
                            status: $push['status'],
                            ride_request_id: $shareReferralUser?->id,
                            notification_type: 'referral_code',
                            action: $push['action'],
                            user_id: $shareReferralUser?->id
                        );
                    }
                }
            }
            $data['coordinate']['drop_coordinates'] = tripDropPoint($trip, $data['status'] == 'completed');
            $drivingMode = resolveDrivingMode($trip?->vehicleCategory?->type);
            $intermediate_coordinate = [];
            if ($trip->coordinate->is_reached_1) {
                if ($trip->coordinate->is_reached_2) {
                    $intermediate_coordinate[1] = [
                        $trip->coordinate->int_coordinate_2->latitude,
                        $trip->coordinate->int_coordinate_2->longitude
                    ];
                }
                $intermediate_coordinate[0] = [
                    $trip->coordinate->int_coordinate_1->latitude,
                    $trip->coordinate->int_coordinate_1->longitude
                ];
                ksort($intermediate_coordinate); // first stop first
            }
            $getRoutes = getRoutes([
                $trip->coordinate->pickup_coordinates->latitude,
                $trip->coordinate->pickup_coordinates->longitude
            ], [$data['coordinate']['drop_coordinates']->latitude, $data['coordinate']['drop_coordinates']->longitude], $intermediate_coordinate, $drivingMode);
            if (array_key_exists('error', $getRoutes)) {
                DB::rollBack();
                return false;
            }
            $driverDetails = $this->driverDetailService->findOneBy(criteria: ['user_id' => auth('api')->id()]);
            if ($trip->type == RIDE_REQUEST && $trip->ride_request_type != SCHEDULED) {
                $driverDetails->ride_count = max(0, $driverDetails->ride_count - 1);
            } else if ($trip->type == PARCEL && ($data['status'] == 'completed' || ($trip->driver_id && $data['status'] == 'cancelled' && $trip->current_status == ACCEPTED))) {
                $driverDetails->parcel_count = max(0, $driverDetails->parcel_count - 1);
            }
            $driverDetails->save();
        }

        if ($data['require_delivery_proof'] ?? false) {
            $trip->proofImage()->updateOrCreate([], ['delivery_proof_images' => $data['upload_delivery_images'] ?? []]);
        }

        if ($data['status'] ?? null) {
            $this->tripRequestRepository->update(id: $trip->id, data: ['current_status' => $data['status']]);
            $trip->tripStatus()->update([
                $data['status'] => now()
            ]);
        }

        if ($data['cancel_reason'] ?? null) {
            $this->tripRequestRepository->update(id: $trip->id, data: ['trip_cancellation_reason' => $data['cancel_reason']]);
        }

        if ($data['driver_id'] ?? null) {
            $this->tripRequestRepository->update(id: $trip->id, data: ['driver_id' => null]);
        }

        if ($data['coordinate'] ?? null) {
            $coordinate = $trip->coordinate;
            if ($coordinate) {
                $coordinate->update([
                    'drop_coordinates' => $data['coordinate']['drop_coordinates'],
                ]);
            }
        }

        if ($data['fee'] ?? null) {
            $trip->fee()->update($data['fee']);
        }
        if ($data['status'] == 'cancelled') {
            $this->customerLevelUpdateChecker($trip->customer);
            $this->driverLevelUpdateChecker(auth('api')->user());
        } elseif ($data['status'] == 'completed') {
            $this->customerLevelUpdateChecker($trip->customer);
            $this->driverLevelUpdateChecker(auth('api')->user());
        }
        if ($trip->driver_id && $data['status'] == 'cancelled' && $trip->current_status == ONGOING && $trip->type == PARCEL) {
            $env = env('APP_MODE');
            $otp = $env != "live" ? '0000' : rand(1000, 9999);
            $trip->otp = $otp;
            if ((businessConfig('do_not_charge_customer_return_fee')?->value ?? 0) == 0 && businessConfig('parcel_return_time_fee_status', PARCEL_SETTINGS)?->value ?? false) {
                $trip->paid_fare = ($trip->paid_fare + $trip->return_fee);
                $trip->due_amount = $trip->return_fee;
            } else {
                $trip->return_fee = 0;
            }

            $trip->current_status = RETURNING;
            $trip->return_time = Carbon::parse($data['return_time'])->second(0);
            $trip->save();
            $trip->tripStatus()->update([
                RETURNING => now()
            ]);
//            if ($trip->cancellation_fee > 0) {
//                $this->driverParcelCancellationTransaction($trip);
//            }
            if (businessConfig('parcel_return_time_fee_status', PARCEL_SETTINGS)?->value ?? false) {
                $trip->lateReturnPenaltyNotification()->create([
                    'sending_notification_at' => $trip->return_time
                ]);
            }

            // A food delivery with Food & Shops refunds off: the delivery fee is not
            // returned to the wallet (nor the rider's share taken back); E-Ride's
            // team settles with the customer.
            $foodWithoutRefunds = !\Modules\StoreManagement\Lib\StoreSettings::refunds()
                && \Modules\StoreManagement\Entities\StoreOrder::where('trip_request_id', $trip->id)->exists();
            if (!$foodWithoutRefunds && $trip?->parcel?->payer === 'sender' && $trip->payment_status == PAID) {
                if ($trip->payment_method === 'cash') {
                    $this->senderCashPaymentDriverParcelCancelReverseTransaction($trip);
                } elseif ($trip->payment_method === 'wallet') {
                    $this->senderWalletPaymentDriverParcelCancelReverseTransaction($trip);
                } else {
                    $this->senderDigitalPaymentDriverParcelCancelReverseTransaction($trip);
                }
                if ((businessConfig('do_not_charge_customer_return_fee')?->value ?? 0) == 0 && businessConfig('parcel_return_time_fee_status', PARCEL_SETTINGS)?->value ?? false) {
                    $trip->update(['payment_status' => PARTIAL_PAID]);
                    $trip->refresh();
                }
            }
        }

        DB::commit();

        return $trip;
    }

    public function getLockedTrip(array $data = []): mixed
    {
        return $this->tripRequestRepository->getLockedTrip(data: $data);
    }

    public function updateTripRequestAction(array $attributes, Model $trip): Model
    {
        if ($trip->ride_request_type === 'regular' && $trip->current_status === PENDING) {
            $data = ['out_for_pickup' => now(), 'accepted' => now()];
        } else {
            $data = [$attributes['current_status'] => now()];
        }
        $trip_request_keys = ['customer_id', 'driver_id', 'vehicle_category_id', 'vehicle_id', 'zone_id', 'estimated_fare',
            'actual_fare', 'extra_fare_amount', 'estimated_distance', 'paid_fare', 'actual_distance', 'accepted_by', 'payment_method',
            'payment_status', 'coupon_id', 'coupon_amount', 'vat_tax', 'additional_charge', 'trx_id', 'note', 'otp', 'rise_request_count',
            'type', 'current_status', 'tips', 'is_paused', 'map_screenshot'];

        $result = [];
        foreach ($trip_request_keys as $key) {
            if ($key === 'current_status' && ($attributes[$key] ?? null) === ACCEPTED && $trip->ride_request_type === 'regular') {
                $result[$key] = 'out_for_pickup';
            } else {
                $result[$key] = $attributes[$key] ?? $trip->$key ?? null;
            }
        }

        if ($attributes['rise_request_count'] ?? null) {
            $trip->increment('rise_request_count');
        }

        $trip->update($result);

        if ($attributes['trip_status'] ?? null) {
            $trip->tripStatus()->update($data);
        }

        if ($attributes['driver_arrival_time'] ?? null) {
            $trip->time()->update(['driver_arrival_time' => $attributes['driver_arrival_time']]);
        }

        if ($attributes['coordinate'] ?? null) {
            $trip->coordinate()->update($attributes['coordinate']);
        }

        return $trip->refresh();
    }

    public function findNearestDrivers(string $latitude, string $longitude, string $zoneId, int|string $radius, ?string $vehicleCategoryId = null, ?string $requestType = null, ?string $rideRequestType = null, int|string|null $parcelWeight = null, bool $femaleDriverOnly = false, ?string $scheduledAt = null): mixed
    {
        $attributes = [
            'latitude' => $latitude,
            'longitude' => $longitude,
            'radius' => $radius,
            'zone_id' => $zoneId,
        ];

        if ($vehicleCategoryId) {
            $attributes['vehicle_category_id'] = $vehicleCategoryId;
        }
        if ($parcelWeight) {
            $attributes['parcel_weight_capacity'] = $parcelWeight;
        }
        if ($requestType) {
            $attributes['service'] = $requestType;
        }
        if ($femaleDriverOnly && (bool)(businessConfig(key: 'female_only_ride_service', settingsType: TRIP_SETTINGS)?->value ?? 0)) {
            $attributes['driver_gender'] = GENDER_FEMALE;
        }

        if ($rideRequestType === SCHEDULED && $scheduledAt) {
            $attributes['availability_at'] = $scheduledAt;
        }

        $maxParcelRequestAcceptLimit = businessConfig(key: 'maximum_parcel_request_accept_limit', settingsType: DRIVER_SETTINGS);
        $maxParcelRequestAcceptLimitStatus = (bool)($maxParcelRequestAcceptLimit?->value['status'] ?? false);
        $maxParcelRequestAcceptLimitCount = (int)($maxParcelRequestAcceptLimit?->value['limit'] ?? 0);
        $driverList = $this->userLastLocationRepository->getNearestDrivers($attributes);
        $isRegularRide = $requestType === RIDE_REQUEST && $rideRequestType === 'regular';
        $isParcel = $requestType === PARCEL && $maxParcelRequestAcceptLimitStatus;

        return $driverList->filter(function ($driver) use ($isRegularRide, $isParcel, $maxParcelRequestAcceptLimitCount) {
            $details = $driver->driverDetails;
            $user = $driver->user;
            if ($isRegularRide) {
                if (($details->ride_count ?? 0) >= 2 || $user->getDriverAcceptedRegularTrip()) {
                    return false;
                }
                $destination = json_decode($user->getDriverOngoingTrip()?->coordinate, true);
                if ($destination && isset($destination['destination_coordinates']['coordinates'])) {
                    $data = [
                        'from_longitude' => (float)$driver->longitude,
                        'from_latitude' => (float)$driver->latitude,
                        'to_longitude' => (float)$destination['destination_coordinates']['coordinates'][0],
                        'to_latitude' => (float)$destination['destination_coordinates']['coordinates'][1],
                    ];
                    if ((distanceCalculator(data: $data) * 1.5) > 1) {
                        return false;
                    }
                }
            }
            if ($isParcel) {
                return ($details->parcel_count ?? 0) < $maxParcelRequestAcceptLimitCount;
            }

            return true;
        })->values();
    }

    public function getIncompleteRide(array $criteria = []): mixed
    {
        $data = ['type' => RIDE_REQUEST, 'customer_id' => auth('api')->id()];

        if (!empty($criteria)) {
            $data = array_merge($data, $criteria);
        }
        $tripRequest = $this->tripRequestRepository->getIncompleteRide(criteria: $data);
        if (!$tripRequest) {
            return null;
        }
        return $this->tripRequestRepository->findOneWithAvg(
            criteria: ['id' => $tripRequest->id],
            relations: ['customer', 'driver', 'vehicleCategory', 'vehicleCategory.tripFares', 'vehicle', 'coupon', 'time',
                'coordinate', 'fee', 'tripStatus', 'zone', 'vehicle.model', 'vehicle.brand', 'fare_biddings', 'parcel', 'parcelUserInfo', 'customerReceivedReviews', 'driverReceivedReviews'],
            withAvgRelation: ['driverReceivedReviews', 'rating']
        );
    }

    public function createRideRequest(array $attributes = []): mixed
    {
        if ($attributes['ride_request_type'] == SCHEDULED) {
            $driverRequestNotifyTime = businessConfig(key: 'driver_request_notify_time', settingsType: SCHEDULE_TRIP_SETTINGS)->value ?? 0;
            $driverRequestNotifyTimeType = businessConfig(key: 'driver_request_notify_time_type', settingsType: SCHEDULE_TRIP_SETTINGS)->value ?? 'minute';
            $scheduled_at = Carbon::parse($attributes['scheduled_at'])->format('Y-m-d H:i:s');
            $scheduled_at = Carbon::createFromFormat('Y-m-d H:i:s', $scheduled_at);
            $sending_notification_at = match ($driverRequestNotifyTimeType) {
                'hour' => $scheduled_at->copy()->subHours($driverRequestNotifyTime),
                'minute' => $scheduled_at->copy()->subMinutes($driverRequestNotifyTime),
                'day' => $scheduled_at->copy()->subDays($driverRequestNotifyTime),
                default => $scheduled_at,
            };
            $sending_notification_at = $sending_notification_at->format('Y-m-d H:i:s');
        }

        $femaleOnlyServiceEnabled = (bool)(businessConfig(key: 'female_only_ride_service', settingsType: TRIP_SETTINGS)?->value ?? 0);
        $isFemaleDriverRequested = $femaleOnlyServiceEnabled && filter_var($attributes['is_female_driver_requested'] ?? false, FILTER_VALIDATE_BOOLEAN);

        $parcelDeliveryProofEnabled = (bool)(businessConfig(key: 'enable_parcel_delivery_proof', settingsType: PARCEL_SETTINGS)?->value ?? 0);
        $isParcelDeliveryProofEnabled = $parcelDeliveryProofEnabled && ($attributes['type'] ?? null) == PARCEL ? 1 : 0;

        try {
            $trip = $this->tripRequestRepository->create([
                'customer_id' => $attributes['customer_id'] ?? null,
                'vehicle_category_id' => $attributes['vehicle_category_id'] ?? null,
                'zone_id' => $attributes['zone_id'] ?? null,
                'area_id' => $attributes['area_id'] ?? null,
                'actual_fare' => $attributes['actual_fare'],
                'estimated_fare' => $attributes['estimated_fare'] ?? 0,
                'return_fee' => $attributes['return_fee'] ?? 0,
                'cancellation_fee' => $attributes['cancellation_fee'] ?? 0,
                'extra_fare_fee' => $attributes['extra_fare_fee'] ?? 0,
                'extra_fare_amount' => $attributes['extra_fare_amount'] ?? 0,
                'surge_percentage' => $attributes['surge_multiplier'],
                'rise_request_count' => $attributes['rise_request_count'] ?? 0,
                'estimated_distance' => str_replace(',', '', $attributes['estimated_distance']) ?? null,
                'route_estimated' => (bool)($attributes['route_estimated'] ?? false),
                'payment_method' => $attributes['payment_method'] ?? null,
                'note' => $attributes['note'] ?? null,
                'pickup_note' => $attributes['pickup_note'] ?? null,
                'type' => $attributes['type'],
                'is_parcel_delivery_proof_enabled' => $isParcelDeliveryProofEnabled,
                'ride_request_type' => $attributes['ride_request_type'] ?? null,
                'is_female_driver_requested' => $isFemaleDriverRequested,
                'is_move' => (bool)($attributes['is_move'] ?? false),
                // Drop fare: a fixed price on this route (DropFareService).
                'drop_fare_id' => $attributes['drop_fare_id'] ?? null,
                'drop_fare_price' => $attributes['drop_fare_price'] ?? null,
                'is_health_ride' => (bool)($attributes['is_health_ride'] ?? false),
                'move_photos' => $attributes['move_photos'] ?? null,
                'voice_note' => $attributes['voice_note'] ?? null,
                'voice_note_seconds' => $attributes['voice_note_seconds'] ?? null,
                'voice_note_text' => $attributes['voice_note_text'] ?? null,
                // How many people ride; for someone else; paid upfront, at a fixed price, E-Ride's fee (decided in the controller).
                'passenger_count' => max(1, (int)($attributes['passenger_count'] ?? 1)),
                'for_someone' => (bool)($attributes['for_someone'] ?? false),
                'rider_name' => $attributes['rider_name'] ?? null,
                'rider_phone' => $attributes['rider_phone'] ?? null,
                'pay_upfront' => (bool)($attributes['pay_upfront'] ?? false),
                'fixed_fare' => (bool)($attributes['fixed_fare'] ?? false),
                'booking_fee' => (float)($attributes['booking_fee'] ?? 0),
                'scheduled_at' => $attributes['scheduled_at'] ?? null,
                'is_notification_sent' => $attributes['ride_request_type'] == SCHEDULED ? 0 : 1,
                'sending_notification_at' => $attributes['ride_request_type'] == SCHEDULED ? $sending_notification_at ?? null : null,
                'entrance' => $attributes['entrance'] ?? null,
                'encoded_polyline' => $attributes['encoded_polyline'] ?? null,
            ]);
            $trip->tripStatus()->create([
                'customer_id' => $attributes['customer_id'],
                'pending' => now()
            ]);

            $coordinates = [
                'pickup_coordinates' => $attributes['pickup_coordinates'],
                'start_coordinates' => $attributes['pickup_coordinates'],
                'destination_coordinates' => $attributes['destination_coordinates'],
                'pickup_address' => $attributes['pickup_address'],
                'destination_address' => $attributes['destination_address'],
                'customer_request_coordinates' => $attributes['customer_request_coordinates']
            ];
            $int_coordinates = json_decode((string)($attributes['intermediate_coordinates'] ?? ''));
            if (!is_null($int_coordinates)) {
                foreach ($int_coordinates as $key => $ic) {
                    if ($key == 0) {
                        $coordinates['int_coordinate_1'] = new Point($ic[0], $ic[1]);
                    } elseif ($key == 1) {
                        $coordinates['int_coordinate_2'] = new Point($ic[0], $ic[1]);
                    }
                }

            }
            $coordinates['intermediate_coordinates'] = $attributes['intermediate_coordinates'] ?? null;
            $coordinates['intermediate_addresses'] = $attributes['intermediate_addresses'] ?? null;

            $trip->coordinate()->create($coordinates);
            $trip->fee()->create();
            $trip->time()->create([
                'estimated_time' => str_replace(',', '', $attributes['estimated_time'])
            ]);

            if ($attributes['type'] == 'parcel') {
                $trip->parcel()->create([
                    'payer' => $attributes['payer'],
                    'weight' => $attributes['weight'],
                    'parcel_category_id' => $attributes['parcel_category_id'],
                ]);

                $sender = [
                    'name' => $attributes['sender_name'],
                    'contact_number' => $attributes['sender_phone'],
                    'address' => $attributes['sender_address'],
                    'user_type' => 'sender'
                ];
                $receiver = [
                    'name' => $attributes['receiver_name'],
                    'contact_number' => $attributes['receiver_phone'],
                    'address' => $attributes['receiver_address'],
                    'user_type' => 'receiver'
                ];
                $trip->parcelUserInfo()->createMany([$sender, $receiver]);

            }
        } catch (\Exception $e) {
            throw $e;
        }

        return $trip;
    }

    public function isSmartRebookingEligible(?Model $trip, ?string $status): bool
    {
        if (!$trip || $status != CANCELLED || !in_array($trip->current_status, [ACCEPTED, OUT_FOR_PICKUP])) {
            return false;
        }
        // The customer paid the deposit: another driver is found, and the deposit goes with the
        // booking (rides, moves and parcels; a shop's delivery finds its next rider by itself).
        $deposits = app(TripDepositService::class);
        if ($deposits->holdsPaid($trip->id) && !$deposits->isStoreOrderTrip($trip)) {
            return true;
        }
        if ($trip->type != RIDE_REQUEST) {
            return false;
        }
        // A scheduled ride a driver drops before its time is always offered to other
        // drivers: the rider booked ahead and counts on it (and its deposit carries over).
        if ($trip->ride_request_type == SCHEDULED && !$trip->is_move && $trip->scheduled_at
            && Carbon::parse($trip->scheduled_at)->gt(now()->subMinutes(\Modules\TripManagement\Lib\DepositSettings::all()['scheduled_no_driver_minutes']))) {
            return true;
        }
        if (!(bool)(businessConfig('smart_rebooking', TRIP_SETTINGS)?->value ?? 0)) {
            return false;
        }

        $trip->loadMissing('tripStatus');
        $referenceTime = $trip->current_status == OUT_FOR_PICKUP
            ? ($trip->tripStatus?->out_for_pickup ?? $trip->tripStatus?->accepted)
            : $trip->tripStatus?->accepted;

        return $referenceTime && Carbon::parse($referenceTime)->diffInSeconds(now()) <= SMART_REBOOKING_THRESHOLD * 60;
    }

    public function rebookCancelledTrip($oldTrip, $cancellingDriverId): mixed
    {
        $oldTrip->loadMissing(['coordinate', 'time']);
        $coordinate = $oldTrip->coordinate;
        if (!$coordinate) {
            return null;
        }

        $attributes = [
            'customer_id' => $oldTrip->customer_id,
            'vehicle_category_id' => $oldTrip->vehicle_category_id,
            'zone_id' => $oldTrip->zone_id,
            'area_id' => $oldTrip->area_id,
            'actual_fare' => $oldTrip->actual_fare,
            'estimated_fare' => $oldTrip->estimated_fare,
            'return_fee' => $oldTrip->return_fee,
            'cancellation_fee' => $oldTrip->cancellation_fee,
            'extra_fare_fee' => $oldTrip->extra_fare_fee,
            'extra_fare_amount' => $oldTrip->extra_fare_amount,
            'surge_multiplier' => $oldTrip->surge_percentage,
            'rise_request_count' => $oldTrip->rise_request_count,
            'estimated_distance' => (string)$oldTrip->estimated_distance,
            'payment_method' => $oldTrip->payment_method,
            'note' => $oldTrip->note,
            'pickup_note' => $oldTrip->pickup_note,
            'type' => $oldTrip->type,
            'ride_request_type' => $oldTrip->ride_request_type,
            'is_female_driver_requested' => $oldTrip->is_female_driver_requested,
            'is_move' => $oldTrip->is_move,
            // The rebooked trip keeps its drop price and its health-ride rules.
            'drop_fare_id' => $oldTrip->drop_fare_id,
            'drop_fare_price' => $oldTrip->drop_fare_price,
            'is_health_ride' => $oldTrip->is_health_ride,
            'move_photos' => $oldTrip->move_photos,
            'voice_note' => $oldTrip->voice_note,
            'voice_note_seconds' => $oldTrip->voice_note_seconds,
            'voice_note_text' => $oldTrip->voice_note_text,
            // ...and who rides and how it is paid.
            'passenger_count' => $oldTrip->passenger_count,
            'for_someone' => $oldTrip->for_someone,
            'rider_name' => $oldTrip->rider_name,
            'rider_phone' => $oldTrip->rider_phone,
            'pay_upfront' => $oldTrip->pay_upfront,
            'fixed_fare' => $oldTrip->fixed_fare,
            'booking_fee' => $oldTrip->booking_fee,
            'scheduled_at' => $oldTrip->scheduled_at,
            'entrance' => $oldTrip->entrance,
            'encoded_polyline' => $oldTrip->encoded_polyline,
            'pickup_coordinates' => $coordinate->pickup_coordinates,
            'destination_coordinates' => $coordinate->destination_coordinates,
            'pickup_address' => $coordinate->pickup_address,
            'destination_address' => $coordinate->destination_address,
            'customer_request_coordinates' => $coordinate->customer_request_coordinates ?? $coordinate->pickup_coordinates,
            'intermediate_coordinates' => !is_null($coordinate->intermediate_coordinates) ? json_encode($coordinate->intermediate_coordinates) : null,
            'intermediate_addresses' => $coordinate->intermediate_addresses,
            'estimated_time' => (string)($oldTrip->time?->estimated_time ?? 0),
        ];
        if ($oldTrip->type == PARCEL) {
            // What is sent, who gives it and who gets it.
            $sender = $oldTrip->parcelUserInfo->firstWhere('user_type', 'sender');
            $receiver = $oldTrip->parcelUserInfo->firstWhere('user_type', 'receiver');
            if (!$oldTrip->parcel || !$sender || !$receiver) {
                return null;
            }
            $attributes += [
                'payer' => $oldTrip->parcel->payer, 'weight' => $oldTrip->parcel->weight, 'parcel_category_id' => $oldTrip->parcel->parcel_category_id,
                'sender_name' => $sender->name, 'sender_phone' => $sender->contact_number, 'sender_address' => $sender->address,
                'receiver_name' => $receiver->name, 'receiver_phone' => $receiver->contact_number, 'receiver_address' => $receiver->address,
            ];
        }

        DB::beginTransaction();
        try {
            // Drivers see it at once, a scheduled ride too (they can accept it ahead of time).
            $newTrip = $this->createRideRequest(attributes: $attributes);
            // The price stays the one the customer agreed to, with the discount given at booking.
            $this->tripRequestRepository->update(id: $newTrip->id, data: ['is_notification_sent' => 1, 'discount_id' => $oldTrip->discount_id, 'discount_amount' => $oldTrip->discount_amount]);
            $this->rejectedDriverRequestService->create([
                'trip_request_id' => $newTrip->id,
                'user_id' => $cancellingDriverId,
            ]);
            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            return null;
        }

        // A phone that missed the news finds the new trip from the old one.
        \Modules\TripManagement\Entities\TripRequest::whereKey($oldTrip->id)->toBase()->update(['rebooked_to' => $newTrip->id]);
        $final = $this->findOneBy(criteria: ['id' => $newTrip->id], relations: ['coordinate', 'time', 'customer']);
        $searchRadius = $final->is_health_ride ? app(HealthRideService::class)->radiusKm() : ((double)get_cache('search_radius') ?? 5);
        ProcessPushNotifications::dispatch(radius: $searchRadius, trip: $final, parcelWeight: $final->parcel?->weight, exceptDriverId: $cancellingDriverId)->afterResponse();

        return $final;
    }

    public function storeScreenShot(array $attributes): mixed
    {
        $trip = $this->tripRequestRepository->findOneBy(criteria: ['id' => $attributes['trip_request_id']]);

        if ($attributes['file'] && $trip) {
            $data = [
                'map_screenshot' => fileUploader('trip/screenshots/', APPLICATION_IMAGE_FORMAT, $attributes['file'], $trip->map_screenshot),
            ];

            $this->tripRequestRepository->update(id: $trip->id, data: $data);
        }

        return true;
    }

    public function getRidesBy(array $criteria = [], array $whereBetweenCriteria = []): mixed
    {
        return $this->tripRequestRepository->getRidesBy(data: $criteria);
    }

    public function getCustomerPendingRideList(array $criteria, array $relations, ?int $limit = null, ?int $offset = null): mixed
    {
        return $this->tripRequestRepository->getCustomerPendingRideList(data: $criteria, relations: $relations, limit: $limit, offset: $offset);
    }

    public function canDriverReachInTime(array $segments, float $avgKmPerMinute, int|string $scheduledAt, Carbon $timeAddedWith, float $addTripEstimatedDistance = 0, int $minimumScheduleBookTime = 0): bool
    {
        $totalDistance = 0;
        foreach ($segments as $segment) {
            $totalDistance += distanceCalculator([
                'from_longitude' => $segment['from']['longitude'],
                'from_latitude' => $segment['from']['latitude'],
                'to_longitude' => $segment['to']['longitude'],
                'to_latitude' => $segment['to']['latitude'],
            ]);
        }

        if ($avgKmPerMinute > 0) {
            $estimatedTripTime = (($totalDistance + $addTripEstimatedDistance) / $avgKmPerMinute) * 60;
        } else {
            $estimatedTripTime = 0;
        }
        $toBeCompletedAt = $timeAddedWith->addSeconds($estimatedTripTime);

        return $toBeCompletedAt <= $scheduledAt;
    }

    private function buildSegment($from, $to): array
    {
        return [
            'from' => ['longitude' => (float)$from->longitude, 'latitude' => (float)$from->latitude],
            'to' => ['longitude' => (float)$to->longitude, 'latitude' => (float)$to->latitude],
        ];
    }

    public function canDriverAcceptRegularTrip(User $user, Model $trip, float $estimatedDistance, float $avgKmPerMinute): bool
    {
        $getDriverScheduledTrip = $user->getDriverAcceptedScheduledTrip();
        $getDriverOngoingTrip = $user->getDriverOngoingTrip();

        if ($trip->ride_request_type == 'regular') {
            if ($getDriverScheduledTrip) {
                $scheduledAt = Carbon::parse($getDriverScheduledTrip->scheduled_at);
                if (is_null($getDriverOngoingTrip)) {
                    $segments = [
                        $this->buildSegment(from: $user->lastLocations, to: $trip->coordinate['pickup_coordinates']),
                        $this->buildSegment(from: $trip->coordinate['destination_coordinates'], to: $getDriverScheduledTrip->coordinate['pickup_coordinates']),
                    ];
                    return $this->canDriverReachInTime(segments: $segments, avgKmPerMinute: $avgKmPerMinute, scheduledAt: $scheduledAt, timeAddedWith: now(), addTripEstimatedDistance: $estimatedDistance);
                }
                if ($getDriverOngoingTrip) {
                    $segments = [
                        $this->buildSegment(from: $user->lastLocations, to: $getDriverOngoingTrip->coordinate['destination_coordinates']),
                        $this->buildSegment(from: $getDriverOngoingTrip->coordinate['destination_coordinates'], to: $trip->coordinate['pickup_coordinates']),
                        $this->buildSegment(from: $trip->coordinate['destination_coordinates'], to: $getDriverScheduledTrip->coordinate['pickup_coordinates']),
                    ];
                    return $this->canDriverReachInTime(segments: $segments, avgKmPerMinute: $avgKmPerMinute, scheduledAt: $scheduledAt, timeAddedWith: now(), addTripEstimatedDistance: $estimatedDistance);
                }
            }
        }
        return true;
    }

    public function canDriverAcceptScheduledTrip(User $user, Model $trip, float $estimatedDistance, float $avgKmPerMinute): bool
    {
        $scheduledTrips = $user->getDriverAcceptedScheduledTrips();
        $ongoingTrip = $user->getDriverOngoingTrip();
        $regularTrip = $user->getDriverAcceptedRegularTrip();

        if ($trip->ride_request_type !== SCHEDULED) {
            return true;
        }

        $scheduledAt = Carbon::parse($trip->scheduled_at);

        if ($scheduledTrips) {
            $closest = $this->getClosestTrips($scheduledTrips, $scheduledAt);

            if ($closest === false) {
                return false;
            }

            if ($closest->count() === 1) {
                $closestTrip = $closest->values()->first();
                $segments = $this->buildSegmentsForOneClosestTrip($user, $trip, $closestTrip, $scheduledAt);

                $tripScheduledAt = $scheduledAt->lt(Carbon::parse($closestTrip->scheduled_at))
                    ? Carbon::parse($closestTrip->scheduled_at)
                    : $scheduledAt;

                $timeAddedWith = $scheduledAt->lt(Carbon::parse($closestTrip->scheduled_at))
                    ? $scheduledAt
                    : Carbon::parse($closestTrip->scheduled_at);

                return $this->canDriverReachInTime(
                    segments: $segments,
                    avgKmPerMinute: $avgKmPerMinute,
                    scheduledAt: $tripScheduledAt,
                    timeAddedWith: $timeAddedWith
                );
            }

            if ($closest->count() === 2) {
                [$firstTrip, $secondTrip] = [$closest->values()->first(), $closest->values()->last()];
                $firstTime = Carbon::parse($firstTrip->scheduled_at);
                $secondTime = Carbon::parse($secondTrip->scheduled_at);

                if ($scheduledAt->lt($firstTime)) {
                    $segments = [
                        $this->buildSegment($trip->coordinate['pickup_coordinates'], $trip->coordinate['destination_coordinates']),
                        $this->buildSegment($trip->coordinate['destination_coordinates'], $firstTrip->coordinate['pickup_coordinates']),
                    ];
                    return $this->canDriverReachInTime($segments, $avgKmPerMinute, $firstTime, $scheduledAt);
                }

                if ($scheduledAt->gt($secondTime)) {
                    $segments = [
                        $this->buildSegment($secondTrip->coordinate['pickup_coordinates'], $secondTrip->coordinate['destination_coordinates']),
                        $this->buildSegment($secondTrip->coordinate['destination_coordinates'], $trip->coordinate['pickup_coordinates']),
                    ];
                    return $this->canDriverReachInTime($segments, $avgKmPerMinute, $scheduledAt, $secondTime);
                }

                $segments = [
                    $this->buildSegment($firstTrip->coordinate['pickup_coordinates'], $firstTrip->coordinate['destination_coordinates']),
                    $this->buildSegment($firstTrip->coordinate['destination_coordinates'], $trip->coordinate['pickup_coordinates']),
                    $this->buildSegment($trip->coordinate['pickup_coordinates'], $trip->coordinate['destination_coordinates']),
                    $this->buildSegment($trip->coordinate['destination_coordinates'], $secondTrip->coordinate['pickup_coordinates']),
                ];
                return $this->canDriverReachInTime($segments, $avgKmPerMinute, $secondTime, $firstTime);
            }
        }

        $segments = [];
        $scheduledAt = Carbon::parse($trip->scheduled_at);
        $timeAddedWith = now();

        if ($ongoingTrip && $regularTrip) {
            $segments = [
                $this->buildSegment($user->lastLocations, $ongoingTrip->coordinate['destination_coordinates']),
                $this->buildSegment($ongoingTrip->coordinate['destination_coordinates'], $regularTrip->coordinate['pickup_coordinates']),
                $this->buildSegment($regularTrip->coordinate['pickup_coordinates'], $regularTrip->coordinate['destination_coordinates']),
                $this->buildSegment($regularTrip->coordinate['destination_coordinates'], $trip->coordinate['pickup_coordinates']),
            ];
        } elseif ($regularTrip) {
            $segments = [
                $this->buildSegment($user->lastLocations, $regularTrip->coordinate['pickup_coordinates']),
                $this->buildSegment($regularTrip->coordinate['pickup_coordinates'], $regularTrip->coordinate['destination_coordinates']),
                $this->buildSegment($regularTrip->coordinate['destination_coordinates'], $trip->coordinate['pickup_coordinates']),
            ];
        } elseif ($ongoingTrip) {
            $segments = [
                $this->buildSegment($user->lastLocations, $ongoingTrip->coordinate['destination_coordinates']),
                $this->buildSegment($ongoingTrip->coordinate['destination_coordinates'], $trip->coordinate['pickup_coordinates']),
            ];
        } else {
            return true;
        }

        return $this->canDriverReachInTime($segments, $avgKmPerMinute, $scheduledAt, $timeAddedWith);
    }

    private function getClosestTrips(Collection $scheduledTrips, Carbon $upcomingTripScheduledAt): \Illuminate\Support\Collection|bool
    {
        $closestBefore = null;
        $closestAfter = null;

        foreach ($scheduledTrips as $trip) {
            $tripTime = Carbon::parse($trip->scheduled_at);
            if ($tripTime->eq($upcomingTripScheduledAt)) {
                return false;
            }

            if ($tripTime->lt($upcomingTripScheduledAt)) {
                $closestBefore = $trip;
            } elseif ($tripTime->gt($upcomingTripScheduledAt)) {
                $closestAfter = $trip;
                break;
            }
        }

        return collect(array_filter([$closestBefore, $closestAfter]));
    }

    private function buildSegmentsForOneClosestTrip($user, $trip, $closestTrip, Carbon $upcomingTripScheduledAt): array
    {
        if ($upcomingTripScheduledAt->lt(Carbon::parse($closestTrip->scheduled_at))) {
            $ongoingTrip = $user->getDriverOngoingTrip();
            $regularTrip = $user->getDriverAcceptedRegularTrip();
            if ($ongoingTrip && $regularTrip) {
                return [
                    $this->buildSegment($user->lastLocations, $ongoingTrip->coordinate['destination_coordinates']),
                    $this->buildSegment($ongoingTrip->coordinate['destination_coordinates'], $regularTrip->coordinate['pickup_coordinates']),
                    $this->buildSegment($regularTrip->coordinate['pickup_coordinates'], $regularTrip->coordinate['destination_coordinates']),
                    $this->buildSegment($regularTrip->coordinate['destination_coordinates'], $trip->coordinate['pickup_coordinates']),
                    $this->buildSegment($trip->coordinate['pickup_coordinates'], $trip->coordinate['destination_coordinates']),
                    $this->buildSegment($trip->coordinate['destination_coordinates'], $closestTrip->coordinate['pickup_coordinates'])
                ];
            } elseif ($regularTrip) {
                return [
                    $this->buildSegment($user->lastLocations, $regularTrip->coordinate['pickup_coordinates']),
                    $this->buildSegment($regularTrip->coordinate['pickup_coordinates'], $regularTrip->coordinate['destination_coordinates']),
                    $this->buildSegment($regularTrip->coordinate['destination_coordinates'], $trip->coordinate['pickup_coordinates']),
                    $this->buildSegment($trip->coordinate['pickup_coordinates'], $trip->coordinate['destination_coordinates']),
                    $this->buildSegment($trip->coordinate['destination_coordinates'], $closestTrip->coordinate['pickup_coordinates'])
                ];
            } elseif ($ongoingTrip) {
                return [
                    $this->buildSegment($user->lastLocations, $ongoingTrip->coordinate['destination_coordinates']),
                    $this->buildSegment($ongoingTrip->coordinate['destination_coordinates'], $trip->coordinate['pickup_coordinates']),
                    $this->buildSegment($trip->coordinate['pickup_coordinates'], $trip->coordinate['destination_coordinates']),
                    $this->buildSegment($trip->coordinate['destination_coordinates'], $closestTrip->coordinate['pickup_coordinates'])
                ];
            } else {
                return [
                    $this->buildSegment(from: $trip->coordinate['pickup_coordinates'], to: $trip->coordinate['destination_coordinates']),
                    $this->buildSegment(from: $trip->coordinate['destination_coordinates'], to: $closestTrip->coordinate['pickup_coordinates']),
                ];
            }

        } else {
            return [
                $this->buildSegment(from: $closestTrip->coordinate['pickup_coordinates'], to: $closestTrip->coordinate['destination_coordinates']),
                $this->buildSegment(from: $closestTrip->coordinate['destination_coordinates'], to: $trip->coordinate['pickup_coordinates']),
            ];
        }
    }

    public function pendingRideResponse(array $data, $request): JsonResponse
    {
        $trips = $this->getPendingRide(data: $data);
        $transformed = TripRequestResource::collection($trips);

        return response()->json(responseFormatter(
            constant: DEFAULT_200,
            content: $transformed,
            limit: $request['limit'],
            offset: $request['offset'],
        ));
    }

    public function hasIncompleteRegularRide(array $data): bool
    {
        return $this->tripRequestRepository->hasIncompleteRegularRideQuery(data: $data);
    }

    public function resolveRouteProgress(Model $trip, array $route): array
    {
        $result = [
            'is_dropped' => in_array($trip->current_status, [COMPLETED, CANCELLED], true),
            'is_picked' => !in_array($trip->current_status, [PENDING, ACCEPTED], true),
        ];

        return array_merge($result, $route);
    }

    public function sendAutoArrivalNotification(Model $trip, array $route, Model $driver): void
    {
        if (!(businessConfig('auto_arrival_notification', TRIP_SETTINGS)?->value ?? 0)) {
            return;
        }

        if ($trip->current_status !== OUT_FOR_PICKUP || $trip->is_arrival_notification_sent) {
            return;
        }

        $thresholdMinutes = (int)(businessConfig('auto_arrival_notification_time', TRIP_SETTINGS)?->value ?? 0);
        $thresholdSeconds = (int)convertTimeToSecond($thresholdMinutes, 'minute');
        if ($thresholdSeconds <= 0) {
            return;
        }

        $durationSec = (int)($route['duration_sec'] ?? 0);
        if ($durationSec < 0 || $durationSec > $thresholdSeconds) {
            return;
        }

        $customer = $trip->customer;
        if ($customer?->fcm_token) {
            sendDeviceNotification(
                fcm_token: $customer->fcm_token,
                title: translate(key: 'Driver is Nearby', locale: $customer->current_language_key),
                description: textVariableDataFormat(value: businessConfig('auto_arrival_notification_customer_message', TRIP_SETTINGS)?->value, min: $thresholdMinutes),
                status: 1,
                ride_request_id: $trip->id,
                type: $trip->type,
                notification_type: 'auto_arrival',
                action: 'auto_arrival_notification_customer_message',
                user_id: $customer->id,
            );
        }

        if ($driver?->fcm_token) {
            sendDeviceNotification(
                fcm_token: $driver->fcm_token,
                title: translate(key: 'Almost at pickup point', locale: $driver->current_language_key),
                description: textVariableDataFormat(value: businessConfig('auto_arrival_notification_driver_message', TRIP_SETTINGS)?->value, min: $thresholdMinutes),
                status: 1,
                ride_request_id: $trip->id,
                type: $trip->type,
                notification_type: 'auto_arrival',
                action: 'auto_arrival_notification_driver_message',
                user_id: $driver->id,
            );
        }

        $this->tripRequestRepository->update(id: $trip->id, data: ['is_arrival_notification_sent' => 1]);
    }

    public function sendDriverIdentityVerificationPush(Model $trip): void
    {
        if ($trip->type != RIDE_REQUEST
            || !(int)(businessConfig(key: 'driver_identity_verification', settingsType: TRIP_SETTINGS)?->value ?? 0)
            || !$trip->customer?->fcm_token) {
            return;
        }

        $identityMessage = businessConfig(key: 'driver_identity_verification_message', settingsType: TRIP_SETTINGS)?->value ?? '';
        if ($identityMessage === '') {
            return;
        }

        sendDeviceNotification(
            fcm_token: $trip->customer->fcm_token,
            title: translate(key: 'Verify Driver Identity', locale: $trip->customer->current_language_key),
            description: $identityMessage,
            status: 1,
            ride_request_id: $trip->id,
            type: $trip->type,
            notification_type: 'driver_identity_verification_message',
            action: 'verify_driver_identity',
            user_id: $trip->customer->id,
        );
    }

    public function normalizeBracketedInput(Request $request, string $key): void
    {
        if (is_array($request->input($key))) {
            return;
        }

        $values = [];
        foreach ($request->all() as $inputKey => $value) {
            if (preg_match('/^' . preg_quote($key, '/') . '\[(\d*)]$/', $inputKey, $matches)) {
                $values[$matches[1] === '' ? count($values) : (int)$matches[1]] = $value;
            }
        }

        if (!empty($values)) {
            ksort($values);
            $request->merge([$key => array_values($values)]);
        }
    }

    public function sendIdentityMismatchCancellationPush(Model $trip, ?array $reasonKeys): void
    {
        if (empty($reasonKeys) || !$trip->driver?->fcm_token) {
            return;
        }

        $push = getNotification('trip_canceled_for_driver_identity_mismatch', 'driver');
        if (!$push['status']) {
            return;
        }

        $locale = $trip->driver->current_language_key;

        sendDeviceNotification(
            fcm_token: $trip->driver->fcm_token,
            title: translate(key: $push['title'], locale: $locale),
            description: textVariableDataFormat(value: $push['description'], tripId: $trip->ref_id, sentTime: pushSentTime($trip->updated_at), reason: $this->identityMismatchReasonList($reasonKeys, $locale), locale: $locale),
            status: $push['status'],
            ride_request_id: $trip->id,
            type: $trip->type,
            notification_type: 'trip',
            action: $push['action'],
            user_id: $trip->driver->id,
            notificationData: [
                'readable_id' => $trip->ref_id,
                'cancellation_time' => $trip->tripStatus->cancelled
            ]
        );
    }

    private function identityMismatchReasonList(array $reasonKeys, ?string $locale): string
    {
        $labels = array_map(fn ($key) => translate(key: IDENTITY_MISMATCH_REASONS[$key], locale: $locale), $reasonKeys);

        return Arr::join(
            $labels,
            translate(key: 'list_separator', locale: $locale) . ' ',
            ' ' . translate(key: 'and', locale: $locale) . ' '
        );
    }

    public function resolveIdentityMismatch(Model $trip, ?string $status, ?array $reasonKeys): array
    {
        $isMismatched = $status == 'cancelled'
            && $trip->current_status === OUT_FOR_PICKUP
            && !empty($reasonKeys);

        if (!$isMismatched) {
            return ['is_identity_mismatched' => false, 'cancel_reason' => null];
        }

        $labels = array_map(fn ($key) => IDENTITY_MISMATCH_REASONS[$key], $reasonKeys);

        return [
            'is_identity_mismatched' => true,
            'cancel_reason' => 'did not match ' . Arr::join($labels, ', ', ' and '),
        ];
    }
}
