<?php

namespace App\Domain\WhatsApp;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/** A chat that belongs to nobody goes to whoever handles the lead, as long as that person may use the number of the chat. */
final class ChatOwner
{
    /** @param  int|null  $previous  who handled the lead until now: their chats with this client move on with the lead */
    public static function followLead(int $tenantId, int $leadId, ?int $previous = null): void
    {
        self::give(DB::table('whatsapp_conversations as conversation')->where('conversation.tenant_id', $tenantId)->where('contact.lead_id', $leadId)
            ->where(fn (Builder $free) => $free->whereNull('conversation.assignee_id')
                ->when($previous !== null, fn (Builder $theirs) => $theirs->orWhere('conversation.assignee_id', $previous))));
    }

    public static function followChat(int $tenantId, int $conversationId): void
    {
        self::give(DB::table('whatsapp_conversations as conversation')->where('conversation.tenant_id', $tenantId)
            ->where('conversation.id', $conversationId)->whereNull('conversation.assignee_id'));
    }

    private static function give(Builder $chats): void
    {
        $chats->join('whatsapp_contacts as contact', fn ($join) => $join->on('contact.id', '=', 'conversation.contact_id')->on('contact.tenant_id', '=', 'conversation.tenant_id'))
            ->join('leads as lead', fn ($join) => $join->on('lead.id', '=', 'contact.lead_id')->on('lead.tenant_id', '=', 'contact.tenant_id'))
            ->join('whatsapp_channel_members as access', fn ($join) => $join->on('access.channel_id', '=', 'conversation.channel_id')
                ->on('access.membership_id', '=', 'lead.assignee_id')->on('access.tenant_id', '=', 'conversation.tenant_id'))
            ->update(['conversation.assignee_id' => DB::raw('lead.assignee_id'), 'conversation.version' => DB::raw('conversation.version + 1'), 'conversation.updated_at' => now()]);
    }
}
