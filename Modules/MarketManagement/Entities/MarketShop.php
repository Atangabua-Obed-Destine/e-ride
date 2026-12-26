<?php

namespace Modules\MarketManagement\Entities;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\UserManagement\Entities\User;
use Modules\ZoneManagement\Traits\InCity;

/** A rider's shop on E-Ride Market. One per rider; a closed shop stays closed (its owner cannot open another). */
class MarketShop extends Model
{
    use HasUuid, InCity;

    protected array $cityPoint = ['pickup_lat', 'pickup_lng'];
    protected ?string $cityText = 'area_label';

    public const LIVE = 'live';
    public const KIND_SHOP = 'shop';
    /** A person selling things they own, not a shop. */
    public const KIND_PRIVATE = 'private';
    public const CLOSED = 'closed';
    public const LOGO_DIR = 'market/shop/';
    public const SHOPFRONT_DIR = 'market/shopfront/';
    public const MAX_SELLS = 12;

    protected $fillable = [
        'user_id', 'kind', 'venue_id', 'shed_building', 'shed_floor', 'shed_number', 'shed_block', 'shopfront', 'sells', 'sells_search', 'shed_changed_at', 'map_visible', 'address_note', 'name', 'slug', 'category', 'categories', 'about', 'area_label', 'pickup_lat', 'pickup_lng', 'pickup_address', 'logo',
        'status', 'closed_reason', 'closed_at', 'verification_requested_at', 'verified_at', 'verified_by',
        'visits', 'chats', 'new_users', 'followers_notified_at',
        'taking_orders', 'fulfilment', 'pay_methods', 'open_from', 'open_to', 'min_order', 'rating', 'rating_count', 'orders_completed',
        'reply_minutes', 'demoted_until',
        'service_hours', 'service_capacity', 'service_notice_minutes', 'service_ahead_days', 'service_auto_confirm', 'taking_bookings',
        'service_areas', 'travel_fee', 'bookings_completed', 'sends_far', 'far_pay',
    ];

