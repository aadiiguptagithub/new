<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('projects', fn (Blueprint $table) => $table->unique(['tenant_id', 'client_id', 'id'], 'projects_document_owner_unique'));
        Schema::create('client_documents', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('client_id');
            $table->unsignedBigInteger('project_id')->nullable();
            $table->string('label', 120);
            $table->string('category', 40);
            $table->string('remarks', 500)->nullable();
            $table->string('extension', 4);
            $table->string('mime', 32);
            $table->unsignedBigInteger('size_bytes');
            $table->char('digest', 64);
            $table->string('state', 16)->default('quarantine');
            $table->foreignId('uploaded_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('scanned_at')->nullable();
            $table->timestamp('archived_at')->nullable();
            $table->timestamp('removed_at')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'id'], 'cd_tenant_id_unique');
            $table->foreign(['tenant_id', 'client_id'], 'cd_client_fk')->references(['tenant_id', 'id'])->on('clients')->restrictOnDelete();
            $table->foreign(['tenant_id', 'client_id', 'project_id'], 'cd_project_fk')->references(['tenant_id', 'client_id', 'id'])->on('projects')->restrictOnDelete();
            $table->index(['tenant_id', 'client_id', 'project_id', 'id'], 'cd_directory_index');
            $table->index(['state', 'archived_at', 'id'], 'cd_cleanup_index');
        });
        Schema::create('client_document_events', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('document_id');
            $table->foreignId('user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('kind', 24);
            $table->timestamp('created_at');
            $table->foreign(['tenant_id', 'document_id'], 'cde_document_fk')->references(['tenant_id', 'id'])->on('client_documents')->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('client_document_events');
        Schema::dropIfExists('client_documents');
        Schema::table('projects', fn (Blueprint $table) => $table->dropUnique('projects_document_owner_unique'));
    }
};
