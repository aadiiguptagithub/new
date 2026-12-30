<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const CHECK = "amount_minor > 0 AND currency = 'INR' AND (cycle IS NULL OR cycle IN (%s)) AND ((source = 'manual' AND channel IN ('cash','upi','bank_transfer') AND provider_account IS NULL AND provider_payment_id IS NULL) OR (source IN ('checkout','mandate') AND channel = 'razorpay' AND provider_account IS NOT NULL AND provider_payment_id IS NOT NULL))";

    /** Invoices could only record monthly and annual payments, so a quarterly or half-yearly one could not be saved. */
    public function up(): void
    {
        $this->rebuild(16, "'monthly','quarterly','half_yearly','annual'");
    }

    public function down(): void
    {
        DB::table('saas_invoices')->whereIn('cycle', ['quarterly', 'half_yearly'])->update(['cycle' => null]);
        $this->rebuild(8, "'monthly','annual'");
    }

    private function rebuild(int $length, string $cycles): void
    {
        $exists = DB::table('information_schema.TABLE_CONSTRAINTS')->whereRaw('CONSTRAINT_SCHEMA = DATABASE()')
            ->where('TABLE_NAME', 'saas_invoices')->where('CONSTRAINT_NAME', 'saas_invoice_payment_check')->exists();
        if ($exists) {
            DB::statement('ALTER TABLE saas_invoices DROP CONSTRAINT saas_invoice_payment_check');
        }
        DB::statement('ALTER TABLE saas_invoices MODIFY cycle VARCHAR('.$length.') NULL');
        DB::statement('ALTER TABLE saas_invoices ADD CONSTRAINT saas_invoice_payment_check CHECK ('.sprintf(self::CHECK, $cycles).')');
    }
};
