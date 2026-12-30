<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lead_forms', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->string('kind', 20);
            $table->unsignedSmallInteger('revision')->default(0);
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'kind', 'id']);
        });
        Schema::create('lead_form_versions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('form_id');
            $table->foreign(['tenant_id', 'form_id'], 'lead_form_versions_parent_fk')->references(['tenant_id', 'id'])->on('lead_forms')->restrictOnDelete();
            $table->unsignedSmallInteger('revision');
            $table->string('title', 100);
            $table->json('fields');
            $table->json('origins');
            $table->string('theme', 12);
            $table->string('pixel_id', 32)->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'form_id', 'revision'], 'lead_form_versions_revision_key');
        });
        Schema::create('lead_questionnaire_shares', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('lead_id');
            $table->unsignedBigInteger('version_id');
            $table->foreign(['tenant_id', 'lead_id'], 'question_share_lead_fk')->references(['tenant_id', 'id'])->on('leads')->restrictOnDelete();
            $table->foreign(['tenant_id', 'version_id'], 'question_share_version_fk')->references(['tenant_id', 'id'])->on('lead_form_versions')->restrictOnDelete();
            $table->char('token_hash', 64);
            $table->char('call_reference', 64)->nullable();
            $table->dateTime('expires_at');
            $table->dateTime('revoked_at')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'call_reference']);
            $table->index(['tenant_id', 'lead_id', 'id']);
        });
        Schema::create('lead_form_responses', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('lead_id');
            $table->unsignedBigInteger('version_id');
            $table->unsignedBigInteger('share_id')->nullable();
            $table->foreign(['tenant_id', 'lead_id'], 'lead_responses_lead_fk')->references(['tenant_id', 'id'])->on('leads')->restrictOnDelete();
            $table->foreign(['tenant_id', 'version_id'], 'lead_responses_version_fk')->references(['tenant_id', 'id'])->on('lead_form_versions')->restrictOnDelete();
            $table->foreign(['tenant_id', 'share_id'], 'lead_responses_share_fk')->references(['tenant_id', 'id'])->on('lead_questionnaire_shares')->restrictOnDelete();
            $table->char('submission_key', 64);
            $table->char('fingerprint', 64);
            $table->json('answers');
            $table->unsignedSmallInteger('consent_version')->nullable();
            $table->boolean('marketing_consent')->default(false);
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['tenant_id', 'submission_key']);
            $table->unique('share_id');
            $table->index(['tenant_id', 'lead_id', 'id']);
        });
    }

    public function down(): void
    {
        foreach (['lead_form_responses', 'lead_questionnaire_shares', 'lead_form_versions', 'lead_forms'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
