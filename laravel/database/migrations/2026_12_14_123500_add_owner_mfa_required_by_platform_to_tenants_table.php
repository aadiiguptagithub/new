<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('tenants', 'owner_mfa_required_by_platform')) {
            Schema::table('tenants', function (Blueprint $table) {
                $table->boolean('owner_mfa_required_by_platform')->default(false)->after('owner_mfa_required');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('tenants', 'owner_mfa_required_by_platform')) {
            Schema::table('tenants', function (Blueprint $table) {
                $table->dropColumn('owner_mfa_required_by_platform');
            });
        }
    }
};
