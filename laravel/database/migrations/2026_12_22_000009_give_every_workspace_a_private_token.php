<?php

use App\Domain\Tenancy\Actions\WorkspaceDeviceToken;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * A workspace without a private token skipped the "prove this workspace's token" check.
     * Give each one a token; devices that are already signed in stay signed in.
     */
    public function up(): void
    {
        $tokens = app(WorkspaceDeviceToken::class);
        DB::table('tenants')
            ->where(fn ($query) => $query->whereNull('workspace_token_hash')->orWhere('workspace_token_hash', ''))
            ->orderBy('id')->pluck('id')
            ->each(fn ($id) => $tokens->ensureTenantToken((int) $id));
    }

    public function down(): void
    {
        // Tokens are kept: removing them would switch the check off again.
    }
};
