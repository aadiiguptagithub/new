<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('billing_mandates', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id')->unique();
            $table->unsignedBigInteger('subscription_id');
            $table->foreign(['tenant_id', 'subscription_id'], 'mandates_subscription_fk')
                ->references(['tenant_id', 'id'])->on('tenant_subscriptions')->restrictOnDelete();
            $table->foreignId('plan_version_id')->constrained()->restrictOnDelete();
            $table->char('provider_account', 64);
            $table->string('provider_subscription_id', 48);
            $table->string('provider_plan_id', 48);
            $table->string('state', 20);
            $table->string('cycle', 8);
            $table->char('currency', 3);
            $table->unsignedBigInteger('amount_minor');
            $table->unsignedBigInteger('last_event_at')->default(0);
            $table->timestamps();
            $table->unique(['tenant_id', 'id'], 'mandates_tenant_key');
            $table->unique(['provider_account', 'provider_subscription_id'], 'mandates_provider_key');
        });

        Schema::create('billing_mandate_charges', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('mandate_id');
            $table->foreign(['tenant_id', 'mandate_id'], 'mandate_charges_mandate_fk')
                ->references(['tenant_id', 'id'])->on('billing_mandates')->restrictOnDelete();
            $table->char('provider_account', 64);
            $table->string('provider_payment_id', 48);
            $table->string('provider_invoice_id', 48);
            $table->dateTime('period_start');
            $table->dateTime('period_end');
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['provider_account', 'provider_payment_id'], 'mandate_charges_payment_key');
            $table->unique(['provider_account', 'provider_invoice_id'], 'mandate_charges_invoice_key');
            $table->unique(['mandate_id', 'period_start'], 'mandate_charges_cycle_key');
        });

        Schema::table('billing_webhook_inbox', function (Blueprint $table) {
            $table->string('provider_subscription_id', 48)->nullable();
            $table->unsignedBigInteger('provider_event_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('billing_webhook_inbox', function (Blueprint $table) {
            $table->dropColumn(['provider_subscription_id', 'provider_event_at']);
        });
        Schema::dropIfExists('billing_mandate_charges');
        Schema::dropIfExists('billing_mandates');
    }
};
