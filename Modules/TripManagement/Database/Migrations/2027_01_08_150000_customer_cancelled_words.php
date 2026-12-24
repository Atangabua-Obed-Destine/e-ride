<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** A driver whose customer cancels was told "Customer just declined a request": said plainly, where the admin has not changed it. */
return new class extends Migration {
    public function up(): void
    {
        DB::table('firebase_push_notifications')->where('value', 'Customer just declined a request.')
            ->update(['value' => 'The customer cancelled this trip. You are free for new requests.', 'updated_at' => now()]);
    }

    public function down(): void
    {
        DB::table('firebase_push_notifications')->where('value', 'The customer cancelled this trip. You are free for new requests.')
            ->update(['value' => 'Customer just declined a request.']);
    }
};
