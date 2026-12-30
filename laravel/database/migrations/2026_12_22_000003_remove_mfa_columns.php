<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const ACCOUNT_COLUMNS = ['two_factor_secret', 'two_factor_recovery_codes', 'two_factor_confirmed_at', 'last_totp_step'];

    private const TENANT_COLUMNS = ['owner_mfa_required', 'owner_mfa_required_by_platform'];

    public function up(): void
    {
        foreach (['users', 'platform_users'] as $table) {
            $columns = array_values(array_filter(self::ACCOUNT_COLUMNS, fn (string $column) => Schema::hasColumn($table, $column)));
            if ($columns !== []) {
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropColumn($columns));
            }
        }
        $columns = array_values(array_filter(self::TENANT_COLUMNS, fn (string $column) => Schema::hasColumn('tenants', $column)));
        if ($columns !== []) {
            Schema::table('tenants', fn (Blueprint $blueprint) => $blueprint->dropColumn($columns));
        }
    }

    public function down(): void
    {
        foreach (['users', 'platform_users'] as $table) {
            Schema::table($table, function (Blueprint $blueprint) {
                $blueprint->text('two_factor_secret')->nullable();
                $blueprint->text('two_factor_recovery_codes')->nullable();
                $blueprint->timestamp('two_factor_confirmed_at')->nullable();
                $blueprint->unsignedBigInteger('last_totp_step')->nullable();
            });
        }
        Schema::table('tenants', function (Blueprint $blueprint) {
            $blueprint->boolean('owner_mfa_required')->default(true);
            $blueprint->boolean('owner_mfa_required_by_platform')->default(false);
        });
    }
};
