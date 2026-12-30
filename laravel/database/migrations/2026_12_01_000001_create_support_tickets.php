<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('support_tickets', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->uuid('request_key');
            $table->char('request_hash', 64);
            $table->string('subject', 160);
            $table->enum('state', ['open', 'closed'])->default('open');
            $table->unsignedInteger('revision')->default(1);
            $table->timestamps();
            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'created_by', 'request_key']);
            $table->index(['state', 'updated_at', 'id']);
            $table->index(['tenant_id', 'updated_at', 'id']);
            $table->index(['tenant_id', 'state', 'updated_at', 'id']);
        });
        Schema::create('support_messages', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('ticket_id');
            $table->foreignId('user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('platform_user_id')->nullable()->constrained('platform_users')->restrictOnDelete();
            $table->char('replay_key', 64);
            $table->text('body');
            $table->timestamp('created_at');
            $table->foreign(['tenant_id', 'ticket_id'])->references(['tenant_id', 'id'])->on('support_tickets')->cascadeOnDelete();
            $table->unique(['ticket_id', 'replay_key']);
            $table->index(['tenant_id', 'ticket_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('support_messages');
        Schema::dropIfExists('support_tickets');
    }
};
