<?php

namespace App\Domain\WhatsApp;

use App\Domain\Tenancy\TenantContext;
use App\Domain\WhatsApp\Jobs\AddChatLead;
use App\Domain\WhatsApp\Jobs\DownloadMedia;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/** Everything Meta or the bridge sends is stored first and worked through after, so nothing is lost when something goes wrong. */
class WebhookInbox
{
    /** Companies whose messages are taken in. */
    public const KEEPS_FOR = ['active', 'suspended'];

    private const MAX_ATTEMPTS = 8;

    private const STOP = ['stop', 'unsubscribe', 'opt out', 'optout', 'stop promotions', 'band karo'];

    private const START = ['start', 'subscribe', 'unstop'];

    public function __construct(private TenantContext $context, private Channels $channels, private Messenger $messenger, private Templates $templates, private LeadLink $leads, private LinkedNumbers $linked) {}

    /**
     * The row of a number by the address Meta calls. Used before any company is known. What arrives for a suspended
     * company is kept, and worked through once the company is active again.
     */
    public static function endpoint(string $publicId): ?object
    {
        return DB::table('whatsapp_channels as channel')->join('tenants', 'tenants.id', '=', 'channel.tenant_id')
            ->whereIn('tenants.status', self::KEEPS_FOR)->where('channel.public_id', $publicId)->where('channel.status', '<>', 'disconnected')->first(['channel.*']);
    }

    /**
     * The numbers a call of Meta is about. One Meta app calls one address for all its numbers: once the number of that
     * address is disconnected, or its company is gone, any of these takes the call in, when it is signed for its app.
     *
     * @return list<object>
     */
    public static function namedIn(mixed $payload): array
    {
        $numbers = [];
        $accounts = [];
        foreach (array_slice(array_filter((array) data_get($payload, 'entry', []), is_array(...)), 0, 50) as $entry) {
            $accounts[] = $entry['id'] ?? null;
            foreach (array_filter((array) ($entry['changes'] ?? []), is_array(...)) as $change) {
                $numbers[] = data_get($change, 'value.metadata.phone_number_id');
            }
        }
        $ids = static fn (array $found): array => array_values(array_unique(array_filter($found, static fn (mixed $id): bool => is_string($id) && preg_match('/\A\d{5,64}\z/', $id) === 1)));

        return DB::table('whatsapp_channels as channel')->join('tenants', 'tenants.id', '=', 'channel.tenant_id')
            ->whereIn('tenants.status', self::KEEPS_FOR)->where('channel.type', '<>', LinkedNumbers::TYPE)->where('channel.status', '<>', 'disconnected')
            ->where(fn (Builder $either) => $either->whereIn('channel.phone_number_id', $ids($numbers))->orWhereIn('channel.waba_id', $ids($accounts)))
            ->orderBy('channel.id')->limit(20)->get(['channel.*'])->all();
    }

    public function verified(object $channel): void
    {
        DB::table('whatsapp_channels')->where('tenant_id', $channel->tenant_id)->where('app_id', $channel->app_id)
            ->where('status', '<>', 'disconnected')->update(['webhook_verified_at' => now(), 'updated_at' => now()]);
    }

    public function receive(object $channel, string $payload): void
    {
        $digest = hash('sha256', $payload);
        DB::table('whatsapp_webhook_receipts')->insertOrIgnore([
            'tenant_id' => $channel->tenant_id, 'channel_id' => $channel->id, 'digest' => $digest, 'payload' => $payload,
            'status' => 'pending', 'available_at' => now(), 'created_at' => now(),
        ]);
        $id = DB::table('whatsapp_webhook_receipts')->where('channel_id', $channel->id)->where('digest', $digest)->where('status', 'pending')->value('id');
        if ($id !== null) {
            $this->process((int) $id);
        }
    }

    /** Works through receipts that failed earlier. */
    public function retry(int $limit = 50): int
    {
        $ids = self::due()->orderBy('id')->limit($limit)->pluck('id');
        $ids->each(fn ($id) => $this->process((int) $id));

        return $ids->count();
    }

