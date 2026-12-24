<?php

use App\Lib\PrivateFiles;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration {
    /** ID pictures, licences and papers of cars were open to anybody who had the address: they move to private storage. */
    public function up(): void
    {
        PrivateFiles::moveOld();
        // Run by a system user who may not delete the site's files, copies would stay open in silence.
        if ($left = PrivateFiles::stillPublic()) {
            throw new RuntimeException("$left papers are still in the public folder. Run this as the user of the website (www-data).");
        }
    }

    public function down(): void
    {
    }
};
