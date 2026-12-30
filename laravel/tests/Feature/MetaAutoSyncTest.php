<?php

use App\Domain\Integrations\Jobs\PullMetaLeads;
use App\Domain\Integrations\MetaAutoSync;
use App\Domain\Integrations\MetaSyncState;
use App\Support\QueuePump;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Log;
use Tests\Support\EntitlementFixture;
use Tests\Support\FakeMeta;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

/** Everything about bringing new Meta leads in by themselves: how fast, from which forms, and what may go wrong. */
beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-12-28 06:00:30', 'UTC'));
    $this->company = $this->integrationFixture();
    $this->meta = (new FakeMeta)->form('101')->form('102');
});

function metaNames(object $test): array
{
    return DB::table('leads')->where('tenant_id', $test->company['tenant']->id)->orderBy('id')->pluck('name')->all();
}

function metaRow(object $test): object
{
    return DB::table('integration_connections')->where('tenant_id', $test->company['tenant']->id)->where('provider', 'meta_ads')->first();
}

/** The cron job, this many minutes later. */
function metaCron(object $test, int $minutes = 1): void
{
    $test->travel($minutes)->minutes();
    MetaAutoSync::fromCron();
}

// ── How fast ────────────────────────────────────────────────────────────────────────────────────────────────────────

it('is planned for every single minute, so a server cron at any interval starts it', function () {
    $task = collect(app(Schedule::class)->events())->sole(fn ($event) => $event->description === 'meta:recover-leads');
    foreach (range(0, 59) as $minute) {
        $this->travelTo(Carbon::parse('2026-12-28 06:00:00', 'UTC')->addMinutes($minute));
        expect($task->isDue(app()))->toBeTrue('minute '.$minute);
    }
});

it('brings a new lead in with the next cron minute', function (array $page) {
    $this->meta->connect($this->company['tenant']->id, page: $page);
    metaCron($this);
    expect(metaNames($this))->toBe([]);

    $this->meta->lead('101', 'First Enquiry');
    metaCron($this);
    expect(metaNames($this))->toBe(['First Enquiry']);

    $this->meta->lead('102', 'Second Enquiry');
    metaCron($this);
    expect(metaNames($this))->toBe(['First Enquiry', 'Second Enquiry']);
})->with([
    'page subscribed in Meta' => [['subscribed' => true]],
    'page not subscribed, the only one' => [['subscribed' => false]],
    'page switched on by hand' => [['auto' => true]],
]);

it('keeps the promise with a slower server cron too', function (int $every) {
    $this->meta->connect($this->company['tenant']->id);
    foreach (['A', 'B', 'C'] as $name) {
        $this->meta->lead('101', 'Enquiry '.$name);
        metaCron($this, $every);
        expect(metaNames($this))->toContain('Enquiry '.$name);
    }
})->with(['every 2 minutes' => 2, 'every 5 minutes' => 5, 'every 15 minutes' => 15, 'once an hour' => 60]);

it('brings leads in within five minutes when only visits start it', function (string $visitor) {
    config(['queue.web_pump' => true]);
    $this->withCredentials();
    if ($visitor === 'signed in') {
        $this->signIntoPanel($this->company['user']);
    }
    $visit = fn () => $this->getJson('http://app.atelier.test/notifications/feed')->assertStatus($visitor === 'signed in' ? 200 : 401);
    $this->meta->connect($this->company['tenant']->id);
    $visit();
    $this->meta->askedNow();
    $this->meta->lead('101', 'Visit Enquiry');

    foreach ([1, 2, 3, 4] as $minute) {
        $this->travel(1)->minutes();
        $visit();
        expect($this->meta->askedNow())->toBe([], 'minute '.$minute);
    }
    $this->travel(1)->minutes();
    $visit();
    expect(metaNames($this))->toBe(['Visit Enquiry'])->and(DB::table('jobs')->where('queue', 'integrations')->count())->toBe(0);
})->with(['signed in', 'signed out, an idle tab']);

it('does not let a page wait on a server that cannot answer first', function () {
    config(['queue.web_pump' => true]);
    $this->meta->connect($this->company['tenant']->id);
    $this->meta->lead('101', 'Waiting Enquiry');

    $this->get('http://app.atelier.test/login')->assertOk();
    expect(QueuePump::answersFirst())->toBeFalse()->and($this->meta->askedNow())->toBe([]);
});

