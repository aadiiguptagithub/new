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
        Schema::table('support_tickets', function (Blueprint $table): void {
            $table->string('priority', 12)->default('normal');
            $table->foreignId('assigned_to')->nullable()->constrained('platform_users')->restrictOnDelete();
            $table->index(['assigned_to', 'state', 'id'], 'support_assignment_index');
        });
        Schema::table('support_messages', fn (Blueprint $table) => $table->unique(['tenant_id', 'ticket_id', 'id'], 'support_message_cursor_owner'));
        Schema::create('support_reads', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('ticket_id');
            $table->string('panel', 12);
            $table->unsignedBigInteger('actor_id');
            $table->unsignedBigInteger('last_message_id');
            $table->timestamps();
            $table->unique(['ticket_id', 'panel', 'actor_id'], 'support_read_actor_unique');
            $table->foreign(['tenant_id', 'ticket_id', 'last_message_id'], 'support_read_cursor_fk')->references(['tenant_id', 'ticket_id', 'id'])->on('support_messages')->cascadeOnDelete();
        });
        Schema::create('support_ticket_events', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('ticket_id');
            $table->string('kind', 24);
            $table->string('panel', 12);
            $table->unsignedBigInteger('actor_id');
            $table->json('details');
            $table->timestamp('created_at');
            $table->foreign(['tenant_id', 'ticket_id'], 'support_event_ticket_fk')->references(['tenant_id', 'id'])->on('support_tickets')->restrictOnDelete();
            $table->index(['tenant_id', 'ticket_id', 'id'], 'support_event_history_index');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('support_ticket_events');
        Schema::dropIfExists('support_reads');
        Schema::table('support_messages', fn (Blueprint $table) => $table->dropUnique('support_message_cursor_owner'));
        Schema::table('support_tickets', function (Blueprint $table): void {
            $table->dropForeign(['assigned_to']);
            $table->dropIndex('support_assignment_index');
            $table->dropColumn(['priority', 'assigned_to']);
        });
    }
};
