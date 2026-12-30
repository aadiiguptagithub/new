<?php

namespace App\Domain\Integrations;

use App\Domain\Platform\Actions\CronHealth;
use App\Support\DisplayTime;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * What a Meta connection needs, in plain words: what is connected, what is not, what happens without it and how to
 * connect it.
 *
 * States: ok (works), todo (needed and missing), warn (there is a problem), off (optional and not used).
 * A row without "without" only reports on or off: the studio cannot change it.
 *
 * @phpstan-type Row array{state: 'ok'|'todo'|'warn'|'off', name: string, now: string, without: string, how: list<string>, link: ?array{label: string, url: string}}
 * @phpstan-type Checklist array{ready: bool, headline: string, needed: list<Row>, extra: list<Row>, extra_title: string}
 * @phpstan-type Counts array{last: ?string, sent: int, waiting: int, rejected: int}
 */
final class MetaChecklist
{
    /** From this many days before its end, the Meta page and the bell ask for a new access token. */
    public const TOKEN_WARNING_DAYS = 14;

    private const DEVELOPERS = ['label' => 'Open Meta for Developers', 'url' => 'https://developers.facebook.com/apps'];

    private const SYSTEM_USERS = ['label' => 'Open system users in Meta', 'url' => 'https://business.facebook.com/settings/system-users'];

    private const EVENTS_MANAGER = ['label' => 'Open Events Manager', 'url' => 'https://business.facebook.com/events_manager2'];

    /** Without these no lead can be read; the others only add details or speed. */
    private const NEEDED_PERMISSIONS = ['leads_retrieval', 'pages_show_list', 'pages_read_engagement'];

    public function __construct(private IntegrationCredentialVault $vault, private CronHealth $cron) {}

    /** @return ?Checklist nothing for a connection that is not Meta's */
    public function for(object $connection): ?array
    {
        return match ($connection->provider) {
            'meta_ads' => $this->leadAds($connection),
            'meta_capi' => $this->conversions($connection),
            default => null,
        };
    }

    /** @return Checklist */
    private function leadAds(object $connection): array
    {
        $settings = json_decode((string) ($connection->settings ?? ''), true) ?: [];
        $health = is_array($settings['health'] ?? null) ? $settings['health'] : [];
        $secrets = $this->vault->decrypt($connection->credentials_encrypted);
        $state = MetaSyncState::of($connection);
        $pages = MetaPages::of($connection);
        $on = array_filter($pages, static fn (int|string $id): bool => MetaPages::fetches($pages, $id), ARRAY_FILTER_USE_KEY);
        $cron = $this->cron->status()['state'] === 'running';

        $needed = [
            $this->token($connection, $health, $secrets, $state),
            $this->permissions($health),
            $this->pages($pages, $on),
            $this->forms($on),
        ];
        $needed[] = $this->fetching($connection, $state, $on, $cron, self::allFine($needed));
        $ready = self::allFine($needed);

        return [
            'ready' => $ready,
            'headline' => match (true) {
                ! $ready => 'New leads are not coming in: '.Str::lcfirst(self::firstProblem($needed)),
                $cron => 'New leads come in by themselves, every minute.',
                default => 'New leads come in by themselves every 5 minutes, while someone has the app open.',
            },
            'needed' => $needed,
            'extra' => [
                $this->cronJob($cron),
                $this->appSecret($settings, $health, $secrets, $state['hook']),
                $this->webhook($state['hook'], ($secrets['app_secret'] ?? '') !== ''),
                $this->subscription($on),
            ],
            'extra_title' => 'For faster leads (optional)',
        ];
    }