it('leaves the work to the cron job when visits are not used for it', function () {
    config(['queue.web_pump' => false]);
    $this->meta->connect($this->company['tenant']->id);
    $this->getJson('http://app.atelier.test/notifications/feed')->assertUnauthorized();
    expect($this->meta->askedNow())->toBe([]);
});

it('asks once although many visits come at the same time', function () {
    config(['queue.web_pump' => true]);
    $this->meta->connect($this->company['tenant']->id);
    foreach (range(1, 6) as $visit) {
        $this->getJson('http://app.atelier.test/notifications/feed');
    }
    expect(array_count_values($this->meta->askedNow())['500/leadgen_forms'])->toBe(1);
});

it('looks at once when somebody opens the Meta screen', function () {
    config(['queue.web_pump' => true]);
    $this->withCredentials();
    $this->signIntoPanel($this->company['user']);
    $this->meta->connect($this->company['tenant']->id, ['synced_at' => now()->subMinutes(2)]);
    $this->meta->lead('101', 'Screen Enquiry');
    $this->getJson('http://app.atelier.test/integrations/meta_ads', ['X-Meta-Ping' => '1'])->assertOk();
    expect(metaNames($this))->toBe(['Screen Enquiry']);
});

// ── Which connections and pages ─────────────────────────────────────────────────────────────────────────────────────

it('asks Meta only for a connection that may fetch', function (array $row, array $page, bool $asks) {
    $this->meta->connect($this->company['tenant']->id, $row, $page);
    $this->meta->lead('101', 'Maybe');
    metaCron($this);
    expect($this->meta->askedNow() !== [])->toBe($asks)->and(metaNames($this))->toBe($asks ? ['Maybe'] : []);
})->with([
    'connected' => [['status' => 'connected'], [], true],
    'paused' => [['status' => 'paused'], [], false],
    'not set up' => [['status' => 'not_configured'], [], false],
    'page switched off' => [[], ['auto' => false], false],
    'page switched off although subscribed' => [[], ['auto' => false, 'subscribed' => true], false],
    'page disabled' => [[], ['enabled' => false], false],
    'credentials cleared' => [['credentials_encrypted' => null], [], false],
]);

it('stops with the plan and with the company', function (string $why) {
    $this->meta->connect($this->company['tenant']->id);
    $this->meta->lead('101', 'Nobody');
    $why === 'plan'
        ? DB::table('plan_versions')->where('id', $this->company['plan']->latest_version_id)->update(['meta_integration' => false])
        : DB::table('tenants')->where('id', $this->company['tenant']->id)->update(['status' => 'suspended']);
    metaCron($this);
    expect($this->meta->askedNow())->toBe([])->and(metaNames($this))->toBe([]);
})->with(['plan', 'company']);

it('fetches only the pages that are on when the token sees several', function () {
    $this->meta->pages += ['600' => 'Page 600', '700' => 'Page 700'];
    $this->meta->form('201', page: '600')->form('301', page: '700');
    $page = fn (string $id, array $more) => $more + ['id' => $id, 'name' => 'Page '.$id, 'enabled' => true, 'subscribed' => false, 'forms' => []];
    $this->meta->connect($this->company['tenant']->id, ['settings' => json_encode(['pages' => [
        '500' => $page('500', ['subscribed' => true]), '600' => $page('600', ['auto' => true]), '700' => $page('700', [])]])]);
    foreach (['101' => 'Subscribed', '201' => 'Switched On', '301' => 'Left Off'] as $form => $name) {
        $this->meta->lead((string) $form, $name);
    }
    metaCron($this);
    expect(collect(metaNames($this))->sort()->values()->all())->toBe(['Subscribed', 'Switched On']);
});

it('keeps two studios apart, and one broken connection does not hold up the other', function () {
    $other = $this->integrationFixture();
    $this->meta->connect($this->company['tenant']->id, ['settings' => '{"pages":"broken"}']);
    $this->meta->connect($other['tenant']->id);
    $this->meta->lead('101', 'Other Studio');
    metaCron($this);
    expect(metaNames($this))->toBe([])->and(DB::table('leads')->where('tenant_id', $other['tenant']->id)->pluck('name')->all())->toBe(['Other Studio']);
});

// ── Which forms ─────────────────────────────────────────────────────────────────────────────────────────────────────

it('asks one small question when nothing is new', function () {
    $this->meta->connect($this->company['tenant']->id);
    $this->meta->lead('101', 'Known');
    metaCron($this);
    expect($this->meta->askedNow())->toBe(['101/leads', '102/leads', '500/leadgen_forms']);
    metaCron($this);
    expect($this->meta->askedNow())->toBe(['500/leadgen_forms']);

    $this->meta->lead('102', 'New');
    metaCron($this);
    expect($this->meta->askedNow())->toBe(['102/leads', '500/leadgen_forms'])->and(metaNames($this))->toBe(['Known', 'New']);
});

