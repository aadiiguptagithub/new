<?php

namespace App\Domain\Ai;

use App\Domain\Entitlements\PlanConflict;
use App\Domain\Identity\Panel;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

final class AiConnectionStore
{
    public static function featureEnabled(): bool
    {
        return (bool) config('ai.enabled', true);
    }

    /**
     * Lightweight cached status pill for the topbar AI drawer header (zero decrypted secrets).
     *
     * @return array{connected: bool, label: string}
     */
    public function statusBadge(Panel $panel, ?int $tenantId = null): array
    {
        if (! self::featureEnabled()) {
            return ['connected' => false, 'label' => 'Disabled'];
        }
        if ($panel === Panel::Workspace && ($tenantId === null || $tenantId <= 0)) {
            return ['connected' => false, 'label' => 'Setup required'];
        }

        $scopeSuffix = $panel === Panel::Platform ? 'platform' : 'tenant:'.$tenantId;
        $req = app()->bound('request') ? request() : null;
        $memoKey = $req !== null ? 'ai_badge_'.spl_object_id($req).'_'.$scopeSuffix : null;
        if ($req !== null && $memoKey !== null && $req->attributes->has($memoKey)) {
            return $req->attributes->get($memoKey);
        }

        $loader = function () use ($panel, $tenantId): array {
            try {
                $scopeKey = $this->scopeKey($panel, $tenantId);
                $controlKey = $panel === Panel::Workspace ? AiCompanyControl::scopeKey((int) $tenantId) : null;
                $keys = $controlKey === null ? [$scopeKey] : [$scopeKey, 'platform', $controlKey];
                $rows = DB::table('ai_connections')
                    ->select(['scope_key', 'enabled', 'share_with_workspaces', 'provider', 'model', 'sealed_api_key'])
                    ->whereIn('scope_key', $keys)
                    ->get()
                    ->keyBy('scope_key');
            } catch (QueryException) {
                return ['connected' => false, 'label' => 'Connect API'];
            }

            $control = $controlKey === null ? null : $rows->get($controlKey);
            if ($control !== null && ! (bool) $control->enabled) {
                return ['connected' => false, 'label' => 'Switched off'];
            }

            $row = $rows->get($scopeKey);
            if ($row !== null && (bool) $row->enabled && is_string($row->sealed_api_key) && $row->sealed_api_key !== '') {
                return ['connected' => true, 'label' => $this->friendlyModelName((string) $row->model)];
            }

            if ($panel === Panel::Workspace) {
                $tenantDisabled = $row !== null && ! (bool) $row->enabled && is_string($row->sealed_api_key) && $row->sealed_api_key !== '';
                if (! $tenantDisabled) {
                    $plat = $rows->get('platform');
                    if ($plat !== null && (bool) $plat->enabled && (bool) $plat->share_with_workspaces && is_string($plat->sealed_api_key) && $plat->sealed_api_key !== '') {
                        return ['connected' => true, 'label' => $this->friendlyModelName((string) $plat->model)];
                    }
                }
            }

            return ['connected' => false, 'label' => 'Connect API'];
        };

        $badge = app()->environment('testing')
            ? $loader()
            : Cache::remember('ai_status_badge:'.$scopeSuffix, 60, $loader);

        if ($req !== null && $memoKey !== null) {
            $req->attributes->set($memoKey, $badge);
        }

        return $badge;
    }

