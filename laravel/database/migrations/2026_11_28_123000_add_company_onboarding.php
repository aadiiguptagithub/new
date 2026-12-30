<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table) {
            $table->string('contact_email')->nullable();
            $table->string('contact_name', 100)->nullable();
            $table->string('city', 100)->nullable();
            $table->string('phone', 32)->nullable();
            $table->unsignedInteger('revision')->default(1);
            $table->index(['name', 'id']);
            $table->index(['status', 'name', 'id']);
        });
        Schema::table('memberships', fn (Blueprint $table) => $table->string('quota_reference', 160)->nullable());

        Schema::create('account_invitations', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('tenant_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('issued_by')->constrained('platform_users')->restrictOnDelete();
            $table->string('panel', 16);
            $table->string('role', 20);
            $table->string('email');
            $table->string('name', 100);
            $table->char('token_hash', 64);
            $table->timestamp('expires_at');
            $table->timestamp('accepted_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['tenant_id', 'email', 'expires_at']);
        });

        Schema::create('platform_audit_events', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('actor_id')->nullable()->constrained('platform_users')->restrictOnDelete();
            $table->foreignId('tenant_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('action', 64);
            $table->ulid('subject');
            $table->json('changes')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['tenant_id', 'created_at', 'id']);
            $table->index(['action', 'created_at', 'id']);
            $table->index(['created_at', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_audit_events');
        Schema::dropIfExists('account_invitations');
        Schema::table('memberships', fn (Blueprint $table) => $table->dropColumn('quota_reference'));
        Schema::table('tenants', function (Blueprint $table) {
            $table->dropIndex(['name', 'id']);
            $table->dropIndex(['status', 'name', 'id']);
            $table->dropColumn(['contact_email', 'contact_name', 'city', 'phone', 'revision']);
        });
    }
};
