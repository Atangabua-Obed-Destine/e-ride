<?php

namespace App\Console\Commands;

use App\Lib\CustomDomains;
use App\Lib\PartnerAddresses;
use Illuminate\Console\Command;

/**
 * One line per partner's own domain the server should serve now, for the server's script
 * (/usr/local/sbin/eride-domain-certs): "mamafons.cm 1 mama-fons.eride.innovakickstarter.com",
 * that is the domain, 1 when www. points here too, and the free address visitors go to until the
 * domain's certificate is ready. Nothing when the feature is off.
 */
class PartnerAddressDomains extends Command
{
    protected $signature = 'partner-addresses:domains';
    protected $description = "List the partners' own domains that need a certificate";

    public function handle(): int
    {
        if (!PartnerAddresses::on() || !CustomDomains::settings()['on']) {
            return self::SUCCESS;
        }
        foreach (CustomDomains::forServer() as [$domain, $www, $free]) {
            $this->line($domain . ' ' . ($www ? 1 : 0) . ' ' . $free);
        }
        return self::SUCCESS;
    }
}
