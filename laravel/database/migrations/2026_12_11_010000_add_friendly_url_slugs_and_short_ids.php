<?php

use App\Support\FriendlyUrl;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** @var array<string, bool> table => has tenant_id */
    private const TABLES = [
        'leads' => true,
        'lead_tasks' => true,
        'lead_task_attachments' => true,
        'lead_forms' => true,
        'lead_questionnaire_shares' => true,
        'boq_templates' => true,
        'boq_template_lines' => true,
        'boq_workspace_versions' => true,
        'boq_quotations' => true,
        'boq_quotation_deliveries' => true,
        'clients' => true,
        'projects' => true,
        'lead_conversions' => true,
        'client_documents' => true,
        'boq_catalogue_items' => true,
        'support_tickets' => true,
        'billing_orders' => true,
        'workspace_roles' => true,
        'memberships' => true,
        'tenants' => false,
        'plans' => false,
        'account_invitations' => false,
        'company_documents' => false,
        'manual_subscription_payments' => false,
    ];

    /** @var list<string> tables also queried without tenant_id on public/platform routes */
    private const GLOBAL_LOOKUP_TABLES = [
        'lead_forms',
        'lead_questionnaire_shares',
        'boq_quotation_deliveries',
        'support_tickets',
        'billing_orders',
    ];

    public function up(): void
    {
        Schema::table('leads', function (Blueprint $table): void {
            $table->string('url_reference', 160)->nullable()->change();
        });

        $isMariaDb = str_contains(strtolower((string) DB::selectOne('SELECT VERSION() AS v')->v), 'mariadb');

        foreach (self::TABLES as $tableName => $tenantScoped) {
            if (! Schema::hasColumn($tableName, 'short_id')) {
                Schema::table($tableName, function (Blueprint $table) use ($tableName, $tenantScoped, $isMariaDb): void {
                    if ($isMariaDb) {
                        $table->char('short_id', 12)->nullable()->after('public_id');
                    } else {
                        $table->char('short_id', 12)
                            ->storedAs('LOWER(RIGHT(public_id, 12))')
                            ->after('public_id');
                    }

                    if ($tenantScoped) {
                        $table->index(['tenant_id', 'short_id'], $tableName.'_tenant_short_idx');
                    } else {
                        $table->index(['short_id'], $tableName.'_short_idx');
                    }

                    if ($tenantScoped && in_array($tableName, self::GLOBAL_LOOKUP_TABLES, true)) {
                        $table->index(['short_id'], $tableName.'_global_short_idx');
                    }
                });

                if ($isMariaDb) {
                    DB::statement("UPDATE `{$tableName}` SET `short_id` = LOWER(RIGHT(`public_id`, 12)) WHERE `short_id` IS NULL");
                }
            }
        }

        // Backfill existing leads from `enquiry-xxxxxxxxxxxx` to `{client-name-slug}-{short12}`
        DB::table('leads')
            ->select(['id', 'public_id', 'name'])
            ->orderBy('id')
            ->chunkById(200, function ($rows): void {
                foreach ($rows as $row) {
                    $friendly = FriendlyUrl::id($row->public_id, $row->name);
                    DB::table('leads')->where('id', $row->id)->update(['url_reference' => $friendly]);
                }
            });
    }

    public function down(): void
    {
        foreach (array_reverse(self::TABLES, true) as $tableName => $tenantScoped) {
            if (Schema::hasColumn($tableName, 'short_id')) {
                Schema::table($tableName, function (Blueprint $table) use ($tableName, $tenantScoped): void {
                    if ($tenantScoped && in_array($tableName, self::GLOBAL_LOOKUP_TABLES, true)) {
                        $table->dropIndex($tableName.'_global_short_idx');
                    }
                    if ($tenantScoped) {
                        $table->dropIndex($tableName.'_tenant_short_idx');
                    } else {
                        $table->dropIndex($tableName.'_short_idx');
                    }
                    $table->dropColumn('short_id');
                });
            }
        }

        DB::table('leads')->update(['url_reference' => DB::raw("CONCAT('enquiry-', LOWER(RIGHT(public_id, 12)))")]);

        Schema::table('leads', function (Blueprint $table): void {
            $table->string('url_reference', 20)->nullable()->change();
        });
    }
};
