<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenants', function (Blueprint $table): void {
            if (! Schema::hasColumn('tenants', 'workspace_token_hash')) {
                $table->char('workspace_token_hash', 64)->nullable()->index();
            }
            if (! Schema::hasColumn('tenants', 'workspace_token_encrypted')) {
                $table->text('workspace_token_encrypted')->nullable();
            }
            if (! Schema::hasColumn('tenants', 'workspace_token_hint')) {
                $table->string('workspace_token_hint', 12)->nullable();
            }
            if (! Schema::hasColumn('tenants', 'workspace_token_rotated_at')) {
                $table->timestamp('workspace_token_rotated_at')->nullable();
            }
        });

        Schema::table('users', function (Blueprint $table): void {
            if (! Schema::hasColumn('users', 'active_device_token_hash')) {
                $table->char('active_device_token_hash', 64)->nullable();
            }
            if (! Schema::hasColumn('users', 'active_device_bound_at')) {
                $table->timestamp('active_device_bound_at')->nullable();
            }
        });

        Schema::table('memberships', function (Blueprint $table): void {
            if (! Schema::hasColumn('memberships', 'onboarding_password_encrypted')) {
                $table->text('onboarding_password_encrypted')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('memberships', function (Blueprint $table): void {
            if (Schema::hasColumn('memberships', 'onboarding_password_encrypted')) {
                $table->dropColumn('onboarding_password_encrypted');
            }
        });

        Schema::table('users', function (Blueprint $table): void {
            foreach (['active_device_bound_at', 'active_device_token_hash'] as $column) {
                if (Schema::hasColumn('users', $column)) {
                    $table->dropColumn($column);
                }
            }
        });

        Schema::table('tenants', function (Blueprint $table): void {
            foreach (['workspace_token_rotated_at', 'workspace_token_hint', 'workspace_token_encrypted', 'workspace_token_hash'] as $column) {
                if (Schema::hasColumn('tenants', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