it('lets a form made in Meta later join by itself', function () {
    $connection = $this->meta->connect($this->company['tenant']->id);
    metaCron($this);
    $this->meta->form('109', questions: ['full_name' => 'Full name', 'phone_number' => 'Phone', 'kitchen_type' => 'Which kitchen?']);
    $this->meta->lead('109', 'New Form Lead', ['kitchen_type' => 'L-shape']);
    metaCron($this);

    $form = json_decode(metaRow($this)->settings, true)['pages']['500']['forms']['109'];
    expect(metaNames($this))->toBe(['New Form Lead'])->and($form['capture'])->toBeTrue()->and($form['questions']['kitchen_type'])->toBe('Which kitchen?')
        ->and(DB::table('integration_form_mappings')->where('connection_id', $connection->id)->where('external_form_id', '109')->value('status'))->toBe('creating_leads')
        ->and(DB::table('leads')->where('name', 'New Form Lead')->value('requirements'))->toContain('kitchen_type: L-shape');
});

it('leaves a form alone while its capture is off', function () {
    $this->meta->connect($this->company['tenant']->id, page: ['forms' => ['101' => ['id' => '101', 'capture' => false], '102' => ['id' => '102', 'capture' => true]]]);
    $this->meta->lead('101', 'Off');
    $this->meta->lead('102', 'On');
    metaCron($this);
    expect(metaNames($this))->toBe(['On'])->and($this->meta->asked)->not->toContain('101/leads');
});

it('still takes the last leads of a form that was just archived', function () {
    $this->meta->connect($this->company['tenant']->id);
    metaCron($this);
    $this->meta->lead('101', 'Last One');
    $this->meta->forms['101']['status'] = 'ARCHIVED';
    metaCron($this);
    expect(metaNames($this))->toBe(['Last One'])
        ->and(json_decode(metaRow($this)->settings, true)['pages']['500']['forms']['101']['status'])->toBe('ARCHIVED');
});

it('finds leads although the totals of Meta are late or missing', function (?int $total, int $minutes) {
    $this->meta->totals = ['101' => $total];
    $this->meta->connect($this->company['tenant']->id);
    metaCron($this);
    $this->meta->lead('101', 'Silent Lead');
    foreach (range(1, $minutes) as $minute) {
        metaCron($this);
    }
    expect(metaNames($this))->toBe(['Silent Lead']);
})->with(['no total at all: within five minutes' => [null, 5], 'a total that does not move: within two hours' => [4, 120]]);

it('takes all of many new leads', function (int $count) {
    $this->meta->connect($this->company['tenant']->id);
    foreach (range(1, $count) as $number) {
        $this->meta->lead('101', 'Lead '.$number);
    }
    metaCron($this);
    expect(metaNames($this))->toHaveCount($count)->and(array_unique(metaNames($this)))->toHaveCount($count);
})->with(['one page' => 50, 'two pages' => 51]);

// ── What may go wrong ───────────────────────────────────────────────────────────────────────────────────────────────

it('says honestly when Meta refuses, and goes on by itself afterwards', function (array|string $trouble, string $status, int $wait) {
    $this->meta->connect($this->company['tenant']->id);
    metaCron($this);
    $this->meta->broken = ['500' => $trouble];
    $this->meta->lead('101', 'During The Trouble');
    metaCron($this);
    expect(metaNames($this))->toBe([])->and(metaRow($this)->status)->toBe($status)
        ->and(MetaSyncState::of(metaRow($this))['pages']['500']['trouble'])->not->toBeNull();

    $this->meta->broken = [];
    metaCron($this, $wait);
    expect(metaNames($this))->toBe(['During The Trouble'])->and(metaRow($this)->status)->toBe('connected')
        ->and(MetaSyncState::of(metaRow($this))['pages']['500']['trouble'])->toBeNull();
})->with([
    'token expired, HTTP 400 with code 190' => [[400, FakeMeta::error(190)], 'needs_attention', 30],
    'token refused, HTTP 401' => [[401, []], 'needs_attention', 30],
    'permission missing' => [[403, FakeMeta::error(200)], 'connected', 1],
    'slow down, HTTP 400 with code 4' => [[400, FakeMeta::error(4)], 'connected', 11],
    'slow down, HTTP 429' => [[429, []], 'connected', 11],
    'Meta is down' => [[500, []], 'connected', 1],
    'no answer' => ['away', 'connected', 1],
]);

