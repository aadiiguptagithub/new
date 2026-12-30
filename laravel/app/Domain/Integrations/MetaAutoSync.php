<?php

namespace App\Domain\Integrations;

use App\Domain\Integrations\Jobs\PullMetaLeads;
use App\Support\QueuePump;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Brings new Meta form leads in by itself.
 * One small request per page asks Meta how many leads each form has; only a form whose number moved is fetched.
 * The server's cron job does this every minute. Without one, any visit to the app does it every five minutes,
 * after its own answer has been sent, so nobody waits for it.
 */
final class MetaAutoSync
{
    public const CRON_MINUTES = 1;

    public const VISIT_MINUTES = 5;

    /** A connection whose token was refused is only tried again now and then. */
    private const REFUSED_MINUTES = 30;

    /** Meta's totals can lag, so a form is also looked at directly: often after a recent lead, rarely otherwise. */
    private const BUSY_FORM_SECONDS = 600;

    private const QUIET_FORM_SECONDS = 7200;

    private const NO_TOTAL_SECONDS = 300;

    /** A fetch that never reported back is planned again after this time, unless it still waits in the queue. */
    private const LOST_SECONDS = 300;

    /** A form that failed rests before the next try. After this many tries it rests longer. */
    private const RETRY_SECONDS = 600;

    private const RETRIES = 6;

    private const REFUSED_FORM_SECONDS = 3600;

    /** Meta keeps the leads of a form for 90 days. */
    private const KEPT_BY_META_SECONDS = 89 * 86400;

    /** How far back the first look goes. */
    private const FIRST_LOOK_SECONDS = 86400;

    /** The leads are saved right here and not left to the queue worker, which needs its own process and may be busy with PDFs. */
    public static function fromCron(): void
    {
        self::run(self::CRON_MINUTES, 30);
        QueuePump::run('integrations', 25);
    }