    /** Receipts that can be worked through now. */
    public static function due(): Builder
    {
        return DB::table('whatsapp_webhook_receipts')->where('status', 'pending')->where('available_at', '<=', now())
            ->whereIn('tenant_id', DB::table('tenants')->where('status', 'active')->select('id'));
    }

    private function process(int $id): void
    {
        $asks = ['media' => [], 'leads' => [], 'unlink' => [], 'elsewhere' => []];
        try {
            $tenantId = DB::transaction(function () use ($id, &$asks): ?int {
                $asks = ['media' => [], 'leads' => [], 'unlink' => [], 'elsewhere' => []];
                $receipt = DB::table('whatsapp_webhook_receipts')->where('id', $id)->lockForUpdate()->first();
                if ($receipt === null || $receipt->status !== 'pending' || DB::table('tenants')->where('id', $receipt->tenant_id)->value('status') !== 'active') {
                    return null;
                }
                $this->context->set((int) $receipt->tenant_id);
                $endpoint = $this->channels->rows()->where('channel.id', $receipt->channel_id)->first();
                $payload = json_decode((string) $receipt->payload, true);
                if ($endpoint !== null && is_array($payload)) {
                    foreach ($this->list($payload, 'entry') as $entry) {
                        foreach ($this->list($entry, 'changes') as $change) {
                            if (! isset($payload['handed_on'])) {
                                array_push($asks['elsewhere'], ...$this->elsewhere($endpoint, $entry, $change));
                            }
                            $value = is_array($change['value'] ?? null) ? $change['value'] : [];
                            $linked = $endpoint->type === LinkedNumbers::TYPE;
                            match (($linked ? 'link:' : '').($change['field'] ?? '')) {
                                'link:messages', 'link:message_echoes', 'messages' => $this->messages($endpoint, $value, $asks),
                                'link:device' => $asks['unlink'][] = $this->linked->changed($endpoint, $value),
                                'message_template_status_update' => $this->templates->statusFromMeta((string) ($entry['id'] ?? ''), $endpoint, $value),
                                'phone_number_quality_update' => $this->quality($endpoint, $value),
                                default => null,
                            };
                        }
                    }
                }
                DB::table('whatsapp_webhook_receipts')->where('id', $id)->update(['status' => 'done', 'payload' => null, 'error' => null]);

                return (int) $receipt->tenant_id;
            }, 3);
        } catch (Throwable $exception) {
            report($exception);
            $attempts = 1 + (int) DB::table('whatsapp_webhook_receipts')->where('id', $id)->value('attempts');
            DB::table('whatsapp_webhook_receipts')->where('id', $id)->update([
                'attempts' => $attempts, 'status' => $attempts >= self::MAX_ATTEMPTS ? 'failed' : 'pending',
                'available_at' => now()->addMinutes(min(60, 2 ** $attempts)), 'error' => Str::limit(class_basename($exception), 290),
            ]);

            return;
        } finally {
            $this->context->clear();
        }
        if ($tenantId === null) {
            return;
        }
        foreach ($asks['media'] as $messageId) {
            DownloadMedia::dispatch($tenantId, $messageId);
        }
        $this->linked->forget(array_values(array_filter($asks['unlink'])));
        // The lead has its own locks, so it is made after the messages are safely saved.
        foreach (array_unique($asks['leads']) as $conversationId) {
            $this->context->set($tenantId);
            try {
                $this->leads->addAutomatically($conversationId);
            } catch (Throwable $exception) {
                report($exception);
                AddChatLead::dispatch($tenantId, $conversationId)->delay(60);
            } finally {
                $this->context->clear();
            }
        }
        foreach ($asks['elsewhere'] as [$channel, $payload]) {
            $this->receive($channel, $payload);
        }
    }

