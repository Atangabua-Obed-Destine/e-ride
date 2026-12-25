<?php

namespace Modules\StoreManagement\Console;

use Illuminate\Console\Command;
use Modules\StoreManagement\Service\StorePaymentService;
use Modules\StoreManagement\Service\StoreRefundService;
use Modules\StoreManagement\Service\StoreStatementService;

/**
 * Businesses paid into their own Fapshi: settle payments whose webhook never came, make the
 * weekly statements (Monday), take them from what E-Ride holds, follow refunds, and hold businesses that
 * are too late or owe too much. With --check: read last days' payments again at each business's Fapshi.
 */
class StorePaymentsTick extends Command
{
    protected $signature = 'store-payments:tick {--check : Only check the last payments with Fapshi}';
    protected $description = 'Own-Fapshi payments of Food & Shops businesses: reconcile, weekly statements, refunds, limits';

    public function handle(StorePaymentService $payments, StoreStatementService $statements, StoreRefundService $refunds): int
    {
        if ($this->option('check')) {
            $counts = $payments->checkRecent();
        } else {
            $counts = ['settled' => $payments->reconcile(), 'statements' => $statements->generate(), 'taken' => $statements->payFromBalance(),
                'held_late' => $statements->pauseLate(), 'held_limit' => $statements->markLimits()] + $refunds->tick();
        }
        if (array_sum($counts) > 0) {
            $this->line(json_encode($counts));
        }
        return self::SUCCESS;
    }
}