    private function friendlyModelName(string $model): string
    {
        $short = str_contains($model, '/') ? (string) substr($model, strrpos($model, '/') + 1) : $model;
        $short = (string) preg_replace('/-\d{4,}\z/', '', $short);

        return mb_substr($short !== '' ? $short : 'Connected', 0, 28);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function providers(): array
    {
        /** @var array<string, array<string, mixed>> $providers */
        $providers = config('ai.providers', []);

        return $providers;
    }

    /**
     * Return safe UI-display configuration (NEVER exposes raw or decrypted API key).
     *
     * @return array<string, mixed>
     */
    public function displayForPanel(Panel $panel, ?int $tenantId = null): array
    {
        $defaults = $this->defaultRecord($panel);
        if (! $this->tableReady()) {
            return $defaults;
        }

        $scopeKey = $this->scopeKey($panel, $tenantId);
        $row = DB::table('ai_connections')->where('scope_key', $scopeKey)->first();

        $platformSharedAvailable = false;
        if ($panel === Panel::Workspace) {
            $platformRow = DB::table('ai_connections')->where('scope_key', 'platform')->first();
            $platformSharedAvailable = $platformRow !== null
                && (bool) $platformRow->enabled
                && (bool) $platformRow->share_with_workspaces
                && is_string($platformRow->sealed_api_key)
                && $platformRow->sealed_api_key !== '';
        }

        if ($row === null) {
            $defaults['platform_shared_available'] = $platformSharedAvailable;

            return $defaults;
        }

        $hasKey = is_string($row->sealed_api_key) && $row->sealed_api_key !== '';

        return [
            'enabled' => (bool) $row->enabled,
            'share_with_workspaces' => (bool) $row->share_with_workspaces,
            'provider' => (string) $row->provider,
            'base_url' => (string) $row->base_url,
            'model' => (string) $row->model,
            'has_key' => $hasKey,
            'masked_key' => $hasKey ? (string) ($row->masked_key ?: '••••••••') : null,
            'revision' => (int) $row->revision,
            'last_tested_at' => $row->last_tested_at ? (string) $row->last_tested_at : null,
            'last_test_status' => $row->last_test_status ? (string) $row->last_test_status : null,
            'platform_shared_available' => $platformSharedAvailable,
        ];
    }

    /**
     * Resolve active runtime credentials strictly for the given panel & tenant.
     * A company whose AI the SaaS admin switched off has none, whatever it saved itself.
     *
     * @return array{provider: string, protocol: string, base_url: string, model: string, api_key: string, source: string, tenant_id: int|null}|null
     */
    public function resolveRuntime(Panel $panel, ?int $tenantId = null): ?array
    {
        if (! self::featureEnabled() || ! $this->tableReady()) {
            return null;
        }

        $scopeKey = $this->scopeKey($panel, $tenantId);
        if ($panel === Panel::Workspace && ! app(AiCompanyControl::class)->enabled((int) $tenantId)) {
            return null;
        }
        $row = DB::table('ai_connections')->where('scope_key', $scopeKey)->first();

        if ($row !== null && (bool) $row->enabled && is_string($row->sealed_api_key) && $row->sealed_api_key !== '') {
            return $this->hydrateRuntime($row, $panel === Panel::Workspace ? 'workspace' : 'platform', $panel === Panel::Workspace ? $tenantId : null);
        }

        if ($panel === Panel::Workspace) {
            $platformRow = DB::table('ai_connections')->where('scope_key', 'platform')->first();
            $tenantExplicitlyDisabled = $row !== null && ! (bool) $row->enabled && is_string($row->sealed_api_key) && $row->sealed_api_key !== '';
            if (
                ! $tenantExplicitlyDisabled
                && $platformRow !== null
                && (bool) $platformRow->enabled
                && (bool) $platformRow->share_with_workspaces
                && is_string($platformRow->sealed_api_key)
                && $platformRow->sealed_api_key !== ''
            ) {
                return $this->hydrateRuntime($platformRow, 'platform_shared', $tenantId);
            }
        }

        return null;
    }

    /** Whether this studio uses a key of its own, so that the app's shared one costs nothing for it. */
    public function usesOwnKey(int $tenantId): bool
    {
        return DB::table('ai_connections')->where('scope_key', $this->scopeKey(Panel::Workspace, $tenantId))->where('enabled', true)
            ->whereNotNull('sealed_api_key')->where('sealed_api_key', '<>', '')->exists();
    }

    /**
     * Save panel/tenant AI connection with SSRF-safe HTTPS URL check & AES-256 encrypted key.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function save(Panel $panel, ?int $tenantId, array $input): array
    {
        $providers = $this->providers();
        $providerKey = (string) ($input['provider'] ?? 'dl_deepseek');
        if (! isset($providers[$providerKey])) {
            throw ValidationException::withMessages(['provider' => 'Select a supported AI provider.']);
        }

        $preset = $providers[$providerKey];
        $baseUrl = rtrim(trim((string) ($input['base_url'] ?? $preset['base_url'])), '/');
        $this->assertSafePublicHttpsUrl($baseUrl);

        $model = trim((string) ($input['model'] ?? $preset['default_model']));
        if ($model === '') {
            throw ValidationException::withMessages(['model' => 'Enter a valid model identifier.']);
        }

        $enabled = (bool) ($input['enabled'] ?? false);
        $shareWithWorkspaces = $panel === Panel::Platform && (bool) ($input['share_with_workspaces'] ?? false);
        $clearKey = (bool) ($input['clear_key'] ?? false);
        $rawKey = isset($input['api_key']) && is_string($input['api_key']) ? trim($input['api_key']) : '';
        $expectedRevision = isset($input['revision']) ? (int) $input['revision'] : null;

        $scopeKey = $this->scopeKey($panel, $tenantId);
        $scopeType = $panel === Panel::Workspace ? 'tenant' : 'platform';

        DB::transaction(function () use (
            $scopeKey,
            $scopeType,
            $tenantId,
            $providerKey,
            $baseUrl,
            $model,
            $enabled,
            $shareWithWorkspaces,
            $clearKey,
            $rawKey,
            $expectedRevision
        ): void {
            $existing = DB::table('ai_connections')->where('scope_key', $scopeKey)->lockForUpdate()->first();
            if ($existing !== null && $expectedRevision !== null && $expectedRevision > 0 && (int) $existing->revision !== $expectedRevision) {
                throw new PlanConflict('AI connection settings changed. Refresh before saving.');
            }

            $sealedKey = $existing->sealed_api_key ?? null;
            $maskedKey = $existing->masked_key ?? null;

            if ($clearKey) {
                $sealedKey = null;
                $maskedKey = null;
            } elseif ($rawKey !== '') {
                $sealedKey = Crypt::encryptString($rawKey);
                $maskedKey = $this->maskKey($rawKey);
            } elseif ($existing !== null && ((string) $existing->provider !== $providerKey || (string) $existing->base_url !== $baseUrl)) {
                // Switching provider or endpoint without supplying a new key clears the old credential for safety.
                $sealedKey = null;
                $maskedKey = null;
            }

            if ($enabled && ($sealedKey === null || $sealedKey === '')) {
                throw ValidationException::withMessages([
                    'api_key' => 'Paste a valid API key before enabling AI Connect.',
                ]);
            }

            $now = now();
            if ($existing === null) {
                DB::table('ai_connections')->insert([
                    'scope_key' => $scopeKey,
                    'scope_type' => $scopeType,
                    'tenant_id' => $scopeType === 'tenant' ? $tenantId : null,
                    'enabled' => $enabled,
                    'share_with_workspaces' => $shareWithWorkspaces,
                    'provider' => $providerKey,
                    'base_url' => $baseUrl,
                    'model' => $model,
                    'sealed_api_key' => $sealedKey,
                    'masked_key' => $maskedKey,
                    'revision' => 1,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            } else {
                DB::table('ai_connections')->where('id', $existing->id)->update([
                    'enabled' => $enabled,
                    'share_with_workspaces' => $shareWithWorkspaces,
                    'provider' => $providerKey,
                    'base_url' => $baseUrl,
                    'model' => $model,
                    'sealed_api_key' => $sealedKey,
                    'masked_key' => $maskedKey,
                    'revision' => ((int) $existing->revision) + 1,
                    'last_test_status' => $rawKey !== '' || $clearKey ? null : $existing->last_test_status,
                    'updated_at' => $now,
                ]);
            }
        }, 3);

        Cache::forget('ai_status_badge:'.$scopeKey);
        if ($panel === Panel::Platform) {
            Cache::forget('ai_status_badge:platform');
        }

        return $this->displayForPanel($panel, $tenantId);
    }

    public function recordTestStatus(Panel $panel, ?int $tenantId, string $status): void
    {
        if (! $this->tableReady()) {
            return;
        }
        DB::table('ai_connections')
            ->where('scope_key', $this->scopeKey($panel, $tenantId))
            ->update([
                'last_tested_at' => now(),
                'last_test_status' => substr($status, 0, 32),
                'updated_at' => now(),
            ]);
    }

    /** @var list<string> */
    public const TRUSTED_PROVIDER_HOSTS = [
        'api.openai.com',
        'api.dl.new',
        'api.deepseek.com',
        'generativelanguage.googleapis.com',
        'openrouter.ai',
        'api.anthropic.com',
        'api.groq.com',
        'api.mistral.ai',
        'api.together.xyz',
    ];

    public function assertSafePublicHttpsUrl(string $url, bool $allowTrustedSkip = true): ?string
    {
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));

