<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('workspace_roles', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->string('slug', 40);
            $table->string('name', 60);
            $table->string('description', 200)->nullable();
            $table->json('permissions');
            $table->boolean('is_system')->default(false);
            $table->timestamps();

            $table->unique(['tenant_id', 'id'], 'workspace_roles_tenant_id_unique');
            $table->unique(['tenant_id', 'slug'], 'workspace_roles_tenant_slug_unique');
        });

        Schema::table('memberships', function (Blueprint $table) {
            $table->unsignedBigInteger('custom_role_id')->nullable()->after('role');
            $table->foreign(['tenant_id', 'custom_role_id'], 'memberships_owned_role_fk')
                ->references(['tenant_id', 'id'])->on('workspace_roles')->restrictOnDelete();
            $table->index(['tenant_id', 'custom_role_id'], 'memberships_custom_role_idx');
        });
    }

    public function down(): void
    {
        Schema::table('memberships', function (Blueprint $table) {
            $table->dropForeign('memberships_owned_role_fk');
            $table->dropIndex('memberships_custom_role_idx');
            $table->dropColumn('custom_role_id');
        });

        Schema::dropIfExists('workspace_roles');
    }
};
