<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('platform_announcements', function (Blueprint $table): void {
            $table->foreignId('target_plan_id')->nullable()->after('tenant_id')->constrained('plans')->nullOnDelete();
            $table->string('target_subscription_status', 16)->nullable()->after('target_plan_id');
        });

        Schema::table('support_tickets', function (Blueprint $table): void {
            $table->dropForeign(['created_by']);
        });

        Schema::table('support_tickets', function (Blueprint $table): void {
            $table->unsignedBigInteger('created_by')->nullable()->change();
            $table->foreignId('created_by_platform_user_id')->nullable()->after('created_by')->constrained('platform_users')->restrictOnDelete();
            $table->foreign('created_by')->references('id')->on('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        DB::table('support_tickets')->whereNull('created_by')->delete();

        Schema::table('support_tickets', function (Blueprint $table): void {
            $table->dropForeign(['created_by_platform_user_id']);
            $table->dropForeign(['created_by']);
        });

        Schema::table('support_tickets', function (Blueprint $table): void {
            $table->dropColumn('created_by_platform_user_id');
            $table->unsignedBigInteger('created_by')->nullable(false)->change();
            $table->foreign('created_by')->references('id')->on('users')->restrictOnDelete();
        });

        Schema::table('platform_announcements', function (Blueprint $table): void {
            $table->dropForeign(['target_plan_id']);
            $table->dropColumn(['target_plan_id', 'target_subscription_status']);
        });
    }
};
