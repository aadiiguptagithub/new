<?php

use App\Domain\Billing\SaasInvoiceLedger;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('manual_subscription_payments', function (Blueprint $table) {
            $table->string('cycle', 8)->nullable();
        });

        Schema::create('saas_invoices', function (Blueprint $table) {
            $table->id();
            $table->string('number', 40)->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('plan_version_id')->constrained()->restrictOnDelete();
            $table->string('company_name');
            $table->string('plan_name');
            $table->string('source', 12);
            $table->unsignedBigInteger('source_id');
            $table->string('channel', 20);
            $table->string('cycle', 8)->nullable();
            $table->unsignedBigInteger('amount_minor');
            $table->char('currency', 3);
            $table->char('provider_account', 64)->nullable();
            $table->string('provider_payment_id', 48)->nullable()->unique();
            $table->dateTime('issued_at');
            $table->unique(['tenant_id', 'id'], 'saas_invoices_tenant_key');
            $table->unique(['source', 'source_id'], 'saas_invoices_source_key');
            $table->index(['issued_at', 'id']);
            $table->index(['tenant_id', 'issued_at', 'id']);
        });

        Schema::create('saas_refunds', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('invoice_id');
            $table->foreign(['tenant_id', 'invoice_id'], 'saas_refunds_invoice_fk')->references(['tenant_id', 'id'])
                ->on('saas_invoices')->restrictOnDelete();
            $table->text('reference');
            $table->char('reference_hash', 64)->unique();
            $table->unsignedBigInteger('amount_minor');
            $table->string('state', 12)->default('pending');
            $table->foreignId('recorded_by')->constrained('platform_users')->restrictOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('platform_users')->restrictOnDelete();
            $table->char('request_key_hash', 64);
            $table->dateTime('reviewed_at')->nullable();
            $table->timestamps();
            $table->unique(['recorded_by', 'request_key_hash'], 'saas_refunds_request_key');
            $table->index(['invoice_id', 'state', 'id']);
            $table->index(['state', 'reviewed_at', 'id']);
        });

        DB::statement("ALTER TABLE saas_invoices ADD CONSTRAINT saas_invoice_payment_check CHECK (amount_minor > 0 AND currency = 'INR' AND (cycle IS NULL OR cycle IN ('monthly','annual')) AND ((source = 'manual' AND channel IN ('cash','upi','bank_transfer') AND provider_account IS NULL AND provider_payment_id IS NULL) OR (source IN ('checkout','mandate') AND channel = 'razorpay' AND provider_account IS NOT NULL AND provider_payment_id IS NOT NULL)))");
        DB::statement("ALTER TABLE saas_refunds ADD CONSTRAINT saas_refunds_review_check CHECK (amount_minor > 0 AND ((state = 'pending' AND reviewed_by IS NULL AND reviewed_at IS NULL) OR (state IN ('approved','rejected') AND reviewed_by IS NOT NULL AND reviewed_by <> recorded_by AND reviewed_at IS NOT NULL)))");

        app(SaasInvoiceLedger::class)->backfill();
    }

    public function down(): void
    {
        Schema::dropIfExists('saas_refunds');
        Schema::dropIfExists('saas_invoices');
        Schema::table('manual_subscription_payments', function (Blueprint $table) {
            $table->dropColumn('cycle');
        });
    }
};
