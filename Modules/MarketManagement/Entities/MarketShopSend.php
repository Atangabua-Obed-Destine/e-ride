<?php

namespace Modules\MarketManagement\Entities;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One other city a shop sends to (no city: all of them): how, the price and the days. See Lib\OtherCities. */
class MarketShopSend extends Model
{
    /** Bus agency parcel, a courier, or the shop brings it itself. */
    public const WAYS = ['bus', 'courier', 'own'];

    protected $fillable = ['shop_id', 'city_id', 'way', 'agency', 'price', 'collect', 'days'];

    protected $casts = ['city_id' => 'integer', 'price' => 'float', 'collect' => 'boolean', 'days' => 'integer'];

    public function shop(): BelongsTo
    {
        return $this->belongsTo(MarketShop::class, 'shop_id');
    }
}
