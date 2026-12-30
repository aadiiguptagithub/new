<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lead_tasks', function (Blueprint $table): void {
            $table->timestamp('visit_started_at')->nullable();
            $table->timestamp('visit_submitted_at')->nullable();
            $table->unsignedInteger('visit_duration_seconds')->nullable();
            $table->json('visit_report')->nullable();
            $table->string('visit_review_state', 30)->nullable();
            $table->timestamp('visit_reviewed_at')->nullable();
            $table->text('visit_review_remarks')->nullable();
            $table->unsignedBigInteger('visit_reviewed_by')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('lead_tasks', fn (Blueprint $table) => $table->dropColumn([
            'visit_started_at', 'visit_submitted_at', 'visit_duration_seconds', 'visit_report',
            'visit_review_state', 'visit_reviewed_at', 'visit_review_remarks', 'visit_reviewed_by',
        ]));
    }
};
