<?php

namespace App\Domain\Ai;

use App\Domain\Tenancy\TenantContext;
use App\Support\FriendlyUrl;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * The assistant's own index of one studio: which words lead to which record. It keeps itself up to date from what
 * changed in the studio, a little when somebody asks and the rest in the background, and it is never read for another
 * studio. What the assistant is told comes from the record itself, and only when the member who asks may see it.
 */
final class AiKnowledge
{
    /** Records learned in one go. */
    private const BATCH = 250;

    /** A word that leads to more records than this says too little to look for it alone. */
    private const FREQUENT = 2000;

    /** Records given to the AI with one question, and the characters they may have together. */
    private const TOLD = 6;

    private const CHARACTERS = 9000;

    /** Seconds a question may wait until the newest records are learned: the first time, and later. */
    private const FIRST_WAIT = 1.5;

    private const WAIT = 0.4;

    /** A change is looked at again for this long, because a slow save shows up later than its time says. */
    private const LOOK_BACK_SECONDS = 120;

    /** All records are read again after this many days, for what changed without a time of its own. */
    private const AGAIN_AFTER_DAYS = 7;

    /** A studio that has not asked anything for so long is forgotten, and learned again with its next question. */
    public const KEPT_DAYS = 60;

    /**
     * Where to see that a record changed: table, column with the time, the rows that count, and which records they mean.
     */
    private const CHANGES = [
        'leads' => ['leads', 'updated_at', null, ['lead' => 'id']],
        'remarks' => ['lead_activity', 'created_at', null, ['lead' => 'lead_id']],
        'tasks' => ['lead_tasks', 'updated_at', 'follow_up', ['lead' => 'lead_id']],
        'visits' => ['lead_tasks', 'updated_at', 'site_visit', ['visit' => 'id', 'lead' => 'lead_id']],
        'boqs' => ['boq_templates', 'updated_at', 'scope', ['boq' => 'id']],
        'quotes' => ['boq_quotations', 'updated_at', null, ['quote' => 'id']],
        'items' => ['boq_catalogue_items', 'updated_at', null, ['item' => 'id']],
        'clients' => ['clients', 'updated_at', null, ['client' => 'id']],
        'projects' => ['projects', 'updated_at', null, ['project' => 'id']],
    ];

    public function __construct(private TenantContext $context, private AiRecords $records, private AiClientData $choice) {}

    /** Whether the assistant of this studio looks up its records: the tables are there and the studio did not switch it off. */
    public function on(int $tenantId): bool
    {
        return $tenantId > 0 && self::ready() && $this->choice->looksUp($tenantId);
    }

    /** False as long as the update of the database has not run: the assistant then works without this. */
    public static function ready(): bool
    {
        return Schema::hasTable('ai_knowledge_words');
    }

    /**
     * The records that fit this question best, as the signed-in member may see them.
     *
     * @param  string  $before  the question before this one, for "and what is their budget?"
     * @param  string  $path  the page the member has open: its record always belongs to the question
     * @return array<string, mixed> what the AI gets, by its name; empty when there is nothing
     */
    public function forQuestion(string $question, string $before, AiPrivacy $privacy, string $path = '/'): array
    {
        $tenantId = $this->context->id();
        $complete = $this->refresh($tenantId);
        $open = $this->openRecord($path);
        $told = [];
        if ($open !== null) {
            $told = array_filter(['open_page_record' => $this->tell($privacy, [$open])[0] ?? null]);
        }
        $found = $this->find($tenantId, AiKnowledgeWords::ofQuestion($question), AiKnowledgeWords::kindsAskedFor($question));
        if ($found === [] && $before !== '') {
            $found = $this->find($tenantId, AiKnowledgeWords::ofQuestion($before), AiKnowledgeWords::kindsAskedFor($question.' '.$before));
        }
        $records = $this->tell($privacy, array_values(array_filter($found, fn (array $record): bool => $record !== $open)));
        if ($records !== []) {
            $told['matching_records'] = $records;
        }
        $told['about_matching_records'] = ($records === [] ? 'No record of the studio fits the words of this question.' : 'The records that fit the words of this question best, never all of them: do not count them.')
            .($complete ? '' : ' Older records are still being learned: say so when something cannot be found.');

        return $told;
    }