        if ($scheme !== 'https' || $host === '' || isset($parts['user']) || isset($parts['pass'])) {
            throw ValidationException::withMessages([
                'base_url' => 'Base URL must use https:// with a valid public API host and no embedded credentials.',
            ]);
        }

        if (isset($parts['port']) && (int) $parts['port'] !== 443) {
            throw ValidationException::withMessages([
                'base_url' => 'Custom non-443 ports are not permitted for AI Base URL.',
            ]);
        }

        $rebindingSuffixes = ['.local', '.test', '.internal', '.localhost', '.nip.io', '.sslip.io', '.xip.io', '.lvh.me', '.localtest.me', '.vcap.me', '.traefik.me'];
        foreach ($rebindingSuffixes as $suffix) {
            if (str_ends_with($host, $suffix)) {
                throw ValidationException::withMessages([
                    'base_url' => 'Local, internal, or wildcard DNS-rebinding hosts are not permitted for AI Base URL.',
                ]);
            }
        }

        if (
            in_array($host, ['localhost', '127.0.0.1', '0.0.0.0', '::1'], true)
            || preg_match('/(?:^|[.-])(127\.\d+\.\d+\.\d+|10\.\d+\.\d+\.\d+|169\.254\.\d+\.\d+|192\.168\.\d+\.\d+|172\.(?:1[6-9]|2\d|3[01])\.\d+\.\d+|0\.0\.0\.0)(?:$|[.-])/', $host) === 1
        ) {
            throw ValidationException::withMessages([
                'base_url' => 'Local, internal, or private network hosts are not permitted for AI Base URL.',
            ]);
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            $publicIp = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
            if ($publicIp === false || self::isCarrierGradeNatIp($host)) {
                throw ValidationException::withMessages([
                    'base_url' => 'Private or reserved IP addresses are not permitted for AI Base URL.',
                ]);
            }

            return $host;
        }

