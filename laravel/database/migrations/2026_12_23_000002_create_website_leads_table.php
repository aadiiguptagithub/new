<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Enquiries sent from the public website's contact and quote forms. SaaS Admin reads them. */
    public function up(): void
    {
        if (Schema::hasTable('website_leads')) {
            return;
        }
        Schema::create('website_leads', function (Blueprint $table): void {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->string('name', 120);
            $table->string('phone', 24);
            $table->string('email', 254)->nullable();
            $table->string('industry', 120)->nullable();
            $table->string('team_size', 120)->nullable();
            $table->string('source', 20)->default('demo');
            $table->string('page', 20)->nullable();
            $table->string('status', 20)->default('new');
            $table->timestamps();
            $table->index(['status', 'id'], 'website_leads_status_idx');
            $table->index(['phone', 'created_at'], 'website_leads_phone_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('website_leads');
    }
};
