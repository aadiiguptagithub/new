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
        Schema::table('projects', fn (Blueprint $table) => $table->string('property_type', 80)->nullable());
        Schema::table('support_ticket_events', fn (Blueprint $table) => $table->unique(['tenant_id', 'ticket_id', 'id'], 'support_event_owned_unique'));
        Schema::table('support_notification_outbox', function (Blueprint $table): void {
            $table->dropForeign(['event_id']);
            $table->foreign(['tenant_id', 'ticket_id', 'event_id'], 'support_notification_event_fk')->references(['tenant_id', 'ticket_id', 'id'])->on('support_ticket_events')->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('support_notification_outbox', function (Blueprint $table): void {
            $table->dropForeign('support_notification_event_fk');
            $table->foreign('event_id')->references('id')->on('support_ticket_events')->restrictOnDelete();
        });
        Schema::table('support_ticket_events', fn (Blueprint $table) => $table->dropUnique('support_event_owned_unique'));
        Schema::table('projects', fn (Blueprint $table) => $table->dropColumn('property_type'));
    }
};
