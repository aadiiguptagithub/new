<?php

namespace App\Domain\WhatsApp;

use App\Domain\Platform\Actions\SaasEmails;
use App\Support\ChannelAlerts;

/** Tells the owner of a studio by email that a WhatsApp number no longer works, because nobody may have the app open. */
final class StoppedNumbers
{
    /** A short break mends itself. */
    private const AFTER_MINUTES = 30;

    /** @return int how many numbers an email was lined up for */
    public static function tellOwners(): int
    {
        if (! WhatsAppModule::enabled()) {
            return 0;
        }
        $rows = ChannelAlerts::stoppedQuery()
            ->whereBetween('updated_at', [now()->subDay(), now()->subMinutes(self::AFTER_MINUTES)])
            ->whereExists(fn ($tenant) => $tenant->selectRaw('1')->from('tenants')->whereColumn('tenants.id', 'whatsapp_channels.tenant_id')->where('tenants.status', 'active'))
            ->orderBy('id')->limit(500)->get(['tenant_id', 'public_id', 'name', 'last_error', 'updated_at']);
        foreach ($rows as $number) {
            // The day is part of the key: a number that keeps breaking sends one email a day, not one each time.
            app(SaasEmails::class)->enqueue((int) $number->tenant_id, 'whatsapp-stopped', 'whatsapp-stopped:'.$number->public_id.':'.substr((string) $number->updated_at, 0, 10), [
                'number' => $number->name,
                'reason' => $number->last_error ?: 'The connection to WhatsApp ended.',
            ]);
        }

        return $rows->count();
    }
}