    /** Called after every request; does something at most once a minute. */
    public static function fromVisit(Request $request): void
    {
        // A server that cannot send its answer first would keep a visitor waiting: there only the requests
        // a page makes on its own, such as the bell, may do the work.
        if (! config('queue.web_pump', true) || (! QueuePump::answersFirst() && ! $request->expectsJson())) {
            return;
        }
        try {
            if (Cache::add('meta-visit', 1, 55)) {
                QueuePump::keepRunning();
                self::run(self::VISIT_MINUTES, QueuePump::budget());
                QueuePump::run('integrations');
            }
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /** Looks for new leads of one studio as soon as this request has been answered. */
    public static function soon(int $tenantId): void
    {
        QueuePump::afterResponse('integrations', static fn () => self::run(self::CRON_MINUTES, QueuePump::budget(), $tenantId));
    }

    /** Checks every connection that is due, the one waiting longest first. */
    public static function run(int $minutes, int $seconds, ?int $tenantId = null): void
    {
        // Ten seconds less, so a trigger that comes once a minute is never a whole minute late.
        $due = now()->subSeconds($minutes * 60 - 10);
        $connections = DB::table('integration_connections')->where('provider', 'meta_ads')
            ->when($tenantId !== null, fn ($query) => $query->where('tenant_id', $tenantId))
            ->where(fn ($query) => $query
                ->where(fn ($row) => $row->where('status', 'connected')->where(fn ($at) => $at->whereNull('synced_at')->orWhere('synced_at', '<=', $due)))
                ->orWhere(fn ($row) => $row->where('status', 'needs_attention')
                    ->where(fn ($at) => $at->whereNull('synced_at')->orWhere('synced_at', '<=', now()->subMinutes(self::REFUSED_MINUTES)))))
            ->orderBy('synced_at')->limit(200)->pluck('synced_at', 'id');
        $until = microtime(true) + $seconds;
        foreach ($connections as $id => $syncedAt) {
            // Only one of several requests at the same time gets the connection.
            if (DB::table('integration_connections')->where('id', $id)->where('synced_at', $syncedAt)->update(['synced_at' => now()]) !== 1) {
                continue;
            }
            try {
                $row = DB::table('integration_connections')->where('id', $id)->first();
                if ($row !== null && IntegrationPlan::allows((int) $row->tenant_id, 'meta_integration')) {
                    self::check($row);
                }
            } catch (Throwable $exception) {
                report($exception);
            }
            if (microtime(true) >= $until) {
                break;
            }
        }
    }

    private static function check(object $row): void
    {
        $state = MetaSyncState::of($row);
        $now = now()->timestamp;
        if ($state['wait_until'] > $now) {
            return;
        }
        $pages = MetaPages::of($row);
        $vault = app(IntegrationCredentialVault::class);
        if ($vault->unreadable($row->credentials_encrypted)) {
            self::tokenRefused($row, IntegrationCredentialVault::UNREADABLE);

            return;
        }
        $secrets = $vault->decrypt($row->credentials_encrypted);
        $looked = [];
        $due = [];
        $waiting = [];
        $isWaiting = static function (int $plannedAt) use ($row, &$waiting): bool {
            return $waiting[$plannedAt] ??= PullMetaLeads::isWaiting((int) $row->id, $plannedAt);
        };
        foreach ($pages as $pageId => $page) {
            $token = MetaPages::token($secrets, $pageId);
            if (! MetaPages::fetches($pages, $pageId) || $token === '') {
                continue;
            }
            ['forms' => $totals, 'trouble' => $trouble] = MetaForms::totals((string) $pageId, $token);
            $looked[$pageId] = ['at' => $now, 'trouble' => $trouble];
            $forms = self::withNews($row, (string) $pageId, $token, is_array($page['forms'] ?? null) ? $page['forms'] : [], $totals);
            if (in_array($trouble['kind'] ?? null, ['token', 'busy', 'away'], true)) {
                continue;
            }
            foreach ($forms as $formId => $form) {
                $known = $state['forms'][$formId] ?? null;
                $count = $totals[$formId]['count'] ?? null;
                if (($form['capture'] ?? true) && self::isDue($known, $count, ($form['status'] ?? 'ACTIVE') === 'ACTIVE', $now, $isWaiting)) {
                    $due[] = ['page' => (string) $pageId, 'form' => (string) $formId, 'count' => $count, 'at' => $now, 'since' => self::since($row, $known, $now)];
                }
            }
        }
        self::note($row, $looked, array_column($due, 'since', 'form'), $now);
        PullMetaLeads::startForms($row, $due);
    }

    /**
     * A form made in Meta after connecting joins by itself, and names, totals and "archived" stay current.
     *
     * @param  array<int|string, array<string, mixed>>  $saved
     * @param  array<int|string, array{name: string, status: string, count: ?int}>  $totals
     * @return array<int|string, array<string, mixed>>
     */
    private static function withNews(object $row, string $pageId, string $token, array $saved, array $totals): array
    {
        $new = [];
        if (array_diff_key($totals, $saved) !== []) {
            try {
                $new = array_diff_key(MetaForms::read((int) $row->tenant_id, (int) $row->id, $pageId, $token, $saved), $saved);
            } catch (ConnectionException) {
                // The next look tries again.
            }
        }
        $current = array_map(static fn (array $total): array => array_filter(
            ['name' => $total['name'], 'status' => $total['status'], 'leads_count' => $total['count']], static fn (string|int|null $value): bool => $value !== null && $value !== ''), $totals);
        if ($new === [] && array_filter($current, static fn (array $facts, int|string $id): bool => isset($saved[$id]) && array_diff_assoc($facts, array_intersect_key($saved[$id], $facts)) !== [], ARRAY_FILTER_USE_BOTH) === []) {
            return $saved;
        }
        MetaPages::change((int) $row->id, static function (array $pages) use ($pageId, $current, $new, &$saved): array {
            if (! isset($pages[$pageId])) {
                return $pages;
            }
            $saved = (is_array($pages[$pageId]['forms'] ?? null) ? $pages[$pageId]['forms'] : []) + $new;
            foreach (array_intersect_key($current, $saved) as $formId => $facts) {
                $saved[$formId] = $facts + $saved[$formId];
            }
            $pages[$pageId]['forms'] = $saved;

            return $pages;
        });

        return $saved;
    }

    /**
     * @param  array<string, mixed>|null  $known  what is remembered about the form
     * @param  callable(int): bool  $isWaiting  whether what was planned at that time is still in the queue
     */
    private static function isDue(?array $known, ?int $count, bool $active, int $now, callable $isWaiting): bool
    {
        if ($known === null) {
            return $active;
        }
        $queued = (int) ($known['queued'] ?? 0);
        if ($queued > $now - self::LOST_SECONDS || ($queued > 0 && $isWaiting($queued)) || ($known['tried'] ?? 0) > $now - self::RETRY_SECONDS) {
            return false;
        }
        if (($known['fails'] ?? 0) > self::RETRIES) {
            return ($count !== null && $count !== ($known['tried_count'] ?? null)) || ($known['tried'] ?? 0) <= $now - self::REFUSED_FORM_SECONDS;
        }
        if ($count !== null && $count !== ($known['count'] ?? null)) {
            return true;
        }

        return $active && ($known['at'] ?? 0) <= $now - match (true) {
            $count === null => self::NO_TOTAL_SECONDS,
            ($known['moved'] ?? 0) > $now - 86400 => self::BUSY_FORM_SECONDS,
            default => self::QUIET_FORM_SECONDS,
        };
    }

    /**
     * From when on leads are fetched. An hour of overlap covers leads Meta shows late; known leads are skipped.
     * A form without a memory goes back to the last lead that came in, or to the day its token was checked, so a
     * pause of the server loses nothing. A fetch that did not go through is repeated from where it started.
     *
     * @param  array<string, mixed>|null  $known
     */
    private static function since(object $row, ?array $known, int $now): int
    {
        $last = $row->last_received_at ?? $row->last_checked_at;
        $from = $known['at'] ?? min($now - self::FIRST_LOOK_SECONDS + 3600, $last === null ? $now : strtotime($last.' UTC'));

        return max(min($from - 3600, $known['since'] ?? PHP_INT_MAX), $now - self::KEPT_BY_META_SECONDS);
    }

    /**
     * Writes down what this look found, and marks a dead token on the connection.
     *
     * @param  array<int|string, array{at: int, trouble: ?array{kind: string, message: string}}>  $looked
     * @param  array<int|string, int>  $queued  from when on the leads of these forms are fetched
     */
    private static function note(object $row, array $looked, array $queued, int $now): void
    {
        if ($looked === []) {
            return;
        }
        $kinds = array_map(static fn (array $page): ?string => $page['trouble']['kind'] ?? null, $looked);
        MetaSyncState::change((int) $row->id, static function (array $state) use ($looked, $kinds, $queued, $now): array {
            foreach ($looked as $pageId => $page) {
                $state['pages'][$pageId] = $page + ($state['pages'][$pageId] ?? []);
            }
            if (in_array(null, $kinds, true)) {
                $state['ok_at'] = $now;
            }
            $state['wait_until'] = in_array('busy', $kinds, true) ? $now + self::RETRY_SECONDS : 0;
            foreach ($queued as $formId => $since) {
                $state['forms'][$formId] = ['queued' => $now, 'since' => $since] + ($state['forms'][$formId] ?? []);
            }

            return $state;
        });
        if (array_filter($kinds, static fn (?string $kind): bool => $kind !== 'token') === []) {
            self::tokenRefused($row, (string) reset($looked)['trouble']['message']);
        } elseif ($row->status === 'needs_attention' && in_array(null, $kinds, true)) {
            DB::table('integration_connections')->where('id', $row->id)->where('status', 'needs_attention')->update([
                'status' => 'connected', 'last_checked_at' => now(), 'last_check_status' => 'ok', 'last_check_message' => 'Meta answers again. New leads are being fetched.', 'updated_at' => now(),
            ]);
            $row->status = 'connected';
        }
    }

    /**
     * What Meta said when leads were fetched. Totals can be readable while the leads themselves are not.
     *
     * @param  ?array{kind: string, message: string}  $trouble
     */
    public static function noteFetch(object $row, string $pageId, ?array $trouble): void
    {
        if (($trouble['kind'] ?? null) === 'token') {
            self::tokenRefused($row, $trouble['message']);
        }
        if ($trouble === null && ! isset(MetaSyncState::of($row)['pages'][$pageId]['leads'])) {
            return;
        }
        MetaSyncState::change((int) $row->id, static function (array $state) use ($pageId, $trouble): array {
            $page = $state['pages'][$pageId] ?? [];
            unset($page['leads']);
            $state['pages'][$pageId] = ($trouble === null || $trouble['kind'] === 'away' ? [] : ['leads' => $trouble]) + $page;
            if (($trouble['kind'] ?? null) === 'busy') {
                $state['wait_until'] = now()->timestamp + self::RETRY_SECONDS;
            }

            return $state;
        });
    }

    /** Leads stop until a new token is saved, so the card and the bell say it. A token saved in the meantime is left alone. */
    public static function tokenRefused(object $row, string $message): void
    {
        DB::table('integration_connections')->where('id', $row->id)->where('credentials_encrypted', $row->credentials_encrypted)->whereIn('status', ['connected', 'needs_attention'])->update([
            'status' => 'needs_attention', 'last_checked_at' => now(), 'last_check_status' => 'auth_error', 'last_check_message' => $message, 'updated_at' => now(),
        ]);
        $row->status = 'needs_attention';
    }

    /** A fetch that waited so long that a later one was planned or has finished. It would only ask Meta the same again. */
    public static function covered(object $row, string $formId, int $plannedAt): bool
    {
        $form = MetaSyncState::of($row)['forms'][$formId] ?? [];

        return ($form['queued'] ?? 0) > $plannedAt || ($form['at'] ?? 0) >= $plannedAt;
    }

    /** Every lead of a form up to $at is saved. */
    public static function remember(int $connectionId, string $formId, ?int $count, int $at): void
    {
        MetaSyncState::changeForm($connectionId, $formId, static fn (array $form): array => [
            'count' => $count,
            'at' => $at,
            'moved' => $form !== [] && array_key_exists('count', $form) && $form['count'] !== $count ? $at : ($form['moved'] ?? 0),
        ]);
    }

    /** All leads up to $at are here, but one of them could not be saved. After several tries the check moves on without it. */
    public static function stumbled(int $connectionId, string $formId, ?int $count, int $at): void
    {
        MetaSyncState::changeForm($connectionId, $formId, static function (array $form) use ($count, $at): array {
            $fails = ($form['fails'] ?? 0) + 1;

            return $fails > self::RETRIES
                ? ['count' => $count, 'at' => $at, 'moved' => $form['moved'] ?? 0]
                : self::failedForm($form, $fails, $count);
        });
    }

    /**
     * The leads could not be read: Meta was away or refused them. However long that takes, the next fetch starts
     * from the same time, so the leads of the pause come in afterwards. Only a refusal makes the tries rarer.
     */
    public static function unread(int $connectionId, string $formId, ?int $count, bool $outage): void
    {
        MetaSyncState::changeForm($connectionId, $formId, static fn (array $form): array => self::failedForm($form, min(($form['fails'] ?? 0) + ($outage ? 0 : 1), self::RETRIES + 1), $count));
    }

    /**
     * @param  array<string, mixed>  $form
     * @return array<string, mixed>
     */
    private static function failedForm(array $form, int $fails, ?int $count): array
    {
        unset($form['queued']);

        return ['fails' => $fails, 'tried' => now()->timestamp, 'tried_count' => $count] + $form;
    }

    /**
     * Forms that were just switched on start with the last 24 hours, so leads of the paused time are not brought in.
     *
     * @param  list<int|string>  $formIds
     */
    public static function restart(int $connectionId, array $formIds): void
    {
        $fresh = array_fill_keys($formIds, ['at' => now()->timestamp - self::FIRST_LOOK_SECONDS + 3600]);
        MetaSyncState::change($connectionId, static fn (array $state): array => ['forms' => $fresh + $state['forms']] + $state);
    }
}
