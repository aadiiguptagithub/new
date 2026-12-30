<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Customers may now send their own bank transfer proof: it opens a support chat and waits for
     * the SaaS admin. Support messages can carry one image or PDF.
     */
    public function up(): void
    {
        Schema::table('manual_subscription_payments', function (Blueprint $table): void {
            $table->unsignedBigInteger('recorded_by')->nullable()->change();
        });
        Schema::table('manual_subscription_payments', function (Blueprint $table): void {
            $table->foreignId('submitted_by')->nullable()->after('recorded_by')->constrained('users', indexName: 'manual_payments_submitter_fk')->restrictOnDelete();
            $table->foreignId('support_ticket_id')->nullable()->after('submitted_by')->constrained('support_tickets', indexName: 'manual_payments_ticket_fk')->nullOnDelete();
            $table->string('review_note', 300)->nullable()->after('reviewed_by');
            $table->unique(['submitted_by', 'request_key_hash'], 'manual_payments_submitter_key');
        });
        Schema::table('support_messages', function (Blueprint $table): void {
            $table->string('attachment_path', 120)->nullable()->after('body');
            $table->string('attachment_name', 160)->nullable()->after('attachment_path');
            $table->string('attachment_mime', 60)->nullable()->after('attachment_name');
            $table->unsignedInteger('attachment_bytes')->nullable()->after('attachment_mime');
        });
    }

    public function down(): void
    {
        Schema::table('support_messages', function (Blueprint $table): void {
            $table->dropColumn(['attachment_path', 'attachment_name', 'attachment_mime', 'attachment_bytes']);
        });
        Schema::table('manual_subscription_payments', function (Blueprint $table): void {
            $table->dropForeign('manual_payments_ticket_fk');
            $table->dropForeign('manual_payments_submitter_fk');
            $table->dropUnique('manual_payments_submitter_key');
            $table->dropColumn(['submitted_by', 'support_ticket_id', 'review_note']);
        });
        // Rows sent by customers have no recorder, so the old rule returns only when none exist.
        if (! DB::table('manual_subscription_payments')->whereNull('recorded_by')->exists()) {
            Schema::table('manual_subscription_payments', function (Blueprint $table): void {
                $table->dropForeign(['recorded_by']);
            });
            Schema::table('manual_subscription_payments', function (Blueprint $table): void {
                $table->unsignedBigInteger('recorded_by')->nullable(false)->change();
                $table->foreign('recorded_by')->references('id')->on('platform_users')->restrictOnDelete();
            });
        }
    }
};
