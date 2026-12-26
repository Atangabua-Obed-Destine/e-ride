<?php

namespace Modules\MarketManagement\Entities;

use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Something a shop sells. Live at once when posted; a banned word blocks it, reports
 * can hide it until an admin decides. Public (web and app) while live or sold out.
 */
class MarketItem extends Model
{
    use HasUuid, SoftDeletes;

    public const LIVE = 'live';
    public const HIDDEN = 'hidden';
    public const BLOCKED = 'blocked';
    public const REMOVED = 'removed';
    public const SOLD_OUT = 'sold_out';
    public const PUBLIC = [self::LIVE, self::SOLD_OUT];

    public const CONDITIONS = ['new', 'used', 'digital', 'service'];
    public const MAX_PHOTOS = 6;
    public const MAX_PREVIEWS = 3;

    protected $fillable = [
        'shop_id', 'code', 'title', 'description', 'price', 'negotiable', 'condition', 'digital_kind', 'category', 'tags', 'tags_search', 'quantity',
        'pickup', 'eride_delivery', 'seller_delivers', 'status', 'blocked_word', 'status_note', 'report_count', 'visits', 'chats',
        'options', 'stock', 'wholesale_price', 'wholesale_min', 'orders', 'sale_type', 'used_grade',
        'price_type', 'duration_minutes', 'service_where', 'extras', 'service_kind',
        'zama_open', 'zama_price', 'zama_only', 'zama_of', 'far',
    ];

    /** A copy follows its owner's item: these change on the copy when they change on the item. */
    public const ZAMA_SYNCED = ['title', 'description', 'condition', 'category', 'used_grade', 'options', 'stock', 'quantity'];
    /** status_note of a copy hidden because the owner's item is not on sale right now. */
    public const ZAMA_PAUSED = 'zama_source';

    /** Services: how the price is given, where it happens, and the kinds clients filter by. */
    public const PRICE_TYPES = ['fixed', 'from', 'hour', 'quote'];
    public const SERVICE_WHERE = ['place', 'client', 'online'];
    public const SERVICE_KINDS = ['hair_beauty', 'repairs', 'tailoring', 'cleaning', 'lessons', 'events', 'photography', 'other'];
    public const DURATIONS = [30, 60, 90, 120, 180, 240, 360, 480];
    public const MAX_EXTRAS = 6;

    public const SALE_TYPES = ['fixed', 'offers', 'auction'];
    public const USED_GRADES = ['like_new', 'good', 'fair', 'parts'];

    protected $casts = [
        'tags' => 'array',
        'price' => 'float',
        'negotiable' => 'boolean',
        'quantity' => 'integer',
        'pickup' => 'boolean',
        'eride_delivery' => 'boolean',
        'seller_delivers' => 'boolean',
        'report_count' => 'integer',
        'visits' => 'integer',
        'chats' => 'integer',
        'options' => 'array',
        'stock' => 'array',
        'wholesale_price' => 'float',
        'wholesale_min' => 'integer',
        'orders' => 'integer',
        'duration_minutes' => 'integer',
        'service_where' => 'array',
        'extras' => 'array',
        'zama_open' => 'boolean',
        'zama_price' => 'float',
        'zama_only' => 'boolean',
        // Can travel to a buyer in another city (when the shop sends).
        'far' => 'boolean',
    ];

    protected $attributes = ['far' => true];

    protected static function booted(): void
    {
        // The owner changed, sold out, hid or deleted an item: every reseller's copy follows.
        static::saved(function (MarketItem $item) {
            if ($item->zama_of === null && ($item->zama_open || $item->wasChanged('zama_open'))) {
                app(\Modules\MarketManagement\Service\ZamaService::class)->syncCopies($item);
            }
        });
        static::deleted(function (MarketItem $item) {
            if ($item->zama_of === null) {
                app(\Modules\MarketManagement\Service\ZamaService::class)->syncCopies($item, true);
            }
        });
    }

    /** Zama: the owner's item this copy resells. */
    public function zamaSource(): BelongsTo
    {
        return $this->belongsTo(MarketItem::class, 'zama_of')->withTrashed();
    }

    public function zamaCopies(): HasMany
    {
        return $this->hasMany(MarketItem::class, 'zama_of');
    }

    public function isZamaCopy(): bool
    {
        return $this->zama_of !== null;
    }