    /** @return Checklist */
    private function conversions(object $connection): array
    {
        $counts = $this->counts($connection);
        $settings = json_decode((string) ($connection->settings ?? ''), true) ?: [];
        $secrets = $this->vault->decrypt($connection->credentials_encrypted);
        $refused = $connection->status === 'needs_attention' || $connection->last_check_status === 'auth_error';
        $events = array_values(array_unique(array_filter(is_array($settings['stage_mappings'] ?? null) ? $settings['stage_mappings'] : [])));
        $saved = ! empty($connection->external_account_id);
        $steps = [
            'dataset' => ['Open Events Manager and choose the dataset (pixel) of your ads.', 'Open Settings and copy the Dataset ID.', 'Paste it under “Dataset” and press Save.'],
            'token' => ['Open Events Manager → your dataset → Settings.', 'Under “Conversions API” choose “Generate access token”.', 'Paste it under “Dataset” and press Save.'],
        ];

        $needed = [];
        if (! IntegrationPlan::allows((int) $connection->tenant_id, 'conversion_api')) {
            $needed[] = self::row('todo', 'Your plan', 'Your plan does not include the Conversion API.', 'Nothing is sent to Meta, even when everything else is connected.',
                ['Open Plan & Billing.', 'Choose a plan with “Conversion API”.'], ['label' => 'Open Plan & Billing', 'url' => route('workspace.account.billing')]);
        }
        $needed[] = $saved
            ? self::row('ok', 'Dataset ID', 'Saved: '.$connection->external_account_id.'.', 'Meta would not know where the events belong.', $steps['dataset'], self::EVENTS_MANAGER)
            : self::row('todo', 'Dataset ID', 'Not added yet.', 'Meta does not know where the events belong, so nothing is sent.', $steps['dataset'], self::EVENTS_MANAGER);
        $needed[] = match (true) {
            $this->vault->unreadable($connection->credentials_encrypted) => self::row('warn', 'Access token', IntegrationCredentialVault::UNREADABLE, 'Events wait here until then. Meta takes them for 7 days only.', $steps['token'], self::EVENTS_MANAGER),
            empty($secrets['access_token']) => self::row('todo', 'Access token', 'Not added yet.', 'Meta accepts no event from this CRM.', $steps['token'], self::EVENTS_MANAGER),
            $refused => self::row('warn', 'Access token', (string) $connection->last_check_message, 'Events wait here and are sent after you save a working token. Meta takes them for 7 days only.', $steps['token'], self::EVENTS_MANAGER),
            default => self::row('ok', 'Access token', $counts['last'] !== null ? 'Works. Meta accepts the events.' : 'Saved. Press “Send test event” to check it.', 'Meta would accept no event from this CRM.', $steps['token'], self::EVENTS_MANAGER),
        };
        $needed[] = $events !== []
            ? self::row('ok', 'Stages to report', count($events).' '.Str::plural('event', count($events)).': '.Str::limit(implode(', ', $events), 90).'.', 'A stage without an event name is not reported.', ['Write an event name next to each stage and press Save.', 'Use the same names in Events Manager when you set up the CRM funnel.'])
            : self::row('todo', 'Stages to report', 'No stage has an event name.', 'A lead can move forward, but Meta never hears about it.', ['Write an event name next to a stage, for example QualifiedLead, and press Save.']);
        $needed[] = match (true) {
            $connection->status === 'connected' => self::row('ok', 'Reporting', 'On. An event is sent right after a lead reaches a reported stage.', 'Nothing is sent while reporting is paused.', ['Use “Pause reporting” at the top to stop it.']),
            $connection->status === 'needs_attention' => self::row('warn', 'Reporting', 'Waiting for a working access token.', 'Nothing is sent until then.', ['Save a new access token.']),
            default => self::row('todo', 'Reporting', 'Paused.', 'Lead changes are neither sent nor kept for later.', ['Complete the steps above.', 'Press “Report conversions” at the top.']),
        };

        return [
            'ready' => self::allFine($needed),
            'headline' => self::allFine($needed) ? 'Meta hears about every lead that moves forward.' : 'Meta is not told about your leads: '.Str::lcfirst(self::firstProblem($needed)),
            'needed' => $needed,
            'extra' => [$this->events($counts), $this->leadIds((int) $connection->tenant_id), $this->consent($settings), $this->testCode($secrets)],
            'extra_title' => 'For better results (optional)',
        ];
    }

