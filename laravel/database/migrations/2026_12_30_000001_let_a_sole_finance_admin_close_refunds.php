<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * As for manual payments: "the reviewer must differ from the recorder" is decided by the application, which
     * knows whether a second finance reviewer exists. A platform with one admin could never close a refund.
     * No row changes.
     */
    public function up(): void
    {
        $this->replaceReviewCheck('');
    }

    public function down(): void
    {
        // Self-reviewed rows would break the old rule, so it is only restored when none exist.
        if (! DB::table('saas_refunds')->whereColumn('reviewed_by', 'recorded_by')->exists()) {
            $this->replaceReviewCheck(' AND reviewed_by <> recorded_by');
        }
    }

    private function replaceReviewCheck(string $otherPerson): void
    {
        $drop = stripos((string) DB::selectOne('SELECT VERSION() AS v')->v, 'mariadb') !== false ? 'DROP CONSTRAINT IF EXISTS' : 'DROP CHECK';
        if ($drop !== 'DROP CHECK' || DB::table('information_schema.table_constraints')->where('table_schema', DB::getDatabaseName())
            ->where('table_name', 'saas_refunds')->where('constraint_name', 'saas_refunds_review_check')->exists()) {
            DB::statement("ALTER TABLE saas_refunds {$drop} saas_refunds_review_check");
        }
        DB::statement("ALTER TABLE saas_refunds ADD CONSTRAINT saas_refunds_review_check CHECK (amount_minor > 0 AND ((state = 'pending' AND reviewed_by IS NULL AND reviewed_at IS NULL) OR (state IN ('approved','rejected') AND reviewed_by IS NOT NULL{$otherPerson} AND reviewed_at IS NOT NULL)))");
    }
};
