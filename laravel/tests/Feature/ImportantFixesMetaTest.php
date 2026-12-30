<?php

// The important faults of the test of 29 December 2026, part 2: Meta takes the access away for a while.
// However long Meta refuses and whatever it says, the leads of that time come in afterwards, and the studio is told.

use App\Domain\Integrations\MetaAutoSync;
use App\Domain\Integrations\MetaSyncState;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Support\EntitlementFixture;
use Tests\Support\FakeMeta;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-12-28 06:00:30', 'UTC'));
    $this->company = $this->integrationFixture();
    $this->tenant = (int) $this->company['tenant']->id;
    // The plan runs on; what happens when it ends is another matter.
    DB::table('tenant_subscriptions')->where('tenant_id', $this->tenant)->update(['ends_at' => now()->addYear(), 'grace_ends_at' => now()->addYear()]);
    $this->meta = (new FakeMeta)->form('101')->form('102');
});

function refusedCron(object $test, int $times, int $every = 1): void
{
    foreach (range(1, $times) as $round) {
        $test->travel($every)->minutes();
        MetaAutoSync::fromCron();
    }
}

/** @return list<string> */
function refusedNames(object $test): array
{
    return DB::table('leads')->where('tenant_id', $test->tenant)->orderBy('name')->pluck('name')->all();
}

function refusedRow(object $test): object
{
    return DB::table('integration_connections')->where('tenant_id', $test->tenant)->where('provider', 'meta_ads')->first();
}

it('brings in every lead of the time in which Meta refused', function (array $answer, int $minutes) {
    $this->meta->connect($this->tenant);
    $this->meta->lead('101', 'A before');
    refusedCron($this, 2);
    expect(refusedNames($this))->toBe(['A before']);

    $this->meta->broken = ['leads' => $answer];
    $this->meta->lead('101', 'B at the start');
    refusedCron($this, 12, intdiv($minutes, 24));
    $this->meta->lead('102', 'C in the middle');
    refusedCron($this, 12, intdiv($minutes, 24));
    $this->meta->lead('101', 'D at the end');
    expect(refusedNames($this))->toBe(['A before']);

    $this->meta->broken = [];
    refusedCron($this, 7, 10);
    expect(refusedNames($this))->toBe(['A before', 'B at the start', 'C in the middle', 'D at the end']);
})->with([
    'no permission' => [[403, FakeMeta::error(200, 'Requires leads_retrieval permission')]],
    'Leads Access Manager' => [[400, FakeMeta::error(10, 'Lead access denied')]],
    'slow down' => [[429, FakeMeta::error(4)]],
    'something Meta does not explain' => [[400, FakeMeta::error(100)]],
    'Meta is down' => [[503, FakeMeta::error(2)]],
])->with(['half an hour' => 24, 'two hours' => 120, 'two days' => 2880, 'forty days' => 57600]);

it('brings them in when the token was dead for a long time', function (int $days) {
    $this->meta->connect($this->tenant);
    refusedCron($this, 2);
    $this->meta->broken = ['500' => [400, FakeMeta::error(190)], 'leads' => [400, FakeMeta::error(190)]];
    $this->meta->lead('101', 'Lead of that time');
    refusedCron($this, 6, $days * 240);
    expect(refusedRow($this)->status)->toBe('needs_attention');
    $this->meta->broken = [];
    refusedCron($this, 2, 31);
    expect(refusedNames($this))->toBe(['Lead of that time'])->and(refusedRow($this)->status)->toBe('connected');
})->with(['one day' => 1, 'forty days' => 40]);

it('brings in the leads of the time without a plan once the company has one again', function (int $days, int $found) {
    $this->meta->connect($this->tenant);
    refusedCron($this, 2);
    $plan = fn (Carbon $ends) => DB::table('tenant_subscriptions')->where('tenant_id', $this->tenant)->update(['ends_at' => $ends, 'grace_ends_at' => $ends]);
    $plan(now()->subMinute());
    $this->meta->lead('101', 'Right after the end');
    refusedCron($this, 3, $days * 480);
    $this->meta->lead('102', 'Just before the renewal');
    refusedCron($this, 2);
    expect(refusedNames($this))->toBe([]);
    $plan(now()->addYear());
    refusedCron($this, 3);
    expect(refusedNames($this))->toHaveCount($found)->toContain('Just before the renewal');
})->with(['three days' => [3, 2], 'sixty days' => [60, 2], 'longer than Meta keeps them' => [120, 1]]);

it('asks a refused form only now and then', function () {
    $this->meta->connect($this->tenant);
    refusedCron($this, 2);
    $this->meta->broken = ['101/leads' => [403, FakeMeta::error(200)]];
    $this->meta->lead('101', 'Waits');
    refusedCron($this, 100);
    $this->meta->askedNow();
    // A whole day after the first tries: about one try an hour, and each try asks once more with fewer details.
    refusedCron($this, 144, 10);
    $asked = count(array_filter($this->meta->askedNow(), fn (string $path): bool => $path === '101/leads'));
    expect($asked)->toBeGreaterThanOrEqual(30)->toBeLessThanOrEqual(50);
});

it('takes a new lead of a refused form without waiting an hour', function () {
    $this->meta->connect($this->tenant);
    refusedCron($this, 2);
    $this->meta->broken = ['101/leads' => [403, FakeMeta::error(200)]];
    $this->meta->lead('101', 'First');
    refusedCron($this, 100);
    $this->meta->broken = [];
    refusedCron($this, 12);
    $this->meta->lead('101', 'Second');
    refusedCron($this, 2);
    expect(refusedNames($this))->toBe(['First', 'Second']);
});

it('starts at once after the access was checked', function () {
    $row = $this->meta->connect($this->tenant);
    refusedCron($this, 2);
    $this->meta->broken = ['leads' => [403, FakeMeta::error(200)]];
    $this->meta->lead('101', 'Waits');
    refusedCron($this, 100);
    $this->meta->broken = [];
    MetaSyncState::fresh((int) $row->id);
    refusedCron($this, 1);
    expect(refusedNames($this))->toBe(['Waits']);
});

it('tells the studio in the bell while Meta gives no leads', function (array $broken, bool $told) {
    $this->meta->connect($this->tenant);
    refusedCron($this, 2);
    $this->withCredentials();
    $this->signIntoPanel($this->company['user']);
    $feed = fn (): string => (string) $this->withHeaders(['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json'])->get('http://app.atelier.test/notifications/feed')->assertOk()->json('html');
    expect($feed())->not->toContain('Meta does not give access to your leads');

    $this->meta->broken = $broken;
    $this->meta->lead('101', 'Waits');
    refusedCron($this, 3);
    expect(str_contains($feed(), 'Meta does not give access to your leads'))->toBe($told);

    $this->meta->broken = [];
    refusedCron($this, 12);
    expect($feed())->not->toContain('Meta does not give access to your leads')->and(refusedNames($this))->toBe(['Waits']);
})->with([
    'the leads are refused' => [['leads' => [403, FakeMeta::error(200)]], true],
    'the forms are refused' => [['500/leadgen_forms' => [403, FakeMeta::error(200)]], true],
    'Meta is slow' => [['leads' => [429, FakeMeta::error(4)]], false],
    'Meta is away' => [['leads' => 'away'], false],
]);
