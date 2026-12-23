<?php

namespace App\Console\Commands;

use App\Lib\Health;
use Illuminate\Console\Command;

/** Looks at every part E-Ride leans on (App\Lib\Health). Every minute, and by hand. */
class HealthTick extends Command
{
    protected $signature = 'eride:health {--show : Print the result}';
    protected $description = 'Check the database, pushes, maps, payments, disk and backups';

    public function handle(): int
    {
        foreach (Health::tick() as $p) {
            $this->option('show') && $this->line(str_pad($p['level'], 6) . $p['name'] . '  ' . $p['text']);
        }
        return self::SUCCESS;
    }
}
