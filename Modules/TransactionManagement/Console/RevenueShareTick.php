<?php

namespace Modules\TransactionManagement\Console;

use Illuminate\Console\Command;
use Modules\TransactionManagement\Service\RevenueShareService;

/** Daily: on the statement day, issues last month's revenue share statement (when switched on). */
class RevenueShareTick extends Command
{
    protected $signature = 'revenue-share:tick';
    protected $description = "Issue last month's revenue share statement on the statement day";

    public function handle(RevenueShareService $service): int
    {
        $statement = $service->tick();
        if ($statement) {
            $this->info('Issued the statement for ' . $statement->month->format('F Y') . ': ' . number_format($statement->payable) . ' payable.');
        }
        return self::SUCCESS;
    }
}
