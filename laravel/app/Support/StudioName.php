<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/** The name a studio shows its own clients: the brand name of its settings, otherwise the company name. */
final class StudioName
{
    public static function of(int $tenantId): string
    {
        $row = DB::table('tenants as tenant')
            ->leftJoin('workspace_settings as settings', 'settings.tenant_id', '=', 'tenant.id')
            ->where('tenant.id', $tenantId)->first(['tenant.name', 'settings.preferences']);
        $brand = json_decode((string) ($row->preferences ?? ''), true)['brand_name'] ?? null;

        return is_string($brand) && trim($brand) !== '' ? trim($brand) : (string) ($row->name ?? '');
    }
}