    /**
     * @param  array<string, mixed>  $health
     * @param  array<string, string>  $secrets
     * @param  array<string, mixed>  $state
     * @return Row
     */
    private function token(object $connection, array $health, array $secrets, array $state): array
    {
        $how = [
            'In Meta Business settings open Users → System users and add a system user with the Admin role.',
            'Press “Assign assets” and give it your Facebook page and your ad account with full control.',
            'Press “Generate new token”, choose your app and set the expiry to “Never”.',
            'Tick these permissions: '.implode(', ', array_keys(MetaAssets::PERMISSIONS)).'.',
            'Paste the token under “Access token” and press Save & check.',
        ];
        $expires = (int) ($health['expires_at'] ?? 0);
        $owner = 'Works, owned by '.(($health['token_owner'] ?? '') ?: 'your system user');
        [$status, $now] = match (true) {
            $this->vault->unreadable($connection->credentials_encrypted) => ['warn', IntegrationCredentialVault::UNREADABLE],
            ($secrets['access_token'] ?? '') === '' => ['todo', 'Not added yet.'],
            $connection->status === 'needs_attention' || ($health['token_ok'] ?? true) === false => ['warn', $connection->last_check_message ?: 'Meta refused the saved token.'],
            $expires > 0 && $expires < now()->addDays(self::TOKEN_WARNING_DAYS)->timestamp => ['warn', $owner.', but it stops working on '.self::day($expires).'.'],
            $expires > 0 => ['ok', $owner.', until '.self::day($expires).'.'],
            $health === [] && $state['ok_at'] === 0 => ['warn', 'Saved, but not checked yet. Press “Check connection”.'],
            default => ['ok', $owner.'.'],
        };

        return self::row($status, 'Access token', $now, 'No lead can be read from Meta. Everything else depends on it.', $how, self::SYSTEM_USERS);
    }

    /**
     * @param  array<string, mixed>  $health
     * @return Row
     */
    private function permissions(array $health): array
    {
        $missing = is_array($health['missing_permissions'] ?? null) ? $health['missing_permissions'] : [];
        $explained = array_map(static fn (string $name): string => $name.' ('.(MetaAssets::PERMISSIONS[$name] ?? 'other').')', $missing);
        [$state, $now] = match (true) {
            $health === [] => ['todo', 'Checked as soon as an access token is saved.'],
            $missing === [] => ['ok', 'All granted.'],
            array_intersect($missing, self::NEEDED_PERMISSIONS) !== [] => ['warn', 'Missing: '.implode(', ', $explained).'.'],
            default => ['off', 'Leads can be read. Missing: '.implode(', ', $explained).'.'],
        };

        return self::row($state, 'Permissions of the token', $now, 'Meta refuses exactly the part a permission is for.', [
            'Generate the token again and tick every permission: '.implode(', ', array_keys(MetaAssets::PERMISSIONS)).'.',
            'Save the new token under “Access token”.',
        ], self::SYSTEM_USERS);
    }

    /**
     * @param  array<int|string, array<string, mixed>>  $pages
     * @param  array<int|string, array<string, mixed>>  $on
     * @return Row
     */
    private function pages(array $pages, array $on): array
    {
        $names = Str::limit(implode(', ', array_map(static fn (array $page): string => (string) ($page['name'] ?? 'Facebook page'), $on)), 90);
        $off = count($pages) - count($on);
        [$state, $now, $how] = match (true) {
            $pages === [] => ['todo', 'No page is visible to the token.', ['In Meta Business settings give the system user your Facebook page (Assign assets).', 'Press “Find pages” next to “Facebook pages”.']],
            $on === [] => ['todo', count($pages).' '.Str::plural('page', count($pages)).' found, none is switched on.', ['Switch “New leads” on next to your page.']],
            default => ['ok', 'On: '.$names.'.'.($off > 0 ? ' '.$off.' more '.Str::plural('page', $off).' switched off.' : ''), ['Switch “New leads” on or off next to each page.']],
        };

        return self::row($state, 'Facebook page', $now, 'Leads of a page that is off are not brought in.', $how);
    }

