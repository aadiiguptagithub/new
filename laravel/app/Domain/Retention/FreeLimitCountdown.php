<?php

namespace App\Domain\Retention;

use App\Domain\Platform\Actions\RecordPlatformAudit;
use App\Domain\Platform\Actions\SaasEmails;
use App\Domain\Tenancy\TenantContext;
use App\Support\DisplayTime;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Follows every company without a paid plan that keeps more than the Free plan allows: tells its owner, counts the
 * days, and deletes the oldest data when SaaS Admin chose that. It stops by itself once the company pays.
 *
 * Nothing is deleted before the owner really heard of it (an email that was sent, or the pop-up in the CRM) and
 * had every promised day, with a last warning at least one day before.
 *
 * @phpstan-import-type Excess from FreeLimitExcess
 */
class FreeLimitCountdown
{
    /** Days before the deletion on which the owner is reminded by email. */
    public const REMINDERS = [7, 3, self::LAST_WARNING];

    private const LAST_WARNING = 1;

    /** Seconds one run may spend deleting. The next run goes on where this one stopped. */
    private const SECONDS = 50;

    public function __construct(
        private FreeLimitRules $rules,
        private FreeLimitExcess $excess,
        private OldDataCleanup $cleanup,
        private SaasEmails $emails,
        private RecordPlatformAudit $audit,
        private TenantContext $context,
    ) {}

    /** @return array{following: int, stopped: int, cleaned: int} */
    public function run(int $seconds = self::SECONDS): array
    {
        $result = ['following' => 0, 'stopped' => 0, 'cleaned' => 0];
        if (! $this->rules->on()) {
            return $result;
        }
        $over = $this->excess->all();
        foreach ($over as $tenantId => $excess) {
            $result['following'] += (int) DB::transaction(fn (): bool => $this->follow($tenantId, $excess), 3);
        }
        foreach ($this->running()->pluck('tenant_id') as $tenantId) {
            if (! isset($over[(int) $tenantId])) {
                $this->stop((int) $tenantId);
                $result['stopped']++;
            }
        }
        if ($this->rules->deletes()) {
            $until = microtime(true) + $seconds;
            foreach ($this->due()->orderBy('delete_after')->pluck('tenant_id') as $tenantId) {
                if (microtime(true) >= $until) {
                    break;
                }
                $result['cleaned'] += (int) $this->clean((int) $tenantId, $until);
            }
        }

        return $result;
    }

    /**
     * The running countdown of the studio this page belongs to, or null.
     *
     * @return ?object{id: int, data: string, deletes_on: ?string, to_delete: string}
     */
    public function current(): ?object
    {
        if (! $this->rules->on()) {
            return null;
        }
        $page = app()->bound('request') && request()->attributes->get('_active_http_dispatch') === true ? request()->attributes : null;
        $key = 'over_limit_notice:'.$this->context->id();
        if ($page?->has($key)) {
            return $page->get($key);
        }
        $row = $this->excess->studios($this->context->id())->join(FreeLimitRules::TABLE.' as notice', 'notice.tenant_id', '=', 't.id')
            ->where('notice.exempt', false)->whereNotNull('notice.started_at')->first(['notice.id', 'notice.excess', 'notice.delete_after']);
        $excess = $row === null ? [] : self::decode($row->excess);
        $current = $excess === [] ? null : (object) [
            'id' => (int) $row->id, 'data' => FreeLimitExcess::inWords($excess),
            'deletes_on' => $row->delete_after === null ? null : DisplayTime::format($row->delete_after, 'd M Y'), 'to_delete' => FreeLimitExcess::toDelete($excess),
        ];
        $page?->set($key, $current);

        return $current;
    }

    /** Whether the pop-up opens now: once a day for each owner. Opening it counts as having told them. */
    public function show(int $userId): bool
    {
        $current = $this->current();
        $today = CarbonImmutable::now(DisplayTime::timezone());
        if ($current === null || ! Cache::add('over-limit:'.$current->id.':'.$userId.':'.$today->toDateString(), 1, $today->endOfDay())) {
            return false;
        }
        DB::transaction(function () use ($current): void {
            $row = DB::table(FreeLimitRules::TABLE)->where('id', $current->id)->lockForUpdate()->first();
            if ($row !== null && $row->started_at !== null) {
                $this->told($row, CarbonImmutable::now('UTC'));
            }
        }, 3);

        return true;
    }