it('rests while Meta asks to slow down', function () {
    $this->meta->connect($this->company['tenant']->id);
    $this->meta->broken = ['500' => [429, []]];
    metaCron($this);
    $this->meta->askedNow();
    foreach (range(1, 9) as $minute) {
        metaCron($this);
    }
    expect($this->meta->askedNow())->toBe([]);
});

it('names the page whose leads may not be read although its totals can', function () {
    $this->meta->connect($this->company['tenant']->id);
    $this->meta->lead('101', 'Locked');
    $this->meta->broken = ['leads' => [403, FakeMeta::error(200, 'Requires leads_retrieval')]];
    metaCron($this);
    expect(MetaSyncState::of(metaRow($this))['pages']['500']['leads']['kind'])->toBe('permission')->and(metaRow($this)->status)->toBe('connected');

    $this->meta->broken = [];
    metaCron($this, 11);
    expect(metaNames($this))->toBe(['Locked'])->and(MetaSyncState::of(metaRow($this))['pages']['500'])->not->toHaveKey('leads');
});

it('saves the other leads when one cannot be saved, and tries that one again', function () {
    $this->meta->connect($this->company['tenant']->id);
    foreach (['Good One', 'Bad One', 'Good Two'] as $name) {
        $this->meta->lead('101', $name);
    }
    $broken = true;
    DB::listen(function ($query) use (&$broken): void {
        if ($broken && str_contains($query->sql, 'insert into `leads`') && in_array('Bad One', $query->bindings, true)) {
            throw new RuntimeException('The database hiccuped.');
        }
    });
    metaCron($this);
    expect(collect(metaNames($this))->sort()->values()->all())->toBe(['Good One', 'Good Two']);

    $broken = false;
    metaCron($this, 11);
    expect(collect(metaNames($this))->sort()->values()->all())->toBe(['Bad One', 'Good One', 'Good Two']);
});

it('plans a fetch again that never came back', function () {
    $this->meta->connect($this->company['tenant']->id);
    $this->meta->lead('101', 'Lost And Found');
    MetaAutoSync::run(1, 5);
    DB::table('jobs')->where('queue', 'integrations')->delete();
    metaCron($this, 2);
    expect(metaNames($this))->toBe([]);
    metaCron($this, 4);
    expect(metaNames($this))->toBe(['Lost And Found']);
});

it('never plans a form twice while its fetch still waits in a slow queue', function (int $forms) {
    foreach (range(103, 100 + $forms) as $id) {
        $this->meta->form((string) $id);
    }
    $this->meta->connect($this->company['tenant']->id);
    $last = (string) (100 + $forms);
    $this->meta->lead($last, 'At The End Of The Queue');
    $most = 0;
    // A small server that gets one fetch done per minute.
    foreach (range(1, $forms + 1) as $minute) {
        $this->travel(1)->minutes();
        MetaAutoSync::run(5, 5);
        $most = max($most, DB::table('jobs')->where('queue', 'integrations')->count());
        QueuePump::run('integrations', 0, 1);
    }
    $asked = array_count_values(array_filter($this->meta->askedNow(), fn (string $path): bool => str_ends_with($path, '/leads')));
    expect($most)->toBeLessThanOrEqual($forms)
        ->and($asked[$last.'/leads'])->toBe(1)
        ->and(metaNames($this))->toBe(['At The End Of The Queue']);
})->with(['three forms' => 3, 'twelve forms' => 12, 'thirty-three forms' => 33]);

it('clears a pile of old fetches without asking Meta for each', function (int $old, bool $done) {
    $row = $this->meta->connect($this->company['tenant']->id);
    $this->meta->lead('101', 'Only Once');
    $now = now()->timestamp;
    foreach (range($old, 1) as $round) {
        PullMetaLeads::startForms($row, [['page' => '500', 'form' => '101', 'since' => $now - 86400, 'count' => 1, 'at' => $now - $round * 300]]);
    }
    MetaSyncState::changeForm($row->id, '102', fn (): array => ['count' => 0, 'at' => $now]);
    if ($done) {
        MetaSyncState::changeForm($row->id, '101', fn (): array => ['count' => 1, 'at' => $now]);
    } else {
        MetaAutoSync::run(1, 5);
    }
    $this->meta->askedNow();
    QueuePump::run('integrations', 30, 200);
    expect(DB::table('jobs')->where('queue', 'integrations')->count())->toBe(0)
        ->and($this->meta->askedNow())->toBe($done ? [] : ['101/leads'])
        ->and(metaNames($this))->toBe($done ? [] : ['Only Once'])
        ->and(DB::table('job_batches')->where('pending_jobs', '>', 0)->count())->toBe(0);
})->with([
    'one old fetch, a newer one waits' => [1, false], 'thirty old fetches, a newer one waits' => [30, false],
    'one old fetch, all is in already' => [1, true], 'thirty old fetches, all is in already' => [30, true],
]);

