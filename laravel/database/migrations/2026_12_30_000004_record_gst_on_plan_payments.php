<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLES = ['billing_orders', 'manual_subscription_payments', 'billing_mandates', 'saas_invoices'];

    /**
     * The GST a plan payment was asked with, and on the invoice who charged it and how it splits. Kept with each
     * payment, so a later change of the rate or of the GSTIN never touches what was already paid. Empty without GST.
     */
    public function up(): void
    {
        foreach (self::TABLES as $name) {
            if (! Schema::hasColumn($name, 'tax')) {
                Schema::table($name, fn (Blueprint $table) => $table->text('tax')->nullable());
            }
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropColumn('tax'));
        }
    }
};