    /** SaaS Admin leaves the company alone, or counts it again. Counting always starts from the first day. */
    public function exempt(int $tenantId, bool $exempt): void
    {
        DB::table(FreeLimitRules::TABLE)->upsert([['tenant_id' => $tenantId, 'exempt' => $exempt, 'created_at' => now(), 'updated_at' => now()] + self::blank()],
            ['tenant_id'], ['exempt', 'updated_at', ...array_keys(self::blank())]);
    }

    /** Puts the date of a running countdown off. Returns the new date, or null when no date is running. */
    public function extend(int $tenantId, int $days): ?CarbonImmutable
    {
        return DB::transaction(function () use ($tenantId, $days): ?CarbonImmutable {
            $row = DB::table(FreeLimitRules::TABLE)->where('tenant_id', $tenantId)->where('exempt', false)->whereNotNull('delete_after')->lockForUpdate()->first();
            if ($row === null) {
                return null;
            }
            $date = max(self::time($row->delete_after), CarbonImmutable::now('UTC'))->addDays($days);
            DB::table(FreeLimitRules::TABLE)->where('id', $row->id)->update(['delete_after' => $date, 'warned_days' => null, 'updated_at' => now()]);

            return $date;
        }, 3);
    }

    /** Another rule was chosen: every company starts again, so nobody loses data by a promise made under the old one. */
    public function restart(): void
    {
        if (FreeLimitRules::available()) {
            $this->running()->update(self::blank() + ['updated_at' => now()]);
        }
    }

    /** @param Excess $excess */
    private function follow(int $tenantId, array $excess): bool
    {
        $rows = DB::table(FreeLimitRules::TABLE);
        $row = (clone $rows)->where('tenant_id', $tenantId)->lockForUpdate()->first();
        if ($row !== null && $row->exempt) {
            return false;
        }
        $now = CarbonImmutable::now('UTC')->startOfSecond();
        if ($row === null || $row->started_at === null) {
            $days = $this->rules->days();
            $start = ['excess' => json_encode($excess, JSON_THROW_ON_ERROR), 'started_at' => $now, 'delete_after' => $this->rules->deletes() ? $now->addDays($days) : null,
                'warned_days' => $days <= self::REMINDERS[0] ? self::REMINDERS[0] : null, 'deleted' => null, 'deleted_at' => null, 'told_at' => null, 'updated_at' => $now];
            $rows->updateOrInsert(['tenant_id' => $tenantId], $start + ($row === null ? ['created_at' => $now] : []));
            $this->tell($tenantId, $start, $excess, 'first');

            return true;
        }
        (clone $rows)->where('id', $row->id)->update(['excess' => json_encode($excess, JSON_THROW_ON_ERROR), 'updated_at' => $now]);
        if ($row->delete_after === null) {
            return true;
        }
        if ($row->told_at === null && ($sent = $this->mailSentAt($row)) !== null) {
            $row = $this->told($row, $sent);
        }
        $this->remind($row, $excess, $now);

        return true;
    }