it('writes one line about an outage, with the reason and without the address', function (string $said, string $reason, string $part) {
    $this->meta->form('103')->form('104')->connect($this->company['tenant']->id);
    $lines = [];
    Log::listen(function ($line) use (&$lines): void {
        $lines[] = $line;
    });
    $this->meta->broken = [$part => 'away'];
    $this->meta->awayBecause = $said;
    foreach (range(1, 9) as $minute) {
        metaCron($this);
    }
    expect($lines)->toHaveCount(1)->and($lines[0]->level)->toBe('warning')->and($lines[0]->context)->toBe(['reason' => $reason]);
    foreach (range(1, 20) as $minute) {
        metaCron($this);
    }
    expect(count($lines))->toBeLessThanOrEqual(3);
})->with([
    'no internet' => ['cURL error 6: Could not resolve host: graph.facebook.com (see https://curl.haxx.se/libcurl/c/libcurl-errors.html) for https://graph.facebook.com/v25.0/500/leads?after=secret', 'cURL error 6: Could not resolve host: graph.facebook.com'],
    'too slow' => ['cURL error 28: Operation timed out after 15001 milliseconds with 0 bytes received (see https://curl.haxx.se) for https://graph.facebook.com/v25.0/500', 'cURL error 28: Operation timed out after 15001 milliseconds with 0 bytes received'],
    'refused' => ['cURL error 7: Failed to connect to graph.facebook.com port 443 (see https://curl.haxx.se) for https://graph.facebook.com/', 'cURL error 7: Failed to connect to graph.facebook.com port 443'],
    'something else' => ['Weird text with https://graph.facebook.com/v25.0/500/leads?access_token=secret', 'No answer'],
])->with(['everything is away' => '500', 'only the leads are away' => 'leads']);

it('loses no lead in an outage of Meta or of the internet', function (string $part, int $minutes) {
    $this->meta->connect($this->company['tenant']->id);
    metaCron($this);
    $this->meta->broken = [$part => 'away'];
    $this->meta->lead('101', 'At The Start');
    foreach (range(1, $minutes) as $minute) {
        metaCron($this);
        expect(DB::table('jobs')->where('queue', 'integrations')->count())->toBeLessThanOrEqual(2);
    }
    $this->meta->lead('102', 'At The End');
    $this->meta->broken = [];
    foreach (range(1, 12) as $minute) {
        metaCron($this);
    }
    expect(collect(metaNames($this))->sort()->values()->all())->toBe(['At The End', 'At The Start'])
        ->and(metaRow($this)->status)->toBe('connected');
})->with(['everything' => '500', 'only the leads' => 'leads'])->with(['a minute' => 1, 'five minutes' => 5, 'half an hour' => 30, 'three hours' => 180]);

it('repeats a first look that failed from where it started', function () {
    $this->meta->connect($this->company['tenant']->id, ['last_checked_at' => now()]);
    $this->meta->lead('101', 'Two Days Ago');
    $this->travel(2)->days();
    $this->meta->broken = ['101/leads' => 'away'];
    $this->meta->lead('102', 'Of The Other Form');
    foreach (range(1, 5) as $minute) {
        metaCron($this);
    }
    expect(metaNames($this))->toBe(['Of The Other Form']);
    $this->meta->broken = [];
    foreach (range(1, 12) as $minute) {
        metaCron($this);
    }
    expect(metaNames($this))->toBe(['Of The Other Form', 'Two Days Ago']);
});

it('stops asking for a form that never works, but still takes its next lead', function () {
    $this->meta->form('103')->connect($this->company['tenant']->id);
    $this->meta->broken = ['103/leads' => [400, FakeMeta::error(100)]];
    foreach (range(1, 9) as $round) {
        metaCron($this, 11);
    }
    $this->meta->askedNow();
    metaCron($this, 11);
    expect($this->meta->askedNow())->not->toContain('103/leads');

    $this->meta->broken = [];
    $this->meta->lead('103', 'Works Again');
    metaCron($this);
    expect(metaNames($this))->toBe(['Works Again']);
});

