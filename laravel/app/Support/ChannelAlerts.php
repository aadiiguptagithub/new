<?php

namespace App\Support;

use App\Domain\Identity\Permission;
use App\Domain\Integrations\IntegrationCatalog;
use App\Domain\WhatsApp\ChatAccess;
use App\Domain\WhatsApp\LinkedNumbers;
use App\Domain\WhatsApp\Viewer;
use App\Domain\WhatsApp\WhatsAppModule;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Bell events of the ways customers reach the studio:
 *
 *  - whoever may read a WhatsApp number: a customer wrote and nobody has opened the chat yet;
 *  - the BOQ team and site visitors: a client answered a message of theirs, as long as nobody wrote back;
 *  - whoever wrote it: a WhatsApp message that did not arrive;
 *  - whoever runs the workspace: a WhatsApp number stopped working, an ad lead came without phone and email.
 *
 * Everything is read from what is saved anyway, so an event is gone as soon as the chat is read or the number works again.
 */
final class ChannelAlerts
{
    /** How many chats and failed messages are listed one by one. */
    private const LISTED = 3;

    /** An event rings only this long after it happened, so an old one never rings late. */
    private const ALERT_MINUTES = 120;

    public function __construct(private readonly ChatAccess $access) {}

    /** @return list<array<string, mixed>> newest first within each kind */
    public function for(object $membership, int $userId): array
    {
        $tenantId = (int) $membership->tenant_id;
        $manages = Permission::ManageCompany->allowedForMembership($membership);
        $viewer = WhatsAppModule::enabled() ? $this->access->viewer($membership, $userId) : null;

        $items = [
            ...($viewer !== null ? $this->waitingChats($tenantId, $viewer) : []),
            ...($viewer !== null ? $this->failedMessages($tenantId, $userId) : []),
            ...($manages && WhatsAppModule::enabled() ? $this->stoppedNumbers($tenantId) : []),
            ...($manages ? $this->leadsWithoutContact($tenantId) : []),
        ];

        return array_map(static function (array $item): array {
            $at = CarbonImmutable::parse($item['at'], 'UTC');
            unset($item['at']);

            return $item + ['alert' => $at->greaterThan(now()->subMinutes(self::ALERT_MINUTES)), 'time' => DisplayTime::format($at, 'd M, g:i a')];
        }, $items);
    }

    /**
     * Chats with a message nobody has opened. A chat somebody has taken rings only for that person. For the BOQ team and site
     * visitors: chats they wrote in, where the last word is the client's.
     */
    private function waitingChats(int $tenantId, Viewer $viewer): array
    {
        $worker = $viewer->worker !== null;
        $rows = DB::table('whatsapp_conversations as chat')
            ->join('whatsapp_contacts as contact', 'contact.id', '=', 'chat.contact_id')
            ->join('whatsapp_messages as last', 'last.id', '=', 'chat.last_message_id')
            ->where('chat.tenant_id', $tenantId)->where('chat.last_message_at', '>', now()->subDays(WorkflowAlerts::EVENT_DAYS))
            ->when($worker, fn (Builder $chats) => $chats->where('last.direction', 'in')
                ->whereExists(fn (Builder $own) => $own->selectRaw('1')->from('whatsapp_messages as own')
                    ->whereColumn('own.conversation_id', 'chat.id')->where('own.author_id', $viewer->userId)->where('own.direction', 'out')))
            ->unless($worker, fn (Builder $chats) => $chats->where('chat.unread', '>', 0)
                ->where(fn (Builder $mine) => $mine->whereNull('chat.assignee_id')->orWhere('chat.assignee_id', $viewer->membershipId)));
        $rows = $this->access->limit($rows, $viewer, 'chat')
            ->orderByDesc('chat.last_message_at')->orderByDesc('chat.id')->limit(self::LISTED + 1)
            ->get(['chat.public_id', 'chat.unread', 'chat.last_message_id', 'chat.last_message_at', 'contact.name', 'last.type'])
            ->map(static fn (object $chat): array => [
                'key' => 'wa-chat:'.$chat->public_id.':'.$chat->last_message_id,
                'at' => (string) $chat->last_message_at,
                'icon' => 'message',
                'tag' => 'WhatsApp',
                'title' => Str::limit($chat->name, 60).($worker ? ' answered you on WhatsApp' : ' wrote on WhatsApp'),
                'meta' => $worker ? 'Open the chat to write back' : ((int) $chat->unread === 1 ? '1 message waits for an answer' : $chat->unread.' messages wait for an answer'),
                'href' => route('workspace.whatsapp.chats', ['chat' => $chat->public_id]),
            ])->all();
        if (count($rows) > self::LISTED) {
            $rows[self::LISTED] = ($worker ? ['title' => 'More answers on WhatsApp', 'meta' => 'Open the chats', 'href' => route('workspace.whatsapp.chats')]
                : ['title' => 'More unread WhatsApp chats', 'meta' => 'Open the unread chats', 'href' => route('workspace.whatsapp.chats', ['filter' => 'unread'])]) + $rows[self::LISTED];
        }

        return $rows;
    }