    /**
     * @param  array<int|string, array<string, mixed>>  $on
     * @return Row
     */
    private function forms(array $on): array
    {
        $forms = array_merge(...array_values(array_map(static fn (array $page): array => array_values(is_array($page['forms'] ?? null) ? $page['forms'] : []), $on)));
        $active = array_filter($forms, static fn (array $form): bool => ($form['status'] ?? 'ACTIVE') === 'ACTIVE');
        $capturing = array_filter($active, static fn (array $form): bool => (bool) ($form['capture'] ?? true));
        $off = count($active) - count($capturing);
        [$state, $now, $how] = match (true) {
            $active === [] => ['todo', $on === [] ? 'Shown when a page is switched on.' : 'No active Instant Form was found on the page.', ['Create an Instant Form for your lead ad in Meta Ads Manager.', 'It appears here by itself within a few minutes.']],
            $capturing === [] => ['todo', 'Capture is off for all '.count($active).' forms.', ['Open “Forms” of your page and switch Capture on.']],
            default => ['ok', count($capturing).' '.Str::plural('form', count($capturing)).' with Capture on.'.($off > 0 ? ' '.$off.' switched off.' : '').' A new form in Meta joins by itself.', ['Open “Forms” of your page to switch single forms on or off.']],
        };

        return self::row($state, 'Instant Forms', $now, 'Leads of a form with Capture off are not brought in.', $how);
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  array<int|string, array<string, mixed>>  $on
     * @return Row
     */
    private function fetching(object $connection, array $state, array $on, bool $cron, bool $setUp): array
    {
        $trouble = null;
        foreach (array_intersect_key($state['pages'], $on) as $page) {
            $trouble ??= $page['trouble'] ?? $page['leads'] ?? null;
        }
        $last = $state['ok_at'] > 0 ? ' Last checked '.self::ago($state['ok_at']).'.' : '';
        $rhythm = $cron ? 'every minute' : 'every 5 minutes while someone has the app open';
        [$status, $now, $how] = match (true) {
            $connection->status === 'paused' => ['warn', 'Paused.'.$last, ['Press “Resume” at the top.']],
            ! $setUp => ['todo', 'Starts by itself when the steps above are done.'.$last, []],
            $trouble !== null && $trouble['kind'] !== 'away' => ['warn', $trouble['message'].$last, match ($trouble['kind']) {
                'permission' => ['Check the permissions above.', 'In Meta Business settings → Integrations → Leads access, allow your system user or app to read the leads of the page.', 'Press “Check connection”.'],
                'busy' => ['Nothing to do: the check goes on by itself in a few minutes.'],
                default => ['Press “Check connection”. If it stays, save a new access token.'],
            }],
            ! $cron && ! config('queue.web_pump', true) => ['warn', 'Nothing starts the check on this server.'.$last, ['Open a support ticket and ask for the server cron job.']],
            $cron && $last !== '' && $state['ok_at'] < now()->subMinutes(15)->timestamp => ['warn', 'The check has stopped.'.$last, ['Press “Check connection”.', 'If it stays, open a support ticket.']],
            default => ['ok', 'On, '.$rhythm.'.'.($last ?: ' The first check runs in a moment.'), []],
        };

        return self::row($status, 'Automatic fetch', $now, 'New leads would only come in with “Fetch last 30 days”.', $how);
    }

    /** @return Row only on or off: the SaaS Admin runs one cron job for all studios, so there is nothing to connect here */
    private function cronJob(bool $running): array
    {
        return self::row($running ? 'ok' : 'off', 'Server cron job', $running
            ? 'New leads arrive within a minute, day and night.'
            : 'New leads arrive every 5 minutes while someone has the app open. Leads from the time in between come in when it is opened again.', '', []);
    }

    /**
     * @param  array<string, mixed>  $settings
     * @param  array<string, mixed>  $health
     * @param  array<string, string>  $secrets
     * @param  array<string, mixed>  $hook
     * @return Row
     */
    private function appSecret(array $settings, array $health, array $secrets, array $hook): array
    {
        $tokenApp = (string) ($health['app_id'] ?? '');
        $app = ($health['app_name'] ?? '') !== '' ? '“'.$health['app_name'].'”, the app your token was made with' : 'the app your token was made with';
        $refused = ($hook['refused'] ?? null) !== null ? self::ago((int) $hook['refused']) : null;
        [$state, $now] = match (true) {
            ($secrets['app_secret'] ?? '') === '' => $refused === null ? ['off', 'Not added.'] : ['warn', 'Not added, so a notification from Meta was refused '.$refused.'.'],
            $refused !== null && ($hook['why'] ?? '') === 'wrong_secret' => ['warn', 'A notification from Meta was refused '.$refused.': the App Secret belongs to another app.'],
            $tokenApp !== '' && ! in_array((string) ($settings['app_id'] ?? ''), ['', $tokenApp], true) => ['warn', 'The App ID here is not the app your token was made with ('.$tokenApp.').'],
            default => ['ok', 'Saved.'],
        };

        return self::row($state, 'App ID and App Secret', $now, 'Meta cannot announce a lead within seconds. Leads still come in with the automatic fetch.', [
            'Open Meta for Developers → My Apps and choose '.$app.'.',
            'Open App settings → Basic. Copy the App ID and press “Show” for the App Secret.',
            'Paste both under “Meta app and webhook” and press Check & save.',
        ], self::DEVELOPERS);
    }

    /**
     * @param  array<string, mixed>  $hook
     * @return Row
     */
    private function webhook(array $hook, bool $hasSecret): array
    {
        [$state, $now] = match (true) {
            ! empty($hook['received']) => ['ok', 'Working. Last notification '.self::ago((int) $hook['received']).'.'],
            ! empty($hook['verified']) => ['ok', 'Connected '.self::ago((int) $hook['verified']).'. No lead was announced yet.'],
            default => ['off', $hasSecret ? 'Meta has not called this address yet.' : 'Not set up. Add the App Secret first.'],
        };

        return self::row($state, 'Webhook in Meta', $now, 'Leads come in with the automatic fetch instead of within seconds.', [
            'In your Meta app open Webhooks and choose the object “Page”.',
            'Paste the Callback URL and the Verify token from “Webhook setup in Meta” and press Verify and save.',
            'Press Subscribe next to “leadgen”.',
        ], self::DEVELOPERS);
    }

    /**
     * @param  array<int|string, array<string, mixed>>  $on
     * @return Row
     */
    private function subscription(array $on): array
    {
        $subscribed = count(array_filter($on, static fn (array $page): bool => ! empty($page['subscribed'])));

        return self::row($on !== [] && $subscribed === count($on) ? 'ok' : 'off', 'Page subscription',
            $on === [] ? 'Switch a page on first.' : $subscribed.' of '.count($on).' '.Str::plural('page', count($on)).' subscribed.',
            'Meta does not announce leads of this page. They still come in with the automatic fetch.', ['Press “Subscribe” next to the page.']);
    }

    /** @return Counts when the last event was accepted, and the events of the last 30 days */
    private function counts(object $connection): array
    {
        $row = DB::table('integration_conversion_deliveries')->where('tenant_id', $connection->tenant_id)->where('connection_id', $connection->id)->where('is_test', false)
            ->selectRaw("MAX(CASE WHEN status = 'sent' THEN sent_at END) AS last_sent, COALESCE(SUM(status = 'sent' AND occurred_at >= ?), 0) AS sent,
                COALESCE(SUM(status = 'waiting'), 0) AS waiting, COALESCE(SUM(status = 'rejected' AND occurred_at >= ?), 0) AS rejected", [now()->subDays(30), now()->subDays(30)])->first();

        return ['last' => $row->last_sent ?? null, 'sent' => (int) ($row->sent ?? 0), 'waiting' => (int) ($row->waiting ?? 0), 'rejected' => (int) ($row->rejected ?? 0)];
    }

    /**
     * @param  Counts  $counts
     * @return Row
     */
    private function events(array $counts): array
    {
        $now = $counts['last'] === null ? 'No event was sent yet.' : 'Last event '.CarbonImmutable::parse($counts['last'], 'UTC')->diffForHumans().', '.$counts['sent'].' in the last 30 days.';
        $now .= $counts['waiting'] > 0 ? ' '.$counts['waiting'].' waiting.' : '';
        $now .= $counts['rejected'] > 0 ? ' '.$counts['rejected'].' refused by Meta.' : '';

        return self::row($counts['rejected'] > 0 ? 'warn' : ($counts['last'] === null ? 'off' : 'ok'), 'Events sent', $now, 'Meta only learns from events it has accepted.', $counts['rejected'] > 0
            ? ['Read the reason next to the event under “Conversions”.', 'Press “Retry failed” there.']
            : ['Move a lead from a Meta ad to a reported stage. The event appears under “Conversions”.']);
    }

    /** @return Row */
    private function leadIds(int $tenantId): array
    {
        $on = DB::table('integration_connections')->where('tenant_id', $tenantId)->where('provider', 'meta_ads')->where('status', 'connected')->exists();

        return self::row($on ? 'ok' : 'off', 'Meta Lead Ads', $on ? 'Connected. Leads carry Meta’s own lead ID.' : 'Not connected.',
            'Meta finds the person only by phone, email or click ID, so fewer events are matched.', ['Connect the “Meta Lead Ads” card.'],
            ['label' => 'Open Meta Lead Ads', 'url' => route('workspace.integrations.provider', ['provider' => 'meta_ads'])]);
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return Row
     */
    private function consent(array $settings): array
    {
        $needed = (bool) ($settings['require_consent'] ?? true);

        return self::row('ok', 'Consent', $needed ? 'Only leads with recorded consent are sent. Leads from Meta forms count as consented.' : 'Leads with unknown consent are sent too. A lead that refused is never sent.',
            $needed ? 'Leads without recorded consent are listed as Skipped.' : 'Your privacy policy must cover this.', ['Change it with “Require recorded ad-data consent”.']);
    }

    /**
     * @param  array<string, string>  $secrets
     * @return Row
     */
    private function testCode(array $secrets): array
    {
        $saved = ! empty($secrets['test_event_code']);

        return self::row($saved ? 'ok' : 'off', 'Test event code', $saved ? 'Saved. Test events appear in Events Manager.' : 'Not added.',
            '“Send test event” then only checks the token and sends nothing. Real events are not affected.', [
                'Open Events Manager → your dataset → Test events and copy the code.',
                'Paste it under “Dataset” and press Save.',
            ], self::EVENTS_MANAGER);
    }

    /**
     * @param  'ok'|'todo'|'warn'|'off'  $state
     * @param  list<string>  $how
     * @param  ?array{label: string, url: string}  $link
     * @return Row
     */
    private static function row(string $state, string $name, string $now, string $without, array $how, ?array $link = null): array
    {
        return ['state' => $state, 'name' => $name, 'now' => $now, 'without' => $without, 'how' => $how, 'link' => $link];
    }

    /** @param  list<Row>  $rows */
    private static function allFine(array $rows): bool
    {
        return array_intersect(array_column($rows, 'state'), ['todo', 'warn']) === [];
    }

    /** @param  list<Row>  $rows */
    private static function firstProblem(array $rows): string
    {
        foreach ($rows as $row) {
            if (in_array($row['state'], ['todo', 'warn'], true)) {
                return $row['name'].' – '.$row['now'];
            }
        }

        return '';
    }

    private static function ago(int $timestamp): string
    {
        return CarbonImmutable::createFromTimestamp($timestamp)->diffForHumans();
    }

    private static function day(int $timestamp): string
    {
        return DisplayTime::format(CarbonImmutable::createFromTimestamp($timestamp), 'd M Y');
    }
}
