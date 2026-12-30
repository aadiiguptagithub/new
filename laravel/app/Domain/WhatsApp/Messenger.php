<?php

namespace App\Domain\WhatsApp;

use App\Domain\Crm\LeadDirectory;
use App\Domain\Entitlements\PlanConflict;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/** Finds or opens a conversation and sends messages into it. A message is saved before Meta is asked, never the other way round. */
class Messenger
{
    /** How far a message has come. A late "sent" never replaces "read". */
    private const RANK = ['sending' => 0, 'sent' => 1, 'delivered' => 2, 'read' => 3];

    public function __construct(private TenantContext $context, private GraphClient $graph, private BridgeClient $bridge, private Channels $channels, private MediaStore $files) {}

    public function contactByPhone(string $phone, ?string $name = null): object
    {
        $tenantId = $this->context->id();
        $find = fn (): ?object => DB::table('whatsapp_contacts')->where('tenant_id', $tenantId)->where('phone', $phone)->first();
        $contact = $find();
        if ($contact !== null) {
            return $contact;
        }
        DB::table('whatsapp_contacts')->insertOrIgnore([
            'public_id' => (string) Str::ulid(), 'tenant_id' => $tenantId, 'phone' => $phone,
            'name' => Str::limit(trim((string) $name), 116, '') ?: WhatsAppModule::display($phone), 'created_at' => now(), 'updated_at' => now(),
        ] + $this->knownLead($phone));

        return $find() ?? throw new PlanConflict('The contact could not be saved. Try again.');
    }

    /** @return array{lead_id: int|null, lead_state: string} an enquiry that already has this phone number */
    public function knownLead(string $phone): array
    {
        $id = DB::table('leads')->where('tenant_id', $this->context->id())->whereNull('archived_at')
            ->where('phone_normalized', LeadDirectory::normalizePhone($phone))->orderByDesc('id')->value('id');

        return ['lead_id' => $id === null ? null : (int) $id, 'lead_state' => $id === null ? 'undecided' : 'lead'];
    }