    /** @return array{0: string, 1: int}|null the record of this page; whether the member may see it is asked for later */
    private function openRecord(string $path): ?array
    {
        $name = FriendlyUrl::PATTERN;
        $rows = fn (string $table): Builder => DB::table($table)->where('tenant_id', $this->context->id());
        // On a single domain the panel has a path of its own in front.
        $path = (string) preg_replace('#\A/[a-z]+(?=/(?:leads|clients|projects|quotations|site-visits|boqs)/)(?<!/boqs)#', '', $path);
        try {
            [$kind, $record] = match (true) {
                // The pages of a lead's visits and of its BOQs: the newest one stands for them.
                preg_match('#\A/site-visits/clients/('.$name.')(?:/|\z)#', $path, $page) === 1 => ['visit', $rows('lead_tasks')->where('kind', 'site_visit')->whereIn('lead_id', FriendlyUrl::where($rows('leads'), $page[1])->select('id'))->orderByDesc('starts_at')],
                preg_match('#\A/boqs/leads/('.$name.')(?:/|\z)#', $path, $page) === 1 => ['boq', $rows('boq_templates')->where('kind', 'scope')->whereIn('lead_id', FriendlyUrl::where($rows('leads'), $page[1])->select('id'))->orderByDesc('id')],
                preg_match('#\A/site-visits/'.$name.'/('.$name.')(?:/|\z)#', $path, $page) === 1 => ['visit', FriendlyUrl::where($rows('lead_tasks')->where('kind', 'site_visit'), $page[1])],
                preg_match('#\A/(leads|clients|projects|quotations|boqs)/('.$name.')(?:/|\z)#', $path, $page) === 1 => [
                    ['leads' => 'lead', 'clients' => 'client', 'projects' => 'project', 'quotations' => 'quote', 'boqs' => 'boq'][$page[1]],
                    FriendlyUrl::where($rows(['quotations' => 'boq_quotations', 'boqs' => 'boq_templates'][$page[1]] ?? $page[1]), $page[2]),
                ],
                default => [null, null],
            };
            $id = $record?->value('id');
        } catch (HttpException) {
            // Another page than that of a record.
            return null;
        }

        return $kind === null || $id === null ? null : [$kind, (int) $id];
    }

    /** Learns what is new since the last time, as far as it goes in a moment. Returns whether nothing is left. */
    private function refresh(int $tenantId): bool
    {
        $wait = (int) DB::scalar('SELECT @@SESSION.innodb_lock_wait_timeout');
        try {
            // A new word waits for whoever holds the studio's row at this moment. The person who asks does not wait long.
            DB::statement('SET SESSION innodb_lock_wait_timeout = 2');
            $known = DB::table('ai_knowledge_sync')->where('tenant_id', $tenantId)->value('caught_up_at') !== null;
            $complete = $this->catchUp($tenantId, $known ? self::WAIT : self::FIRST_WAIT) === true;
            DB::table('ai_knowledge_sync')->where('tenant_id', $tenantId)->update(['asked_at' => now()]);

            // The weekly second look at everything is no gap: those records are known.
            return $complete || $known;
        } catch (QueryException $e) {
            // The question is answered with what is known already.
            report($e);

            return false;
        } finally {
            DB::statement('SET SESSION innodb_lock_wait_timeout = '.max(1, $wait));
        }
    }

    /**
     * Learns what changed first, then the older records from the newest to the oldest.
     *
     * @return bool|null whether nothing is left; null when it is already being learned by somebody else
     */
    public function catchUp(int $tenantId, float $seconds): ?bool
    {
        $lock = Cache::lock('ai-knowledge:'.$tenantId, 120);
        if (! $lock->get()) {
            return null;
        }
        try {
            $until = microtime(true) + $seconds;
            $state = $this->state($tenantId);
            $complete = $this->learnChanges($tenantId, $state, $until) && $this->learnOlder($tenantId, $state, $until);
            DB::table('ai_knowledge_sync')->where('tenant_id', $tenantId)->update(['cursors' => json_encode($state, JSON_THROW_ON_ERROR)] + ($complete ? ['caught_up_at' => now()] : []));

            return $complete;
        } finally {
            $lock->release();
        }
    }

