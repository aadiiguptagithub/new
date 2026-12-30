<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('boq_categories', function (Blueprint $table) {
            $table->id();
            $table->char('public_id', 26)->unique();
            $table->foreignId('tenant_id')->constrained('tenants');
            $table->string('name', 100);
            $table->string('trade', 80)->nullable();
            $table->string('description', 320)->nullable();
            $table->string('status', 20)->default('active');
            $table->unsignedInteger('revision')->default(1);
            $table->timestamps();

            $table->unique(['tenant_id', 'name']);
            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'status', 'name']);
        });

        Schema::create('boq_subcategories', function (Blueprint $table) {
            $table->id();
            $table->char('public_id', 26)->unique();
            $table->foreignId('tenant_id')->constrained('tenants');
            $table->unsignedBigInteger('category_id');
            $table->string('name', 100);
            $table->string('description', 320)->nullable();
            $table->string('status', 20)->default('active');
            $table->unsignedInteger('revision')->default(1);
            $table->timestamps();

            $table->foreign(['tenant_id', 'category_id'])
                ->references(['tenant_id', 'id'])
                ->on('boq_categories')
                ->restrictOnDelete();
            $table->unique(['tenant_id', 'category_id', 'name']);
            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'category_id', 'status']);
        });

        Schema::create('boq_units', function (Blueprint $table) {
            $table->id();
            $table->char('public_id', 26)->unique();
            $table->foreignId('tenant_id')->constrained('tenants');
            $table->string('code', 20);
            $table->string('name', 60);
            $table->string('measurement_type', 24)->default('manual');
            $table->string('status', 20)->default('active');
            $table->unsignedInteger('revision')->default(1);
            $table->timestamps();

            $table->unique(['tenant_id', 'code']);
            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'status', 'code']);
        });

        Schema::create('boq_catalogue_items', function (Blueprint $table) {
            $table->id();
            $table->char('public_id', 26)->unique();
            $table->foreignId('tenant_id')->constrained('tenants');
            $table->string('code', 40);
            $table->string('name', 140);
            $table->string('specification', 1000)->nullable();
            $table->unsignedBigInteger('category_id');
            $table->unsignedBigInteger('subcategory_id')->nullable();
            $table->unsignedBigInteger('unit_id');
            $table->unsignedBigInteger('current_version_id')->nullable();
            $table->string('status', 20)->default('active');
            $table->unsignedInteger('revision')->default(1);
            $table->timestamps();

            $table->foreign(['tenant_id', 'category_id'])
                ->references(['tenant_id', 'id'])
                ->on('boq_categories')
                ->restrictOnDelete();
            $table->foreign(['tenant_id', 'subcategory_id'])
                ->references(['tenant_id', 'id'])
                ->on('boq_subcategories')
                ->restrictOnDelete();
            $table->foreign(['tenant_id', 'unit_id'])
                ->references(['tenant_id', 'id'])
                ->on('boq_units')
                ->restrictOnDelete();
            $table->unique(['tenant_id', 'code']);
            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'status', 'category_id', 'id']);
        });

        Schema::create('boq_catalogue_item_versions', function (Blueprint $table) {
            $table->id();
            $table->char('public_id', 26)->unique();
            $table->foreignId('tenant_id')->constrained('tenants');
            $table->unsignedBigInteger('catalogue_item_id');
            $table->unsignedInteger('version');
            $table->string('name', 140);
            $table->string('specification', 1000)->nullable();
            $table->unsignedBigInteger('unit_id');
            $table->unsignedBigInteger('material_rate_minor')->default(0);
            $table->unsignedBigInteger('labour_rate_minor')->default(0);
            $table->unsignedSmallInteger('default_waste_bps')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('created_at')->nullable();

            $table->foreign(['tenant_id', 'catalogue_item_id'])
                ->references(['tenant_id', 'id'])
                ->on('boq_catalogue_items')
                ->restrictOnDelete();
            $table->foreign(['tenant_id', 'unit_id'])
                ->references(['tenant_id', 'id'])
                ->on('boq_units')
                ->restrictOnDelete();
            $table->unique(['catalogue_item_id', 'version']);
            $table->unique(['tenant_id', 'id']);
            $table->index(['tenant_id', 'catalogue_item_id', 'id'], 'boq_cat_ver_tenant_item_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('boq_catalogue_item_versions');
        Schema::dropIfExists('boq_catalogue_items');
        Schema::dropIfExists('boq_units');
        Schema::dropIfExists('boq_subcategories');
        Schema::dropIfExists('boq_categories');
    }
};
