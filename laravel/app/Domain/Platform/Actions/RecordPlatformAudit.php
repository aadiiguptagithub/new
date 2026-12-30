<?php

namespace App\Domain\Platform\Actions;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class RecordPlatformAudit
{
    /** Pass only explicit non-sensitive state transitions or changed field names. */
    public function handle(?int $actor, string $action, string $subject, ?int $tenant = null, array $changes = []): void
    {
        DB::table('platform_audit_events')->insert([
            'public_id' => (string) Str::ulid(),
            'actor_id' => $actor,
            'tenant_id' => $tenant,
            'action' => $action,
            'subject' => $subject,
            'changes' => json_encode($changes, JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ]);
    }
}