    /** Takes out what no longer exists in the studio or is archived. */
    public function tidy(int $tenantId): void
    {
        foreach (AiRecords::KINDS as $kind => $number) {
            do {
                $gone = DB::table('ai_knowledge as known')->where('known.tenant_id', $tenantId)->where('known.kind', $number)
                    ->whereNotExists(fn (Builder $record) => $record->selectRaw('1')->fromSub(AiRecords::existing($tenantId, $kind)->select('record.id'), 'now')->whereColumn('now.id', 'known.source_id'))
                    ->limit(self::BATCH)->pluck('known.source_id')->map(intval(...))->all();
                $this->drop($tenantId, $kind, $gone);
            } while (count($gone) === self::BATCH);
        }
    }

    /**
     * Forgets a whole studio. The records themselves are not touched.
     *
     * @return bool whether everything is gone; the rest goes with the next background run
     */
    public function forget(int $tenantId, float $seconds = 1.5): bool
    {
        $until = microtime(true) + $seconds;
        $lock = Cache::lock('ai-knowledge:'.$tenantId, 120);
        try {
            $lock->block(2);
        } catch (LockTimeoutException) {
            // It is being learned at this moment. Without its row it is taken out by the next background run.
            DB::table('ai_knowledge_sync')->where('tenant_id', $tenantId)->delete();

            return false;
        }
        try {
            // In this order: a record counts as learned as long as it stands in the first table.
            foreach (['ai_knowledge_sync', 'ai_knowledge', 'ai_knowledge_words'] as $table) {
                while (DB::table($table)->where('tenant_id', $tenantId)->limit(5000)->delete() === 5000) {
                    if (microtime(true) > $until) {
                        return false;
                    }
                }
            }

            return true;
        } finally {
            $lock->release();
        }
    }

    /** How many records of this studio the assistant can look up now. */
    public static function count(int $tenantId): int
    {
        return self::ready() ? DB::table('ai_knowledge')->where('tenant_id', $tenantId)->count() : 0;
    }

    /** @return array{changes: array<string, array{string, int}>, older: array<string, int>, since: string} */
    private function state(int $tenantId): array
    {
        $stored = json_decode((string) DB::table('ai_knowledge_sync')->where('tenant_id', $tenantId)->value('cursors'), true);
        if (! is_array($stored)) {
            $stored = ['changes' => [], 'older' => [], 'since' => ''];
        }
        $from = now()->subSeconds(self::LOOK_BACK_SECONDS)->format('Y-m-d H:i:s');
        foreach (array_keys(self::CHANGES) as $name) {
            $stored['changes'][$name] ??= [$from, 0];
        }
        if ($stored['since'] === '' || $stored['since'] < now()->subDays(self::AGAIN_AFTER_DAYS)->format('Y-m-d H:i:s')) {
            $stored['since'] = now()->format('Y-m-d H:i:s');
            $stored['older'] = array_fill_keys(array_keys(AiRecords::KINDS), PHP_INT_MAX);
            DB::table('ai_knowledge_sync')->insertOrIgnore(['tenant_id' => $tenantId, 'cursors' => json_encode($stored, JSON_THROW_ON_ERROR), 'asked_at' => now()]);
        }

        return $stored;
    }

