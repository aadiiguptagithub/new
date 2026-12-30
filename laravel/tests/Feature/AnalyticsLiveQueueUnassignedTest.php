<?php

use App\Domain\Crm\LeadDirectory;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

// Open work without an assignee is one row of the report's live queue. It used to have an empty name and role, on the
// "Team & Live" tab and in the export; it is now called "Unassigned", like the same case in the users table.

const REPORTS_URL = 'http://app.atelier.test/reports';

/** A studio whose owner is signed in, with one open task per entry of $tasks: [kind, days from now, has an assignee]. */
function liveQueueStudio(): Closure
{
    return function (array $tasks): array {
        $studio = $this->entitlementFixture();
        app(TenantContext::class)->set($studio['tenant']->id);
        $member = DB::table('memberships')->where('tenant_id', $studio['tenant']->id)->where('user_id', $studio['user']->id)->firstOrFail();
        $lead = app(LeadDirectory::class)->record(['name' => 'Queue sample', 'source' => 'manual', 'assignee_id' => $member->id], (string) Str::uuid(), $studio['user']->id);
        $leadId = DB::table('leads')->where('public_id', $lead->public_id)->value('id');
        foreach ($tasks as [$kind, $days, $assigned]) {
            DB::table('lead_tasks')->insert([
                'public_id' => (string) Str::ulid(), 'tenant_id' => $studio['tenant']->id, 'lead_id' => $leadId, 'assignee_id' => $assigned ? $member->id : null,
                'kind' => $kind, 'state' => 'open', 'starts_at' => now()->addDays($days), 'request_key' => (string) Str::uuid(),
                'request_fingerprint' => hash('sha256', (string) Str::uuid()), 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $this->withCredentials();
        $this->signIntoPanel($studio['user']);

        return $studio;
    };
}

/** The rows of the export between the "Live assignee" heading and the next heading, as lists of cells. */
function liveQueueRows(string $csv): array
{
    $lines = preg_split('/\r?\n/', trim($csv, "\u{FEFF}\r\n"));
    $start = collect($lines)->search(fn (string $line): bool => str_starts_with(ltrim($line, '"'), 'Live assignee'));
    $rows = [];
    foreach (array_slice($lines, $start + 1) as $line) {
        $cells = str_getcsv($line);
        if (count($cells) !== 8 || ! is_numeric($cells[7])) {
            break;
        }
        $rows[] = $cells;
    }

    return $rows;
}

it('names open work without an assignee "Unassigned" in the live queue and in the export', function (string $kind, int $days, int $column): void {
    liveQueueStudio()->call($this, [[$kind, $days, false], ['follow_up', -2, true]]);

    $rows = liveQueueRows($this->get(REPORTS_URL.'?period=all&export=csv')->assertOk()->streamedContent());
    $unassigned = collect($rows)->firstWhere(0, 'Unassigned');

    expect(collect($rows)->pluck(0)->all())->not->toContain('')
        ->and($unassigned)->not->toBeNull()
        ->and($unassigned[1])->toBe('')
        ->and((int) $unassigned[$column])->toBe(1)
        ->and((int) $unassigned[7])->toBe(1)
        ->and(count($rows))->toBe(2);

    $this->get(REPORTS_URL.'?period=all&view=team')->assertOk()
        ->assertSee('<th scope="row">Unassigned</th><td>—</td>', false)
        ->assertDontSee('<th scope="row"></th>', false);
})->with([
    'an overdue follow-up' => ['follow_up', -3, 2],
    'a follow-up next week' => ['follow_up', 6, 5],
    'a follow-up due a month ago' => ['follow_up', -30, 2],
    'a follow-up in a month' => ['follow_up', 30, 5],
]);

it('adds no Unassigned row when every open task has an assignee', function (array $tasks): void {
    liveQueueStudio()->call($this, $tasks);

    $rows = liveQueueRows($this->get(REPORTS_URL.'?period=all&export=csv')->assertOk()->streamedContent());

    expect(collect($rows)->pluck(0)->all())->not->toContain('Unassigned')->not->toContain('');
    $this->get(REPORTS_URL.'?period=all&view=team')->assertOk()->assertDontSee('<th scope="row">Unassigned</th><td>—</td>', false);
})->with([
    'one assigned follow-up' => [[['follow_up', -1, true]]],
    'two assigned follow-ups' => [[['follow_up', 2, true], ['follow_up', -4, true]]],
    'no open task at all' => [[]],
]);