    /**
     * One Meta app calls one address only, also when several companies use that app. What belongs to a number of another
     * company is handed on to it, and only when that company proved with the same app secret that the app is its own.
     *
     * @param  array<string, mixed>  $entry
     * @param  array<string, mixed>  $change
     * @return list<array{object, string}>
     */
    private function elsewhere(object $endpoint, array $entry, array $change): array
    {
        if ($endpoint->type === LinkedNumbers::TYPE) {
            return [];
        }
        $number = $this->words($change['value']['metadata']['phone_number_id'] ?? null, 64);
        [$column, $id] = $number !== '' ? ['phone_number_id', $number] : ['waba_id', $this->words($entry['id'] ?? null, 64)];
        if ($id === '') {
            return [];
        }
        $secrets = $this->channels->appSecrets($endpoint);

        return DB::table('whatsapp_channels as channel')->join('tenants', 'tenants.id', '=', 'channel.tenant_id')->whereIn('tenants.status', self::KEEPS_FOR)
            ->where('channel.tenant_id', '<>', $endpoint->tenant_id)->where('channel.app_id', $endpoint->app_id)->where('channel.'.$column, $id)
            ->where('channel.type', $endpoint->type)->where('channel.status', '<>', 'disconnected')->orderBy('channel.id')->limit(20)->get(['channel.*'])
            ->unique('tenant_id')->filter(fn (object $channel): bool => array_intersect($secrets, $this->channels->appSecrets($channel)) !== [])
            ->map(static fn (object $channel): array => [$channel, json_encode(
                ['object' => 'whatsapp_business_account', 'handed_on' => true, 'entry' => [['id' => $entry['id'] ?? null, 'changes' => [$change]]]], JSON_THROW_ON_ERROR)])
            ->values()->all();
    }

    /**
     * @param  array<string, mixed>  $value
     * @param  array{media: list<int>, leads: list<int>, unlink: list<string|null>}  $asks
     */
    private function messages(object $endpoint, array $value, array &$asks): void
    {
        // One Meta app has one address for all its numbers, so the number inside decides where the message belongs.
        $channel = $this->channels->rows()->where('channel.phone_number_id', (string) ($value['metadata']['phone_number_id'] ?? ''))
            ->where('channel.app_id', $endpoint->app_id)->where('channel.status', '<>', 'disconnected')->lockForUpdate()->first();
        if ($channel === null) {
            return;
        }
        foreach ($this->list($value, 'messages') as $message) {
            $this->incoming($channel, $message, $this->list($value, 'contacts'), $asks);
        }
        foreach ($this->list($value, 'statuses') as $status) {
            $this->status($channel, $status);
        }
        foreach ($channel->type === LinkedNumbers::TYPE ? $this->list($value, 'message_echoes') : [] as $message) {
            $this->typedOnPhone($channel, $message, $asks);
        }
    }

    /**
     * A reply written on the phone itself. The team sees it, and the chat counts as read.
     *
     * @param  array<string, mixed>  $message
     * @param  array{media: list<int>, leads: list<int>, unlink: list<string|null>}  $asks
     */
    private function typedOnPhone(object $channel, array $message, array &$asks): void
    {
        $wamid = $this->words($message['id'] ?? null, 191);
        $phone = WhatsAppModule::phone('+'.preg_replace('/\D+/', '', $this->words($message['to'] ?? null, 32)));
        $userId = $this->words($message['to_user_id'] ?? null, 160) ?: null;
        if ($wamid === '' || ($phone === null && $userId === null) || DB::table('whatsapp_messages')->where('tenant_id', $channel->tenant_id)->where('wamid', $wamid)->exists()) {
            return;
        }
        $conversation = $this->conversation($channel, $phone, $userId, []);
        $fields = $this->content($message);
        $row = $this->messenger->add($conversation, ['direction' => 'out', 'status' => 'sent', 'wamid' => $wamid, 'sent_at' => $this->time($message['timestamp'] ?? null)] + $fields);
        $this->messenger->touch((int) $conversation->id, ['unread' => 0]);
        DB::table('whatsapp_channels')->where('id', $channel->id)->update(['last_activity_at' => now()]);
        if (($fields['media_state'] ?? null) === 'pending') {
            $asks['media'][] = (int) $row->id;
        }
    }

