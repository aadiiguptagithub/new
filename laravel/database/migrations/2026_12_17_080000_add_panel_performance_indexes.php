<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * @return array<string, array<string, list<string>>>
     */
    private function definitions(): array
    {
        return [
            'account_invitations' => [
                'ai_panel_pending_idx' => ['panel', 'accepted_at', 'revoked_at', 'id'],
            ],
            'tenant_subscriptions' => [
                'ts_ends_id_idx' => ['ends_at', 'id'],
                'ts_created_at_idx' => ['created_at'],
            ],
            'saas_invoices' => [
                'si_cancel_channel_issued_idx' => ['cancelled_at', 'channel', 'issued_at', 'id'],
                'si_cancel_issued_id_idx' => ['cancelled_at', 'issued_at', 'id'],
            ],
            'platform_audit_events' => [
                'pae_actor_created_id_idx' => ['actor_id', 'created_at', 'id'],
            ],
            'platform_announcements' => [
                'pa_withdrawn_pub_window_idx' => ['withdrawn_at', 'published_at', 'starts_at', 'ends_at'],
            ],
            'lead_tasks' => [
                'lt_tenant_state_starts_id_idx' => ['tenant_id', 'state', 'starts_at', 'id'],
            ],
            'leads' => [
                'leads_tenant_created_idx' => ['tenant_id', 'created_at'],
                'leads_tenant_arch_cb_id_idx' => ['tenant_id', 'archived_at', 'callback_at', 'id'],
            ],
            'clients' => [
                'clients_tenant_created_idx' => ['tenant_id', 'created_at'],
            ],
            'projects' => [
                'projects_tenant_status_created_idx' => ['tenant_id', 'status', 'created_at'],
            ],
            'lead_activity' => [
                'la_tenant_lead_kind_id_idx' => ['tenant_id', 'lead_id', 'kind', 'id'],
            ],
            'boq_template_lines' => [
                'btl_tenant_tpl_arch_inc_pos_idx' => ['tenant_id', 'template_id', 'archived_at', 'included', 'position'],
            ],
            'boq_quotations' => [
                'bq_tenant_tpl_status_id_idx' => ['tenant_id', 'template_id', 'status', 'id'],
                'bq_tenant_created_idx' => ['tenant_id', 'created_at'],
            ],
        ];
    }

    public function up(): void
    {
        foreach ($this->definitions() as $tableName => $indexes) {
            if (! Schema::hasTable($tableName)) {
                continue;
            }
            $existing = array_map(
                static fn (array $idx): string => strtolower($idx['name']),
                Schema::getIndexes($tableName)
            );
            Schema::table($tableName, function (Blueprint $table) use ($indexes, $existing): void {
                foreach ($indexes as $indexName => $columns) {
                    if (! in_array(strtolower($indexName), $existing, true)) {
                        $table->index($columns, $indexName);
                    }
                }
            });
        }
    }

    public function down(): void
    {
        foreach ($this->definitions() as $tableName => $indexes) {
            if (! Schema::hasTable($tableName)) {
                continue;
            }
            $existing = array_map(
                static fn (array $idx): string => strtolower($idx['name']),
                Schema::getIndexes($tableName)
            );
            foreach (array_keys($indexes) as $indexName) {
                if (! in_array(strtolower($indexName), $existing, true)) {
                    continue;
                }
                try {
                    Schema::table($tableName, static fn (Blueprint $table) => $table->dropIndex($indexName));
                } catch (QueryException $e) {
                    // MySQL 1553: a foreign key on the same leading column now relies on this index, so it has to stay.
                    if ((int) ($e->errorInfo[1] ?? 0) !== 1553) {
                        throw $e;
                    }
                }
            }
        }
    }
};
