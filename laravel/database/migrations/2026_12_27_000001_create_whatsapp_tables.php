<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLES = [
        'whatsapp_webhook_receipts', 'whatsapp_campaign_recipients', 'whatsapp_messages', 'whatsapp_campaigns',
        'whatsapp_templates', 'whatsapp_conversations', 'whatsapp_contacts', 'whatsapp_channel_members', 'whatsapp_channels',
    ];

    public function up(): void
    {
        Schema::create('whatsapp_channels', function (Blueprint $table): void {
            $this->identity($table);
            $table->string('type', 12)->default('official');
            $table->string('name', 60);
            $table->string('status', 16)->default('connecting');
            $table->boolean('is_default')->default(false);
            $table->string('phone', 32)->nullable();
            $table->string('phone_number_id', 32);
            $table->string('waba_id', 32);
            $table->string('app_id', 32);
            $table->text('credentials_encrypted')->nullable();
            $table->string('verified_name', 160)->nullable();
            $table->string('quality', 16)->nullable();
            $table->unsignedInteger('daily_limit')->nullable();
            $table->string('lead_mode', 8)->default('ask');
            $table->foreignId('default_assignee_id')->nullable()->constrained('memberships')->nullOnDelete();
            $table->timestamp('webhook_verified_at')->nullable();
            $table->timestamp('last_received_at')->nullable();
            $table->timestamp('last_activity_at')->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->string('last_error', 300)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['tenant_id', 'phone_number_id']);
            $table->index(['tenant_id', 'waba_id']);
        });

        Schema::create('whatsapp_channel_members', function (Blueprint $table): void {
            $table->foreignId('tenant_id')->constrained('tenants');
            $table->unsignedBigInteger('channel_id');
            $table->foreignId('membership_id')->constrained('memberships')->cascadeOnDelete();
            $table->primary(['channel_id', 'membership_id']);
            $table->index(['tenant_id', 'membership_id']);
            $this->belongs($table, 'channel_id', 'whatsapp_channels', 'wa_members_channel_fk');
        });

        Schema::create('whatsapp_contacts', function (Blueprint $table): void {
            $this->identity($table);
            $table->string('phone', 20)->nullable();
            $table->string('username', 120)->nullable();
            $table->string('name', 120);
            $table->foreignId('lead_id')->nullable()->constrained('leads')->nullOnDelete();
            $table->string('lead_state', 10)->default('undecided');
            $table->timestamp('opted_out_at')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'phone']);
        });

        Schema::create('whatsapp_conversations', function (Blueprint $table): void {
            $this->identity($table);
            $table->unsignedBigInteger('channel_id');
            $table->unsignedBigInteger('contact_id');
            // Meta's own id for the person inside one business. It is the only address of someone who hides the phone.
            $table->string('wa_user_id', 160)->nullable();
            $table->foreignId('assignee_id')->nullable()->constrained('memberships')->nullOnDelete();
            $table->string('priority', 8)->default('medium');
            $table->unsignedInteger('unread')->default(0);
            $table->timestamp('window_ends_at')->nullable();
            $table->unsignedBigInteger('last_message_id')->nullable();
            $table->timestamp('last_message_at')->nullable();
            // Goes up with every change, so an open page can ask cheaply whether anything is new.
            $table->unsignedBigInteger('version')->default(1);
            $table->timestamps();
            $table->unique(['channel_id', 'contact_id']);
            $table->unique(['channel_id', 'wa_user_id']);
            $table->index(['tenant_id', 'last_message_at']);
            $this->belongs($table, 'channel_id', 'whatsapp_channels', 'wa_conversations_channel_fk');
            $this->belongs($table, 'contact_id', 'whatsapp_contacts', 'wa_conversations_contact_fk');
        });

        Schema::create('whatsapp_templates', function (Blueprint $table): void {
            $this->identity($table);
            $table->unsignedBigInteger('channel_id');
            $table->string('waba_id', 32);
            $table->string('meta_id', 40)->nullable();
            $table->string('name', 191);
            $table->string('language', 12);
            $table->string('category', 20);
            $table->string('status', 16)->default('draft');
            $table->string('header_type', 10)->nullable();
            $table->string('header_text', 60)->nullable();
            $table->string('header_path')->nullable();
            $table->string('header_mime', 100)->nullable();
            $table->string('header_name', 160)->nullable();
            $table->text('body');
            $table->string('footer', 60)->nullable();
            $table->json('buttons');
            $table->json('samples');
            $table->string('rejected_reason', 300)->nullable();
            // Set when Meta has the template but this app cannot fill it in, for example a changing link.
            $table->string('unsupported', 160)->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['tenant_id', 'waba_id', 'name', 'language'], 'wa_templates_name_unique');
            $table->index(['waba_id', 'meta_id']);
            $this->belongs($table, 'channel_id', 'whatsapp_channels', 'wa_templates_channel_fk');
        });

        Schema::create('whatsapp_campaigns', function (Blueprint $table): void {
            $this->identity($table);
            $table->unsignedBigInteger('channel_id');
            $table->foreignId('template_id')->nullable()->constrained('whatsapp_templates')->nullOnDelete();
            $table->string('name', 80);
            $table->string('status', 16);
            // The template as it was when the campaign was made.
            $table->json('content');
            $table->json('variables');
            $table->string('header_path')->nullable();
            $table->string('header_mime', 100)->nullable();
            $table->string('header_name', 160)->nullable();
            $table->string('header_media_id', 80)->nullable();
            $table->string('audience', 10);
            $table->unsignedInteger('recipients')->default(0);
            $table->timestamp('scheduled_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamp('resume_at')->nullable();
            $table->string('note', 300)->nullable();
            $table->timestamp('consent_at')->useCurrent();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->char('request_key', 36);
            $table->timestamps();
            $table->unique(['tenant_id', 'request_key']);
            $table->index(['status', 'scheduled_at']);
            $this->belongs($table, 'channel_id', 'whatsapp_channels', 'wa_campaigns_channel_fk');
        });

        Schema::create('whatsapp_messages', function (Blueprint $table): void {
            $this->identity($table);
            $table->unsignedBigInteger('conversation_id');
            $table->string('direction', 4);
            $table->string('type', 16)->default('text');
            $table->text('body')->nullable();
            $table->string('status', 12)->nullable();
            $table->string('wamid', 191)->nullable();
            $table->foreignId('author_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('campaign_id')->nullable()->constrained('whatsapp_campaigns')->nullOnDelete();
            $table->string('template_name', 191)->nullable();
            // What is needed to send this message once more after a failure.
            $table->json('payload')->nullable();
            $table->string('media_id', 80)->nullable();
            $table->string('media_path')->nullable();
            $table->string('media_mime', 100)->nullable();
            $table->string('media_name', 160)->nullable();
            $table->unsignedInteger('media_size')->nullable();
            $table->string('media_state', 10)->nullable();
            $table->string('error', 300)->nullable();
            $table->char('request_key', 36)->nullable();
            $table->timestamp('sent_at')->useCurrent();
            $table->timestamps();
            $table->unique(['tenant_id', 'wamid']);
            $table->unique(['tenant_id', 'request_key']);
            $table->index(['conversation_id', 'id']);
            $table->index(['tenant_id', 'sent_at']);
            $table->index(['status', 'updated_at']);
            $this->belongs($table, 'conversation_id', 'whatsapp_conversations', 'wa_messages_conversation_fk');
        });

        Schema::create('whatsapp_campaign_recipients', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants');
            $table->unsignedBigInteger('campaign_id');
            $table->foreignId('message_id')->nullable()->constrained('whatsapp_messages')->nullOnDelete();
            $table->foreignId('conversation_id')->nullable()->constrained('whatsapp_conversations')->nullOnDelete();
            $table->string('phone', 20);
            $table->string('name', 120)->nullable();
            $table->string('status', 12)->default('queued');
            $table->string('reason', 300)->nullable();
            $table->timestamp('claimed_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('read_at')->nullable();
            $table->timestamp('replied_at')->nullable();
            $table->timestamps();
            $table->unique(['campaign_id', 'phone']);
            $table->index(['campaign_id', 'status', 'id']);
            $table->index(['conversation_id', 'sent_at']);
            $this->belongs($table, 'campaign_id', 'whatsapp_campaigns', 'wa_recipients_campaign_fk');
        });

        Schema::create('whatsapp_webhook_receipts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants');
            $table->unsignedBigInteger('channel_id');
            $table->char('digest', 64);
            // Emptied as soon as it is processed: the messages then live in their own table.
            $table->mediumText('payload')->nullable();
            $table->string('status', 10)->default('pending');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('available_at')->useCurrent();
            $table->string('error', 300)->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['channel_id', 'digest']);
            $table->index(['status', 'available_at']);
            $this->belongs($table, 'channel_id', 'whatsapp_channels', 'wa_receipts_channel_fk');
        });
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            Schema::dropIfExists($table);
        }
    }

    private function identity(Blueprint $table): void
    {
        $table->id();
        $table->ulid('public_id')->unique();
        $table->foreignId('tenant_id')->constrained('tenants');
        // Lets child tables point at a parent of the same company only.
        $table->unique(['tenant_id', 'id']);
    }

    private function belongs(Blueprint $table, string $column, string $parent, string $name): void
    {
        $table->foreign(['tenant_id', $column], $name)->references(['tenant_id', 'id'])->on($parent);
    }
};
