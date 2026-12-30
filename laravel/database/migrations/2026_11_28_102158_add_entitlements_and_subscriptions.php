<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plan_versions', function (Blueprint $table) {
            $table->unsignedInteger('seat_limit')->default(0);
            $table->unsignedInteger('project_limit')->default(0);
            $table->unsignedBigInteger('storage_limit_bytes')->default(0);
            $table->boolean('meta_integration')->default(false);
        });
        DB::statement('ALTER TABLE plan_versions ADD CONSTRAINT plan_entitlement_bounds CHECK (seat_limit <= 100000 AND project_limit <= 1000000 AND storage_limit_bytes <= 1099511627776)');
        Schema::create('tenant_subscriptions', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('tenant_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('plan_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('plan_version_id');
            $table->foreign(['plan_id', 'plan_version_id'])->references(['plan_id', 'id'])->on('plan_versions')->restrictOnDelete();
            $table->string('status', 16);
            $table->string('cycle', 8);
            $table->timestamp('starts_at');
            $table->timestamp('ends_at');
            $table->timestamp('grace_ends_at');
            $table->string('suspended_from', 16)->nullable();
            $table->unsignedInteger('revision')->default(1);
            $table->foreignId('created_by')->constrained('platform_users')->restrictOnDelete();
            $table->timestamps();
            $table->unique(['tenant_id', 'id']);
            $table->index(['status', 'ends_at', 'id']);
            $table->index(['status', 'grace_ends_at', 'id']);
        });
        DB::statement("ALTER TABLE tenant_subscriptions ADD CONSTRAINT subscription_state_check CHECK (revision >= 1 AND status IN ('trial','active','grace','expired','suspended') AND cycle IN ('monthly','annual') AND starts_at < ends_at AND grace_ends_at >= ends_at AND ((status = 'suspended' AND suspended_from IS NOT NULL AND suspended_from IN ('trial','active','grace','expired')) OR (status <> 'suspended' AND suspended_from IS NULL)))");
        Schema::create('entitlement_usage', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->foreign('tenant_id')->references('tenant_id')->on('tenant_subscriptions')->restrictOnDelete();
            $table->string('resource', 16);
            $table->unsignedBigInteger('used')->default(0);
            $table->unique(['tenant_id', 'resource']);
        });
        Schema::create('quota_claims', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->unsignedBigInteger('tenant_id');
            $table->string('resource', 16);
            $table->foreign(['tenant_id', 'resource'])->references(['tenant_id', 'resource'])->on('entitlement_usage')->restrictOnDelete();
            $table->char('key_hash', 64);
            $table->unsignedBigInteger('amount');
            $table->json('response');
            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('released_at')->nullable();
            $table->unique(['tenant_id', 'resource', 'key_hash']);
        });
        DB::statement("ALTER TABLE entitlement_usage ADD CONSTRAINT usage_resource_check CHECK (resource IN ('seats','projects','storage'))");
        DB::statement('ALTER TABLE quota_claims ADD CONSTRAINT quota_amount_check CHECK (amount > 0)');
        Schema::create('subscription_events', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('subscription_id');
            $table->foreign(['tenant_id', 'subscription_id'])->references(['tenant_id', 'id'])->on('tenant_subscriptions')->restrictOnDelete();
            $table->unsignedInteger('revision');
            $table->string('action', 32);
            $table->string('from_status', 16)->nullable();
            $table->string('to_status', 16);
            $table->foreignId('actor_id')->nullable()->constrained('platform_users')->restrictOnDelete();
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['subscription_id', 'revision']);
            $table->index(['tenant_id', 'created_at', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_events');
        Schema::dropIfExists('quota_claims');
        Schema::dropIfExists('entitlement_usage');
        Schema::dropIfExists('tenant_subscriptions');
        DB::statement('ALTER TABLE plan_versions DROP CHECK plan_entitlement_bounds');
        Schema::table('plan_versions', fn (Blueprint $table) => $table->dropColumn(['seat_limit', 'project_limit', 'storage_limit_bytes', 'meta_integration']));
    }
};
