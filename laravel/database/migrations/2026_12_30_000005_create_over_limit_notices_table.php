<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One row for each company without a paid plan that was found with more data than the Free plan allows:
     * when it was told, when its oldest data may be deleted, what was deleted, and whether it is left alone.
     */
    public function up(): void
    {
        if (Schema::hasTable('over_limit_notices')) {
            return;
        }
        Schema::create('over_limit_notices', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->unique()->constrained()->cascadeOnDelete();
            $table->boolean('exempt')->default(false);
            $table->json('excess')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('delete_after')->nullable();
            $table->timestamp('told_at')->nullable();
            $table->unsignedTinyInteger('warned_days')->nullable();
            $table->json('deleted')->nullable();
            $table->timestamp('deleted_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        // Without the table the rule cannot stay switched on.
        DB::table('platform_settings')->where('section', 'over-limit')->delete();
        Schema::dropIfExists('over_limit_notices');
    }
};