    /** @param Excess $excess */
    private function remind(object $row, array $excess, CarbonImmutable $now): void
    {
        $date = self::time($row->delete_after);
        $warned = $row->warned_days === null ? PHP_INT_MAX : (int) $row->warned_days;
        if ($date <= $now && $row->told_at === null) {
            // Nobody heard of it yet: the date waits, see told().
            return;
        }
        $due = array_filter(self::REMINDERS, static fn (int $days): bool => $date <= $now->addDays($days) && $days < $warned);
        if ($due !== []) {
            // After the last warning there is always one whole day.
            $date = in_array(self::LAST_WARNING, $due, true) ? max($date, $now->addDays(self::LAST_WARNING)) : $date;
            $change = ['delete_after' => $date, 'warned_days' => min($due)];
            DB::table(FreeLimitRules::TABLE)->where('id', $row->id)->update($change);
            $this->tell((int) $row->tenant_id, $change + ['started_at' => self::time($row->started_at)], $excess, (string) min($due));
        }
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  Excess  $excess
     */
    private function tell(int $tenantId, array $row, array $excess, string $moment): void
    {
        $date = $row['delete_after'];
        $event = $this->event($row['started_at']).($date === null ? '0' : $date->getTimestamp()).':'.$moment;
        $bindings = ['notice' => $date?->toDateTimeString(), 'data' => FreeLimitExcess::inWords($excess)];
        $this->emails->enqueue($tenantId, $date === null ? 'over-limit' : 'over-limit-deletion', $event, $date === null ? $bindings
            : $bindings + ['date' => DisplayTime::format($date->toDateTimeString(), 'd F Y'), 'deleted' => FreeLimitExcess::toDelete($excess)]);
    }

    /** From here on the owner knows. Told late, they still get every day that was promised. */
    private function told(object $row, CarbonImmutable $at): object
    {
        if ($row->told_at !== null || $row->delete_after === null) {
            return $row;
        }
        $change = ['told_at' => $at];
        if ($at > self::time($row->started_at)->addDay() && ($full = $at->addDays($this->rules->days())) > self::time($row->delete_after)) {
            $change += ['delete_after' => $full, 'warned_days' => null];
        }
        DB::table(FreeLimitRules::TABLE)->where('id', $row->id)->update($change);

        return DB::table(FreeLimitRules::TABLE)->where('id', $row->id)->firstOrFail();
    }

    private function mailSentAt(object $row): ?CarbonImmutable
    {
        $sent = DB::table('saas_email_outbox')->where('tenant_id', $row->tenant_id)->where('event_key', 'like', $this->event(self::time($row->started_at)).'%')
            ->where('state', 'sent')->min('updated_at');

        return $sent === null ? null : self::time($sent);
    }

    private function clean(int $tenantId, float $until): bool
    {
        $result = $this->cleanup->run($tenantId, $until);
        if ($result['deleted'] !== []) {
            DB::transaction(function () use ($tenantId, $result): void {
                $row = DB::table(FreeLimitRules::TABLE)->where('tenant_id', $tenantId)->lockForUpdate()->first();
                if ($row !== null) {
                    $deleted = self::decode($row->deleted);
                    foreach ($result['deleted'] as $kind => $amount) {
                        $deleted[$kind] = (int) ($deleted[$kind] ?? 0) + $amount;
                    }
                    DB::table(FreeLimitRules::TABLE)->where('id', $row->id)->update(['deleted' => json_encode($deleted, JSON_THROW_ON_ERROR), 'updated_at' => now()]);
                }
            }, 3);
        }
        if ($result['done']) {
            $this->stop($tenantId);
        }

        return $result['done'];
    }

    /** The company fits the Free plan again, pays, or is suspended. What was deleted until then is written down and told. */
    private function stop(int $tenantId): void
    {
        DB::transaction(function () use ($tenantId): void {
            $row = DB::table(FreeLimitRules::TABLE)->where('tenant_id', $tenantId)->whereNotNull('started_at')->lockForUpdate()->first();
            if ($row === null) {
                return;
            }
            $deleted = self::decode($row->deleted);
            $words = FreeLimitExcess::deletedInWords($deleted);
            DB::table(FreeLimitRules::TABLE)->where('id', $row->id)->update(self::blank() + ['deleted_at' => $words === '' ? $row->deleted_at : now(), 'updated_at' => now()]);
            if ($words !== '') {
                $this->emails->enqueue($tenantId, 'over-limit-deleted', $this->event(self::time($row->started_at)).'done', ['deleted' => $words]);
                $this->audit->handle(null, 'company.old-data-deleted', (string) DB::table('tenants')->where('id', $tenantId)->value('public_id'), $tenantId, $deleted);
            }
        }, 3);
    }

    /** Companies a countdown runs for. */
    private function running(): Builder
    {
        return DB::table(FreeLimitRules::TABLE)->whereNotNull('started_at');
    }

    /** Told, warned a last time, and past their date. */
    private function due(): Builder
    {
        return $this->running()->where('exempt', false)->whereNotNull('told_at')->where('warned_days', self::LAST_WARNING)->where('delete_after', '<=', now());
    }

    /** @return array<string, null> a countdown that does not run */
    private static function blank(): array
    {
        return ['started_at' => null, 'delete_after' => null, 'told_at' => null, 'warned_days' => null, 'excess' => null];
    }

    /** What the emails of one countdown have in common in the outbox. */
    private function event(CarbonImmutable $started): string
    {
        return 'over-limit:'.$started->getTimestamp().':';
    }

    private static function time(string $stored): CarbonImmutable
    {
        return CarbonImmutable::parse($stored, 'UTC');
    }

    /** @return array<string, mixed> */
    private static function decode(?string $json): array
    {
        return $json === null ? [] : (array) json_decode($json, true, flags: JSON_THROW_ON_ERROR);
    }
}
