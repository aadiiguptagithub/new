<?php

namespace App\Domain\Integrations;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** What the access token of a Meta Lead Ads connection can see: its owner, permissions, pages, Instant Forms and ad accounts. */
final class MetaAssets
{
    /** What each permission is for, so a missing one can be explained. */
    public const PERMISSIONS = [
        'leads_retrieval' => 'reading the leads',
        'pages_show_list' => 'finding your Facebook pages',
        'pages_read_engagement' => 'reading the Instant Forms',
        'pages_manage_metadata' => 'instant lead notifications',
        'ads_read' => 'showing the ad and campaign name',
    ];

    /**
     * Asks Meta what the token can do and saves the answer on the connection. A new token is only saved when it
     * works, so a wrong paste never stops a working connection.
     *
     * @return array{ok: bool, message: string}
     */
    public static function sync(object $row, string $token, bool $isNew = false): array
    {
        $vault = app(IntegrationCredentialVault::class);
        try {
            $me = MetaGraph::client($token)->get(MetaGraph::url('me'), ['fields' => 'id,name']);
            if (! $me->successful()) {
                return self::failed($row, $isNew, MetaGraph::trouble($me));
            }
            $owner = ['id' => trim((string) $me->json('id')), 'name' => trim((string) $me->json('name')) ?: 'System User'];
            $health = self::health($token, $owner);
            // Page tokens belong to the access token they came with, so a new one starts without them.
            $secrets = $isNew ? [] : $vault->decrypt($row->credentials_encrypted);
            ['pages' => $pages, 'trouble' => $trouble] = self::pages($row, $token, $owner, $secrets);
            if ($trouble !== null) {
                return self::failed($row, $isNew, $trouble);
            }
            $accounts = self::adAccounts($token);
        } catch (ConnectionException $exception) {
            return self::failed($row, $isNew, MetaGraph::unreachable($exception));
        }

        return DB::transaction(static function () use ($row, $token, $isNew, $vault, $owner, $health, $pages, $accounts): array {
            $connection = DB::table('integration_connections')->where('id', $row->id)->lockForUpdate()->firstOrFail();
            $settings = json_decode((string) ($connection->settings ?? ''), true) ?: [];
            $secrets = $vault->decrypt($connection->credentials_encrypted);
            if ($isNew) {
                $secrets = array_filter($secrets, static fn (string $key): bool => ! str_starts_with($key, 'page_token_'), ARRAY_FILTER_USE_KEY);
            }
            $saved = MetaPages::of($connection);
            $found = [];
            foreach ($pages as $pageId => ['listed' => $listed, 'token' => $pageToken, 'facts' => $facts]) {
                if (! $listed && ! isset($saved[$pageId])) {
                    continue; // Removed on this screen while Meta was being asked.
                }
                foreach ($facts['forms'] as $formId => $form) {
                    // A switch that was changed in the meantime counts.
                    $facts['forms'][$formId]['capture'] = $saved[$pageId]['forms'][$formId]['capture'] ?? $form['capture'] ?? true;
                }
                $found[$pageId] = $facts;
                if ($pageToken !== '') {
                    $secrets['page_token_'.$pageId] = $pageToken;
                }
            }
            $saved = MetaPages::with($saved, $found);
            foreach ($accounts as $accountId => $account) {
                $settings['ad_accounts'][$accountId] = $account + ['enabled' => (bool) ($settings['ad_accounts'][$accountId]['enabled'] ?? true)];
            }
            if (empty($settings['page_id']) && $saved !== []) {
                $first = reset($saved);
                $settings = ['page_id' => (string) $first['id'], 'page_name' => (string) $first['name']] + $settings;
            }
            $status = ! $isNew && $connection->status === 'paused' ? 'paused' : 'connected';
            $message = 'Connected as '.$owner['name'].'. '.count($saved).' Facebook page(s) visible to this token.'
                .($status === 'paused' ? ' The connection is paused: press Resume to bring leads in again.' : '');
            DB::table('integration_connections')->where('id', $connection->id)->update([
                'external_account_id' => ($settings['page_id'] ?? '') ?: $connection->external_account_id,
                'status' => $status,
                'settings' => json_encode(['pages' => $saved, 'health' => $health] + $settings, JSON_THROW_ON_ERROR),
                'credentials_encrypted' => $vault->mergeAndEncrypt($secrets, [
                    'access_token' => $token,
                    'verify_token' => $secrets['verify_token'] ?? IntegrationCredentialVault::generateToken('meta_verify_'),
                ]),
                'last_checked_at' => now(), 'last_check_status' => 'ok', 'last_check_message' => Str::limit($message, 240, ''), 'updated_at' => now(),
            ]);
            MetaSyncState::fresh((int) $connection->id);

            return ['ok' => true, 'message' => $message];
        }, 3);
    }

