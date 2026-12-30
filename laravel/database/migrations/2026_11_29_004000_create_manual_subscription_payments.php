<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('manual_subscription_payments', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('subscription_id');
            $table->foreign(['tenant_id', 'subscription_id'], 'manual_payments_subscription_fk')->references(['tenant_id', 'id'])->on('tenant_subscriptions')->restrictOnDelete();
            $table->foreignId('plan_version_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('subscription_revision');
            $table->string('method', 16);
            $table->string('state', 12)->default('pending');
            $table->unsignedBigInteger('amount_minor');
            $table->char('currency', 3);
            $table->text('transaction_reference')->nullable();
            $table->char('transaction_digest', 64)->nullable()->unique();
            $table->string('proof_path', 72)->nullable();
            $table->char('proof_digest', 64)->nullable();
            $table->foreignId('recorded_by')->constrained('platform_users')->restrictOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('platform_users')->restrictOnDelete();
            $table->char('request_key_hash', 64);
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
            $table->unique(['recorded_by', 'request_key_hash'], 'manual_payments_request_key');
            $table->index(['tenant_id', 'subscription_revision', 'state'], 'manual_payments_subscription_review');
            $table->index(['state', 'id']);
        });

        DB::statement("ALTER TABLE manual_subscription_payments ADD CONSTRAINT manual_payments_proof_check CHECK ((method = 'cash' AND transaction_reference IS NULL AND transaction_digest IS NULL AND proof_path IS NULL AND proof_digest IS NULL) OR (method IN ('bank_transfer','upi') AND transaction_reference IS NOT NULL AND transaction_digest IS NOT NULL AND proof_path IS NOT NULL AND proof_digest IS NOT NULL))");
        DB::statement("ALTER TABLE manual_subscription_payments ADD CONSTRAINT manual_payments_review_check CHECK ((state = 'pending' AND reviewed_by IS NULL AND reviewed_at IS NULL) OR (state IN ('approved','rejected') AND reviewed_by IS NOT NULL AND reviewed_by <> recorded_by AND reviewed_at IS NOT NULL))");
    }

    public function down(): void
    {
        Schema::dropIfExists('manual_subscription_payments');
    }
};
