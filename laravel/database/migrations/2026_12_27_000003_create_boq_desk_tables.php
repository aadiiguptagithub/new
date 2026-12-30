<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The BOQ desk: who builds a lead's BOQ, the review a quotation passes before it goes to the
     * client, who recorded the client's decision, and what the client writes back on the private link.
     */
    public function up(): void
    {
        if (! Schema::hasTable('lead_boq_assignments')) {
            Schema::create('lead_boq_assignments', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
                $table->unsignedBigInteger('lead_id');
                $table->foreign(['tenant_id', 'lead_id'], 'boq_assignments_owned_lead_fk')->references(['tenant_id', 'id'])->on('leads')->cascadeOnDelete();
                // The BOQ Maker; empty again when that member leaves the studio.
                $table->foreignId('maker_id')->nullable()->constrained('memberships')->nullOnDelete();
                $table->foreignId('assigned_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('assigned_at')->nullable();
                $table->timestamps();
                $table->unique(['tenant_id', 'lead_id'], 'boq_assignments_lead_unique');
                $table->index(['tenant_id', 'maker_id', 'lead_id'], 'boq_assignments_maker_index');
            });
        }

        if (! Schema::hasColumn('boq_quotations', 'review_state')) {
            Schema::table('boq_quotations', function (Blueprint $table): void {
                $table->string('review_state', 12)->nullable()->after('status');
                $table->foreignId('review_requested_by')->nullable()->after('review_state')->constrained('users')->nullOnDelete();
                $table->timestamp('review_requested_at')->nullable()->after('review_requested_by');
                $table->foreignId('reviewed_by')->nullable()->after('review_requested_at')->constrained('users')->nullOnDelete();
                $table->timestamp('reviewed_at')->nullable()->after('reviewed_by');
                $table->string('review_remark', 1000)->nullable()->after('reviewed_at');
                // Who recorded the client's yes or no.
                $table->foreignId('decided_by')->nullable()->after('finalized_at')->constrained('users')->nullOnDelete();
                $table->index(['tenant_id', 'review_state', 'id'], 'bq_review_index');
            });
            DB::statement("ALTER TABLE boq_quotations ADD CONSTRAINT bq_review_state_check CHECK (review_state IS NULL OR review_state IN ('pending', 'approved', 'returned'))");
        }

        if (! Schema::hasTable('boq_quotation_remarks')) {
            Schema::create('boq_quotation_remarks', function (Blueprint $table): void {
                $table->id();
                $table->char('public_id', 26)->unique();
                $table->foreignId('tenant_id')->constrained('tenants')->restrictOnDelete();
                $table->unsignedBigInteger('quotation_id');
                $table->foreign(['tenant_id', 'quotation_id'], 'bq_remarks_quotation_fk')->references(['tenant_id', 'id'])->on('boq_quotations')->cascadeOnDelete();
                $table->string('author_name', 80)->nullable();
                $table->text('body');
                $table->timestamp('created_at');
                $table->index(['tenant_id', 'quotation_id', 'id'], 'bq_remarks_quotation_index');
                $table->index(['tenant_id', 'created_at'], 'bq_remarks_recent_index');
            });
        }

        $this->keepExistingAccess();
    }

    public function down(): void
    {
        Schema::dropIfExists('boq_quotation_remarks');
        if (Schema::hasColumn('boq_quotations', 'review_state')) {
            DB::statement('ALTER TABLE boq_quotations DROP CONSTRAINT bq_review_state_check');
            Schema::table('boq_quotations', function (Blueprint $table): void {
                $table->dropIndex('bq_review_index');
                foreach (['review_requested_by', 'reviewed_by', 'decided_by'] as $column) {
                    $table->dropConstrainedForeignId($column);
                }
                $table->dropColumn(['review_state', 'review_requested_at', 'reviewed_at', 'review_remark']);
            });
        }
        Schema::dropIfExists('lead_boq_assignments');
    }

    /**
     * Nobody loses work on the day the BOQ desk arrives: a custom role that could already build BOQs and
     * approve quotations keeps seeing every lead, and each BOQ in progress stays with the member who made it.
     */
    private function keepExistingAccess(): void
    {
        foreach (DB::table('workspace_roles')->get(['id', 'permissions']) as $role) {
            $permissions = json_decode((string) $role->permissions, true);
            if (is_array($permissions) && in_array('boq.edit', $permissions, true) && in_array('quotation.finalize', $permissions, true) && ! in_array('boq.lead', $permissions, true)) {
                DB::table('workspace_roles')->where('id', $role->id)->update(['permissions' => json_encode([...$permissions, 'boq.lead'])]);
            }
        }

        // The member who saved the newest version of a lead's working BOQ is its maker.
        $authors = DB::table('boq_templates as boq')
            ->join('leads as lead', fn ($join) => $join->on('lead.id', '=', 'boq.lead_id')->on('lead.tenant_id', '=', 'boq.tenant_id'))
            ->join('boq_workspace_versions as version', fn ($join) => $join->on('version.template_id', '=', 'boq.id')->on('version.tenant_id', '=', 'boq.tenant_id'))
            ->join('memberships as member', fn ($join) => $join->on('member.user_id', '=', 'version.created_by')->on('member.tenant_id', '=', 'boq.tenant_id'))
            ->where('boq.kind', 'scope')->where('boq.status', 'active')->whereNull('lead.archived_at')->whereNotNull('lead.boq_transferred_at')
            ->where('member.status', 'active')
            ->whereNotExists(fn ($taken) => $taken->from('lead_boq_assignments as given')->whereColumn('given.lead_id', 'lead.id')->whereColumn('given.tenant_id', 'lead.tenant_id'))
            ->orderBy('version.id')
            ->get(['boq.tenant_id', 'lead.id as lead_id', 'member.id as maker_id']);
        foreach ($authors->keyBy(fn (object $row): string => $row->tenant_id.':'.$row->lead_id) as $row) {
            DB::table('lead_boq_assignments')->insertOrIgnore([
                'tenant_id' => $row->tenant_id, 'lead_id' => $row->lead_id, 'maker_id' => $row->maker_id,
                'assigned_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }
};
