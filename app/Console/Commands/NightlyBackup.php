<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Spatie\DbDumper\Compressors\GzipCompressor;
use Spatie\DbDumper\Databases\MySql;
use Throwable;

/**
 * The E-Ride database, every night: a compressed copy in storage/backups (never in a web folder),
 * the last 14 kept. Credentials go to mysqldump through a temporary options file, never on the
 * command line. A copy away from the server is a separate step (see the restore test).
 */
class NightlyBackup extends Command
{
    protected $signature = 'eride:backup {--keep=14 : How many nightly copies to keep}';
    protected $description = 'Back up the E-Ride database into storage/backups and keep the last copies';

    public function handle(): int
    {
        $dir = storage_path('backups');
        File::ensureDirectoryExists($dir, 0750);
        $file = $dir . '/eride-' . now()->format('Y-m-d_His') . '.sql.gz';
        $db = config('database.connections.' . config('database.default'));

        try {
            MySql::create()
                ->setHost($db['host'] ?? '127.0.0.1')
                ->setPort((int)($db['port'] ?? 3306))
                ->setDbName($db['database'])
                ->setUserName($db['username'])
                ->setPassword($db['password'] ?? '')
                ->setDumpBinaryPath(env('DUMP_BINARY_PATH', '/usr/bin/'))
                ->addExtraOption('--single-transaction')
                ->addExtraOption('--routines')
                ->useCompressor(new GzipCompressor())
                ->dumpToFile($file);
        } catch (Throwable $e) {
            File::delete($file);
            Log::error('Nightly backup failed: ' . $e->getMessage());
            $this->error('Backup failed: ' . $e->getMessage());
            return self::FAILURE;
        }

        if (!File::exists($file) || File::size($file) < 1024) {
            Log::error('Nightly backup failed: the file is missing or empty.');
            $this->error('Backup failed: the file is missing or empty.');
            return self::FAILURE;
        }
        @chmod($file, 0640);

        // Keep the newest copies only.
        $keep = max(1, (int)$this->option('keep'));
        collect(File::glob($dir . '/eride-*.sql.gz'))->sort()->reverse()->values()->slice($keep)->each(fn($old) => File::delete($old));

        $this->info('Backup written: ' . basename($file) . ' (' . round(File::size($file) / 1024 / 1024, 2) . ' MB)');
        return self::SUCCESS;
    }
}
