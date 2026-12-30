<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Deleting a company removes its invoices and refunds. What was collected and refunded is copied here
     * first, so past finance reports and revenue charts keep the same totals.
     */
    public function up(): void
    {
        if (Schema::hasTable('saas_revenue_archive')) {
            return;
        }
        Schema::create('saas_revenue_archive', function (Blueprint $table): void {
            $table->id();
            $table->string('kind', 10);
            $table->string('reference', 40);
            $table->string('company_name');
            $table->string('plan_name');
            $table->string('cycle', 16)->nullable();
            $table->string('channel', 20);
            $table->unsignedBigInteger('amount_minor');
            $table->char('currency', 3);
            $table->dateTime('occurred_at');
            $table->dateTime('archived_at');
            $table->index(['kind', 'occurred_at', 'id'], 'saas_revenue_archive_kind_occurred_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('saas_revenue_archive');
    }
};
