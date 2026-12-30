<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('renewal_work', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('subscription_id');
            $table->foreign(['tenant_id', 'subscription_id'], 'renewal_subscription_tenant_fk')->references(['tenant_id', 'id'])->on('tenant_subscriptions')->restrictOnDelete();
            $table->timestamp('due_at');
            $table->string('kind', 16);
            $table->timestamp('resolved_at')->nullable();
            $table->timestamp('created_at');
            $table->unique(['subscription_id', 'due_at', 'kind'], 'renewal_unique_period');
            $table->index(['resolved_at', 'due_at', 'id'], 'renewal_open_due');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('renewal_work');
    }
};