    /** @param  array{changes: array<string, array{string, int}>, older: array<string, int>, since: string}  $state */
    private function learnChanges(int $tenantId, array &$state, float $until): bool
    {
        foreach (self::CHANGES as $name => [$table, $time, $only, $means]) {
            do {
                [$at, $id] = $state['changes'][$name];
                $before = now()->subSeconds(self::LOOK_BACK_SECONDS)->format('Y-m-d H:i:s');
                $rows = DB::table($table)->where('tenant_id', $tenantId)->when($only !== null, fn (Builder $changed) => $changed->where('kind', $only))
                    ->where($time, '>=', $at)->where(fn (Builder $changed) => $changed->where($time, '>', $at)->orWhere('id', '>', $id))
                    ->orderBy($time)->orderBy('id')->limit(self::BATCH)->get(array_values(array_unique(['id', $time, ...array_values($means)])));
                foreach ($means as $kind => $column) {
                    $this->learn($tenantId, $kind, $rows->pluck($column)->map(intval(...))->unique()->values()->all());
                }
                $last = $rows->last();
                $more = $rows->count() === self::BATCH;
                $state['changes'][$name] = $more ? [(string) $last->{$time}, (int) $last->id] : [max($at, $before), 0];
                if ($more && microtime(true) > $until) {
                    return false;
                }
            } while ($more);
        }

        return true;
    }

    /** @param  array{changes: array<string, array{string, int}>, older: array<string, int>, since: string}  $state */
    private function learnOlder(int $tenantId, array &$state, float $until): bool
    {
        foreach (array_keys(AiRecords::KINDS) as $kind) {
            while (($below = $state['older'][$kind] ?? 0) > 0) {
                $ids = AiRecords::existing($tenantId, $kind)->where('record.id', '<', $below)->orderByDesc('record.id')->limit(self::BATCH)->pluck('record.id')->map(intval(...))->all();
                $this->learn($tenantId, $kind, $ids);
                $state['older'][$kind] = count($ids) === self::BATCH ? min($ids) : 0;
                // At least one step each time, so that it ends one day also on a busy server.
                if (microtime(true) > $until && array_filter($state['older']) !== []) {
                    return false;
                }
            }
        }

        return true;
    }

    /** @param  list<int>  $ids */
    private function learn(int $tenantId, string $kind, array $ids): void
    {
        if ($ids === []) {
            return;
        }
        $number = AiRecords::KINDS[$kind];
        $read = $this->records->read($tenantId, $kind, $ids);
        $this->drop($tenantId, $kind, array_values(array_diff($ids, array_keys($read))));
        $known = DB::table('ai_knowledge')->where('tenant_id', $tenantId)->where('kind', $number)->whereIn('source_id', $ids)->get(['source_id', 'title_words', 'words'])->keyBy('source_id');
        $records = [];
        $words = [];
        foreach ($read as $id => $record) {
            $title = AiKnowledgeWords::of($record['title'], 24);
            $text = AiKnowledgeWords::of(implode(' ', array_map(fn (string|array $fact): string => implode(' ', (array) $fact), $record['facts'])));
            $text = array_values(array_diff($text, $title));
            $old = $known->get($id);
            $new = ['tenant_id' => $tenantId, 'kind' => $number, 'source_id' => $id, 'title_words' => implode(' ', $title), 'words' => implode(' ', $text)];
            if ($old !== null && $old->title_words === $new['title_words'] && $old->words === $new['words']) {
                continue;
            }
            $records[] = $new;
            foreach ([3 => $title, 1 => $text] as $weight => $some) {
                foreach ($some as $word) {
                    $words[] = ['tenant_id' => $tenantId, 'word' => $word, 'kind' => $number, 'source_id' => $id, 'weight' => $weight];
                }
            }
            $left = $old === null ? [] : array_diff(explode(' ', $old->title_words.' '.$old->words), $title, $text);
            if ($left !== []) {
                DB::table('ai_knowledge_words')->where('tenant_id', $tenantId)->whereIn('word', array_values($left))->where('kind', $number)->where('source_id', $id)->delete();
            }
        }
        // The words first: a record that stands in the other table has all of them. Each statement for itself, so
        // nobody waits for this.
        foreach (array_chunk($words, 1000) as $some) {
            DB::table('ai_knowledge_words')->upsert($some, ['tenant_id', 'word', 'kind', 'source_id'], ['weight']);
        }
        if ($records !== []) {
            DB::table('ai_knowledge')->upsert($records, ['tenant_id', 'kind', 'source_id'], ['title_words', 'words']);
        }
    }

