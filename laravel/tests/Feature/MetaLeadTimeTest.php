<?php

use App\Domain\Crm\LeadDirectory;
use App\Domain\Integrations\Jobs\PullMetaLeads;
use App\Domain\Integrations\MetaAutoSync;
use App\Domain\Tenancy\Actions\AvailableMemberships;
use App\Domain\Tenancy\TenantContext;
use App\Support\DisplayTime;
use App\Support\QueuePump;
use App\Support\WorkflowAlerts;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\EntitlementFixture;
use Tests\Support\FakeMeta;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

/** A lead that reaches the CRM late keeps the time at which its form was filled in, and still counts as news. */
beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-20 06:00:00', 'UTC'));
    $this->company = $this->integrationFixture();
    $this->tenant = (int) $this->company['tenant']->id;
    DB::table('tenant_subscriptions')->where('tenant_id', $this->tenant)->update(['ends_at' => now()->addMonths(3), 'grace_ends_at' => now()->addMonths(3)]);
    $this->meta = (new FakeMeta)->form('101')->form('102');
    $this->connection = $this->meta->connect($this->tenant, secrets: ['app_secret' => 'app-secret']);
    MetaAutoSync::fromCron();
});

/** @return array<string, string> the time each lead shows, by name */
function timeShown(object $test, string $column = 'created_at'): array
{
    return DB::table('leads')->where('tenant_id', $test->tenant)->orderBy('id')->pluck($column, 'name')->all();
}

/** Meta announces the lead; the job reads it from Meta. */
function timeAnnounce(object $test, string $lead): void
{
    $body = json_encode(['object' => 'page', 'entry' => [['id' => '500', 'changes' => [['field' => 'leadgen', 'value' => ['page_id' => '500', 'form_id' => '101', 'leadgen_id' => $lead]]]]]]);
    $test->call('POST', 'http://forms.atelier.test/webhooks/lead-intake/meta/'.$test->connection->public_id, [], [], [],
        ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, 'app-secret')], $body)->assertOk();
    QueuePump::run('integrations', 20);
}

it('shows when the form was filled in, however late the lead comes in', function (int $minutes, string $way) {
    $lead = $this->meta->lead('101', 'Late Lead');
    $filled = now()->toDateTimeString();
    $this->travel($minutes)->minutes();
    match ($way) {
        'check' => MetaAutoSync::fromCron(),
        'last 30 days' => PullMetaLeads::start($this->connection, '500', manual: true, minutes: 43200),
        'notification' => timeAnnounce($this, $lead),
    };
    QueuePump::run('integrations', 20);

    $saved = DB::table('leads')->where('tenant_id', $this->tenant)->sole();
    expect([$saved->created_at, $saved->last_submitted_at])->toBe([$filled, $filled])
        // The history tells when the CRM got it.
        ->and(DB::table('lead_activity')->where('lead_id', $saved->id)->where('kind', 'lead.created')->value('created_at'))->toBe(now()->toDateTimeString());

    $this->withCredentials();
    $this->signIntoPanel($this->company['user']);
    $shown = DisplayTime::format($filled, 'd M Y, g:i a');
    $this->get('http://app.atelier.test/leads')->assertOk()->assertSee($shown);
    $this->get('http://app.atelier.test/leads/'.$saved->url_reference)->assertOk()->assertSee($shown);
})->with([
    'a minute' => 1, 'three hours' => 180, 'a night' => 720, 'a day' => 1440, 'five days' => 7200, 'four weeks' => 40320,
])->with(['check', 'last 30 days', 'notification']);

it('lists the leads of a long gap newest first', function (int $leads, int $minutesApart) {
    $expected = [];
    foreach (range(1, $leads) as $number) {
        $this->travel($minutesApart)->minutes();
        $this->meta->lead($minutesApart === 0 || $number % 3 ? '101' : '102', $expected[] = 'Gap '.str_pad((string) $number, 3, '0', STR_PAD_LEFT));
    }
    $this->travel(10)->minutes();
    MetaAutoSync::fromCron();
    QueuePump::run('integrations', 60);

    $listed = DB::table('leads')->where('tenant_id', $this->tenant)->orderByRaw('COALESCE(last_submitted_at, created_at) DESC')->orderByDesc('id')->pluck('name')->all();
    expect($listed)->toBe(array_reverse($expected));
    $this->withCredentials();
    $this->signIntoPanel($this->company['user']);
    $this->get('http://app.atelier.test/leads')->assertOk()->assertSeeInOrder(array_slice($listed, 0, 5));
})->with(['a few' => [5, 60], 'a busy night' => [72, 20], 'a full page of Meta and more' => [130, 10], 'all in the same minute' => [6, 0]]);

