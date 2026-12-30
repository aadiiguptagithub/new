<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Records which workspaces a member's current device has proven the private token for,
     * so one workspace's token no longer opens every workspace the member belongs to.
     */
    public function up(): void
    {
        if (! Schema::hasTable('workspace_device_grants')) {
            Schema::create('workspace_device_grants', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
                $table->char('device_hash', 64);
                $table->char('token_hash', 64);
                $table->timestamp('created_at')->nullable();
                $table->unique(['user_id', 'tenant_id']);
            });
        }

        // Members who belong to a single workspace keep working on their current device.
        $single = DB::table('memberships as m')
            ->join('tenants as t', 't.id', '=', 'm.tenant_id')
            ->join('users as u', 'u.id', '=', 'm.user_id')
            ->where('m.status', 'active')->where('t.status', 'active')
            ->whereNotNull('u.active_device_token_hash')->whereNotNull('t.workspace_token_hash')
            ->whereNotExists(fn ($other) => $other->selectRaw('1')->from('memberships as o')
                ->whereColumn('o.user_id', 'm.user_id')->whereColumn('o.id', '<>', 'm.id')->where('o.status', 'active'))
            ->get(['m.user_id', 'm.tenant_id', 'u.active_device_token_hash', 't.workspace_token_hash']);
        foreach ($single as $row) {
            DB::table('workspace_device_grants')->insertOrIgnore([
                'user_id' => $row->user_id, 'tenant_id' => $row->tenant_id,
                'device_hash' => $row->active_device_token_hash, 'token_hash' => $row->workspace_token_hash,
                'created_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('workspace_device_grants');
    }
};
