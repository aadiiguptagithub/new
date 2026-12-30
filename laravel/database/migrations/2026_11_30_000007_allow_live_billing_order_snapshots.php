<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $version = (string) DB::selectOne('SELECT VERSION() AS v')->v;
        $isMariaDb = stripos($version, 'mariadb') !== false;
        $drop = $isMariaDb ? 'DROP CONSTRAINT IF EXISTS billing_orders_snapshot_check' : 'DROP CHECK billing_orders_snapshot_check';
        DB::statement("ALTER TABLE billing_orders {$drop}, ADD CONSTRAINT billing_orders_snapshot_check CHECK (amount_minor BETWEEN 100 AND 999999999 AND currency = 'INR' AND cycle IN ('monthly', 'annual') AND provider_mode IN ('test', 'live'))");
    }

    public function down(): void
    {
        $version = (string) DB::selectOne('SELECT VERSION() AS v')->v;
        $isMariaDb = stripos($version, 'mariadb') !== false;
        $drop = $isMariaDb ? 'DROP CONSTRAINT IF EXISTS billing_orders_snapshot_check' : 'DROP CHECK billing_orders_snapshot_check';
        DB::statement("ALTER TABLE billing_orders {$drop}, ADD CONSTRAINT billing_orders_snapshot_check CHECK (amount_minor BETWEEN 100 AND 999999999 AND currency = 'INR' AND cycle IN ('monthly', 'annual') AND provider_mode = 'test')");
    }
};
