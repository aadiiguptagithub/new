<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('call_logs', function (Blueprint $table): void {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('membership_id');
            $table->unsignedBigInteger('lead_id')->nullable();
            $table->string('device_id', 100);
            $table->string('device_call_key', 128);
            $table->string('phone_raw', 32);
            $table->string('phone_normalized', 20);
            $table->string('direction', 16);
            $table->unsignedInteger('duration_sec')->default(0);
            $table->dateTime('started_at');
            $table->unsignedTinyInteger('sim_slot')->nullable();
            $table->string('match_status', 16);
            $table->unsignedSmallInteger('matched_count')->default(1);
            $table->timestamp('created_at')->useCurrent();

            $table->foreign(['tenant_id', 'membership_id'], 'call_logs_owned_membership_fk')
                ->references(['tenant_id', 'id'])->on('memberships')->restrictOnDelete();
            // Restrict on composite (tenant_id, lead_id) instead of nullOnDelete.
            // LeadDirectory::delete() sets lead_id = null explicitly before deleting the lead row.
            $table->foreign(['tenant_id', 'lead_id'], 'call_logs_owned_lead_fk')
                ->references(['tenant_id', 'id'])->on('leads')->restrictOnDelete();

            // Idempotency key excludes device_id so reinstalling the app does not create duplicates.
            $table->unique(['tenant_id', 'user_id', 'device_call_key'], 'call_logs_idempotency_unique');
            $table->index(['tenant_id', 'lead_id', 'started_at'], 'call_logs_tenant_lead_idx');
            $table->index(['tenant_id', 'user_id', 'started_at'], 'call_logs_tenant_user_idx');
            $table->index(['tenant_id', 'phone_normalized'], 'call_logs_tenant_phone_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('call_logs');
    }
};