    /**
     * @param  array<string, mixed>  $message
     * @param  list<array<string, mixed>>  $people
     * @param  array{media: list<int>, leads: list<int>, unlink: list<string|null>}  $asks
     */
    private function incoming(object $channel, array $message, array $people, array &$asks): void
    {
        $wamid = $this->words($message['id'] ?? null, 191);
        if ($wamid === '' || DB::table('whatsapp_messages')->where('tenant_id', $channel->tenant_id)->where('wamid', $wamid)->exists()) {
            return;
        }
        $phone = WhatsAppModule::phone('+'.preg_replace('/\D+/', '', $this->words($message['from'] ?? null, 32)));
        $userId = $this->words($message['from_user_id'] ?? null, 160) ?: null;
        if ($phone === null && $userId === null) {
            return;
        }
        $person = collect($people)->first(fn (array $one): bool => ($phone !== null && preg_replace('/\D+/', '', (string) ($one['wa_id'] ?? '')) === $phone)
            || ($userId !== null && ($one['user_id'] ?? null) === $userId)) ?? [];
        $answered = $this->words($message['context']['id'] ?? null, 191);
        // Somebody who hides their number is known by the message of ours they answer.
        $asked = $phone === null && $answered !== '' ? $this->askedIn($channel, $answered) : null;
        $conversation = $this->conversation($channel, $phone, $userId, $person, $asked);
        $at = $this->time($message['timestamp'] ?? null);
        $fields = $this->content($message);
        $row = $this->messenger->add($conversation, ['direction' => 'in', 'wamid' => $wamid, 'sent_at' => $at] + $fields);
        $this->messenger->touch((int) $conversation->id, [
            'unread' => DB::raw('unread + 1'),
            'window_ends_at' => DB::raw('GREATEST(COALESCE(window_ends_at, \'2000-01-01 00:00:00\'), '.DB::getPdo()->quote($at->copy()->addDay()->toDateTimeString()).')'),
        ]);
        DB::table('whatsapp_channels')->where('id', $channel->id)->update(['last_received_at' => now(), 'last_activity_at' => now()]);
        if (($fields['media_state'] ?? null) === 'pending') {
            $asks['media'][] = (int) $row->id;
        }
        $this->reply($conversation, $answered, $at);
        if ($conversation->assignee_id === null) {
            ChatOwner::followChat((int) $channel->tenant_id, (int) $conversation->id);
        }
        $word = Str::lower(trim((string) ($fields['body'] ?? ''), " \t\n\r.!"));
        $stop = in_array($word, self::STOP, true);
        if ($stop || in_array($word, self::START, true)) {
            // Also the contact our message went to, when the hidden number has an entry of its own.
            foreach (array_unique([(int) $conversation->contact_id, (int) ($asked->contact_id ?? $conversation->contact_id)]) as $contactId) {
                $this->messenger->optOut($contactId, $stop);
            }
        }
        if ($this->channels->makesLeads($channel)) {
            $asks['leads'][] = (int) $conversation->id;
        }
    }

    /** The chat of this number in which we sent the message somebody answers. */
    private function askedIn(object $channel, string $wamid): ?object
    {
        return DB::table('whatsapp_messages as message')->join('whatsapp_conversations as conversation', 'conversation.id', '=', 'message.conversation_id')
            ->where('message.tenant_id', $channel->tenant_id)->where('message.wamid', $wamid)->where('message.direction', 'out')
            ->where('conversation.channel_id', $channel->id)->first(['conversation.*']);
    }