    /** @param  list<int>  $ids */
    private function drop(int $tenantId, string $kind, array $ids): void
    {
        if ($ids === []) {
            return;
        }
        $known = DB::table('ai_knowledge')->where('tenant_id', $tenantId)->where('kind', AiRecords::KINDS[$kind])->whereIn('source_id', $ids);
        foreach ((clone $known)->get(['source_id', 'title_words', 'words']) as $record) {
            DB::table('ai_knowledge_words')->where('tenant_id', $tenantId)->whereIn('word', explode(' ', $record->title_words.' '.$record->words))
                ->where('kind', AiRecords::KINDS[$kind])->where('source_id', $record->source_id)->delete();
        }
        $known->delete();
    }

    /**
     * The records these words lead to, best first, only those the signed-in member may see.
     *
     * @param  list<string>  $words
     * @param  list<string>  $asked  the kinds of record the question names
     * @return list<array{0: string, 1: int}>
     */
    private function find(int $tenantId, array $words, array $asked): array
    {
        if ($words === []) {
            return [];
        }
        $counts = $this->counts($tenantId, $words);
        $worth = [];
        foreach ($counts as $word => $count) {
            if ($count > 0) {
                $worth[$word] = 1 / log(2 + $count, 2);
            }
        }
        if ($worth === []) {
            return [];
        }
        $rare = array_filter(array_keys($worth), fn (string|int $word): bool => $counts[$word] <= self::FREQUENT);
        $candidates = $rare === []
            ? $this->newestWith($tenantId, (string) array_search(max($worth), $worth, true))
            : $this->allowed($this->candidates($tenantId, $rare, $worth, $asked));

        return $this->best($tenantId, $candidates, $worth, $asked);
    }

    /**
     * How many records each word leads to; more than FREQUENT is not counted further.
     *
     * @param  list<string>  $words
     * @return array<array-key, int>
     */
    private function counts(int $tenantId, array $words): array
    {
        $all = null;
        foreach ($words as $place => $word) {
            $some = DB::query()->fromSub($this->having($tenantId, $word)->selectRaw('1 as one')->limit(self::FREQUENT + 1), 'w'.$place)->selectRaw($place.' as place, COUNT(*) as records');
            $all = $all === null ? $some : $all->unionAll($some);
        }
        $counts = [];
        foreach ($all?->get() ?? [] as $row) {
            $counts[$words[(int) $row->place]] = (int) $row->records;
        }

        return $counts;
    }

    /** The rows of the index for one word; from four letters on also for its longer forms. */
    private function having(int $tenantId, string $word): Builder
    {
        $rows = DB::table('ai_knowledge_words')->where('tenant_id', $tenantId);

        return mb_strlen($word) >= 4 ? $rows->where('word', 'like', $word.'%') : $rows->where('word', $word);
    }

    /**
     * @param  array<int, string|int>  $rare
     * @param  array<array-key, float>  $worth
     * @param  list<string>  $asked
     * @return array<string, list<int>> kind => ids, the best ones first
     */
    private function candidates(int $tenantId, array $rare, array $worth, array $asked): array
    {
        $kinds = array_flip(AiRecords::KINDS);
        $points = [];
        foreach ($rare as $word) {
            $seen = [];
            foreach ($this->having($tenantId, (string) $word)->limit(self::FREQUENT + 1)->get(['kind', 'source_id', 'weight']) as $row) {
                $key = $row->kind.':'.$row->source_id;
                $seen[$key] = max($seen[$key] ?? 0, (int) $row->weight);
            }
            foreach ($seen as $key => $weight) {
                $points[$key] = ($points[$key] ?? 0) + $weight * $worth[$word];
            }
        }
        foreach ($points as $key => $score) {
            if (in_array($kinds[(int) $key] ?? '', $asked, true)) {
                $points[$key] = $score * 1.5;
            }
        }
        arsort($points);
        $records = [];
        foreach (array_keys(array_slice($points, 0, 4000)) as $key) {
            [$kind, $id] = explode(':', $key);
            $records[$kinds[(int) $kind]][] = (int) $id;
        }

        return $records;
    }