    /**
     * A page added by its ID, with its own token, name and forms when Meta gives them.
     *
     * @return array{name: string, token: string, forms: array<int|string, array<string, mixed>>}
     */
    public static function page(object $row, string $pageId, string $token): array
    {
        $saved = MetaPages::of($row)[$pageId]['forms'] ?? [];
        try {
            $response = MetaGraph::client($token)->get(MetaGraph::url($pageId), ['fields' => 'id,name,access_token']);
            $pageToken = $response->successful() ? trim((string) $response->json('access_token')) : '';

            return ['name' => $response->successful() ? trim((string) $response->json('name')) : '', 'token' => $pageToken,
                'forms' => MetaForms::read((int) $row->tenant_id, (int) $row->id, $pageId, $pageToken ?: $token, $saved)];
        } catch (ConnectionException) {
            return ['name' => '', 'token' => '', 'forms' => $saved];
        }
    }

    /**
     * Who owns the token, what it may do, how long it lives and which Meta app made it. The last two are only shown:
     * Meta may refuse to tell them.
     *
     * @param  array{id: string, name: string}  $owner
     * @return array<string, mixed>
     */
    private static function health(string $token, array $owner): array
    {
        $rows = MetaGraph::client($token)->get(MetaGraph::url('me', 'permissions'))->json('data');
        $granted = [];
        foreach (is_array($rows) ? $rows : [] as $permission) {
            if (is_array($permission) && ($permission['status'] ?? '') === 'granted') {
                $granted[] = (string) ($permission['permission'] ?? '');
            }
        }
        // Without a list there is nothing to compare: a page token has none.
        $missing = is_array($rows) && $rows !== [] ? array_values(array_diff(array_keys(self::PERMISSIONS), $granted)) : [];
        $about = MetaGraph::client($token)->get(MetaGraph::url('debug_token'), ['input_token' => $token])->json('data');

        return [
            'token_ok' => true,
            'token_owner' => $owner['name'],
            'token_owner_id' => $owner['id'],
            'permissions_all_granted' => $missing === [],
            'missing_permissions' => $missing,
            'expires_at' => is_array($about) ? (int) ($about['expires_at'] ?? 0) : 0,
            'app_id' => is_array($about) ? (string) ($about['app_id'] ?? '') : '',
            'app_name' => is_array($about) ? Str::limit((string) ($about['application'] ?? ''), 80, '') : '',
            'checked_at' => now()->toIso8601String(),
        ];
    }

