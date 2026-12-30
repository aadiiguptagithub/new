<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plans', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->string('code', 48)->unique();
            $table->string('name', 100);
            $table->text('description')->nullable();
            $table->string('status', 16)->default('draft');
            $table->unsignedInteger('revision')->default(1);
            $table->foreignId('created_by')->constrained('platform_users')->restrictOnDelete();
            $table->unsignedBigInteger('latest_version_id')->nullable();
            $table->unsignedBigInteger('published_version_id')->nullable();
            $table->timestamps();
            $table->index(['status', 'name', 'id']);
            $table->index(['name', 'id']);
        });
        Schema::create('plan_versions', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('plan_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('version');
            $table->string('name', 100);
            $table->text('description')->nullable();
            $table->char('currency', 3);
            $table->unsignedBigInteger('monthly_amount_minor');
            $table->unsignedBigInteger('annual_amount_minor');
            $table->foreignId('created_by')->constrained('platform_users')->restrictOnDelete();
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['plan_id', 'version']);
            $table->unique(['plan_id', 'id']);
        });
        Schema::table('plans', function (Blueprint $table) {
            $table->foreign(['id', 'latest_version_id'], 'plans_latest_version_fk')->references(['plan_id', 'id'])->on('plan_versions')->restrictOnDelete();
            $table->foreign(['id', 'published_version_id'], 'plans_published_version_fk')->references(['plan_id', 'id'])->on('plan_versions')->restrictOnDelete();
        });
        Schema::create('plan_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('plan_id')->constrained()->restrictOnDelete();
            $table->foreignId('actor_id')->constrained('platform_users')->restrictOnDelete();
            $table->unsignedBigInteger('version_id')->nullable();
            $table->foreign(['plan_id', 'version_id'])->references(['plan_id', 'id'])->on('plan_versions')->restrictOnDelete();
            $table->string('action', 32);
            $table->timestamp('created_at')->useCurrent();
            $table->index(['plan_id', 'created_at', 'id']);
        });
        Schema::create('idempotency_keys', function (Blueprint $table) {
            $table->id();
            $table->string('scope', 96);
            $table->string('operation', 64);
            $table->char('key_hash', 64);
            $table->char('payload_hash', 64);
            $table->json('response');
            $table->unsignedSmallInteger('status_code');
            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('expires_at')->index();
            $table->unique(['scope', 'operation', 'key_hash']);
        });
        DB::statement("ALTER TABLE plans ADD CONSTRAINT plans_publication_check CHECK (status IN ('draft','published','archived') AND (status <> 'published' OR published_version_id IS NOT NULL))");
        DB::statement("ALTER TABLE plan_versions ADD CONSTRAINT plan_prices_check CHECK (currency = 'INR' AND monthly_amount_minor <= 999999999 AND annual_amount_minor <= 999999999)");
    }

    public function down(): void
    {
        Schema::table('plans', function (Blueprint $table) {
            $table->dropForeign('plans_latest_version_fk');
            $table->dropForeign('plans_published_version_fk');
        });
        Schema::dropIfExists('plan_events');
        Schema::dropIfExists('plan_versions');
        Schema::dropIfExists('idempotency_keys');
        Schema::dropIfExists('plans');
    }
};