    /**
     * Keeps the records the signed-in member may read.
     *
     * @param  array<string, list<int>>  $candidates
     * @return array<string, list<int>>
     */
    private function allowed(array $candidates): array
    {
        $allowed = array_fill_keys(array_keys($candidates), []);
        foreach ($candidates as $kind => $ids) {
            $visible = $this->records->visible($kind);
            foreach ($visible === null ? [] : array_chunk($ids, 500) as $some) {
                $may = array_flip((clone $visible)->whereIn('record.id', $some)->pluck('record.id')->all());
                array_push($allowed[$kind], ...array_values(array_filter($some, fn (int $id): bool => isset($may[$id]))));
                if (count($allowed[$kind]) >= 100) {
                    break;
                }
            }
        }

        return $allowed;
    }

    /**
     * For a word that very many records have: the newest ones the signed-in member may read.
     *
     * @return array<string, list<int>>
     */
    private function newestWith(int $tenantId, string $word): array
    {
        $newest = [];
        foreach (AiRecords::KINDS as $kind => $number) {
            $newest[$kind] = $this->records->visible($kind)?->whereExists(fn (Builder $row) => $row->selectRaw('1')->from('ai_knowledge_words as led')->where('led.tenant_id', $tenantId)
                ->where('led.word', $word)->where('led.kind', $number)->whereColumn('led.source_id', 'record.id'))
                ->orderByDesc('record.id')->limit(100)->pluck('record.id')->map(intval(...))->all() ?? [];
        }

        return $newest;
    }

    /**
     * @param  array<string, list<int>>  $candidates
     * @param  array<array-key, float>  $worth
     * @param  list<string>  $asked
     * @return list<array{0: string, 1: int}>
     */
    private function best(int $tenantId, array $candidates, array $worth, array $asked): array
    {
        $scores = [];
        foreach ($candidates as $kind => $ids) {
            if ($ids === []) {
                continue;
            }
            foreach (DB::table('ai_knowledge')->where('tenant_id', $tenantId)->where('kind', AiRecords::KINDS[$kind])->whereIn('source_id', $ids)->get(['source_id', 'title_words', 'words']) as $record) {
                $score = 0;
                $hits = 0;
                foreach ($worth as $word => $value) {
                    $weight = self::has($record->title_words, (string) $word) ? 3 : (self::has($record->words, (string) $word) ? 1 : 0);
                    $score += $weight * $value;
                    $hits += $weight > 0 ? 1 : 0;
                }
                if ($score > 0) {
                    // A record with all the words comes before one with a single word in its name.
                    $scores[] = [$score * ($hits / count($worth)) * (in_array($kind, $asked, true) ? 1.5 : 1), (int) $record->source_id, $kind];
                }
            }
        }
        rsort($scores);
        $enough = ($scores[0][0] ?? 0) * 0.45;

        return array_map(fn (array $one): array => [$one[2], $one[1]], array_slice(array_values(array_filter($scores, fn (array $one): bool => $one[0] >= $enough)), 0, self::TOLD + 1));
    }

    private static function has(string $words, string $word): bool
    {
        return str_contains(' '.$words.' ', ' '.$word.(mb_strlen($word) >= 4 ? '' : ' '));
    }

    /**
     * What these records say now. Each is asked for again under the rights of the signed-in member.
     *
     * @param  list<array{0: string, 1: int}>  $found
     * @return list<array<string, mixed>>
     */
    private function tell(AiPrivacy $privacy, array $found): array
    {
        $told = [];
        $length = 0;
        foreach (array_slice($found, 0, self::TOLD) as [$kind, $id]) {
            if ($this->records->visible($kind)?->where('record.id', $id)->exists() !== true) {
                continue;
            }
            $facts = $this->records->read($this->context->id(), $kind, [$id], $privacy)[$id]['facts'] ?? [];
            $length += $facts === [] ? 0 : mb_strlen(json_encode($facts, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
            if ($facts === [] || ($told !== [] && $length > self::CHARACTERS)) {
                continue;
            }
            $told[] = ['kind' => ['lead' => 'lead', 'visit' => 'site visit', 'boq' => 'BOQ', 'quote' => 'quotation', 'item' => 'rate catalogue item', 'client' => 'client', 'project' => 'project'][$kind]] + $facts;
        }

        return $told;
    }
}