    /** Can be resold: opened by its owner, a physical item for sale, not itself a copy. */
    public function zamaAvailable(): bool
    {
        return $this->zama_open && $this->zama_of === null && in_array($this->condition, ['new', 'used'], true)
            && ($this->sale_type ?? 'fixed') !== 'auction' && in_array($this->status, self::PUBLIC, true) && (bool)$this->shop?->isLive();
    }

    /** Shown in the Market feed, search, markets and the assistant: not copies, not "resellers only". */
    public function scopeListed($query)
    {
        return $query->whereNull($query->qualifyColumn('zama_of'))->where($query->qualifyColumn('zama_only'), false);
    }

    /** A copy shows its owner's photos (photos() reads them through this key). */
    public function getPhotoKeyAttribute(): ?string
    {
        return $this->zama_of ?: $this->getKey();
    }

    public const MAX_COLOURS = 12;
    public const MAX_SIZES = 20;

    public function shop(): BelongsTo
    {
        return $this->belongsTo(MarketShop::class, 'shop_id');
    }

    /** The latest auction of this item (an item can be put up again). */
    public function auction(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(MarketAuction::class, 'item_id')->latestOfMany();
    }

    public function isAuction(): bool
    {
        return $this->sale_type === 'auction';
    }

    public function photos(): HasMany
    {
        return $this->hasMany(MarketItemPhoto::class, 'item_id', 'photo_key')->orderBy('sort');
    }

    public function isDigital(): bool
    {
        return $this->condition === 'digital';
    }

    /** Booked for a time (or quoted), not put in a cart. */
    public function isService(): bool
    {
        return $this->condition === 'service';
    }

    public function isQuoteOnly(): bool
    {
        return $this->isService() && $this->price_type === 'quote';
    }

    /** @return array<int, array{name: string, price: float}> */
    public function extrasList(): array
    {
        return array_values(array_filter((array)($this->extras ?? []), fn($e) => is_array($e) && trim((string)($e['name'] ?? '')) !== ''));
    }

    /** @return string[] */
    public function whereList(): array
    {
        $list = array_values(array_intersect((array)($this->service_where ?? []), self::SERVICE_WHERE));
        return $list ?: ['place'];
    }

    public function isPublic(): bool
    {
        if (!in_array($this->status, self::PUBLIC, true) || !$this->shop?->isLive()) {
            return false;
        }
        if ($this->zama_of !== null) {
            $source = $this->zamaSource;
            return $source && !$source->trashed() && $source->zamaAvailable();
        }
        // "Resellers only": not on the public Market, sold through resellers.
        return !$this->zama_only;
    }

    /** @return array<int, array{name: string, photo_id: ?int}> */
    public function colours(): array
    {
        return array_values(array_filter((array)($this->options['colours'] ?? []), fn($c) => is_array($c) && ($c['name'] ?? '') !== ''));
    }

    /** @return string[] */
    public function sizes(): array
    {
        return array_values(array_filter(array_map('strval', (array)($this->options['sizes'] ?? [])), fn($s) => $s !== ''));
    }

    public function hasOptions(): bool
    {
        return $this->colours() !== [] || $this->sizes() !== [];
    }

    public static function stockKey(?string $colour, ?string $size): string
    {
        return trim((string)$colour) . '|' . trim((string)$size);
    }

    /** How many the seller has of one colour and size (the whole quantity for an item without options). */
    public function stockFor(?string $colour, ?string $size): int
    {
        if (!$this->hasOptions()) {
            return max(0, (int)$this->quantity);
        }
        return max(0, (int)(($this->stock ?? [])[self::stockKey($colour, $size)] ?? 0));
    }

    /** A buyer can put it in a cart: live, priced, and not a digital product (those are bought in the chat). */
    public function orderable(): bool
    {
        // Zama copies are agreed in the chat; "resellers only" items are not sold to the public.
        return $this->status === self::LIVE && $this->price !== null && $this->price > 0 && !$this->isDigital() && !$this->isAuction() && !$this->isService()
            && $this->zama_of === null && !$this->zama_only;
    }

    /** The price for one piece when the buyer takes $count pieces of this item in one order. */
    public function unitPriceFor(int $count): array
    {
        if ($this->wholesale_price !== null && $this->wholesale_min && $count >= $this->wholesale_min && $this->wholesale_price < $this->price) {
            return [(float)$this->wholesale_price, true];
        }
        return [(float)$this->price, false];
    }

    /** The photo shown first (not a digital preview page when there is a cover). */
    public function cover(): ?MarketItemPhoto
    {
        $photos = $this->relationLoaded('photos') ? $this->photos : $this->photos()->get();
        return $photos->firstWhere('preview', false) ?? $photos->first();
    }
}
