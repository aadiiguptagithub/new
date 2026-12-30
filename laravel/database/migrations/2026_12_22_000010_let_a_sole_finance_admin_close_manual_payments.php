<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * The "reviewer must differ from the recorder" rule moves into the application, which can tell
     * whether a second finance reviewer exists. A platform with one admin could never close a payment.
     */
    public function up(): void
    {
        $this->dropReviewCheck();
        DB::statement("ALTER TABLE manual_subscription_payments ADD CONSTRAINT manual_payments_review_check CHECK ((state = 'pending' AND reviewed_by IS NULL AND reviewed_at IS NULL) OR (state IN ('approved','rejected') AND reviewed_by IS NOT NULL AND reviewed_at IS NOT NULL))");
    }

    public function down(): void
    {
        $this->dropReviewCheck();
        // Self-reviewed rows would break the old rule, so it is only restored when none exist.
        if (! DB::table('manual_subscription_payments')->whereColumn('reviewed_by', 'recorded_by')->exists()) {
            DB::statement("ALTER TABLE manual_subscription_payments ADD CONSTRAINT manual_payments_review_check CHECK ((state = 'pending' AND reviewed_by IS NULL AND reviewed_at IS NULL) OR (state IN ('approved','rejected') AND reviewed_by IS NOT NULL AND reviewed_by <> recorded_by AND reviewed_at IS NOT NULL))");
        }
    }

    private function dropReviewCheck(): void
    {
        if (stripos((string) DB::selectOne('SELECT VERSION() AS v')->v, 'mariadb') !== false) {
            DB::statement('ALTER TABLE manual_subscription_payments DROP CONSTRAINT IF EXISTS manual_payments_review_check');

            return;
        }

        $exists = DB::table('information_schema.table_constraints')
            ->where('table_schema', DB::getDatabaseName())->where('table_name', 'manual_subscription_payments')
            ->where('constraint_type', 'CHECK')->where('constraint_name', 'manual_payments_review_check')->exists();
        if ($exists) {
            DB::statement('ALTER TABLE manual_subscription_payments DROP CHECK `manual_payments_review_check`');
        }
    }
};