    /** @param  array<string, mixed>  $person */
    private function conversation(object $channel, ?string $phone, ?string $userId, array $person, ?object $asked = null): object
    {
        $tenantId = (int) $channel->tenant_id;
        $name = $this->words($person['profile']['name'] ?? null, 116);
        $username = $this->words($person['profile']['username'] ?? null, 116) ?: null;
        $conversations = DB::table('whatsapp_conversations')->where('tenant_id', $tenantId);
        $known = $userId === null ? null : (clone $conversations)->where('channel_id', $channel->id)->where('wa_user_id', $userId)->first();
        if ($known === null && $asked !== null && in_array($asked->wa_user_id, [null, $userId], true)) {
            $known = $asked;
        }
        // Another number of the same business may know this person already.
        $contactId = $known->contact_id ?? ($userId === null ? null : (clone $conversations)->where('wa_user_id', $userId)->value('contact_id'));
        $contact = $contactId === null ? null : DB::table('whatsapp_contacts')->where('tenant_id', $tenantId)->where('id', $contactId)->first();
        if ($contact === null) {
            if ($phone !== null) {
                $contact = $this->messenger->contactByPhone($phone, $name);
            } else {
                $id = DB::table('whatsapp_contacts')->insertGetId(['public_id' => (string) Str::ulid(), 'tenant_id' => $tenantId, 'username' => $username,
                    'name' => $name ?: ($username !== null ? '@'.$username : 'WhatsApp contact'), 'created_at' => now(), 'updated_at' => now()]);
                $contact = DB::table('whatsapp_contacts')->where('id', $id)->first();
            }
        }
        $changes = array_filter([
            'username' => $username !== $contact->username ? $username : null,
            // A number becomes a name once the person has written.
            'name' => $name !== '' && preg_match('/\A[+@]|\AWhatsApp contact\z/', $contact->name) === 1 ? $name : null,
            'phone' => $phone !== null && $contact->phone === null
                && ! DB::table('whatsapp_contacts')->where('tenant_id', $tenantId)->where('phone', $phone)->exists() ? $phone : null,
        ], static fn (?string $new): bool => $new !== null);
        if ($changes !== []) {
            DB::table('whatsapp_contacts')->where('id', $contact->id)->update($changes + ['updated_at' => now()]);
        }
        $conversation = $known ?? $this->messenger->conversation($channel, $contact, $userId);
        if ($userId !== null && $conversation->wa_user_id === null) {
            DB::table('whatsapp_conversations')->where('id', $conversation->id)->update(['wa_user_id' => $userId]);
        }

        return $conversation;
    }

    /**
     * @param  array<string, mixed>  $message
     * @return array<string, mixed>
     */
    private function content(array $message): array
    {
        $type = $this->words($message['type'] ?? null, 32);
        $part = is_array($message[$type] ?? null) ? $message[$type] : [];
        $media = ['image' => 'image', 'sticker' => 'image', 'video' => 'video', 'audio' => 'voice', 'document' => 'document'][$type] ?? null;
        if ($media !== null) {
            return ['type' => $media, 'body' => $this->words($part['caption'] ?? null, 4096) ?: null, 'media_state' => 'pending',
                'media_id' => $this->words($part['id'] ?? null, 80), 'media_mime' => $this->words($part['mime_type'] ?? null, 100) ?: null,
                'media_name' => $this->words($part['filename'] ?? null, 150) ?: null];
        }

        return match ($type) {
            'text' => ['type' => 'text', 'body' => $this->words($part['body'] ?? null, 4096)],
            'button' => ['type' => 'text', 'body' => $this->words($part['text'] ?? null, 4096)],
            'interactive' => ['type' => 'text', 'body' => $this->words($part['button_reply']['title'] ?? $part['list_reply']['title'] ?? 'Form answered', 4096)],
            'reaction' => ['type' => 'text', 'body' => ($emoji = $this->words($part['emoji'] ?? null, 32)) !== '' ? 'Reacted '.$emoji : 'Removed a reaction'],
            'location' => ['type' => 'location', 'body' => $this->words($part['address'] ?? null, 300) ?: null,
                'media_name' => $this->words($part['name'] ?? null, 150) ?: 'Shared location',
                'payload' => json_encode(['latitude' => (float) ($part['latitude'] ?? 0), 'longitude' => (float) ($part['longitude'] ?? 0)], JSON_THROW_ON_ERROR)],
            'contacts' => ['type' => 'text', 'body' => 'Shared a contact: '.collect($this->list($message, 'contacts'))
                ->map(fn (array $card): string => trim($this->words($card['name']['formatted_name'] ?? null, 100).' '.$this->words($card['phones'][0]['phone'] ?? null, 32)))->implode(', ')],
            default => ['type' => 'text', 'body' => 'This message type cannot be shown here. Open it in WhatsApp on a phone.'],
        };
    }

