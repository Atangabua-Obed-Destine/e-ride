<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A partner's own address (App\Lib\PartnerAddresses). */
class PartnerAddress extends Model
{
    protected $fillable = ['kind', 'owner_id', 'slug', 'custom_domain'];
}
