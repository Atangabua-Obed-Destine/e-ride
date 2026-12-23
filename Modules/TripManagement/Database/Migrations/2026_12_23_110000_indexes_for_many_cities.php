<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The lookups E-Ride does all day, indexed. Without these, reading one trip's status, fees or
 * coordinates went through every trip ever made, and changing one locked the others: a ride in
 * Douala waited for one in Bamenda. Also: positions as numbers, so nearby drivers can be found
 * by a range on an index.
 */
return new class extends Migration {
    private const INDEXES = [
        'trip_status' => [['trip_request_id']],
        'trip_request_fees' => [['trip_request_id']],
        'trip_request_coordinates' => [['trip_request_id']],
        'trip_request_times' => [['trip_request_id']],
        'temp_trip_notifications' => [['trip_request_id', 'user_id'], ['user_id']],
        'rejected_driver_requests' => [['trip_request_id', 'user_id'], ['user_id']],
        'fare_biddings' => [['trip_request_id', 'driver_id'], ['driver_id']],
        'trip_requests' => [['zone_id', 'current_status'], ['current_status', 'updated_at'], ['ride_request_type', 'current_status', 'scheduled_at'], ['ref_id'], ['created_at']],
        'user_accounts' => [['user_id']],
        'transactions' => [['user_id', 'created_at'], ['attribute_id'], ['trx_ref_id'], ['created_at']],
        'app_notifications' => [['user_id', 'id']],
        'reviews' => [['trip_request_id'], ['received_by']],
        'vehicles' => [['driver_id'], ['category_id']],
        'channel_conversations' => [['channel_id', 'created_at'], ['user_id']],
        'channel_users' => [['channel_id'], ['user_id']],
        'payment_requests' => [['attribute', 'attribute_id'], ['created_at']],
        'activity_logs' => [['logable_type', 'logable_id'], ['created_at']],
        'time_tracks' => [['user_id', 'date']],
        'otp_verifications' => [['phone_or_email']],
        'parcels' => [['trip_request_id']],
        'parcel_information' => [['trip_request_id']],
        'parcel_user_infomations' => [['trip_request_id']],
        'parcel_refunds' => [['trip_request_id']],
        'recent_addresses' => [['user_id', 'created_at']],
        'user_address' => [['user_id']],
        'safety_alerts' => [['trip_request_id'], ['status']],
        'store_orders' => [['zone_id']],
        'job_applications' => [['status', 'created_at']],
        'market_items' => [['status', 'created_at']],
        'user_last_locations' => [['type', 'latitude']],
        'driver_details' => [['is_online', 'availability_status']],
        'users' => [['user_type', 'is_active']],
    ];

    public function up(): void
    {
        // Positions were text. Anything that is not a number was never a position.
        if (Schema::hasColumn('user_last_locations', 'latitude') && !str_contains(Schema::getColumnType('user_last_locations', 'latitude'), 'decimal')) {
            foreach (['latitude', 'longitude'] as $c) {
                DB::statement("UPDATE user_last_locations SET `$c` = NULL WHERE `$c` IS NOT NULL AND `$c` NOT REGEXP '^-?[0-9]+([.][0-9]+)?$'");
                DB::statement("ALTER TABLE user_last_locations MODIFY `$c` DECIMAL(10,7) NULL");
            }
        }
        foreach (self::INDEXES as $name => $sets) {
            if (!Schema::hasTable($name)) {
                continue;
            }
            foreach ($sets as $columns) {
                if (array_filter($columns, fn($c) => !Schema::hasColumn($name, $c)) || $this->covered($name, $columns)) {
                    continue;
                }
                Schema::table($name, fn(Blueprint $table) => $table->index($columns, $this->name($name, $columns)));
            }
        }
    }

    public function down(): void
    {
        foreach (self::INDEXES as $name => $sets) {
            foreach ($sets as $columns) {
                if (Schema::hasTable($name) && collect(DB::select("SHOW INDEX FROM `$name`"))->contains('Key_name', $this->name($name, $columns))) {
                    Schema::table($name, fn(Blueprint $table) => $table->dropIndex($this->name($name, $columns)));
                }
            }
        }
    }

    private function name(string $table, array $columns): string
    {
        return substr($table, 0, 24) . '_' . substr(implode('_', $columns), 0, 28) . '_ix';
    }

    /** An index that already starts with these columns serves as well. */
    private function covered(string $table, array $columns): bool
    {
        return collect(DB::select("SHOW INDEX FROM `$table`"))->groupBy('Key_name')
            ->contains(fn($rows) => array_slice($rows->sortBy('Seq_in_index')->pluck('Column_name')->all(), 0, count($columns)) === $columns);
    }
};
