<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Older studios have both stages on one position, so a lead that moves on to Qualified looks as if it went back. */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("UPDATE lead_statuses AS visit JOIN lead_statuses AS qualified ON qualified.tenant_id = visit.tenant_id AND qualified.code = 'qualified'
            SET visit.position = qualified.position - 1
            WHERE visit.code = 'site_visit_completed' AND visit.position = qualified.position AND qualified.position > 0");
    }

    public function down(): void
    {
        // The earlier shared position carried no meaning.
    }
};