    public const DAYS = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];

    protected $casts = [
        'pickup_lat' => 'float',
        'pickup_lng' => 'float',
        'closed_at' => 'datetime',
        'verification_requested_at' => 'datetime',
        'verified_at' => 'datetime',
        'followers_notified_at' => 'datetime',
        'visits' => 'integer',
        'chats' => 'integer',
        'new_users' => 'integer',
        'categories' => 'array',
        'sells' => 'array',
        'shed_floor' => 'integer',
        'shed_changed_at' => 'datetime',
        'map_visible' => 'boolean',
        'taking_orders' => 'boolean',
        'fulfilment' => 'array',
        'pay_methods' => 'array',
        'min_order' => 'float',
        'rating' => 'float',
        'rating_count' => 'integer',
        'orders_completed' => 'integer',
        'reply_minutes' => 'integer',
        'demoted_until' => 'datetime',
        'service_hours' => 'array',
        'service_capacity' => 'integer',
        'service_notice_minutes' => 'integer',
        'service_ahead_days' => 'integer',
        'service_auto_confirm' => 'boolean',
        'taking_bookings' => 'boolean',
        'travel_fee' => 'float',
        'bookings_completed' => 'integer',
        'sends_far' => 'boolean',
    ];

    /**
     * When the shop takes bookings, day by day: ["08:00","18:00"] or null (closed).
     * Before the shop sets them: its opening hours (or 08:00 to 18:00), Monday to Saturday.
     *
     * @return array<string, ?array{0: string, 1: string}>
     */
    public function serviceHours(): array
    {
        $saved = (array)($this->service_hours ?? []);
        $from = $this->open_from && $this->open_to && $this->open_from < $this->open_to ? $this->open_from : '08:00';
        $to = $this->open_from && $this->open_to && $this->open_from < $this->open_to ? $this->open_to : '18:00';
        $out = [];
        foreach (self::DAYS as $day) {
            if ($saved === []) {
                $out[$day] = $day === 'sun' ? null : [$from, $to];
                continue;
            }
            $h = $saved[$day] ?? null;
            $out[$day] = is_array($h) && count($h) === 2 && preg_match('/^\d{2}:\d{2}$/', (string)$h[0]) && preg_match('/^\d{2}:\d{2}$/', (string)$h[1]) && $h[0] < $h[1]
                ? [(string)$h[0], (string)$h[1]] : null;
        }
        return $out;
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function venue(): BelongsTo
    {
        return $this->belongsTo(MarketVenue::class, 'venue_id');
    }

    /** A shop with a shed in one of E-Ride's markets. */
    public function inVenue(): bool
    {
        return $this->venue_id !== null && !$this->isPrivate();
    }

    /** "Ground floor", "Floor 2", "Basement". */
    public function floorLabel(): ?string
    {
        if ($this->shed_floor === null) {
            return null;
        }
        return match (true) {
            $this->shed_floor === 0 => translate('Ground floor'),
            $this->shed_floor < 0 => translate('Basement') . ($this->shed_floor < -1 ? ' ' . abs($this->shed_floor) : ''),
            default => translate(key: 'Floor {n}', replace: ['n' => $this->shed_floor]),
        };
    }

    /** "Main hall, Floor 1, Block C, Shed 112", or what there is of it. */
    public function shedLabel(): ?string
    {
        $parts = array_filter([
            $this->shed_building ? trim($this->shed_building) : null,
            $this->floorLabel(),
            $this->shed_block ? trim($this->shed_block) : null,
            $this->shed_number ? translate(key: 'shed {n}', replace: ['n' => trim($this->shed_number)]) : null,
        ]);
        return $parts ? implode(', ', $parts) : null;
    }

    /** "Bamenda Main Market, shed 112": where buyers find the shop. */
    public function venueLabel(): ?string
    {
        if (!$this->inVenue() || !$this->venue) {
            return null;
        }
        $shed = $this->shed_number ? translate(key: 'shed {n}', replace: ['n' => trim($this->shed_number)]) : null;
        return implode(', ', array_filter([$this->venue->name, $shed]));
    }

    public function shopfrontUrl(): ?string
    {
        return $this->shopfront ? rtrim(dynamicStorage('storage/app/public/' . self::SHOPFRONT_DIR), '/') . '/' . $this->shopfront : null;
    }

    /** @return string[] */
    public function sellsList(): array
    {
        return array_values(array_filter((array)($this->sells ?? []), 'is_string'));
    }

    public function items(): HasMany
    {
        return $this->hasMany(MarketItem::class, 'shop_id');
    }

    /** The other cities it sends to (Lib\OtherCities). */
    public function sends(): HasMany
    {
        return $this->hasMany(MarketShopSend::class, 'shop_id')->orderBy('id');
    }

    public function follows(): HasMany
    {
        return $this->hasMany(MarketFollow::class, 'shop_id');
    }

    public function isPrivate(): bool
    {
        return $this->kind === self::KIND_PRIVATE;
    }

    /** A shop's place for buyers (pin, address, directions); private sellers never. */
    public function onMap(): bool
    {
        return !$this->isPrivate() && $this->map_visible && $this->pickup_lat !== null && $this->pickup_lng !== null;
    }

    public function isLive(): bool
    {
        return $this->status === self::LIVE;
    }

    public function isVerified(): bool
    {
        return $this->verified_at !== null;
    }

    /** New: under 30 days old. Digital products of new, unverified shops carry a stronger warning. */
    public function isNew(): bool
    {
        return $this->created_at && $this->created_at->gt(now()->subDays(30));
    }

    /** What the shop sells (several kinds allowed); shops from before keep their single category. */
    public function categoryList(): array
    {
        $list = array_values(array_filter((array)($this->categories ?? []), 'is_string'));
        return $list ?: ($this->category ? [$this->category] : []);
    }

    /** How buyers can get items: pickup, E-Ride delivery, the seller's own delivery. */
    public function fulfilmentList(): array
    {
        $list = array_values(array_intersect(MarketOrder::FULFILMENT, (array)($this->fulfilment ?? ['pickup', 'eride'])));
        return $list ?: ['pickup'];
    }

    /** How the seller takes payment. "Before delivery" only for verified shops when the admin says so. */
    public function payMethodList(?bool $beforeVerifiedOnly = null): array
    {
        $list = array_values(array_intersect(MarketOrder::PAY_METHODS, (array)($this->pay_methods ?? ['cash_delivery', 'momo_delivery', 'pickup'])));
        $beforeVerifiedOnly ??= \Modules\MarketManagement\Lib\MarketSettings::all()['before_pay_verified_only'];
        if ($beforeVerifiedOnly && !$this->isVerified()) {
            $list = array_values(array_diff($list, ['before']));
        }
        return $list ?: ['cash_delivery'];
    }

    public function acceptsOrders(): bool
    {
        return $this->isLive() && $this->taking_orders;
    }

    /** Within opening hours now (no hours set: always). */
    public function isOpenAt(\Carbon\CarbonInterface $at): bool
    {
        if (!$this->open_from || !$this->open_to) {
            return true;
        }
        $now = $at->format('H:i');
        return $this->open_from <= $this->open_to
            ? $now >= $this->open_from && $now < $this->open_to
            : $now >= $this->open_from || $now < $this->open_to;
    }

    /** When the shop next opens after $at ($at itself when open). */
    public function nextOpening(\Carbon\CarbonInterface $at): \Carbon\CarbonInterface
    {
        if ($this->isOpenAt($at)) {
            return $at;
        }
        [$h, $m] = array_map('intval', explode(':', $this->open_from));
        $open = $at->copy()->setTime($h, $m);
        return $open->lte($at) ? $open->addDay() : $open;
    }

    public function logoUrl(): ?string
    {
        return $this->logo ? rtrim(dynamicStorage('storage/app/public/' . self::LOGO_DIR), '/') . '/' . $this->logo : null;
    }

    /** Without a pickup point, the shop is where its owner is. */
    protected function cityOwnerId(): ?string
    {
        return $this->user_id;
    }
}
