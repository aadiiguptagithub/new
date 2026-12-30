<?php

use App\Domain\Tenancy\ClientTheme;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The fifteen studio themes become six colours plus a custom colour. A studio on a theme
     * that no longer exists moves to the closest colour kept.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('tenants', 'ui_theme_color')) {
            Schema::table('tenants', function (Blueprint $table) {
                $table->string('ui_theme_color', 7)->nullable()->after('ui_theme');
            });
        }
        Schema::table('tenants', function (Blueprint $table) {
            $table->string('ui_theme', 16)->default(ClientTheme::Ivory->value)->change();
        });
        foreach (ClientTheme::legacyMap() as $old => $new) {
            DB::table('tenants')->where('ui_theme', $old)->update(['ui_theme' => $new]);
        }
    }

    public function down(): void
    {
        // Studios keep the colour they were moved to: the old themes no longer exist.
        if (Schema::hasColumn('tenants', 'ui_theme_color')) {
            Schema::table('tenants', function (Blueprint $table) {
                $table->dropColumn('ui_theme_color');
            });
        }
    }
};
