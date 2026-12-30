<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plan_versions', function (Blueprint $table): void {
            if (! Schema::hasColumn('plan_versions', 'quarterly_amount_minor')) {
                $table->unsignedBigInteger('quarterly_amount_minor')->default(0);
            }
            if (! Schema::hasColumn('plan_versions', 'half_yearly_amount_minor')) {
                $table->unsignedBigInteger('half_yearly_amount_minor')->default(0);
            }
            if (! Schema::hasColumn('plan_versions', 'unlimited_leads')) {
                $table->boolean('unlimited_leads')->default(true);
            }
            if (! Schema::hasColumn('plan_versions', 'boq_pdf_only')) {
                $table->boolean('boq_pdf_only')->default(false);
            }
            if (! Schema::hasColumn('plan_versions', 'conversion_api')) {
                $table->boolean('conversion_api')->default(false);
            }
            if (! Schema::hasColumn('plan_versions', 'personal_whatsapp')) {
                $table->boolean('personal_whatsapp')->default(false);
            }
            if (! Schema::hasColumn('plan_versions', 'whatsapp_business_api')) {
                $table->boolean('whatsapp_business_api')->default(false);
            }
            if (! Schema::hasColumn('plan_versions', 'automation_level')) {
                $table->string('automation_level', 16)->default('none');
            }
            if (! Schema::hasColumn('plan_versions', 'site_visit')) {
                $table->boolean('site_visit')->default(false);
            }
            if (! Schema::hasColumn('plan_versions', 'mobile_app')) {
                $table->boolean('mobile_app')->default(false);
            }
            if (! Schema::hasColumn('plan_versions', 'web_access')) {
                $table->boolean('web_access')->default(true);
            }
            if (! Schema::hasColumn('plan_versions', 'custom_seats')) {
                $table->boolean('custom_seats')->default(false);
            }
            if (! Schema::hasColumn('plan_versions', 'custom_storage')) {
                $table->boolean('custom_storage')->default(false);
            }
        });

        // Widen billing cycle columns & update CHECK constraints to support monthly, quarterly, half_yearly, annual.
        if (DB::getDriverName() === 'mysql') {
            $this->dropCheckIfExists('tenant_subscriptions', 'subscription_state_check');
            DB::statement('ALTER TABLE `tenant_subscriptions` MODIFY `cycle` VARCHAR(16) COLLATE utf8mb4_unicode_ci NOT NULL');
            DB::statement("ALTER TABLE `tenant_subscriptions` ADD CONSTRAINT `subscription_state_check` CHECK (((`revision` >= 1) and (`status` in ('trial','active','grace','expired','suspended')) and (`cycle` in ('monthly','quarterly','half_yearly','annual')) and (`starts_at` < `ends_at`) and (`grace_ends_at` >= `ends_at`) and (((`status` = 'suspended') and (`suspended_from` is not null) and (`suspended_from` in ('trial','active','grace','expired'))) or ((`status` <> 'suspended') and (`suspended_from` is null)))))");

            if (Schema::hasTable('billing_orders')) {
                $this->dropCheckIfExists('billing_orders', 'billing_orders_snapshot_check');
                DB::statement('ALTER TABLE `billing_orders` MODIFY `cycle` VARCHAR(16) COLLATE utf8mb4_unicode_ci NOT NULL');
                DB::statement("ALTER TABLE `billing_orders` ADD CONSTRAINT `billing_orders_snapshot_check` CHECK (((`amount_minor` between 100 and 999999999) and (`currency` = 'INR') and (`cycle` in ('monthly','quarterly','half_yearly','annual')) and (`provider_mode` in ('test','live'))))");
            }

            if (Schema::hasTable('manual_subscription_payments')) {
                DB::statement('ALTER TABLE `manual_subscription_payments` MODIFY `cycle` VARCHAR(16) COLLATE utf8mb4_unicode_ci DEFAULT NULL');
            }

            if (Schema::hasTable('billing_mandates')) {
                DB::statement('ALTER TABLE `billing_mandates` MODIFY `cycle` VARCHAR(16) COLLATE utf8mb4_unicode_ci NOT NULL');
            }
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            $this->dropCheckIfExists('tenant_subscriptions', 'subscription_state_check');
            DB::statement("ALTER TABLE `tenant_subscriptions` ADD CONSTRAINT `subscription_state_check` CHECK (((`revision` >= 1) and (`status` in ('trial','active','grace','expired','suspended')) and (`cycle` in ('monthly','annual')) and (`starts_at` < `ends_at`) and (`grace_ends_at` >= `ends_at`) and (((`status` = 'suspended') and (`suspended_from` is not null) and (`suspended_from` in ('trial','active','grace','expired'))) or ((`status` <> 'suspended') and (`suspended_from` is null)))))");

            if (Schema::hasTable('billing_orders')) {
                $this->dropCheckIfExists('billing_orders', 'billing_orders_snapshot_check');
                DB::statement("ALTER TABLE `billing_orders` ADD CONSTRAINT `billing_orders_snapshot_check` CHECK (((`amount_minor` between 100 and 999999999) and (`currency` = 'INR') and (`cycle` in ('monthly','annual')) and (`provider_mode` in ('test','live'))))");
            }
        }

        Schema::table('plan_versions', function (Blueprint $table): void {
            foreach ([
                'custom_storage', 'custom_seats', 'web_access', 'mobile_app', 'site_visit',
                'automation_level', 'whatsapp_business_api', 'personal_whatsapp',
                'conversion_api', 'boq_pdf_only', 'unlimited_leads',
                'half_yearly_amount_minor', 'quarterly_amount_minor',
            ] as $col) {
                if (Schema::hasColumn('plan_versions', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }

    private function dropCheckIfExists(string $table, string $constraint): void
    {
        $exists = DB::selectOne(
            'SELECT CONSTRAINT_NAME FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = ? AND CONSTRAINT_TYPE = ?',
            [$table, $constraint, 'CHECK']
        );
        if ($exists !== null) {
            DB::statement("ALTER TABLE `{$table}` DROP CONSTRAINT `{$constraint}`");
        }
    }
};
