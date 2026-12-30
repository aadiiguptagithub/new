<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the assistant needs to find a studio's own records. Only words that lead to a record are kept here; what the
 * assistant tells is read from the record itself at that moment. Every key starts with the company, so a search never
 * passes the words of another one.
 */
return new class extends Migration
{
    private const CHANGED = ['lead_tasks' => ['tenant_id', 'kind', 'updated_at'], 'boq_quotations' => ['tenant_id', 'updated_at'], 'boq_templates' => ['tenant_id', 'kind', 'updated_at']];

    public function up(): void
    {
        if (! Schema::hasTable('ai_knowledge_sync')) {
            Schema::create('ai_knowledge_sync', function (Blueprint $table): void {
                $table->foreignId('tenant_id')->primary()->constrained('tenants')->cascadeOnDelete();
                $table->json('cursors');
                $table->timestamp('asked_at')->nullable();
                $table->timestamp('caught_up_at')->nullable()->index();
            });
        }
        if (! Schema::hasTable('ai_knowledge')) {
            Schema::create('ai_knowledge', function (Blueprint $table): void {
                $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
                $table->unsignedTinyInteger('kind');
                $table->unsignedBigInteger('source_id');
                $table->text('title_words');
                $table->text('words');
                $table->primary(['tenant_id', 'kind', 'source_id']);
            });
        }
        if (! Schema::hasTable('ai_knowledge_words')) {
            Schema::create('ai_knowledge_words', function (Blueprint $table): void {
                $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
                $table->string('word', 32)->charset('utf8mb4')->collation('utf8mb4_bin');
                $table->unsignedTinyInteger('kind');
                $table->unsignedBigInteger('source_id');
                $table->unsignedTinyInteger('weight');
                $table->primary(['tenant_id', 'word', 'kind', 'source_id']);
            });
        }
        // "What changed since the last look" without reading all rows of a large studio. leads has such an index already.
        foreach (self::CHANGED as $table => $columns) {
            if (! Schema::hasIndex($table, $table.'_changed_idx')) {
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint->index($columns, $table.'_changed_idx'));
            }
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::CHANGED) as $table) {
            if (Schema::hasIndex($table, $table.'_changed_idx')) {
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropIndex($table.'_changed_idx'));
            }
        }
        Schema::dropIfExists('ai_knowledge_words');
        Schema::dropIfExists('ai_knowledge');
        Schema::dropIfExists('ai_knowledge_sync');
    }
};
