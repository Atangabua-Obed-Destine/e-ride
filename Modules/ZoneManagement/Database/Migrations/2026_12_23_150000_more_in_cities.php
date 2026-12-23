<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Alerts for homes, banners, messages sent to people and the admin bell can be for some cities. */
return new class extends Migration {
    public function up(): void
    {
        foreach (['listing_alerts', 'admin_notifications'] as $name) {
            if (Schema::hasTable($name) && !Schema::hasColumn($name, 'city_id')) {
                Schema::table($name, fn(Blueprint $table) => $table->unsignedBigInteger('city_id')->nullable()->index());
            }
        }
        // [city ids]; null = everywhere.
        foreach (['banner_setups', 'send_notifications'] as $name) {
            if (Schema::hasTable($name) && !Schema::hasColumn($name, 'cities')) {
                Schema::table($name, fn(Blueprint $table) => $table->json('cities')->nullable());
            }
        }
        // One name per city, as it is written in both languages.
        if (Schema::hasTable('cities')) {
            foreach (['yaounde' => 'Yaoundé', 'ngaoundere' => 'Ngaoundéré', 'edea' => 'Edéa', 'bangangte' => 'Bangangté', 'kousseri' => 'Kousséri', 'sangmelima' => 'Sangmélima',
                         'kaele' => 'Kaélé', 'tignere' => 'Tignère', 'tchollire' => 'Tcholliré', 'belabo' => 'Bélabo', 'eseka' => 'Eséka', 'kye-ossi' => 'Kyé-Ossi'] as $slug => $name) {
                DB::table('cities')->where('slug', $slug)->update(['name' => $name, 'name_fr' => null]);
            }
        }
        // Alerts asked for before cities: where their owner is.
        DB::statement('UPDATE listing_alerts a JOIN users u ON u.id = a.user_id SET a.city_id = u.city_id WHERE a.city_id IS NULL');
        DB::statement('UPDATE job_alerts a JOIN users u ON u.id = a.user_id SET a.city_id = u.city_id WHERE a.city_id IS NULL');
    }

    public function down(): void
    {
        foreach (['listing_alerts', 'admin_notifications'] as $name) {
            Schema::table($name, fn(Blueprint $table) => $table->dropColumn('city_id'));
        }
        foreach (['banner_setups', 'send_notifications'] as $name) {
            Schema::hasTable($name) && Schema::table($name, fn(Blueprint $table) => $table->dropColumn('cities'));
        }
    }
};
