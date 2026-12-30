<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

test('D4-B new empty test tables rollback and reapply without changing prior migrations or lead records', function () {
    expect(DB::connection()->getDatabaseName())->toEndWith('_test');
    $tables = ['boq_templates', 'boq_template_groups', 'boq_template_lines', 'boq_template_requests'];
    foreach ($tables as $table) {
        expect(DB::table($table)->count())->toBe(0, 'Rollback is restricted to empty D4-B test tables.');
    }
    $before = DB::table('migrations')->orderBy('id')->get()->toJson();
    $leads = DB::table('leads')->count();
    $migration = require database_path('migrations/2026_12_02_072943_create_boq_scope_template_tables.php');
    $dependentFiles = [
        '2026_12_02_080845_create_boq_line_calculations.php',
        '2026_12_02_101912_extend_boq_workspace_and_create_versions.php',
        '2026_12_02_103425_create_boq_quotations.php',
        '2026_12_02_111500_create_boq_quotation_deliveries.php',
        '2026_12_02_113331_add_quotation_document_accounting.php',
        '2026_12_04_042317_add_quotation_queue_deduplication.php',
        '2026_12_04_082941_create_lead_conversion_tables.php',
        '2026_12_04_090517_add_client_project_metadata.php',
        '2026_12_04_091035_create_client_documents.php',
        '2026_12_04_094110_add_project_property_type_and_notification_ownership.php',
        '2026_12_06_045000_add_boq_line_editor_fields.php',
        '2026_12_06_052000_add_boq_quote_validity.php',
        '2026_12_07_110000_add_boq_template_publication.php',
        '2026_12_10_020000_add_quotation_link_mode_and_open_tracking.php',
        '2026_12_10_050000_add_template_to_boq_quotations.php',
        '2026_12_11_010000_add_friendly_url_slugs_and_short_ids.php',
        '2026_12_11_020000_add_performance_columns_and_indexes.php',
        '2026_12_12_060000_add_boq_payment_schedule_and_terms.php',
        '2026_12_22_000005_link_repeat_leads_to_clients.php',
        '2026_12_23_000006_add_readable_addresses_to_records.php',
        '2026_12_27_000003_create_boq_desk_tables.php',
    ];
    foreach (['boq_quotation_deliveries', 'boq_quotation_events', 'boq_quotations', 'boq_quotation_sequences', 'boq_workspace_versions', 'boq_line_calculations', 'lead_conversions', 'projects', 'clients', 'client_documents'] as $checkTable) {
        if (Schema::hasTable($checkTable)) {
            expect(DB::table($checkTable)->count())->toBe(0, 'Only empty dependent tables may be rolled back.');
        }
    }
    $dependents = [];
    foreach ($dependentFiles as $file) {
        $fullPath = database_path('migrations/'.$file);
        if (is_file($fullPath)) {
            $dependents[] = require $fullPath;
        }
    }
    $rolledBack = [];
    try {
        foreach (array_reverse($dependents) as $dep) {
            $dep->down();
            $rolledBack[] = $dep;
        }
        $migration->down();
        foreach ($tables as $table) {
            expect(Schema::hasTable($table))->toBeFalse();
        }
    } finally {
        if (! Schema::hasTable('boq_templates')) {
            $migration->up();
        }
        foreach (array_reverse($rolledBack) as $dep) {
            $dep->up();
        }
    }
    foreach ($tables as $table) {
        expect(Schema::hasTable($table))->toBeTrue();
    }
    expect(DB::table('migrations')->orderBy('id')->get()->toJson())->toBe($before)
        ->and(DB::table('leads')->count())->toBe($leads);
});