    /** @param  array<string, mixed>  $status */
    private function status(object $channel, array $status): void
    {
        $messages = DB::table('whatsapp_messages')->where('tenant_id', $channel->tenant_id)->where('direction', 'out');
        $wamid = $this->words($status['id'] ?? null, 191);
        $ours = $this->words($status['biz_opaque_callback_data'] ?? null, 26);
        $message = (clone $messages)->where('wamid', $wamid)->first() ?? ($ours !== '' ? (clone $messages)->where('public_id', $ours)->first() : null);
        if ($wamid === '' || $message === null) {
            return;
        }
        $error = $this->list($status, 'errors')[0] ?? [];
        $code = (int) ($error['code'] ?? 0);
        $reason = $error === [] ? null : (GraphFailure::explain($code) ?? ($channel->type === LinkedNumbers::TYPE ? '' : 'Meta says: ').$this->words($error['error_data']['details'] ?? $error['title'] ?? 'Not delivered', 200));
        if ($message->wamid === null) {
            DB::table('whatsapp_messages')->where('id', $message->id)->update(['wamid' => $wamid]);
        }
        $this->messenger->report($message, $this->words($status['status'] ?? null, 12), $this->time($status['timestamp'] ?? null), $reason);
        $conversation = DB::table('whatsapp_conversations')->where('id', $message->conversation_id)->first(['id', 'contact_id', 'wa_user_id']);
        $userId = $this->words($status['recipient_user_id'] ?? null, 160);
        if ($userId !== '' && $conversation->wa_user_id === null
            && ! DB::table('whatsapp_conversations')->where('channel_id', $channel->id)->where('wa_user_id', $userId)->exists()) {
            DB::table('whatsapp_conversations')->where('id', $conversation->id)->update(['wa_user_id' => $userId]);
        }
        if ($code === 131050) {
            $this->messenger->optOut((int) $conversation->contact_id);
        }
    }

    /** Counts a reply for the campaign message it answers, or for the newest one of the last three days. */
    private function reply(object $conversation, string $answered, Carbon $at): void
    {
        $recipients = DB::table('whatsapp_campaign_recipients as recipient')->join('whatsapp_messages as message', 'message.id', '=', 'recipient.message_id')
            ->where('recipient.tenant_id', $conversation->tenant_id)->where('recipient.conversation_id', $conversation->id)
            ->whereIn('recipient.status', ['sent', 'delivered', 'read']);
        $id = ($answered !== '' ? (clone $recipients)->where('message.wamid', $answered)->value('recipient.id') : null)
            ?? $recipients->where('recipient.sent_at', '>=', $at->copy()->subDays(3))->orderByDesc('recipient.id')->value('recipient.id');
        if ($id !== null) {
            DB::table('whatsapp_campaign_recipients')->where('id', $id)->update(['status' => 'replied', 'replied_at' => $at, 'updated_at' => now(),
                'delivered_at' => DB::raw('COALESCE(delivered_at, '.DB::getPdo()->quote($at->toDateTimeString()).')')]);
        }
    }

    /** @param  array<string, mixed>  $value */
    private function quality(object $endpoint, array $value): void
    {
        $phone = WhatsAppModule::display((string) preg_replace('/\D+/', '', $this->words($value['display_phone_number'] ?? null, 32)));
        $limit = Channels::limit($value['current_limit'] ?? $value['max_daily_conversations_per_business'] ?? null);
        if ($phone !== null && $limit !== null) {
            $this->channels->rows()->where('channel.app_id', $endpoint->app_id)->where('channel.phone', $phone)->update(['daily_limit' => $limit, 'updated_at' => now()]);
        }
    }

    private function time(mixed $timestamp): Carbon
    {
        $at = is_numeric($timestamp) ? Carbon::createFromTimestampUTC((int) $timestamp) : now();

        // A wrong clock must neither open the reply window for years nor put a message in the future.
        return $at->isFuture() || $at->lt(now()->subDays(30)) ? now() : $at;
    }

    private function words(mixed $value, int $limit): string
    {
        return is_scalar($value) ? mb_substr(mb_scrub(trim((string) $value)), 0, $limit) : '';
    }

    /**
     * @param  array<string, mixed>  $from
     * @return list<array<string, mixed>>
     */
    private function list(array $from, string $key): array
    {
        return array_values(array_filter(is_array($from[$key] ?? null) ? $from[$key] : [], is_array(...)));
    }
}
