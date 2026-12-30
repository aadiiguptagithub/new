<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lead_statuses', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->string('code', 40);
            $table->string('name', 64);
            $table->string('stage', 12);
            $table->unsignedSmallInteger('position');
            $table->unique(['tenant_id', 'code']);
            $table->unique(['tenant_id', 'name']);
            $table->unique(['tenant_id', 'id']);
        });

        Schema::create('leads', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('status_id');
            $table->foreign(['tenant_id', 'status_id'], 'leads_owned_status_fk')->references(['tenant_id', 'id'])->on('lead_statuses')->restrictOnDelete();
            $table->string('name', 120);
            $table->string('email', 254)->nullable();
            $table->string('phone', 20)->nullable();
            $table->string('source', 24);
            $table->string('campaign_id', 80)->nullable();
            $table->string('ad_set_id', 80)->nullable();
            $table->string('ad_group_id', 80)->nullable();
            $table->string('ad_id', 80)->nullable();
            $table->string('form_id', 80)->nullable();
            $table->boolean('interested')->default(false);
            $table->dateTime('callback_at')->nullable();
            $table->text('requirements')->nullable();
            $table->unsignedInteger('revision')->default(1);
            $table->char('request_key', 64);
            $table->char('request_fingerprint', 64);
            $table->timestamps();
            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'request_key']);
            $table->index(['tenant_id', 'interested', 'callback_at', 'id'], 'leads_priority_index');
            $table->index(['tenant_id', 'name', 'id']);
            $table->index(['tenant_id', 'status_id', 'id']);
            $table->index(['tenant_id', 'source', 'campaign_id', 'ad_set_id', 'ad_group_id', 'ad_id', 'form_id'], 'leads_attribution_index');
        });

        Schema::create('lead_activity', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('lead_id');
            $table->foreign(['tenant_id', 'lead_id'], 'activity_owned_lead_fk')->references(['tenant_id', 'id'])->on('leads')->restrictOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('kind', 24);
            $table->text('body')->nullable();
            $table->json('details')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['tenant_id', 'lead_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lead_activity');
        Schema::dropIfExists('leads');
        Schema::dropIfExists('lead_statuses');
    }
};
