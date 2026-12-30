<?php

use App\Domain\Tenancy\Actions\WorkspaceDeviceToken;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * The workspace token is now a 4-digit PIN. Every workspace still holding a token in the old
     * long format gets a PIN; devices that were already admitted stay admitted.
     */
    public function up(): void
    {
        $tokens = app(WorkspaceDeviceToken::class);
        DB::table('tenants')->orderBy('id')->pluck('id')
            ->each(fn ($id) => $tokens->ensureTenantToken((int) $id));
    }

    public function down(): void
    {
        // PINs are kept: the old long tokens cannot be brought back.
    }
};