    public function conversation(object $channel, object $contact, ?string $waUserId = null): object
    {
        $find = fn (): ?object => DB::table('whatsapp_conversations')->where('tenant_id', $this->context->id())
            ->where('channel_id', $channel->id)->where('contact_id', $contact->id)->first();
        $row = $find();
        if ($row !== null) {
            return $row;
        }
        $assignee = $channel->default_assignee_id !== null && $this->channels->hasAccess((int) $channel->id, (int) $channel->default_assignee_id)
            ? (int) $channel->default_assignee_id : null;
        DB::table('whatsapp_conversations')->insertOrIgnore([
            'public_id' => (string) Str::ulid(), 'tenant_id' => $this->context->id(), 'channel_id' => $channel->id, 'contact_id' => $contact->id,
            'wa_user_id' => $waUserId, 'assignee_id' => $assignee, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $find() ?? throw new PlanConflict('The chat could not be opened. Try again.');
    }

    /**
     * Adds a message and moves the chat to the top. The same request key never adds a second one.
     * A quiet message, one of a campaign, does not move the chat: the inbox shows the people who write back.
     *
     * @param  array<string, mixed>  $fields
     */
    public function add(object $conversation, array $fields, ?string $requestKey = null, bool $quiet = false): object
    {
        $tenantId = $this->context->id();

        return DB::transaction(function () use ($conversation, $fields, $requestKey, $tenantId, $quiet): object {
            DB::table('whatsapp_conversations')->where('tenant_id', $tenantId)->where('id', $conversation->id)->lockForUpdate()->first(['id']);
            if ($requestKey !== null) {
                $earlier = DB::table('whatsapp_messages')->where('tenant_id', $tenantId)->where('request_key', $requestKey)->first();
                if ($earlier !== null) {
                    if ((int) $earlier->conversation_id !== (int) $conversation->id) {
                        throw new PlanConflict('This request key belongs to another chat.');
                    }
                    $earlier->repeated = true;

                    return $earlier;
                }
            }
            $at = $fields['sent_at'] ?? now();
            $id = DB::table('whatsapp_messages')->insertGetId($fields + [
                'public_id' => (string) Str::ulid(), 'tenant_id' => $tenantId, 'conversation_id' => $conversation->id,
                'request_key' => $requestKey, 'sent_at' => $at, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->touch((int) $conversation->id, $quiet ? [] : ['last_message_id' => $id, 'last_message_at' => $at]);

            return DB::table('whatsapp_messages')->where('id', $id)->first();
        }, 3);
    }

    /** @param  array<string, mixed>  $fields */
    public function touch(int $conversationId, array $fields = []): void
    {
        DB::table('whatsapp_conversations')->where('tenant_id', $this->context->id())->where('id', $conversationId)
            ->update($fields + ['version' => DB::raw('version + 1'), 'updated_at' => now()]);
    }

    /**
     * Sends a saved message. A refusal is noted on the message and passed on.
     *
     * @param  array<string, mixed>  $content  the message in Meta's format
     */
    public function deliver(object $channel, object $conversation, ?string $phone, object $message, array $content, string $token): void
    {
        try {
            $wamid = $channel->type === LinkedNumbers::TYPE ? $this->throughBridge($channel, $conversation, $phone, $message, $content)
                : $this->throughMeta($channel, $conversation, $phone, $message, $content, $token);
        } catch (Throwable $exception) {
            $failure = $exception instanceof GraphFailure ? $exception : new GraphFailure('The message could not be sent.');
            $reason = $failure->uncertain
                ? 'Meta did not confirm this message, so it may have arrived. Check on a phone before you send it again.' : $failure->getMessage();
            DB::table('whatsapp_messages')->where('id', $message->id)->where('status', 'sending')
                ->update(['status' => 'failed', 'error' => Str::limit($reason, 290), 'updated_at' => now()]);
            $this->touch((int) $conversation->id);
            $this->channels->noteFailure($channel, $failure);
            if ($failure->graphCode === 131050) {
                $this->optOut((int) $conversation->contact_id);
            }
            if (! $exception instanceof GraphFailure) {
                report($exception);
            }
            throw $failure;
        }
        // Meta's report can overtake this answer, so only an untouched message moves to "sent".
        DB::table('whatsapp_messages')->where('id', $message->id)->update(['wamid' => $wamid, 'updated_at' => now(),
            'status' => DB::raw("IF(status IN ('sending', 'failed'), 'sent', status)"), 'error' => null]);
        $this->touch((int) $conversation->id);
        DB::table('whatsapp_channels')->where('id', $channel->id)->update(['last_activity_at' => now()]);
    }

    /** @param  array<string, mixed>  $content */
    private function throughMeta(object $channel, object $conversation, ?string $phone, object $message, array $content, string $token): string
    {
        $address = $phone !== null ? ['to' => $phone] : ['recipient' => (string) $conversation->wa_user_id];
        $answer = $this->graph->post($token, $channel->phone_number_id.'/messages', [
            'messaging_product' => 'whatsapp', 'recipient_type' => 'individual', ...$address, ...$content,
            'biz_opaque_callback_data' => $message->public_id,
        ]);
        $wamid = $answer['messages'][0]['id'] ?? null;

        return is_string($wamid) && $wamid !== '' ? $wamid
            : throw new GraphFailure('Meta did not confirm this message. Check the chat on a phone before you send it again.', uncertain: true);
    }

    /** @param  array<string, mixed>  $content */
    private function throughBridge(object $channel, object $conversation, ?string $phone, object $message, array $content): string
    {
        $file = $message->media_path === null ? null
            : ['path' => $this->files->absolute($message->media_path), 'mime' => $message->media_mime, 'name' => $message->media_name];

        return $this->bridge->send($channel->phone_number_id, $message->public_id, $phone, $conversation->wa_user_id, $content, $file);
    }

    /** The file of a message, uploaded to Meta first. The bridge takes the file together with its message. */
    public function upload(object $channel, string $token, string $path, string $mime, string $name): string
    {
        if ($channel->type === LinkedNumbers::TYPE) {
            return $path;
        }

        return $this->graph->uploadMedia($token, $channel->phone_number_id, $this->files->absolute($path), $mime, $name);
    }

    /** Applies a delivery report from Meta to a message and to the campaign it belongs to. */
    public function report(object $message, string $status, Carbon $at, ?string $reason = null): void
    {
        if ($status === 'played') {
            $status = 'read';
        }
        $now = (string) $message->status;
        if ($status === 'failed') {
            if (in_array($now, ['delivered', 'read'], true)) {
                return;
            }
            $change = ['status' => 'failed', 'error' => Str::limit($reason ?? 'WhatsApp could not deliver this message.', 290)];
        } elseif (! isset(self::RANK[$status]) || ($now !== 'failed' && self::RANK[$status] <= (self::RANK[$now] ?? 0))) {
            return;
        } else {
            $change = ['status' => $status, 'error' => null];
        }
        DB::table('whatsapp_messages')->where('id', $message->id)->update($change + ['updated_at' => now()]);
        $this->touch((int) $message->conversation_id);
        if ($message->campaign_id === null) {
            return;
        }
        $recipient = DB::table('whatsapp_campaign_recipients')->where('tenant_id', $this->context->id())->where('message_id', $message->id);
        $stamps = match ($status) {
            'sent' => ['sent_at' => DB::raw('COALESCE(sent_at, '.DB::getPdo()->quote($at->toDateTimeString()).')')],
            'delivered' => ['delivered_at' => $at],
            // Someone who switched read receipts on later can skip "delivered".
            'read' => ['read_at' => $at, 'delivered_at' => DB::raw('COALESCE(delivered_at, '.DB::getPdo()->quote($at->toDateTimeString()).')')],
            default => [],
        };
        $recipient->update($stamps + ['updated_at' => now(), 'reason' => $change['error'],
            'status' => $status === 'failed' ? 'failed' : DB::raw("IF(status = 'replied', status, ".DB::getPdo()->quote($status).')')]);
    }

    public function optOut(int $contactId, bool $out = true): void
    {
        DB::table('whatsapp_contacts')->where('tenant_id', $this->context->id())->where('id', $contactId)
            ->update(['opted_out_at' => $out ? now() : null, 'updated_at' => now()]);
        DB::table('whatsapp_conversations')->where('tenant_id', $this->context->id())->where('contact_id', $contactId)
            ->update(['version' => DB::raw('version + 1')]);
    }
}
