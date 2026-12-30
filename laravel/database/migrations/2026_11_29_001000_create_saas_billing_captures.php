<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('billing_captures', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('billing_order_id')->unique();
            $table->foreign(['tenant_id', 'billing_order_id'], 'captures_owned_order_fk')->references(['tenant_id', 'id'])->on('billing_orders')->restrictOnDelete();
            $table->char('provider_account', 64);
            $table->string('provider_payment_id', 48);
            $table->unique(['provider_account', 'provider_payment_id'], 'captures_provider_unique');
            $table->timestamp('created_at')->useCurrent();
            $table->index(['tenant_id', 'created_at', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('billing_captures');
    }
};
