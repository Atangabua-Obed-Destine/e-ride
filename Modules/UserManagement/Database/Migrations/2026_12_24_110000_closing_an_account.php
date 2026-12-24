<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /** What happened to an account that was closed. No name, phone or other detail of the person: only the id. */
    public function up(): void
    {
        if (!Schema::hasTable('account_closures')) {
            Schema::create('account_closures', function (Blueprint $t) {
                $t->id();
                $t->foreignUuid('user_id')->index();
                $t->string('user_type', 20);
                $t->string('status', 12)->index();            // waiting (to be erased), hidden, erased, kept (reopened)
                $t->string('source', 10);                     // app, web, admin
                $t->foreignUuid('asked_by')->nullable();      // the member of staff, when it was one
                $t->dateTime('erase_on')->nullable()->index();
                $t->string('waits_for', 60)->nullable();      // why it is not erased yet, when its day has come
                $t->json('hid')->nullable();                  // what was taken off the public pages, to put back if the account is kept
                $t->json('counts')->nullable();               // rows and files erased, per table
                $t->dateTime('erased_at')->nullable();
                $t->foreignUuid('erased_by')->nullable();
                $t->timestamps();
            });
        }
        // Google Play asks that an account can really be erased; "hide" is one click away in the settings.
        foreach (['account_closing_mode' => 'erase', 'account_closing_days' => 14] as $key => $value) {
            if (!DB::table('business_settings')->where('key_name', $key)->exists()) {
                updateBusinessSetting(keyName: $key, settingType: 'account_closing', value: (string)$value);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('account_closures');
        DB::table('business_settings')->where('settings_type', 'account_closing')->delete();
    }
};
