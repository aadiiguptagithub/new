<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('boq_quotation_deliveries', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('quotation_id');
            $table->unsignedBigInteger('requested_by');
            $table->string('request_hash', 64);
            $table->string('payload_hash', 64);
            $table->enum('mode', ['pdf', 'email']);
            $table->enum('status', ['pending', 'rendering', 'ready', 'handing_off', 'accepted', 'failed', 'uncertain', 'cancelled'])->default('pending');
            $table->string('pdf_hash', 64)->nullable();
            $table->string('token_hash', 64);
            $table->text('encrypted_token');
            $table->timestamp('expires_at');
            $table->timestamp('revoked_at')->nullable();
            $table->string('failure_code', 40)->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'request_hash']);
            $table->index(['status', 'updated_at', 'id']);
            $table->foreign(['tenant_id', 'quotation_id'])->references(['tenant_id', 'id'])->on('boq_quotations')->restrictOnDelete();
            $table->foreign('requested_by')->references('id')->on('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('boq_quotation_deliveries');
    }
};
