<?php

namespace App\Domain\Integrations\Jobs;

use App\Domain\Integrations\ConversionOutbox;
use App\Domain\Integrations\IntegrationCredentialVault;
use App\Domain\Integrations\MetaGraph;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class DeliverConversionEventJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    /** Meta and Google may be away for hours. An event waits for them for two days, well inside Meta's limit of seven. */
    public int $tries = 10;

    private const AGAIN = ' It is sent again by itself.';

    public int $timeout = 30;

    public int $uniqueFor = 300;

    public function __construct(
        public int $tenantId,
        public string $deliveryPublicId,
    ) {
        $this->onQueue('integrations');
        if (! app()->runningUnitTests()) {
            $this->afterCommit();
        }
    }

    public function uniqueId(): string
    {
        return 'conversion-delivery:'.$this->tenantId.':'.$this->deliveryPublicId;
    }

    public function uniqueVia(): Repository
    {
        return Cache::store('database');
    }

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [15, 60, 300, 900, 3600, 10800, 21600, 43200, 86400];
    }

    public function handle(TenantContext $context, IntegrationCredentialVault $vault): void
    {
        $context->clear();
        $context->set($this->tenantId);
        try {
            $delivery = DB::table('integration_conversion_deliveries')
                ->where('tenant_id', $this->tenantId)
                ->where('public_id', $this->deliveryPublicId)
                ->first();

            if ($delivery === null || ! in_array($delivery->status, ['waiting', 'rejected'], true)) {
                return;
            }

            // P-10: Skip real deliveries whose lead was permanently deleted before worker execution
            if (! $delivery->is_test && $delivery->lead_id === null) {
                $this->markSkipped($delivery, 'Lead permanently deleted before delivery.');

                return;
            }

            $connection = DB::table('integration_connections')
                ->where('tenant_id', $this->tenantId)
                ->where('id', $delivery->connection_id)
                ->first();

            if (! $delivery->is_test && $connection?->status === 'needs_attention') {
                // Nothing is lost: it is sent as soon as a working token is saved.
                $this->keepWaiting($delivery, (int) $delivery->attempts, 'Waits for a new access token. '.$connection->last_check_message);

                return;
            }
            if ($connection === null || (! $delivery->is_test && $connection->status !== 'connected')) {
                $this->markSkipped($delivery, 'Connector paused or disconnected before worker sent delivery.');

                return;
            }

            $connSettings = json_decode((string) ($connection->settings ?? '{}'), true) ?: [];
            $requireConsent = (bool) ($connSettings['require_consent'] ?? true);
            $consentBlocked = $delivery->consent_state === 'refused'
                || ($requireConsent && $delivery->consent_state !== 'granted');

            if ($consentBlocked) {
                $this->markSkipped($delivery, $delivery->consent_state === 'refused'
                    ? 'Ad data consent was refused at send time.'
                    : 'Ad data consent was unknown and explicit consent is required.');

                return;
            }

            $secrets = $vault->decrypt($connection->credentials_encrypted);
            $payload = json_decode((string) ($delivery->payload_preview ?? '{}'), true) ?: [];
            $attempts = (int) $delivery->attempts + 1;

            if (! $delivery->is_test && $vault->unreadable($connection->credentials_encrypted)) {
                // Kept until the old key is back or the access is saved again.
                $this->flagConnectionNeedsAttention($connection, IntegrationCredentialVault::UNREADABLE);
                $this->keepWaiting($delivery, $attempts, IntegrationCredentialVault::UNREADABLE);

                return;
            }
            if ($connection->provider === 'meta_capi') {
                $this->deliverMetaCapi($connection, $delivery, $secrets, $payload, $attempts);
            } elseif ($connection->provider === 'google_oci') {
                $this->deliverGoogleDataManager($connection, $delivery, $secrets, $payload, $attempts, $vault);
            }
        } finally {
            $context->clear();
        }
    }

    public function failed(?Throwable $e): void
    {
        app(TenantContext::class)->clear();
        DB::table('integration_conversion_deliveries')
            ->where('tenant_id', $this->tenantId)
            ->where('public_id', $this->deliveryPublicId)
            ->whereIn('status', ['waiting', 'rejected'])
            ->update([
                'status' => 'rejected',
                'diagnostics' => Str::limit('Delivery job failed after retries: '.($e?->getMessage() ?? 'Unknown error'), 240, ''),
                'updated_at' => now(),
            ]);
    }

    /**
     * @param  array<string, string>  $secrets
     * @param  array<string, mixed>  $payload
     */
    private function deliverMetaCapi(object $connection, object $delivery, array $secrets, array $payload, int $attempts): void
    {
        $datasetId = trim((string) ($connection->external_account_id ?? ''));
        $accessToken = $secrets['access_token'] ?? '';
        $testCode = $secrets['test_event_code'] ?? '';

        if ($datasetId === '' || $accessToken === '') {
            $delivery->is_test
                ? $this->markSent($delivery, $attempts, 'Local payload structure validated (save Dataset ID & Access Token to send live to Meta Events Manager).', $payload)
                : $this->markRejected($delivery, $attempts, 'Dataset ID or Conversions API access token is missing.');

            return;
        }
        // One event that is too old makes Meta refuse the whole request.
        if (! $delivery->is_test && (int) ($payload['data'][0]['event_time'] ?? now()->timestamp) < now()->subDays(7)->addMinutes(10)->timestamp) {
            $this->markSkipped($delivery, 'Not sent: Meta only accepts events of the last 7 days.');

            return;
        }

        try {
            if ($delivery->is_test && $testCode === '') {
                // Without a test code Meta would count the made-up lead as a real one, so only the token is checked.
                $response = MetaGraph::client($accessToken)->get(MetaGraph::url($datasetId), ['fields' => 'id']);
                $said = 'Checked without sending. Add the Test event code to see this event in Events Manager.';
                $refused = ! $response->successful() && in_array(MetaGraph::trouble($response)['kind'], ['token', 'busy', 'away'], true);
            } else {
                $payload += $delivery->is_test ? ['test_event_code' => $testCode] : [];
                $response = MetaGraph::client($accessToken)->asJson()->post(MetaGraph::url($datasetId, 'events'), $payload);
                $said = 'Meta accepted '.(int) ($response->json('events_received') ?? 1).' event(s)'.($delivery->is_test ? ' (Test Events)' : '');
                $refused = ! $response->successful();
            }
            $trouble = $refused ? MetaGraph::trouble($response) : null;
        } catch (ConnectionException $exception) {
            $trouble = MetaGraph::unreachable($exception);
        }

        if ($trouble === null) {
            $this->markSent($delivery, $attempts, $said, $payload, (string) $response->json('fbtrace_id'));
            $this->accepted($connection);

            return;
        }
        if (in_array($trouble['kind'], ['token', 'permission'], true)) {
            $this->flagConnectionNeedsAttention($connection, $trouble['message']);
            // The next working token sends it.
            $delivery->is_test ? $this->markRejected($delivery, $attempts, $trouble['message']) : $this->keepWaiting($delivery, $attempts, $trouble['message']);

            return;
        }
        if (! $delivery->is_test && in_array($trouble['kind'], ['busy', 'away'], true)) {
            $this->keepWaiting($delivery, $attempts, $trouble['message'].self::AGAIN);
            throw new RuntimeException($trouble['message']);
        }
        $this->markRejected($delivery, $attempts, $trouble['message']);
    }

    /** Meta takes events again, so an earlier warning is over and what waited is sent. */
    private function accepted(object $connection): void
    {
        $repaired = DB::table('integration_connections')->where('id', $connection->id)->where('status', 'needs_attention')
            ->update(['status' => 'connected', 'updated_at' => now()]) === 1;
        if ($repaired || $connection->last_check_status === 'auth_error') {
            DB::table('integration_connections')->where('id', $connection->id)
                ->update(['last_checked_at' => now(), 'last_check_status' => 'ok', 'last_check_message' => 'Meta accepts the events.']);
        }
        if ($repaired) {
            ConversionOutbox::releaseWaiting((int) $connection->id);
        }
    }

    /**
     * @param  array<string, string>  $secrets
     * @param  array<string, mixed>  $payload
     */
    private function deliverGoogleDataManager(
        object $connection,
        object $delivery,
        array $secrets,
        array $payload,
        int $attempts,
        IntegrationCredentialVault $vault,
    ): void {
        $accessToken = $this->resolveGoogleAccessToken($connection, $secrets, $vault);

        if ($accessToken === '') {
            if ($delivery->is_test) {
                DB::table('integration_conversion_deliveries')
                    ->where('tenant_id', $this->tenantId)
                    ->where('id', $delivery->id)
                    ->update([
                        'status' => 'validated',
                        'attempts' => $attempts,
                        'diagnostics' => 'Local Data Manager v1 payload validated (authorize Google OAuth to run live validateOnly check).',
                        'sent_at' => now(),
                        'updated_at' => now(),
                    ]);

                return;
            }

            $this->markRejected($delivery, $attempts, 'Google OAuth refresh/access token missing — sign in with Google.');

            return;
        }

        try {
            $response = $this->httpClient()
                ->withToken($accessToken)
                ->acceptJson()
                ->asJson()
                ->post('https://datamanager.googleapis.com/v1/events:ingest', $payload);

            if ($response->successful()) {
                $requestId = (string) ($response->json('requestId') ?? '');
                $isValidateOnly = ! empty($payload['validateOnly']);

                DB::table('integration_conversion_deliveries')
                    ->where('tenant_id', $this->tenantId)
                    ->where('id', $delivery->id)
                    ->update([
                        'status' => ($delivery->is_test || $isValidateOnly) ? 'validated' : 'sent',
                        'attempts' => $attempts,
                        'provider_request_id' => $requestId !== '' ? Str::limit($requestId, 140, '') : null,
                        'diagnostics' => Str::limit(($isValidateOnly ? 'Google Data Manager validateOnly passed' : 'Google Data Manager ingested conversion').($requestId !== '' ? ' · '.$requestId : ''), 255, ''),
                        'sent_at' => now(),
                        'updated_at' => now(),
                    ]);

                return;
            }

            if ($response->status() === 401 || $response->status() === 403) {
                $this->flagConnectionNeedsAttention($connection, 'Google Data Manager rejected OAuth token (HTTP '.$response->status().'). Reconnect Google.');
            }
            $errMsg = Str::limit((string) ($response->json('error.message') ?? ('Google HTTP '.$response->status())), 240, '');
            // Google is busy or away: the event is sent again later.
            if (! $delivery->is_test && ($response->status() === 429 || $response->serverError())) {
                throw new RuntimeException($errMsg);
            }
            $this->markRejected($delivery, $attempts, $errMsg);
        } catch (Throwable $e) {
            $said = Str::limit('Google Data Manager error: '.$e->getMessage(), 200, '');
            if ($delivery->is_test) {
                $this->markRejected($delivery, $attempts, $said);

                return;
            }
            $this->keepWaiting($delivery, $attempts, $said.self::AGAIN);
            throw $e;
        }
    }

    /**
     * @param  array<string, string>  $secrets
     */
    private function resolveGoogleAccessToken(object $connection, array $secrets, IntegrationCredentialVault $vault): string
    {
        $refreshToken = $secrets['oauth_refresh_token'] ?? '';
        $clientId = $secrets['oauth_client_id'] ?? '';
        $clientSecret = $secrets['oauth_client_secret'] ?? '';

        if ($refreshToken === '' || $clientId === '' || $clientSecret === '') {
            return $secrets['oauth_access_token'] ?? '';
        }

        $cacheKey = 'atelier:'.config('app.env').':google-oci-token:'.$connection->tenant_id.':'.$connection->id;
        $cached = $this->readEncryptedCacheToken($cacheKey);
        if ($cached !== '') {
            return $cached;
        }

        return (string) Cache::lock($cacheKey.':lock', 15)->block(5, function () use ($cacheKey, $connection, $secrets, $vault, $refreshToken, $clientId, $clientSecret): string {
            $existing = $this->readEncryptedCacheToken($cacheKey);
            if ($existing !== '') {
                return $existing;
            }

            $tokenRes = $this->httpClient()->asForm()->acceptJson()->post('https://oauth2.googleapis.com/token', [
                'client_id' => $clientId,
                'client_secret' => $clientSecret,
                'refresh_token' => $refreshToken,
                'grant_type' => 'refresh_token',
            ]);

            if (! $tokenRes->successful()) {
                if (in_array($tokenRes->status(), [400, 401], true)) {
                    $this->flagConnectionNeedsAttention($connection, 'Google OAuth refresh token expired or revoked. Please sign in again.');
                }

                return '';
            }

            $freshAccess = (string) ($tokenRes->json('access_token') ?? '');
            $expiresIn = max(60, (int) ($tokenRes->json('expires_in') ?? 3500) - 90);
            $returnedRefresh = (string) ($tokenRes->json('refresh_token') ?? '');

            if ($freshAccess !== '') {
                Cache::store('database')->put($cacheKey, Crypt::encryptString($freshAccess), $expiresIn);
                $updates = ['oauth_access_token' => $freshAccess];
                if ($returnedRefresh !== '') {
                    $updates['oauth_refresh_token'] = $returnedRefresh;
                }
                DB::table('integration_connections')
                    ->where('tenant_id', $connection->tenant_id)
                    ->where('id', $connection->id)
                    ->update([
                        'credentials_encrypted' => $vault->mergeAndEncrypt($secrets, $updates),
                        'updated_at' => now(),
                    ]);
            }

            return $freshAccess;
        });
    }

    /** @param  array<string, mixed>  $payload */
    private function markSent(object $delivery, int $attempts, string $note, array $payload, string $requestId = ''): void
    {
        DB::table('integration_conversion_deliveries')->where('tenant_id', $this->tenantId)->where('id', $delivery->id)->update([
            'status' => $delivery->is_test ? 'validated' : 'sent',
            'attempts' => $attempts,
            'provider_request_id' => $requestId !== '' ? Str::limit($requestId, 140, '') : null,
            'diagnostics' => $note,
            'payload_preview' => json_encode($payload, JSON_THROW_ON_ERROR),
            'sent_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function markSkipped(object $delivery, string $reason): void
    {
        DB::table('integration_conversion_deliveries')->where('tenant_id', $this->tenantId)->where('id', $delivery->id)
            ->update(['status' => 'skipped', 'diagnostics' => $reason, 'updated_at' => now()]);
    }

    private function keepWaiting(object $delivery, int $attempts, string $reason): void
    {
        DB::table('integration_conversion_deliveries')->where('tenant_id', $this->tenantId)->where('id', $delivery->id)
            ->update(['status' => 'waiting', 'attempts' => $attempts, 'diagnostics' => Str::limit($reason, 240, ''), 'updated_at' => now()]);
    }

    private function markRejected(object $delivery, int $attempts, string $reason): void
    {
        DB::table('integration_conversion_deliveries')
            ->where('tenant_id', $this->tenantId)
            ->where('id', $delivery->id)
            ->update([
                'status' => 'rejected',
                'attempts' => $attempts,
                'diagnostics' => $reason,
                'updated_at' => now(),
            ]);
    }

    private function flagConnectionNeedsAttention(object $connection, string $message): void
    {
        DB::table('integration_connections')
            ->where('tenant_id', $connection->tenant_id)
            ->where('id', $connection->id)
            ->update([
                // What somebody paused stays paused: a test event must not switch reporting on again later.
                'status' => $connection->status === 'paused' ? 'paused' : 'needs_attention',
                'last_check_status' => 'auth_error',
                'last_check_message' => Str::limit($message, 250, ''),
                'updated_at' => now(),
            ]);
    }

    private function readEncryptedCacheToken(string $cacheKey): string
    {
        $raw = Cache::store('database')->get($cacheKey);
        if (! is_string($raw) || $raw === '') {
            return '';
        }
        try {
            return Crypt::decryptString($raw);
        } catch (Throwable) {
            Cache::store('database')->forget($cacheKey);

            return '';
        }
    }

    private function httpClient(): PendingRequest
    {
        $options = [];
        $xamppBundle = 'c:/xampp/apache/bin/curl-ca-bundle.crt';
        if (ini_get('curl.cainfo') === '' && ini_get('openssl.cafile') === '' && is_file($xamppBundle)) {
            $options['verify'] = $xamppBundle;
        }

        return Http::timeout(15)->connectTimeout(6)->withoutRedirecting()->withOptions($options);
    }
}