    /** Messages this person sent that WhatsApp did not deliver. A campaign has its own report. */
    private function failedMessages(int $tenantId, int $userId): array
    {
        return DB::table('whatsapp_messages as message')
            ->join('whatsapp_conversations as chat', 'chat.id', '=', 'message.conversation_id')
            ->join('whatsapp_contacts as contact', 'contact.id', '=', 'chat.contact_id')
            ->where('message.tenant_id', $tenantId)->where('message.sent_at', '>', now()->subDays(2))
            ->where('message.direction', 'out')->where('message.status', 'failed')->where('message.author_id', $userId)->whereNull('message.campaign_id')
            ->orderByDesc('message.id')->limit(self::LISTED)
            ->get(['message.public_id', 'message.error', 'message.updated_at', 'chat.public_id as chat_id', 'contact.name'])
            ->map(static fn (object $message): array => [
                'key' => 'wa-failed:'.$message->public_id,
                'at' => (string) $message->updated_at,
                'icon' => 'message',
                'tag' => 'WhatsApp not sent',
                'title' => 'Your message to '.Str::limit($message->name, 50).' was not sent',
                'meta' => Str::limit((string) $message->error, 120) ?: 'Open the chat to send it again',
                'href' => route('workspace.whatsapp.chats', ['chat' => $message->chat_id]),
            ])->all();
    }

    private function stoppedNumbers(int $tenantId): array
    {
        return self::stoppedQuery()->where('tenant_id', $tenantId)->orderBy('id')->limit(self::LISTED)
            ->get(['public_id', 'name', 'type', 'last_error', 'updated_at'])
            ->map(static fn (object $number): array => [
                'key' => 'wa-number:'.$number->public_id.':'.strtotime((string) $number->updated_at),
                'at' => (string) $number->updated_at,
                'urgent' => true,
                'icon' => 'plug',
                'tag' => 'WhatsApp number',
                'title' => 'WhatsApp number '.$number->name.' stopped',
                'meta' => Str::limit((string) $number->last_error, 140) ?: ($number->type === LinkedNumbers::TYPE ? 'Scan the QR code again' : 'Connect it again'),
                'href' => route('workspace.whatsapp.connections'),
            ])->all();
    }

    /** Numbers that need a person. */
    public static function stoppedQuery(): Builder
    {
        return DB::table('whatsapp_channels')->where('status', 'attention');
    }

    /** People who filled in an ad form without a phone number or email: no lead can be made of them, but their answers are kept. */
    private function leadsWithoutContact(int $tenantId): array
    {
        return DB::table('integration_webhook_receipts')->where('tenant_id', $tenantId)->where('status', 'failed')->whereNull('lead_id')->where('is_test', false)
            ->where('received_at', '>', now()->subDays(WorkflowAlerts::EVENT_DAYS))
            ->orderByDesc('id')->limit(self::LISTED)->get(['public_id', 'provider', 'received_at'])
            ->map(static fn (object $receipt): array => [
                'key' => 'no-contact:'.$receipt->public_id,
                'at' => (string) $receipt->received_at,
                'icon' => 'plug',
                'tag' => 'Lead without contact',
                'title' => (IntegrationCatalog::find((string) $receipt->provider)['name'] ?? 'A form').': a lead without phone and email',
                'meta' => 'It is not in your lead list. Read the answers in the delivery log and ask for the phone number in the form.',
                'href' => route('workspace.integrations.index', ['tab' => 'deliveries', 'delivery_status' => 'failed']),
            ])->all();
    }
}
