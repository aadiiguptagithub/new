<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_connections', function (Blueprint $table): void {
            $table->id();
            $table->string('scope_key', 48)->unique();
            $table->string('scope_type', 16);
            $table->foreignId('tenant_id')->nullable()->constrained('tenants')->cascadeOnDelete();
            $table->boolean('enabled')->default(false);
            $table->boolean('share_with_workspaces')->default(false);
            $table->string('provider', 32)->default('dl_deepseek');
            $table->string('base_url', 255)->default('https://api.dl.new/v1');
            $table->string('model', 120)->default('deepseek/deepseek-v4.1-flash-1017');
            $table->text('sealed_api_key')->nullable();
            $table->string('masked_key', 32)->nullable();
            $table->unsignedInteger('revision')->default(1);
            $table->timestamp('last_tested_at')->nullable();
            $table->string('last_test_status', 32)->nullable();
            $table->timestamps();

            $table->index(['scope_type', 'tenant_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_connections');
    }
};
