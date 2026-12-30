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
        Schema::create('support_notification_outbox', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('ticket_id');
            $table->foreignId('event_id')->constrained('support_ticket_events')->restrictOnDelete();
            $table->string('panel', 12);
            $table->unsignedBigInteger('actor_id');
            $table->string('state', 16)->default('pending');
            $table->unsignedInteger('attempts')->default(0);
            $table->string('error_code', 40)->nullable();
            $table->timestamp('queued_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
            $table->unique(['event_id', 'panel', 'actor_id'], 'support_notification_event_unique');
            $table->foreign(['tenant_id', 'ticket_id'], 'support_notification_ticket_fk')->references(['tenant_id', 'id'])->on('support_tickets')->restrictOnDelete();
            $table->index(['tenant_id', 'state', 'id'], 'support_notification_due_index');
        });
        Schema::table('jobs', function (Blueprint $table): void {
            $table->string('support_notification_key', 64)->nullable()->storedAs("json_unquote(json_extract(payload, '$.support_notification_key'))");
            $table->unique('support_notification_key', 'jobs_support_notification_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('support_notification_outbox');
        Schema::table('jobs', function (Blueprint $table): void {
            $table->dropUnique('jobs_support_notification_unique');
            $table->dropColumn('support_notification_key');
        });
    }
};
