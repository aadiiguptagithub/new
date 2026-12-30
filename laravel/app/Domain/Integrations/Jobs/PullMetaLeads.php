<?php

namespace App\Domain\Integrations\Jobs;

use App\Domain\Entitlements\PlanConflict;
use App\Domain\Integrations\InboundLeadProcessor;
use App\Domain\Integrations\IntegrationCredentialVault;
use App\Domain\Integrations\IntegrationPlan;
use App\Domain\Integrations\MetaAutoSync;
use App\Domain\Integrations\MetaAway;
use App\Domain\Integrations\MetaGraph;
use App\Domain\Integrations\MetaPages;
use App\Domain\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Batchable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/** Fetches the leads of one Instant Form since a given time, fifty at a time. Known leads are skipped. */
final class PullMetaLeads implements ShouldQueue
{
    use Batchable, Queueable;

    private const FIELDS = 'id,created_time,ad_id,ad_name,adset_id,adset_name,campaign_id,campaign_name,form_id,platform,is_organic,field_data';

    /** For accounts without access to the ads. */
    private const FEWER_FIELDS = 'id,created_time,ad_id,adset_id,campaign_id,form_id,field_data';

    /** After this time a batch that still has jobs is taken for lost, so a new one may start. */
    private const LOST_AFTER_MINUTES = 60;

    public int $tries = 3;

    public int $timeout = 50;

    public array $backoff = [30, 120];

    /** An earlier part of this fetch had a lead that could not be saved. */
    public bool $stumbled = false;

    public function __construct(
        public int $tenantId,
        public int $connectionId,
        public string $pageId,
        public string $formId,
        public int $since,
        public bool $manual,
        public ?string $after = null,
        /** Lead total Meta showed when this fetch was planned, and when that was; set by the automatic check. */
        public ?int $seenCount = null,
        public ?int $seenAt = null,
    ) {}

    public static function start(object $row, ?string $pageId = null, bool $manual = false, ?string $formId = null, int $minutes = 1440): ?string
    {
        if ($row->status !== 'connected' || $row->provider !== 'meta_ads') {
            return null;
        }
        $pages = MetaPages::of($row);
        $since = $manual ? now()->subDays(30)->timestamp : now()->subMinutes($minutes)->timestamp;
        $jobs = [];
        foreach ($pages as $id => $page) {
            if (($pageId !== null && (string) $id !== $pageId) || ! ($manual ? $page['enabled'] ?? true : MetaPages::fetches($pages, $id))) {
                continue;
            }
            foreach ($page['forms'] ?? [] as $key => $form) {
                if (($formId !== null && (string) $key !== $formId) || ! ($form['capture'] ?? true)
                    || (! $manual && ($form['status'] ?? 'ACTIVE') !== 'ACTIVE')) {
                    continue;
                }
                $jobs[] = new self($row->tenant_id, $row->id, (string) $id, (string) $key, $since, $manual);
            }
        }

        return self::dispatchOnce(self::key($row, $manual ? $pageId : null), $jobs);
    }

    /**
     * Fetches only the given forms, for the automatic check. It remembers itself which forms are on their way.
     *
     * @param  list<array{page: string, form: string, since: int, count: ?int, at: int}>  $forms
     */
    public static function startForms(object $row, array $forms): void
    {
        if ($forms !== []) {
            Bus::batch(array_map(static fn (array $form): self => new self(
                $row->tenant_id, $row->id, $form['page'], $form['form'], $form['since'], false, seenCount: $form['count'], seenAt: $form['at'],
            ), $forms))->onQueue('integrations')->allowFailures()->dispatch();
        }
    }

    /** Whether a fetch the automatic check planned at this time still waits for its turn. A slow queue is not a lost one. */
    public static function isWaiting(int $connectionId, int $plannedAt): bool
    {
        $settings = config('queue.connections.database');

        // The payload is JSON around a serialized job, so each quote in it is two characters.
        return DB::connection($settings['connection'])->table($settings['table'])->where('queue', 'integrations')
            ->where('payload', 'like', '%PullMetaLeads%')
            ->where('payload', 'like', '%connectionId__;i:'.$connectionId.';%')
            ->where('payload', 'like', '%seenAt__;i:'.$plannedAt.';%')->exists();
    }

    /** @param  list<self>  $jobs */
    private static function dispatchOnce(string $key, array $jobs): ?string
    {
        if ($jobs === []) {
            return null;
        }

        return Cache::lock($key.':dispatch', 60)->block(3, function () use ($key, $jobs) {
            $previous = self::progress($key);
            if ($previous && ! $previous['done']) {
                return $previous['id'];
            }
            $batch = Bus::batch($jobs)->onQueue('integrations')->allowFailures()->dispatch();
            Cache::put($key, $batch->id, now()->addHours(12));

            return $batch->id;
        });
    }

    public static function key(object $row, ?string $pageId): string
    {
        return "meta-pull:{$row->tenant_id}:{$row->id}:".($pageId ?? 'recent');
    }

