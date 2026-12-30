<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('billing_webhook_inbox', function (Blueprint $table) {
            $table->id();
            $table->char('provider_account', 64);
            $table->string('event_id', 128);
            $table->char('payload_hash', 64);
            $table->string('event_type', 48);
            $table->string('provider_order_id', 48)->nullable();
            $table->string('provider_payment_id', 48)->nullable();
            $table->string('status', 12);
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('available_at')->useCurrent();
            $table->timestamp('received_at')->useCurrent();
            $table->timestamp('processed_at')->nullable();
            $table->unique(['provider_account', 'event_id']);
            $table->unique(['provider_account', 'payload_hash']);
            $table->index(['provider_account', 'status', 'available_at', 'id'], 'billing_webhook_work_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('billing_webhook_inbox');
    }
};
