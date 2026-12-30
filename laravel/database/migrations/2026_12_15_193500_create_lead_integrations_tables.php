<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('integration_connections', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('provider', 32);
            $table->string('name', 140);
            $table->string('status', 24)->default('not_configured');
            $table->string('site_key', 48)->nullable()->unique();
            $table->string('external_account_id', 160)->nullable();
            $table->json('settings')->nullable();
            $table->mediumText('credentials_encrypted')->nullable();
            $table->dateTime('script_last_seen_at')->nullable();
            $table->string('script_last_seen_path', 255)->nullable();
            $table->dateTime('last_checked_at')->nullable();
            $table->string('last_check_status', 32)->nullable();
            $table->string('last_check_message', 255)->nullable();
            $table->dateTime('last_received_at')->nullable();
            $table->unsignedInteger('leads_count')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'provider', 'id'], 'integration_conn_tenant_provider_idx');
            $table->index(['provider', 'external_account_id'], 'integration_conn_external_idx');
        });

        Schema::create('integration_form_mappings', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('connection_id');
            $table->foreign(['tenant_id', 'connection_id'], 'integration_forms_owned_conn_fk')
                ->references(['tenant_id', 'id'])
                ->on('integration_connections')
                ->cascadeOnDelete();
            $table->string('external_form_id', 140);
            $table->string('form_name', 140);
            $table->string('page_path', 255)->nullable();
            $table->string('status', 24)->default('discovered');
            $table->json('field_map');
            $table->json('sample_payload')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->unsignedInteger('submissions_count')->default(0);
            $table->unsignedInteger('leads_count')->default(0);
            $table->dateTime('last_submitted_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'connection_id', 'external_form_id'], 'integration_forms_unique_ext');
            $table->index(['tenant_id', 'connection_id', 'status'], 'integration_forms_status_idx');
        });

        Schema::create('integration_webhook_receipts', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('connection_id');
            $table->unsignedBigInteger('form_mapping_id')->nullable();
            $table->unsignedBigInteger('lead_id')->nullable();
            $table->foreign(['tenant_id', 'connection_id'], 'integration_receipts_owned_conn_fk')
                ->references(['tenant_id', 'id'])
                ->on('integration_connections')
                ->cascadeOnDelete();
            $table->string('provider', 32);
            $table->string('external_event_id', 160);
            $table->char('payload_fingerprint', 64);
            $table->boolean('is_test')->default(false);
            $table->string('status', 24);
            $table->string('page_url', 300)->nullable();
            $table->string('summary', 255)->nullable();
            $table->json('attribution')->nullable();
            $table->json('payload_snapshot')->nullable();
            $table->unsignedSmallInteger('attempts')->default(1);
            $table->string('error_message', 255)->nullable();
            $table->dateTime('received_at');
            $table->dateTime('processed_at')->nullable();

            $table->unique(['tenant_id', 'connection_id', 'external_event_id'], 'integration_receipts_idempotent_uq');
            $table->index(['tenant_id', 'received_at', 'id'], 'integration_receipts_recent_idx');
            $table->index(['tenant_id', 'connection_id', 'form_mapping_id', 'id'], 'integration_receipts_form_idx');
        });

        Schema::create('integration_conversion_deliveries', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('connection_id');
            $table->unsignedBigInteger('lead_id')->nullable();
            $table->foreign(['tenant_id', 'connection_id'], 'integration_conv_owned_conn_fk')
                ->references(['tenant_id', 'id'])
                ->on('integration_connections')
                ->cascadeOnDelete();
            $table->string('provider', 32);
            $table->string('stage_name', 80);
            $table->string('destination_action', 120);
            $table->string('event_key', 160);
            $table->string('consent_state', 24)->default('unknown');
            $table->boolean('is_test')->default(false);
            $table->string('status', 24)->default('waiting');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->string('provider_request_id', 140)->nullable();
            $table->string('diagnostics', 255)->nullable();
            $table->json('payload_preview')->nullable();
            $table->dateTime('occurred_at');
            $table->dateTime('sent_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'connection_id', 'event_key'], 'integration_conv_event_key_uq');
            $table->index(['tenant_id', 'status', 'id'], 'integration_conv_status_idx');
            $table->index(['tenant_id', 'connection_id', 'occurred_at'], 'integration_conv_recent_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('integration_conversion_deliveries');
        Schema::dropIfExists('integration_webhook_receipts');
        Schema::dropIfExists('integration_form_mappings');
        Schema::dropIfExists('integration_connections');
    }
};