it('remembers what is in when the cache is cleared by a deploy', function () {
    $this->meta->connect($this->company['tenant']->id);
    $this->meta->lead('101', 'Before Deploy');
    metaCron($this);
    $this->meta->askedNow();
    Cache::flush();
    metaCron($this);
    expect($this->meta->askedNow())->toBe(['500/leadgen_forms'])->and(metaNames($this))->toBe(['Before Deploy']);
});

it('loses no lead of a long stop', function (int $hours) {
    $this->meta->connect($this->company['tenant']->id);
    $this->meta->lead('101', 'Before');
    metaCron($this);
    $this->travel(5)->minutes();
    $this->meta->lead('101', 'Early In The Stop');
    $this->travel($hours)->hours();
    $this->meta->lead('101', 'Late In The Stop');
    metaCron($this);
    expect(collect(metaNames($this))->sort()->values()->all())->toBe(['Before', 'Early In The Stop', 'Late In The Stop']);
})->with(['a night' => 10, 'a long weekend' => 80, 'twelve days' => 288]);

it('loses nothing when the first check comes days after connecting', function () {
    $this->meta->connect($this->company['tenant']->id, ['last_checked_at' => now()]);
    $this->travel(2)->hours();
    $this->meta->lead('101', 'Right After Connecting');
    $this->travel(3)->days();
    metaCron($this);
    expect(metaNames($this))->toBe(['Right After Connecting']);
});

it('does not import an old campaign when it is connected for the first time', function () {
    $this->meta->lead('101', 'Last Month', more: ['created_time' => now()->subDays(20)->toIso8601String()]);
    $this->meta->lead('101', 'Yesterday', more: ['created_time' => now()->subHours(20)->toIso8601String()]);
    $this->meta->connect($this->company['tenant']->id);
    metaCron($this);
    expect(metaNames($this))->toBe(['Yesterday']);

    PullMetaLeads::start(metaRow($this), '500', manual: true);
    QueuePump::run('integrations', 20);
    expect(collect(metaNames($this))->sort()->values()->all())->toBe(['Last Month', 'Yesterday']);
});

it('works on jobs that were queued before this version', function () {
    $connection = $this->meta->connect($this->company['tenant']->id);
    $this->meta->lead('101', 'Old Job');
    $job = new PullMetaLeads($connection->tenant_id, $connection->id, '500', '101', now()->subDay()->timestamp, false);
    $old = serialize($job);
    expect($old)->not->toContain('stumbled'); // As a job of the earlier version was written.
    app()->call([unserialize($old), 'handle']);
    expect(metaNames($this))->toBe(['Old Job']);
});

// ── A server for many studios ───────────────────────────────────

it('is shared by as many processes as the server is set to', function (int $runners, array $extra) {
    config(['queue.meta_runners' => $runners]);
    app()->instance(Schedule::class, $schedule = new Schedule);
    Facade::clearResolvedInstance(Schedule::class);
    require base_path('routes/console.php');
    $beside = collect($schedule->events())->filter(fn ($event) => str_contains((string) $event->command, 'meta:sync-leads'));

    expect($beside->map(fn ($event) => (int) substr($event->command, -1))->values()->all())->toBe($extra)
        ->and($beside->every(fn ($event) => $event->runInBackground && $event->withoutOverlapping))->toBeTrue()
        ->and($beside->map->mutexName()->unique()->count())->toBe(count($extra))
        ->and(collect($schedule->events())->where('description', 'meta:recover-leads')->count())->toBe(1);
})->with(['one' => [1, []], 'none set' => [0, []], 'three' => [3, [2, 3]]]);

it('asks Meta once about a studio, whichever process comes first', function (array $order) {
    $this->meta->connect($this->company['tenant']->id);
    metaCron($this);
    $this->meta->lead('101', 'First Enquiry');
    $this->travel(1)->minutes();
    $synced = [];
    foreach ($order as $runner) {
        $runner === 1 ? MetaAutoSync::fromCron() : $this->artisan('meta:sync-leads', ['runner' => $runner])->assertSuccessful();
        $this->travel(1)->seconds();
        $synced[] = metaRow($this)->synced_at;
    }

    expect(metaNames($this))->toBe(['First Enquiry'])->and(array_unique($synced))->toHaveCount(1);
})->with(['the scheduler first' => [[1, 2, 3]], 'another first' => [[3, 1, 2]]]);