        if ($allowTrustedSkip && in_array($host, self::TRUSTED_PROVIDER_HOSTS, true)) {
            return null;
        }

        $ips = [];
        $v4 = @gethostbynamel($host);
        if (is_array($v4)) {
            $ips = array_merge($ips, $v4);
        }
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        if (is_array($records)) {
            foreach ($records as $rec) {
                if (isset($rec['ip']) && is_string($rec['ip'])) {
                    $ips[] = $rec['ip'];
                }
                if (isset($rec['ipv6']) && is_string($rec['ipv6'])) {
                    $ips[] = $rec['ipv6'];
                }
            }
        }
        $ips = array_values(array_unique($ips));

        if ($ips === []) {
            throw ValidationException::withMessages([
                'base_url' => 'Could not resolve AI Base URL host to a valid public IP address.',
            ]);
        }

        foreach ($ips as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false || self::isCarrierGradeNatIp($ip)) {
                throw ValidationException::withMessages([
                    'base_url' => 'AI Base URL resolves to a private or reserved IP address and is blocked.',
                ]);
            }
        }

        return $ips[0];
    }

    private static function isCarrierGradeNatIp(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            $long = ip2long($ip);

            return is_int($long) && ($long & 0xFFC00000) === 0x64400000;
        }
        if (preg_match('/\A::ffff:(\d{1,3}(?:\.\d{1,3}){3})\z/i', $ip, $m) === 1) {
            return self::isCarrierGradeNatIp($m[1]);
        }

        return false;
    }

    private function scopeKey(Panel $panel, ?int $tenantId): string
    {
        if ($panel === Panel::Platform) {
            return 'platform';
        }
        if ($tenantId === null || $tenantId <= 0) {
            throw new \LogicException('Workspace AI connection requires an active tenant context.');
        }

        return 'tenant:'.$tenantId;
    }

    private function maskKey(string $rawKey): string
    {
        $len = strlen($rawKey);
        if ($len <= 8) {
            return '••••••••';
        }

        return substr($rawKey, 0, 5).'••••'.substr($rawKey, -4);
    }

    /**
     * @return array{provider: string, protocol: string, base_url: string, model: string, api_key: string, source: string, tenant_id: int|null}|null
     */
    private function hydrateRuntime(object $row, string $source, ?int $tenantId = null): ?array
    {
        try {
            $decrypted = Crypt::decryptString((string) $row->sealed_api_key);
        } catch (\Throwable) {
            return null;
        }
        if ($decrypted === '') {
            return null;
        }

        $providers = $this->providers();
        $provider = (string) $row->provider;
        $protocol = (string) ($providers[$provider]['protocol'] ?? 'openai');
        if ($provider === 'google' || str_contains(strtolower((string) $row->base_url), 'generativelanguage.googleapis.com')) {
            $protocol = str_contains(strtolower((string) $row->base_url), '/openai') ? 'openai' : 'gemini';
        }

        return [
            'provider' => $provider,
            'protocol' => $protocol,
            'base_url' => rtrim((string) $row->base_url, '/'),
            'model' => (string) $row->model,
            'api_key' => $decrypted,
            'source' => $source,
            'tenant_id' => $tenantId,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function defaultRecord(Panel $panel): array
    {
        return [
            'enabled' => false,
            'share_with_workspaces' => false,
            'provider' => 'dl_deepseek',
            'base_url' => 'https://api.dl.new/v1',
            'model' => 'deepseek/deepseek-v4.1-flash-1017',
            'has_key' => false,
            'masked_key' => null,
            'revision' => 0,
            'last_tested_at' => null,
            'last_test_status' => null,
            'platform_shared_available' => false,
            'panel' => $panel->value,
        ];
    }

    private function tableReady(): bool
    {
        return Schema::hasTable('ai_connections');
    }
}
