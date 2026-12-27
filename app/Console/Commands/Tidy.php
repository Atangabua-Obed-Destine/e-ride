<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Every night: what only grows is cut back, a few thousand rows at a time so nobody waits.
 * Never trips, orders, payments or messages: only copies, traces and temporary rows.
 */
class Tidy extends Command
{
    protected $signature = 'eride:tidy {--dry : Only count}';
    protected $description = 'Remove old notifications, temporary rows, expired codes and expired cache files';

    /** table => [date column, days kept] */
    private const KEEP = [
        'app_notifications' => ['created_at', 90],
        'temp_trip_notifications' => [null, 0],          // see below: no date, so by its trip
        'activity_logs' => ['created_at', 365],
        'recent_addresses' => ['created_at', 180],
        'otp_verifications' => ['expires_at', 1],
        'failed_jobs' => ['failed_at', 30],
        'admin_notifications' => ['created_at', 90],
        'assistant_questions' => ['created_at', 365],
        'staff_activity_claims' => ['until', 1],
    ];

    public function handle(): int
    {
        foreach (self::KEEP as $table => [$column, $days]) {
            if (!Schema::hasTable($table) || ($column && !Schema::hasColumn($table, $column))) {
                continue;
            }
            $old = fn() => $column
                ? DB::table($table)->where($column, '<', now()->subDays($days))
                // The drivers asked for a trip that is over.
                : DB::table($table)->whereNotIn('trip_request_id', DB::table('trip_requests')->whereIn('current_status', [PENDING, ACCEPTED, OUT_FOR_PICKUP])->select('id'));
            $n = $old()->count();
            if (!$this->option('dry')) {
                while ($old()->limit(2000)->delete() === 2000) {
                    usleep(100000);
                }
            }
            $n && $this->line("$table: $n");
        }
        $this->line('cache files: ' . $this->cacheFiles());
        return self::SUCCESS;
    }

    /** The file cache never removes what has expired. The first 10 characters of a file say until when it holds. */
    private function cacheFiles(): int
    {
        $n = 0;
        $dir = config('cache.stores.file.path');
        if (config('cache.default') !== 'file' || !$dir || !is_dir($dir)) {
            return 0;
        }
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (!$file->isFile() || $file->getMTime() > time() - 3600) {
                continue;
            }
            $until = (int)@file_get_contents($file->getPathname(), false, null, 0, 10);
            if ($until > 0 && $until < time() && !$this->option('dry')) {
                @unlink($file->getPathname());
                $n++;
            }
        }
        return $n;
    }
}
