<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('billing_orders', function (Blueprint $table) {
            $table->unsignedBigInteger('upgrade_from_subscription_id')->nullable();
            $table->foreignId('upgrade_from_version_id')->nullable()->constrained('plan_versions')->restrictOnDelete();
            $table->unsignedInteger('upgrade_from_revision')->nullable();
            $table->foreign(['tenant_id', 'upgrade_from_subscription_id'], 'billing_upgrade_owned_subscription_fk')
                ->references(['tenant_id', 'id'])->on('tenant_subscriptions')->restrictOnDelete();
            $table->index(['tenant_id', 'upgrade_from_subscription_id', 'upgrade_from_version_id', 'status', 'id'], 'billing_orders_upgrade_lookup');
        });
    }

    public function down(): void
    {
        Schema::table('billing_orders', function (Blueprint $table) {
            $table->dropForeign('billing_upgrade_owned_subscription_fk');
            $table->dropForeign(['upgrade_from_version_id']);
            $table->dropIndex('billing_orders_upgrade_lookup');
        });
        Schema::table('billing_orders', function (Blueprint $table) {
            $table->dropColumn(['upgrade_from_subscription_id', 'upgrade_from_version_id', 'upgrade_from_revision']);
        });
    }
};
