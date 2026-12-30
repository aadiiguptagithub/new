<?php

namespace App\Domain\WhatsApp;

use App\Domain\Crm\LeadDirectory;
use App\Domain\Entitlements\PlanConflict;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** The WhatsApp chat of one lead, for the lead page: found by the lead itself or by its phone numbers. */
class LeadChat
{
    public function __construct(private TenantContext $context, private ChatAccess $access, private Messenger $messenger, private Inbox $inbox, private Templates $templates, private LeadDirectory $leads) {}

    /** The newest chat with this lead that the member reaches. */
    public function find(object $lead, Viewer $viewer): ?object
    {
        $phones = $this->phones($lead);

        $chats = DB::table('whatsapp_conversations as conversation')
            ->join('whatsapp_contacts as contact', 'contact.id', '=', 'conversation.contact_id')
            ->where('conversation.tenant_id', $this->context->id());

        return $this->access->limit($chats, $viewer)
            ->where(fn (Builder $match) => $match->where('contact.lead_id', $lead->id)
                ->when($phones !== [], fn (Builder $phone) => $phone->orWhereIn('contact.phone', $phones)))
            ->orderByDesc('conversation.last_message_at')->orderByDesc('conversation.id')
            ->first(['conversation.public_id', 'conversation.unread']);
    }

    /**
     * What the lead page needs: how many messages are unread for its tab, and on that tab the whole chat screen.
     *
     * @return array<string, mixed>
     */
    public function forPage(object $lead, Viewer $viewer, bool $open): array
    {
        $chat = $this->find($lead, $viewer);
        $data = ['unread' => (int) ($chat->unread ?? 0)];
        if (! $open) {
            return $data;
        }
        $channels = $this->access->numbers($viewer)->orderByDesc('channel.is_default')->orderBy('channel.id')->get();
        $plans = WhatsAppModule::plans($this->context->id());

        return $data + [
            'solo' => ['chat' => $chat?->public_id, 'lead' => $lead->public_id],
            'phone' => WhatsAppModule::display($this->phones($lead)[0] ?? null),
            'plans' => $plans, 'inPlan' => in_array(true, $plans, true),
            'channels' => $channels->map(static fn (object $row): array => Channels::badge($row) + ['waba_id' => $row->waba_id])->values()->all(),
            'connected' => $channels->contains('status', 'connected'),
            'staff' => $this->inbox->staff($viewer)->map(static fn (object $person): array => ['public_id' => $person->public_id, 'name' => $person->name])->all(),
            'stages' => $this->leads->statuses()->get()->map(static fn (object $stage): array => ['public_id' => $stage->public_id, 'name' => $stage->name])->all(),
            'templates' => $this->templates->sendable(array_values($channels->pluck('waba_id')->map(strval(...))->unique()->all())),
        ];
    }

    /** Opens the chat with this lead. Nothing is sent: on the official API the first message is an approved template. */
    public function start(object $lead, Viewer $viewer): string
    {
        $chat = $this->find($lead, $viewer);
        if ($chat !== null) {
            return $chat->public_id;
        }
        $phone = $this->phones($lead)[0] ?? throw new PlanConflict('Add a phone or WhatsApp number to this lead first.');
        $channel = $this->access->numbers($viewer)->where('channel.status', 'connected')
            ->orderByDesc('channel.is_default')->orderBy('channel.id')->first()
            ?? throw new PlanConflict($viewer->worker === null ? 'No connected WhatsApp number is shared with you.' : 'No WhatsApp number of the company is connected.');
        WhatsAppModule::requirePlan($this->context->id(), $channel->type);
        $contact = $this->messenger->contactByPhone($phone, $lead->name);
        if ($contact->lead_id === null) {
            DB::table('whatsapp_contacts')->where('tenant_id', $this->context->id())->where('id', $contact->id)
                ->update(['lead_id' => $lead->id, 'lead_state' => 'lead', 'updated_at' => now()]);
        }

        return $this->messenger->conversation($channel, $contact)->public_id;
    }

    /** @return list<string> the WhatsApp number of the lead first, then its phone number */
    public function phones(object $lead): array
    {
        $intake = json_decode((string) ($lead->intake ?? ''), true);
        $typed = [is_array($intake) && is_string($intake['whatsapp'] ?? null) ? $intake['whatsapp'] : null, $lead->phone];

        return array_values(array_unique(array_filter(array_map(WhatsAppModule::phone(...), $typed))));
    }
}
