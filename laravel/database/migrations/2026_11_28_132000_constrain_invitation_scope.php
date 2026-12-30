<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE account_invitations ADD CONSTRAINT invitation_panel_role_check CHECK ((panel = 'workspace' AND tenant_id IS NOT NULL AND role = 'owner') OR (panel = 'platform' AND tenant_id IS NULL AND role IN ('finance','support','operations'))) ");
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE account_invitations DROP CHECK invitation_panel_role_check');
    }
};
