<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $this->dropExistingStateChecks();
        DB::statement("ALTER TABLE billing_orders ADD CONSTRAINT billing_orders_state_check CHECK (status IN ('creating', 'reconciling', 'ready', 'settled', 'cancelled') AND (status = 'cancelled' OR ((status IN ('ready', 'settled')) = (provider_order_id IS NOT NULL))))");
    }

    public function down(): void
    {
        $this->dropExistingStateChecks();
        DB::statement("ALTER TABLE billing_orders ADD CONSTRAINT billing_orders_state_check CHECK (status IN ('creating', 'reconciling', 'ready', 'settled') AND ((status IN ('ready', 'settled')) = (provider_order_id IS NOT NULL)))");
    }

    private function dropExistingStateChecks(): void
    {
        $version = (string) DB::selectOne('SELECT VERSION() AS v')->v;
        if (stripos($version, 'mariadb') !== false) {
            DB::statement('ALTER TABLE billing_orders DROP CONSTRAINT IF EXISTS billing_orders_state_check, DROP CONSTRAINT IF EXISTS chk_billing_orders_2');

            return;
        }

        $existing = DB::table('information_schema.table_constraints')
            ->where('table_schema', DB::getDatabaseName())
            ->where('table_name', 'billing_orders')
            ->where('constraint_type', 'CHECK')
            ->whereIn('constraint_name', ['billing_orders_state_check', 'chk_billing_orders_2'])
            // MySQL 8 returns this column in capitals, so name it explicitly before reading it.
            ->selectRaw('constraint_name AS check_name')
            ->pluck('check_name')
            ->all();

        foreach ($existing as $name) {
            DB::statement("ALTER TABLE billing_orders DROP CHECK `{$name}`");
        }
    }
};
