<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('company_documents', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('uploaded_by')->constrained('platform_users')->restrictOnDelete();
            $table->string('label', 100);
            $table->string('extension', 4);
            $table->unsignedInteger('size_bytes');
            $table->char('digest', 64);
            $table->string('state', 16)->default('quarantine');
            $table->timestamp('scanned_at')->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'created_at', 'id']);
        });
        DB::statement("ALTER TABLE company_documents ADD CONSTRAINT company_document_state CHECK (state IN ('quarantine','clean','rejected') AND size_bytes BETWEEN 1 AND 10485760 AND extension IN ('pdf','jpg','jpeg','png'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('company_documents');
    }
};
