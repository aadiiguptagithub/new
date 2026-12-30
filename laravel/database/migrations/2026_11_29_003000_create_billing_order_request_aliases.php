<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('billing_order_requests', function (Blueprint $table) {
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('billing_order_id');
            $table->char('request_key_hash', 64);
            $table->timestamp('created_at')->useCurrent();
            $table->primary(['tenant_id', 'request_key_hash'], 'billing_order_requests_pk');
            $table->foreign(['tenant_id', 'billing_order_id'], 'billing_order_requests_owned_order_fk')
                ->references(['tenant_id', 'id'])->on('billing_orders')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('billing_order_requests');
    }
};