    public static function progress(string $key): ?array
    {
        $id = Cache::get($key);
        $batch = $id ? Bus::findBatch($id) : null;
        if (! $batch) {
            return null;
        }

        return ['id' => $id, 'done' => $batch->pendingJobs <= $batch->failedJobs || $batch->createdAt->lt(now()->subMinutes(self::LOST_AFTER_MINUTES)),
            'failed' => $batch->failedJobs, 'total' => $batch->totalJobs, 'processed' => $batch->processedJobs(),
            // Nothing picked up after a few minutes: the page tells the person to keep it open.
            'stalled' => $batch->processedJobs() === 0 && $batch->createdAt->lt(now()->subMinutes(3))];
    }

    public function handle(InboundLeadProcessor $processor, IntegrationCredentialVault $vault, TenantContext $context): void
    {
        $context->clear();
        try {
            $context->set($this->tenantId);
            $this->pull($processor, $vault);
        } finally {
            $context->clear();
        }
    }

    public function failed(?Throwable $exception): void
    {
        if ($this->byCheck()) {
            MetaAutoSync::unread($this->connectionId, $this->formId, $this->seenCount, $exception instanceof MetaAway);
        }
    }

    private function pull(InboundLeadProcessor $processor, IntegrationCredentialVault $vault): void
    {
        $row = DB::table('integration_connections')->where('tenant_id', $this->tenantId)
            ->where('id', $this->connectionId)->where('provider', 'meta_ads')->where('status', 'connected')->first();
        if (! $row || ! IntegrationPlan::allows($this->tenantId, 'meta_integration')) {
            return;
        }
        $pages = MetaPages::of($row);
        $page = $pages[$this->pageId] ?? null;
        $form = $page['forms'][$this->formId] ?? null;
        if (! $form || ! ($form['capture'] ?? true) || ! ($this->manual ? $page['enabled'] ?? true : MetaPages::fetches($pages, $this->pageId))) {
            return;
        }
        if ($this->byCheck() && $this->after === null && MetaAutoSync::covered($row, $this->formId, (int) $this->seenAt)) {
            return;
        }
        $token = MetaPages::token($vault->decrypt($row->credentials_encrypted), $this->pageId);
        if ($token === '') {
            throw new RuntimeException($vault->unreadable($row->credentials_encrypted) ? IntegrationCredentialVault::UNREADABLE : 'Missing Meta access token.');
        }
        ['leads' => $leads, 'after' => $after, 'trouble' => $trouble] = $this->ask($token);
        MetaAutoSync::noteFetch($row, $this->pageId, $trouble);
        if ($trouble !== null) {
            // Only a short outage is worth the retries of the queue. They are planned here and not by an exception,
            // which would put a whole error report in the log for every form and every try.
            if ($trouble['kind'] === 'away') {
                MetaGraph::noteOutage($trouble['message']);
                if ($this->attempts() < $this->tries) {
                    $this->release($this->backoff[$this->attempts() - 1]);

                    return;
                }
            }
            $this->fail($trouble['kind'] === 'away' ? new MetaAway($trouble['message']) : new RuntimeException($trouble['message']));

            return;
        }
        $stumbled = $this->stumbled;
        // Meta lists the newest first; they are saved in the order they were filled in.
        foreach (array_reverse($this->unknown($row, $leads)) as $lead) {
            try {
                $this->save($processor, $row, $lead);
            } catch (PlanConflict) {
                // Meta sent this lead before with other answers: the first one stays.
            } catch (Throwable $exception) {
                // One lead that cannot be saved must not hold back the others.
                report($exception);
                $stumbled = true;
            }
        }
        if ($after !== null) {
            $next = new self($this->tenantId, $this->connectionId, $this->pageId, $this->formId, $this->since, $this->manual, $after, $this->seenCount, $this->seenAt);
            $next->stumbled = $stumbled;
            $this->batch()->add([$next]);
        } elseif ($this->byCheck()) {
            $stumbled
                ? MetaAutoSync::stumbled($this->connectionId, $this->formId, $this->seenCount, (int) $this->seenAt)
                : MetaAutoSync::remember($this->connectionId, $this->formId, $this->seenCount, (int) $this->seenAt);
        } elseif ($stumbled) {
            $this->fail(new RuntimeException('Some Meta leads could not be saved.'));
        }
    }

    private function byCheck(): bool
    {
        return $this->seenAt !== null;
    }

