<?php

namespace App\Console\Commands;

use App\Lib\PartnerAddresses;
use App\Models\PartnerAddress;
use Illuminate\Console\Command;

/**
 * One line per partner address that should have a certificate ({slug}.{base}), for the server's
 * certificate script (/usr/local/sbin/eride-partner-certs, like posinnova's innova:domains).
 * Nothing when addresses are off.
 */
class PartnerAddressHosts extends Command
{
    protected $signature = 'partner-addresses:hosts';
    protected $description = 'List the partner addresses that need a certificate';

    public function handle(): int
    {
        if (!PartnerAddresses::on()) {
            return self::SUCCESS;
        }
        PartnerAddresses::ensureAll();
        PartnerAddress::orderBy('id')->get()
            ->filter(fn(PartnerAddress $a) => PartnerAddresses::owner($a) !== null)
            ->each(fn(PartnerAddress $a) => $this->line(PartnerAddresses::hostOf($a)));
        return self::SUCCESS;
    }
}
