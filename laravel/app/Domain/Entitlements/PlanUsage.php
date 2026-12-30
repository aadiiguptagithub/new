<?php

namespace App\Domain\Entitlements;

use App\Domain\Boq\BoqAccess;
use Illuminate\Support\Facades\DB;

/** What a company already uses, counted the way the plan limits count it. */
final class PlanUsage
{
    /** @return array{seats: int, projects: int, storage: int, boqs: int, quotations: int, forms: int, qr: int, official: int} */
    public static function of(int $tenantId): array
    {
        $used = DB::table('entitlement_usage')->where('tenant_id', $tenantId)->pluck('used', 'resource');
        // A QR number nobody has scanned yet uses no place of the plan.
        $numbers = DB::table('whatsapp_channels')->where('tenant_id', $tenantId)->where('status', '<>', 'disconnected')
            ->whereNot(fn ($waiting) => $waiting->where('type', 'qr')->where('status', 'connecting')->whereNull('phone'))
            ->groupBy('type')->selectRaw('type, COUNT(*) total')->pluck('total', 'type');

        return [
            'seats' => max((int) ($used['seats'] ?? 0), DB::table('memberships')->where('tenant_id', $tenantId)->where('status', 'active')->count()),
            'projects' => (int) ($used['projects'] ?? 0),
            'storage' => (int) ($used['storage'] ?? 0),
            'boqs' => BoqAccess::boqsUsed($tenantId),
            'quotations' => BoqAccess::quotationsUsed($tenantId),
            'forms' => DB::table('lead_forms')->where('tenant_id', $tenantId)->where('kind', 'lead')->whereNull('archived_at')->count(),
            'qr' => (int) ($numbers['qr'] ?? 0),
            'official' => (int) ($numbers['official'] ?? 0),
        ];
    }

    /**
     * What is used beyond this plan, in words, or null when the plan is big enough.
     *
     * @param  array<string, int|string|null>  $used
     */
    public static function beyond(array $used, object $version): ?string
    {
        $count = static fn (string $key): int => (int) ($used[$key] ?? 0);
        $limit = static fn (string $column): int => (int) ($version->{$column} ?? 0);
        $size = static fn (int $bytes): string => $bytes >= 1_073_741_824 ? round($bytes / 1_073_741_824, 1).' GB' : ceil($bytes / 1_048_576).' MB';
        // For these a limit of 0 means "no limit".
        $over = static fn (string $key, string $column): bool => $limit($column) > 0 && $count($key) > $limit($column);
        $parts = array_filter([
            $count('seats') > $limit('seat_limit') ? 'the team has '.$count('seats').' people and this plan allows '.$limit('seat_limit') : null,
            $count('projects') > $limit('project_limit') ? 'there are '.$count('projects').' confirmed projects and this plan allows '.$limit('project_limit') : null,
            $count('storage') > $limit('storage_limit_bytes') ? 'the files take '.$size($count('storage')).' and this plan allows '.$size($limit('storage_limit_bytes')) : null,
            $over('boqs', 'boq_limit') ? 'there are '.$count('boqs').' BOQs and this plan allows '.$limit('boq_limit') : null,
            $over('quotations', 'quotation_limit') ? 'there are '.$count('quotations').' quotations and this plan allows '.$limit('quotation_limit') : null,
            $over('forms', 'widget_limit') ? 'there are '.$count('forms').' lead forms and this plan allows '.$limit('widget_limit') : null,
            // A plan without that kind of WhatsApp only stops it, so its number limit matters only when it is included.
            ($version->personal_whatsapp ?? false) && $over('qr', 'whatsapp_qr_limit')
                ? 'there are '.$count('qr').' personal WhatsApp numbers and this plan allows '.$limit('whatsapp_qr_limit') : null,
            ($version->whatsapp_business_api ?? false) && $over('official', 'whatsapp_api_limit')
                ? 'there are '.$count('official').' WhatsApp API numbers and this plan allows '.$limit('whatsapp_api_limit') : null,
        ]);

        return $parts === [] ? null : implode(', ', $parts);
    }
}
