<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('billing_orders', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('plan_version_id')->constrained()->restrictOnDelete();
            $table->char('request_key_hash', 64);
            $table->string('cycle', 7);
            $table->unsignedBigInteger('amount_minor');
            $table->char('currency', 3);
            $table->char('provider_account', 64);
            $table->string('provider_mode', 8);
            $table->string('provider_order_id', 48)->nullable();
            $table->string('status', 16);
            $table->timestamps();
            $table->unique(['tenant_id', 'request_key_hash']);
            $table->unique(['tenant_id', 'id']);
            $table->unique(['provider_account', 'provider_mode', 'provider_order_id'], 'billing_orders_provider_unique');
            $table->index(['tenant_id', 'status', 'id']);
        });

        DB::statement("ALTER TABLE billing_orders ADD CONSTRAINT billing_orders_snapshot_check CHECK (amount_minor BETWEEN 100 AND 999999999 AND currency = 'INR' AND cycle IN ('monthly', 'annual') AND provider_mode = 'test')");
        DB::statement("ALTER TABLE billing_orders ADD CONSTRAINT billing_orders_state_check CHECK (status IN ('creating', 'reconciling', 'ready', 'settled') AND ((status IN ('ready', 'settled')) = (provider_order_id IS NOT NULL)))");
    }

    public function down(): void
    {
        Schema::dropIfExists('billing_orders');
    }
};
