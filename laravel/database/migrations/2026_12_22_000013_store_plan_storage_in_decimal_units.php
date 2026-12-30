<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Storage is sold and entered in decimal units (1 GB = 1,000,000,000 bytes). Older plan versions were
     * saved in binary units, so "5 GB" showed as 5.37 GB. A value that is an exact number of binary GB or MB
     * becomes the same number of decimal GB or MB; anything else was typed in decimal already and stays.
     */
    public function up(): void
    {
        DB::statement('UPDATE plan_versions SET storage_limit_bytes = (storage_limit_bytes DIV 1073741824) * 1000000000
            WHERE storage_limit_bytes > 0 AND MOD(storage_limit_bytes, 1073741824) = 0');
        DB::statement('UPDATE plan_versions SET storage_limit_bytes = (storage_limit_bytes DIV 1048576) * 1000000
            WHERE storage_limit_bytes > 0 AND MOD(storage_limit_bytes, 1048576) = 0 AND MOD(storage_limit_bytes, 1000000) <> 0');
    }

    public function down(): void
    {
        // The binary values cannot be told apart from decimal ones afterwards, and nothing needs them back.
    }
};
