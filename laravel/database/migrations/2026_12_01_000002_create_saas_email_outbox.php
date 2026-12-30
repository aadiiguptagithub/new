<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('saas_email_outbox', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->string('template', 40);
            $table->string('event_key', 100);
            $table->json('bindings');
            $table->enum('state', ['pending', 'sending', 'sent', 'uncertain', 'skipped'])->default('pending');
            $table->timestamps();
            $table->unique(['tenant_id', 'template', 'event_key']);
            $table->index(['state', 'id']);
            $table->index(['state', 'updated_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('saas_email_outbox');
    }
};