    /**
     * Every page the token sees and every page added by its ID, each with its forms.
     *
     * @param  array{id: string, name: string}  $owner
     * @param  array<string, string>  $secrets
     * @return array{pages: array<int|string, array{listed: bool, token: string, facts: array<string, mixed>}>, trouble: ?array{kind: string, message: string}}
     */
    private static function pages(object $row, string $token, array $owner, array $secrets): array
    {
        $saved = MetaPages::of($row);
        $found = [];
        $forms = static fn (string $pageId, string $pageToken): array => MetaForms::read((int) $row->tenant_id, (int) $row->id, $pageId, $pageToken,
            is_array($saved[$pageId]['forms'] ?? null) ? $saved[$pageId]['forms'] : []);
        $checked = ['checked_at' => now()->toIso8601String()];

        $url = MetaGraph::url('me', 'accounts');
        for ($step = 0; $step < 10 && $url !== ''; $step++) {
            if ($step === 0) {
                $response = MetaGraph::client($token)->get($url, ['fields' => 'id,name,access_token,is_webhooks_subscribed', 'limit' => 100]);
                if ($response->status() === 400) {
                    $response = MetaGraph::client($token)->get($url, ['fields' => 'id,name,access_token', 'limit' => 100]);
                }
            } else {
                $response = MetaGraph::client($token)->get($url);
            }
            if (! $response->successful()) {
                if ($response->status() === 400 && MetaGraph::trouble($response)['kind'] === 'other') {
                    break; // The token of a page itself has no list of pages.
                }

                return ['pages' => [], 'trouble' => MetaGraph::trouble($response)];
            }
            foreach (is_array($response->json('data')) ? $response->json('data') : [] as $page) {
                if (is_array($page) && ! empty($page['id'])) {
                    $id = (string) $page['id'];
                    $pageToken = trim((string) ($page['access_token'] ?? ''));
                    $found[$id] = ['listed' => true, 'token' => $pageToken, 'facts' => $checked + [
                        'name' => trim((string) ($page['name'] ?? '')) ?: 'Facebook Page '.$id,
                        'forms' => $forms($id, $pageToken ?: MetaPages::token(['access_token' => $token] + $secrets, $id)),
                    ] + (isset($page['is_webhooks_subscribed']) ? ['subscribed' => (bool) $page['is_webhooks_subscribed']] : [])];
                }
            }
            $url = MetaGraph::nextPage($response);
        }

        // Someone pasted the token of one page: then that page is all it sees.
        if ($found === [] && ctype_digit($owner['id'])
            && is_array(MetaGraph::client($token)->get(MetaGraph::url($owner['id'], 'leadgen_forms'), ['fields' => 'id', 'limit' => 1])->json('data'))) {
            $found[$owner['id']] = ['listed' => true, 'token' => $token, 'facts' => $checked + ['name' => $owner['name'], 'forms' => $forms($owner['id'], $token)]];
        }

        foreach (array_keys(array_diff_key($saved, $found)) as $id) {
            $found[$id] = ['listed' => false, 'token' => '', 'facts' => $checked + ['forms' => $forms((string) $id, MetaPages::token(['access_token' => $token] + $secrets, $id))]];
        }

        return ['pages' => $found, 'trouble' => null];
    }

    /** @return array<string, array{id: string, name: string, status: string}> */
    private static function adAccounts(string $token): array
    {
        $accounts = [];
        $url = MetaGraph::url('me', 'adaccounts');
        for ($step = 0; $step < 5 && $url !== ''; $step++) {
            $response = $step === 0
                ? MetaGraph::client($token)->get($url, ['fields' => 'id,account_id,name,account_status', 'limit' => 100])
                : MetaGraph::client($token)->get($url);
            if (! $response->successful() || ! is_array($response->json('data'))) {
                break;
            }
            foreach ($response->json('data') as $account) {
                if (is_array($account) && ! empty($account['id'])) {
                    $id = Str::start((string) $account['id'], 'act_');
                    $accounts[$id] = ['id' => $id, 'name' => trim((string) ($account['name'] ?? '')) ?: $id, 'status' => (int) ($account['account_status'] ?? 1) === 1 ? 'ACTIVE' : 'INACTIVE'];
                }
            }
            $url = MetaGraph::nextPage($response);
        }

        return $accounts;
    }

    /**
     * @param  array{kind: string, message: string}  $trouble
     * @return array{ok: false, message: string}
     */
    private static function failed(object $row, bool $isNew, array $trouble): array
    {
        if ($isNew) {
            return ['ok' => false, 'message' => 'This access token was not saved. '.$trouble['message']];
        }
        DB::table('integration_connections')->where('id', $row->id)
            ->update(['last_checked_at' => now(), 'last_check_status' => 'error', 'last_check_message' => $trouble['message'], 'updated_at' => now()]);
        if ($trouble['kind'] === 'token') {
            MetaPages::changeSettings((int) $row->id, static fn (array $settings): array => ['health' => ['token_ok' => false, 'checked_at' => now()->toIso8601String()] + ($settings['health'] ?? [])] + $settings);
            MetaAutoSync::tokenRefused($row, $trouble['message']);
        }

        return ['ok' => false, 'message' => $trouble['message']];
    }
}
