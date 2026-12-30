<?php

namespace App\Domain\Ai;

use App\Domain\Crm\WorkspaceSettings;
use Illuminate\Support\Facades\DB;

/**
 * What the studio itself decides about its data and the AI.
 *
 * May names, phone numbers and emails of its clients go to the AI service? Off until somebody with the right for the
 * company settings switches it on. While it is off, AiPrivacy puts stand-ins in their place.
 *
 * May the assistant look up the studio's own records for a question (see AiKnowledge)? On until it is switched off.
 */
final class AiClientData
{
    private const SHARED = 'ai_client_data';

    private const LOOKS_UP = 'ai_record_search';

    public function __construct(private WorkspaceSettings $settings) {}

    public function shared(int $tenantId): bool
    {
        return $this->saved($tenantId, self::SHARED) === true;
    }

    public function looksUp(int $tenantId): bool
    {
        return $this->saved($tenantId, self::LOOKS_UP) !== false;
    }

    /** @return bool whether the switch changed */
    public function set(int $tenantId, bool $on, int $actorId): bool
    {
        return $this->shared($tenantId) !== $on && $this->save($tenantId, self::SHARED, $on, $actorId);
    }

    /** @return bool whether the switch changed */
    public function setLooksUp(int $tenantId, bool $on, int $actorId): bool
    {
        return $this->looksUp($tenantId) !== $on && $this->save($tenantId, self::LOOKS_UP, $on, $actorId);
    }

    private function saved(int $tenantId, string $setting): mixed
    {
        $preferences = DB::table('workspace_settings')->where('tenant_id', $tenantId)->value('preferences');
        $values = is_string($preferences) ? json_decode($preferences, true) : null;

        return is_array($values) ? ($values[$setting] ?? null) : null;
    }

    private function save(int $tenantId, string $setting, bool $on, int $actorId): bool
    {
        DB::transaction(function () use ($tenantId, $setting, $on, $actorId): void {
            DB::table('tenants')->where('id', $tenantId)->lockForUpdate()->firstOrFail();
            $current = $this->settings->read(fresh: true);
            DB::table('workspace_settings')->upsert([
                'tenant_id' => $tenantId, 'revision' => (int) $current['revision'] + 1,
                'preferences' => json_encode([$setting => $on] + $current['values'], JSON_THROW_ON_ERROR),
                'updated_by' => $actorId, 'created_at' => now(), 'updated_at' => now(),
            ], ['tenant_id'], ['revision', 'preferences', 'updated_by', 'updated_at']);
        }, 3);
        request()->attributes->remove('workspace_settings_memo_'.$tenantId);

        return true;
    }
}
