<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lead_tasks', function (Blueprint $table): void {
            $table->unsignedSmallInteger('reschedule_count')->default(0)->after('state');
            $table->dateTime('previous_starts_at')->nullable()->after('starts_at');
            $table->dateTime('rescheduled_at')->nullable()->after('previous_starts_at');
            $table->string('reschedule_reason', 255)->nullable()->after('notes');
        });
    }

    public function down(): void
    {
        Schema::table('lead_tasks', function (Blueprint $table): void {
            $table->dropColumn([
                'reschedule_count',
                'previous_starts_at',
                'rescheduled_at',
                'reschedule_reason',
            ]);
        });
    }
};
