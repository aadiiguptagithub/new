<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('lead_distribution_rules')) {
            Schema::create('lead_distribution_rules', function (Blueprint $table): void {
                $table->id();
                $table->char('public_id', 26)->unique();
                $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
                $table->string('name', 120);
                $table->string('description', 255)->nullable();
                $table->boolean('is_active')->default(true);
                $table->boolean('is_fallback')->default(false);
                $table->unsignedInteger('priority')->default(100);
                $table->string('match_mode', 8)->default('all');
                $table->string('method', 20)->default('round_robin');
                $table->unsignedSmallInteger('fifo_max_active')->default(1);
                $table->unsignedInteger('sla_minutes')->nullable();
                $table->boolean('send_email_notification')->default(false);
                $table->unsignedInteger('rr_cursor')->default(0);
                $table->unsignedBigInteger('total_assigned')->default(0);
                $table->timestamp('last_assigned_at')->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->index(['tenant_id', 'is_active', 'is_fallback', 'priority', 'id'], 'ldr_tenant_eval_idx');
            });
        }

        if (! Schema::hasTable('lead_distribution_conditions')) {
            Schema::create('lead_distribution_conditions', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
                $table->foreignId('rule_id')->constrained('lead_distribution_rules')->cascadeOnDelete();
                $table->string('field_key', 120);
                $table->string('custom_key', 120)->nullable();
                $table->string('operator', 24)->default('equals');
                $table->text('value')->nullable();
                $table->unsignedInteger('position')->default(0);

                $table->index(['tenant_id', 'rule_id', 'position'], 'ldc_tenant_rule_pos_idx');
            });
        }

        if (! Schema::hasTable('lead_distribution_targets')) {
            Schema::create('lead_distribution_targets', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
                $table->foreignId('rule_id')->constrained('lead_distribution_rules')->cascadeOnDelete();
                $table->foreignId('membership_id')->constrained('memberships')->cascadeOnDelete();
                $table->unsignedSmallInteger('weight')->default(0);
                $table->boolean('is_active')->default(true);
                $table->unsignedInteger('daily_cap')->nullable();
                $table->unsignedInteger('monthly_cap')->nullable();
                $table->unsignedBigInteger('assigned_count')->default(0);
                $table->timestamp('last_assigned_at')->nullable();
                $table->timestamp('last_completed_at')->nullable();
                $table->unsignedInteger('position')->default(0);

                $table->unique(['rule_id', 'membership_id'], 'ldt_rule_member_unique');
                $table->index(['tenant_id', 'rule_id', 'is_active', 'position'], 'ldt_tenant_rule_active_idx');
                $table->index(['tenant_id', 'membership_id', 'is_active'], 'ldt_tenant_member_active_idx');
            });
        }

        if (! Schema::hasTable('lead_distribution_logs')) {
            Schema::create('lead_distribution_logs', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
                $table->foreignId('lead_id')->constrained('leads')->cascadeOnDelete();
                $table->foreignId('rule_id')->nullable()->constrained('lead_distribution_rules')->nullOnDelete();
                $table->foreignId('membership_id')->nullable()->constrained('memberships')->nullOnDelete();
                $table->string('rule_name', 120)->nullable();
                $table->string('method', 20)->nullable();
                $table->string('outcome', 24)->default('assigned');
                $table->json('matched_summary')->nullable();
                $table->timestamp('created_at')->useCurrent();

                $table->index(['tenant_id', 'created_at'], 'ldl_tenant_created_idx');
                $table->index(['tenant_id', 'rule_id', 'created_at'], 'ldl_tenant_rule_created_idx');
                $table->index(['tenant_id', 'membership_id', 'outcome', 'created_at'], 'ldl_tenant_member_outcome_idx');
            });
        }

        Schema::table('leads', function (Blueprint $table): void {
            if (! Schema::hasColumn('leads', 'distribution_rule_id')) {
                $table->foreignId('distribution_rule_id')
                    ->nullable()
                    ->after('assignee_id')
                    ->constrained('lead_distribution_rules')
                    ->nullOnDelete();
            }
            if (! Schema::hasColumn('leads', 'distribution_queued_at')) {
                $table->timestamp('distribution_queued_at')->nullable()->after('distribution_rule_id');
            }
            if (! Schema::hasColumn('leads', 'assigned_at')) {
                $table->timestamp('assigned_at')->nullable()->after('distribution_queued_at');
            }
            if (! Schema::hasColumn('leads', 'completed_at')) {
                $table->timestamp('completed_at')->nullable()->after('assigned_at');
            }
            if (! Schema::hasColumn('leads', 'handling_seconds')) {
                $table->unsignedInteger('handling_seconds')->nullable()->after('completed_at');
            }
            if (! Schema::hasColumn('leads', 'closing_delay_reason')) {
                $table->string('closing_delay_reason', 120)->nullable()->after('handling_seconds');
            }
            if (! Schema::hasColumn('leads', 'closing_notes')) {
                $table->text('closing_notes')->nullable()->after('closing_delay_reason');
            }
        });

        // Indexes on leads for FIFS active count, queue ordering, and completion reporting
        Schema::table('leads', function (Blueprint $table): void {
            if (! Schema::hasIndex('leads', 'leads_dist_queue_idx')) {
                $table->index(['tenant_id', 'distribution_rule_id', 'distribution_queued_at'], 'leads_dist_queue_idx');
            }
            if (! Schema::hasIndex('leads', 'leads_assignee_completed_idx')) {
                $table->index(['tenant_id', 'assignee_id', 'completed_at'], 'leads_assignee_completed_idx');
            }
            if (! Schema::hasIndex('leads', 'leads_tenant_completed_idx')) {
                $table->index(['tenant_id', 'completed_at'], 'leads_tenant_completed_idx');
            }
        });
    }

    public function down(): void
    {
        Schema::table('leads', function (Blueprint $table): void {
            $table->dropIndex('leads_dist_queue_idx');
            $table->dropIndex('leads_assignee_completed_idx');
            $table->dropIndex('leads_tenant_completed_idx');
            if (Schema::hasColumn('leads', 'distribution_rule_id')) {
                $table->dropConstrainedForeignId('distribution_rule_id');
            }
            foreach (['distribution_queued_at', 'assigned_at', 'completed_at', 'handling_seconds', 'closing_delay_reason', 'closing_notes'] as $col) {
                if (Schema::hasColumn('leads', $col)) {
                    $table->dropColumn($col);
                }
            }
        });

        Schema::dropIfExists('lead_distribution_logs');
        Schema::dropIfExists('lead_distribution_targets');
        Schema::dropIfExists('lead_distribution_conditions');
        Schema::dropIfExists('lead_distribution_rules');
    }
};
