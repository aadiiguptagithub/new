<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('boq_templates', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->string('name', 140);
            $table->string('kind', 16);
            $table->string('type', 16);
            $table->unsignedBigInteger('lead_id')->nullable();
            $table->string('status', 16)->default('active');
            $table->unsignedInteger('revision')->default(1);
            $table->timestamps();
            $table->unique(['tenant_id', 'id']);
            $table->foreign(['tenant_id', 'lead_id'])->references(['tenant_id', 'id'])->on('leads')->restrictOnDelete();
            $table->index(['tenant_id', 'kind', 'status', 'id']);
            $table->index(['tenant_id', 'lead_id', 'id']);
        });
        Schema::create('boq_template_groups', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('template_id');
            $table->unsignedBigInteger('parent_id')->nullable();
            $table->string('name', 140);
            $table->string('type', 16);
            $table->unsignedInteger('position');
            $table->timestamps();
            $table->unique(['tenant_id', 'template_id', 'id'], 'btg_scope_unique');
            $table->foreign(['tenant_id', 'template_id'])->references(['tenant_id', 'id'])->on('boq_templates')->restrictOnDelete();
            $table->foreign(['tenant_id', 'template_id', 'parent_id'], 'btg_parent_fk')->references(['tenant_id', 'template_id', 'id'])->on('boq_template_groups')->restrictOnDelete();
            $table->index(['tenant_id', 'template_id', 'parent_id', 'position'], 'btg_order_idx');
        });
        Schema::create('boq_template_lines', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('template_id');
            $table->unsignedBigInteger('group_id');
            $table->unsignedBigInteger('catalogue_version_id');
            $table->decimal('quantity', 16, 4)->default(1);
            $table->unsignedInteger('position');
            $table->timestamps();
            $table->foreign(['tenant_id', 'template_id', 'group_id'], 'btl_group_fk')->references(['tenant_id', 'template_id', 'id'])->on('boq_template_groups')->restrictOnDelete();
            $table->foreign(['tenant_id', 'catalogue_version_id'], 'btl_rate_fk')->references(['tenant_id', 'id'])->on('boq_catalogue_item_versions')->restrictOnDelete();
            $table->index(['tenant_id', 'template_id', 'group_id', 'position'], 'btl_order_idx');
        });
        Schema::create('boq_template_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->char('key_hash', 64);
            $table->char('payload_hash', 64);
            $table->json('response');
            $table->timestamp('created_at');
            $table->unique(['tenant_id', 'key_hash']);
        });
        DB::statement("ALTER TABLE boq_templates ADD CONSTRAINT bt_kind_check CHECK (kind IN ('template','scope') AND type IN ('project','room','work') AND status IN ('active','archived') AND ((kind = 'template' AND lead_id IS NULL) OR (kind = 'scope' AND lead_id IS NOT NULL)))");
        DB::statement("ALTER TABLE boq_template_groups ADD CONSTRAINT btg_type_check CHECK (type IN ('room','work'))");
        DB::statement('ALTER TABLE boq_template_lines ADD CONSTRAINT btl_quantity_check CHECK (quantity > 0)');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('boq_template_requests');
        Schema::dropIfExists('boq_template_lines');
        Schema::dropIfExists('boq_template_groups');
        Schema::dropIfExists('boq_templates');
    }
};