it('puts an old lead below the leads that were added since', function () {
    $this->meta->lead('102', 'From The Morning');
    $this->travel(5)->hours();
    timeAnnounce($this, $this->meta->lead('101', 'From The Afternoon')); // Comes in at once.
    $this->travel(1)->hours();
    MetaAutoSync::fromCron();
    expect(timeShown($this))->toBe(['From The Afternoon' => '2026-12-20 11:00:00', 'From The Morning' => '2026-12-20 06:00:00']);
});

it('keeps the latest enquiry time when the same person asked twice', function (int $firstIn, int $secondIn, string $created, string $latest) {
    $ids = [];
    foreach (['Asha Verma', 'Asha Verma'] as $name) {
        $ids[] = $this->meta->lead('101', $name, ['phone_number' => '+919811100001']);
        $this->travel(3)->hours();
    }
    timeAnnounce($this, $ids[$firstIn]);
    timeAnnounce($this, $ids[$secondIn]);

    $lead = DB::table('leads')->where('tenant_id', $this->tenant)->sole();
    expect([(int) $lead->submission_count, $lead->created_at, $lead->last_submitted_at])->toBe([2, $created, $latest]);
})->with([
    'in order' => [0, 1, '2026-12-20 06:00:00', '2026-12-20 09:00:00'],
    'the older one comes in last' => [1, 0, '2026-12-20 09:00:00', '2026-12-20 09:00:00'],
]);

it('uses the current time when Meta gives no usable time', function (mixed $time) {
    $lead = $this->meta->lead('101', 'No Time', more: ['created_time' => $time]);
    timeAnnounce($this, $lead);
    expect(timeShown($this))->toBe(['No Time' => now()->toDateTimeString()])->and(timeShown($this, 'last_submitted_at'))->toBe(['No Time' => now()->toDateTimeString()]);
})->with(['missing' => null, 'empty' => '', 'not a time' => 'soon-ish', 'in the future' => '2027-03-01T10:00:00+0000', 'before 1970' => '1960-01-01T00:00:00+0000', 'a year zero' => '0000-00-00T00:00:00+0000']);

it('reads the time zone of Meta', function (string $time) {
    timeAnnounce($this, $this->meta->lead('101', 'Zoned', more: ['created_time' => $time]));
    expect(timeShown($this))->toBe(['Zoned' => '2026-12-20 04:30:00']);
})->with(['UTC' => '2026-12-20T04:30:00+0000', 'India' => '2026-12-20T10:00:00+0530', 'California' => '2026-12-19T20:30:00-0800', 'Zulu' => '2026-12-20T04:30:00Z']);

it('rings for a late lead at the moment it comes in', function (int $hours) {
    $this->meta->lead('101', 'Rings Late');
    $filled = now();
    $this->travel($hours)->hours();
    MetaAutoSync::fromCron();
    $bell = function (): ?array {
        app(TenantContext::class)->set($this->tenant);
        $member = app(AvailableMemberships::class)->query($this->company['user'])->where('memberships.tenant_id', $this->tenant)->first();
        $items = app(WorkflowAlerts::class)->for($member, $this->company['user']->id, 30);
        app(TenantContext::class)->clear();

        return collect($items)->first(fn (array $item) => str_contains($item['title'], 'Rings Late'));
    };
    expect($bell())->not->toBeNull()->and($bell()['alert'])->toBeTrue()->and($bell()['time'])->toBe(DisplayTime::format($filled, 'd M, g:i a'));
    $this->travel(3)->hours();
    expect($bell()['alert'])->toBeFalse();
    $this->travel(8)->days();
    expect($bell())->toBeNull();
})->with(['after an hour' => 1, 'after a day' => 24, 'after twelve days' => 288]);

it('does not count the time as part of the enquiry when a request is repeated', function () {
    app(TenantContext::class)->set($this->tenant);
    $key = (string) Str::uuid();
    $record = fn (?CarbonImmutable $at): object => app(LeadDirectory::class)->record(['name' => 'Same Request', 'phone' => '+919811100009', 'source' => 'meta'], $key, null, submittedAt: $at);
    $first = $record(CarbonImmutable::parse('2026-12-19 10:00:00', 'UTC'));
    expect($record(null)->public_id)->toBe($first->public_id)->and(timeShown($this))->toBe(['Same Request' => '2026-12-19 10:00:00']);
});