    /** @return array{leads: list<array<string, mixed>>, after: ?string, trouble: ?array{kind: string, message: string}} */
    private function ask(string $token): array
    {
        $failed = static fn (array $trouble): array => ['leads' => [], 'after' => null, 'trouble' => $trouble];
        $query = array_filter([
            'fields' => self::FIELDS,
            'filtering' => json_encode([['field' => 'time_created', 'operator' => 'GREATER_THAN', 'value' => $this->since]], JSON_THROW_ON_ERROR),
            'limit' => 50,
            'after' => $this->after,
        ], static fn (mixed $value): bool => $value !== null);
        try {
            $response = MetaGraph::client($token)->get(MetaGraph::url($this->formId, 'leads'), $query);
            if (! $response->successful() && in_array(MetaGraph::trouble($response)['kind'], ['other', 'permission'], true)) {
                $response = MetaGraph::client($token)->get(MetaGraph::url($this->formId, 'leads'), ['fields' => self::FEWER_FIELDS] + $query);
            }
        } catch (ConnectionException $exception) {
            return $failed(MetaGraph::unreachable($exception));
        }
        if (! $response->successful() || ! is_array($response->json('data'))) {
            return $failed(MetaGraph::trouble($response));
        }
        $after = null;
        if ($response->json('paging.next')) {
            $after = $response->json('paging.cursors.after');
            if (! is_string($after) || $after === '' || $after === $this->after) {
                throw new RuntimeException('Invalid Meta pagination cursor.');
            }
        }

        return ['leads' => array_values(array_filter($response->json('data'), is_array(...))), 'after' => $after, 'trouble' => null];
    }

    /**
     * The leads that are not in yet. A person who asks for the last 30 days also gets another try for leads that
     * were skipped earlier, for example while the form was paused.
     *
     * @param  list<array<string, mixed>>  $leads
     * @return list<array<string, mixed>>
     */
    private function unknown(object $row, array $leads): array
    {
        $receipts = DB::table('integration_webhook_receipts')->where('tenant_id', $this->tenantId)
            ->where('connection_id', $row->id)->whereIn('external_event_id', array_column($leads, 'id'));
        if ($this->manual) {
            (clone $receipts)->whereNull('lead_id')->whereIn('status', ['skipped', 'failed', 'discovered'])->delete();
        }
        $known = $receipts->pluck('external_event_id')->flip();

        return array_values(array_filter($leads, fn (array $lead): bool => ! empty($lead['id']) && ! isset($known[$lead['id']])
            && (string) ($lead['form_id'] ?? $this->formId) === $this->formId
            && (! isset($lead['created_time']) || strtotime($lead['created_time']) >= $this->since)));
    }

    /** @param  array<string, mixed>  $lead */
    private function save(InboundLeadProcessor $processor, object $row, array $lead): void
    {
        $answers = self::answers($lead);
        if ($answers !== []) {
            $processor->ingest(
                connection: $row,
                externalEventId: (string) $lead['id'],
                externalFormId: $this->formId,
                rawFields: $answers,
                rawAttribution: self::attribution($lead, $this->pageId, $this->formId),
                consentState: 'granted',
                autoCreateMapping: true,
                discoveredStatus: 'creating_leads',
                submittedAt: self::filledInAt($lead),
            );
        }
    }

    /**
     * What the person filled in, by question.
     *
     * @param  array<string, mixed>  $lead
     * @return array<string, string>
     */
    public static function answers(array $lead): array
    {
        $answers = [];
        foreach (is_array($lead['field_data'] ?? null) ? $lead['field_data'] : [] as $field) {
            if (is_array($field) && ! empty($field['name'])) {
                $values = array_map(static fn (mixed $value): string => is_scalar($value) ? trim((string) $value) : '', is_array($field['values'] ?? null) ? $field['values'] : []);
                $answers[(string) $field['name']] = implode(', ', array_filter($values, static fn (string $value): bool => $value !== ''));
            }
        }

        return $answers;
    }

    /**
     * When the person sent the form. A lead that is fetched hours later keeps its real time in the lead list.
     *
     * @param  array<string, mixed>  $lead
     */
    public static function filledInAt(array $lead): ?CarbonImmutable
    {
        $time = (int) strtotime((string) ($lead['created_time'] ?? ''));

        return $time > 0 && $time <= now()->timestamp ? CarbonImmutable::createFromTimestamp($time, 'UTC') : null;
    }

    /**
     * Which page, form, ad and campaign the lead came from.
     *
     * @param  array<string, mixed>  $lead
     * @return array<string, string>
     */
    public static function attribution(array $lead, string $pageId, string $formId): array
    {
        return array_filter([
            'external_lead_id' => (string) $lead['id'],
            'page_id' => $pageId,
            'form_id' => $formId,
            'ad_id' => (string) ($lead['ad_id'] ?? ''),
            'ad_name' => (string) ($lead['ad_name'] ?? ''),
            'ad_set_id' => (string) ($lead['adset_id'] ?? ''),
            'ad_set_name' => (string) ($lead['adset_name'] ?? ''),
            'campaign_id' => (string) ($lead['campaign_id'] ?? ''),
            'campaign_name' => (string) ($lead['campaign_name'] ?? ''),
            'platform' => (string) ($lead['platform'] ?? ''),
            'is_organic' => array_key_exists('is_organic', $lead) ? (! empty($lead['is_organic']) ? '1' : '0') : '',
        ], static fn (string $value): bool => $value !== '');
    }

    /** One lead with all its details, or with fewer when the ads may not be read. */
    public static function leadQuery(bool $everything = true): array
    {
        return ['fields' => $everything ? self::FIELDS : self::FEWER_FIELDS];
    }
}
