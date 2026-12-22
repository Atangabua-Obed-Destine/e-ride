<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A partner's own address (App\Lib\PartnerAddresses), and its own domain when it has one (App\Lib\CustomDomains). */
class PartnerAddress extends Model
{
    protected $fillable = ['kind', 'owner_id', 'slug', 'custom_domain', 'domain_requested_at', 'domain_paid_until', 'domain_free',
        'domain_dns_ok_at', 'domain_checked_at'];

    protected $casts = [
        'domain_requested_at' => 'datetime',
        'domain_paid_until' => 'datetime',
        'domain_free' => 'boolean',
        'domain_dns_ok_at' => 'datetime',
        'domain_checked_at' => 'datetime',
    ];
}
