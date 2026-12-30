<?php

namespace App\Domain\Crm;

use Illuminate\Support\Facades\DB;

/**
 * Takes back the last Aura command of one person on one visit: the remarks and questionnaires it added, changed or
 * deleted get back what they were. Kept for a day, and only while nobody has changed the same entries since.
 */
final class SiteVisitCommandUndo
{
    private const OPERATION = 'ai-command-undo';

    private const LISTS = ['visitor_remarks', 'visitor_questionnaires'];

    private const HOURS = 24;

    /**
     * Both lists of a visit as they are stored. Read before and after the command, inside its transaction.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    public function entries(int $tenantId, int $taskId): array
    {
        return self::lists(DB::table('lead_tasks')->where('tenant_id', $tenantId)->where('id', $taskId)->value('visit_report'));
    }

    /**
     * @param  array<string, list<array<string, mixed>>>  $before
     * @param  list<string>  $applied  what the person read about it
     */
    public function remember(int $tenantId, int $taskId, int $userId, string $command, array $before, array $applied, string $section): void
    {
        $after = $this->entries($tenantId, $taskId);
        $touched = [];
        foreach (self::LISTS as $list) {
            $was = array_column($before[$list], null, 'id');
            $is = array_column($after[$list], null, 'id');
            $places = array_flip(array_keys($was));
            foreach ($was + $is as $id => $entry) {
                $then = isset($was[$id]) ? self::print($was[$id]) : null;
                $now = isset($is[$id]) ? self::print($is[$id]) : null;
                if ($then !== $now) {
                    $touched[] = ['list' => $list, 'id' => (string) $id, 'place' => $places[$id] ?? null, 'before' => $was[$id] ?? null, 'after' => $now];
                }
            }
        }
        if ($touched === []) {
            return;
        }
        DB::table('idempotency_keys')->where('operation', self::OPERATION)->where('expires_at', '<', now())->delete();
        DB::table('idempotency_keys')->updateOrInsert(
            self::key($tenantId, $taskId, $userId),
            ['payload_hash' => hash('sha256', $command), 'response' => json_encode(['applied' => $applied, 'section' => $section, 'touched' => $touched, 'undone' => false], JSON_THROW_ON_ERROR),
                'status_code' => 200, 'created_at' => now(), 'expires_at' => now()->addHours(self::HOURS)],
        );
    }

    /** What the last command of this person did, while it can still be taken back. For the page of the visit. */
    public function offer(int $tenantId, int $taskId, int $userId): ?string
    {
        $last = $this->last($tenantId, $taskId, $userId);
        if ($last === null || $last['undone'] || ! self::unchanged($this->entries($tenantId, $taskId), $last['touched'])) {
            return null;
        }

        return implode(' ', $last['applied']);
    }

    /**
     * The outcome of a command that was saved already, so that a second press of the same button saves nothing twice.
     *
     * @return array{applied: list<string>, section: string, undone: bool}|null
     */
    public function saved(int $tenantId, int $taskId, int $userId, string $command): ?array
    {
        $last = $this->last($tenantId, $taskId, $userId, $command);

        return $last === null ? null : ['applied' => $last['applied'], 'section' => $last['section'], 'undone' => $last['undone']];
    }

    /**
     * The caller holds the locks and has checked that this person may still work on the visit.
     *
     * @return string the part of the page that changed
     */
    public function takeBack(object $task, int $tenantId, int $userId): string
    {
        $last = $this->last($tenantId, (int) $task->id, $userId);
        abort_if($last === null || $last['undone'], 409, 'There is no Aura command left to undo on this visit.');
        $report = json_decode($task->visit_report ?? '{}', true, flags: JSON_THROW_ON_ERROR);
        $lists = self::lists($task->visit_report);
        abort_unless(self::unchanged($lists, $last['touched']), 409, 'Something this command saved was changed afterwards, so it cannot be undone any more. Please correct it by hand.');

        $deleted = [];
        foreach ($last['touched'] as $entry) {
            $place = array_search($entry['id'], array_column($lists[$entry['list']], 'id'), true);
            if ($entry['before'] === null) {
                array_splice($lists[$entry['list']], (int) $place, 1);
            } elseif ($place !== false) {
                // The next number, so that a page that still shows the undone answers cannot save over these.
                $revision = (int) ($lists[$entry['list']][$place]['revision'] ?? 1) + 1;
                $lists[$entry['list']][$place] = ['revision' => $revision] + $entry['before'];
            } else {
                $deleted[] = $entry;
            }
        }
        usort($deleted, fn (array $a, array $b): int => $a['place'] <=> $b['place']);
        foreach ($deleted as $entry) {
            array_splice($lists[$entry['list']], (int) $entry['place'], 0, [$entry['before']]);
        }
        DB::table('lead_tasks')->where('tenant_id', $tenantId)->where('id', $task->id)
            ->update(['visit_report' => json_encode($lists + $report, JSON_THROW_ON_ERROR), 'updated_at' => now()]);
        DB::table('idempotency_keys')->where(self::key($tenantId, (int) $task->id, $userId))
            ->update(['response' => json_encode(['undone' => true, 'touched' => []] + $last, JSON_THROW_ON_ERROR)]);

        return $last['section'];
    }

    /** @return array{applied: list<string>, section: string, touched: list<array{list: string, id: string, place: int|null, before: array<string, mixed>|null, after: string|null}>, undone: bool}|null */
    private function last(int $tenantId, int $taskId, int $userId, ?string $command = null): ?array
    {
        $stored = DB::table('idempotency_keys')->where(self::key($tenantId, $taskId, $userId))->where('expires_at', '>=', now())
            ->when($command !== null, fn ($query) => $query->where('payload_hash', hash('sha256', (string) $command)))->value('response');

        return $stored === null ? null : json_decode((string) $stored, true, flags: JSON_THROW_ON_ERROR);
    }

    /** @return array{scope: string, operation: string, key_hash: string} */
    private static function key(int $tenantId, int $taskId, int $userId): array
    {
        $scope = 'ai-visit:'.$tenantId.':'.$taskId.':'.$userId;

        return ['scope' => $scope, 'operation' => self::OPERATION, 'key_hash' => hash('sha256', $scope)];
    }

    /** @return array<string, list<array<string, mixed>>> */
    private static function lists(?string $report): array
    {
        $report = json_decode($report ?? '{}', true) ?: [];

        return array_combine(self::LISTS, array_map(fn (string $list): array => array_values(array_filter((array) ($report[$list] ?? []), fn ($entry): bool => is_array($entry) && ! empty($entry['id']))), self::LISTS));
    }

    /**
     * @param  array<string, list<array<string, mixed>>>  $lists
     * @param  list<array{list: string, id: string, after: string|null, ...}>  $touched
     */
    private static function unchanged(array $lists, array $touched): bool
    {
        foreach ($touched as $entry) {
            $now = array_column($lists[$entry['list']], null, 'id')[$entry['id']] ?? null;
            if (($now === null ? null : self::print($now)) !== $entry['after']) {
                return false;
            }
        }

        return true;
    }

    /** @param  array<string, mixed>  $entry */
    private static function print(array $entry): string
    {
        $sort = function (array $part) use (&$sort): array {
            ksort($part);

            return array_map(fn (mixed $value): mixed => is_array($value) ? $sort($value) : $value, $part);
        };

        return hash('sha256', json_encode($sort($entry), JSON_THROW_ON_ERROR));
    }
}
