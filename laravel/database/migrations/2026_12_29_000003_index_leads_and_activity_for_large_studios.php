<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * For studios with tens of thousands of leads. The first index alone answers the order, the page and the counts
 * of the leads list and the dashboard. The next two tell an open leads page at once whether anything changed.
 * One finds the leads that came in more than once, the only ones with further phones and emails to compare a new
 * enquiry with. The last one gives the newest lines of the activity log.
 */
return new class extends Migration
{
    private const INDEXES = [
        'leads_directory_idx' => ['leads', ['tenant_id', 'archived_at', 'assignee_id', 'status_id', 'callback_at', 'last_submitted_at', 'created_at', 'completed_at']],
        'leads_repeat_idx' => ['leads', ['tenant_id', 'submission_count']],
        'leads_tenant_updated_idx' => ['leads', ['tenant_id', 'updated_at']],
        'leads_assignee_updated_idx' => ['leads', ['tenant_id', 'assignee_id', 'updated_at']],
        'la_tenant_created_idx' => ['lead_activity', ['tenant_id', 'created_at']],
    ];

    public function up(): void
    {
        foreach (self::INDEXES as $name => [$table, $columns]) {
            if (! Schema::hasIndex($table, $name)) {
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint->index($columns, $name));
            }
        }
    }

    public function down(): void
    {
        foreach (self::INDEXES as $name => [$table]) {
            if (Schema::hasIndex($table, $name)) {
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropIndex($name));
            }
        }
    }
};
