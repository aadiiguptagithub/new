<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('memberships', function (Blueprint $table): void {
            $table->timestamp('invitation_expires_at')->nullable();
            $table->index(['status', 'invitation_expires_at', 'tenant_id'], 'membership_invite_expiry_idx');
        });
    }

    public function down(): void
    {
        Schema::table('memberships', function (Blueprint $table): void {
            $table->dropIndex('membership_invite_expiry_idx');
            $table->dropColumn('invitation_expires_at');
        });
    }
};
