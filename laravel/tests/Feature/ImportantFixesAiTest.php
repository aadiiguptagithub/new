<?php

// The AI part of the "important" faults, repaired on 30 December 2026.
//  A1  While the AI thinks about a voice command, nothing of the studio is locked; the checks are made before and again at the save.
//  A2  A command shows what it would change. It is saved after one confirm, deleting always waits for it, and the last command can be undone.
//  A3  The SaaS admin sets on the plan how many questions a day go to the app's shared AI.
//  A4  Voice to text asks for the same right and plan as the assistant.
//  A14 "Record voice" may use the microphone in the studio's panel, and nowhere else.
//  A0  is in ImportantFixesAiKnowledgeTest.php.

use App\Domain\Ai\AiBudget;
use App\Domain\Ai\AiCompanyControl;
use App\Domain\Crm\LeadForms;
use App\Domain\Entitlements\Models\Plan;
use App\Domain\Entitlements\PlanExtras;
use App\Domain\Identity\Models\PlatformUser;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Client\Request as OutgoingRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\BoqDeskFixture as Desk;
use Tests\Support\PlanStates;
use Tests\TestCase;

uses(DatabaseTransactions::class, PlanStates::class);

const IMPORTANT_AI = 'http://app.atelier.test/api/v1/ai/';
const IMPORTANT_ADMIN = 'http://admin.atelier.test';
/** The first bytes of what Chrome records. */
const IMPORTANT_WEBM = "\x1A\x45\xDF\xA3\x9F\x42\x86\x81\x01\x42\xF7\x81\x01\x42\xF2\x81\x04\x42\xF3\x81\x08\x42\x82\x84webm\x42\x87\x81\x04\x42\x85\x81\x02\x18\x53\x80\x67\x01\x02\x03\x04";

/** A studio with the AI on. ->sent holds what the AI service got, ->answer is what it says next. $shared: with the app's key instead of an own one. */
function importantAi(TestCase $test, bool $shared = false): stdClass
{
    config(['services.ai.enabled' => true]);
    $ai = (object) ['studio' => Desk::studio($test), 'sent' => [], 'answer' => 'Fine.'];
    importantConnection($shared ? null : $ai->studio['tenant']);
    Desk::as($test, $ai->studio, 'owner');
    Http::fake(['https://api.dl.new/*' => function (OutgoingRequest $request) use ($ai) {
        $ai->sent[] = $request->body();
        $answer = $ai->answer instanceof Closure ? ($ai->answer)($request) : $ai->answer;

        return Http::response(['choices' => [['message' => ['content' => $answer]]], 'usage' => ['total_tokens' => 50]]);
    }]);

    return $ai;
}

/** The own connection of a studio, or the shared one of the app. */
function importantConnection(?int $tenant): void
{
    DB::table('ai_connections')->updateOrInsert(['scope_key' => $tenant === null ? 'platform' : 'tenant:'.$tenant], [
        'scope_type' => $tenant === null ? 'platform' : 'tenant', 'tenant_id' => $tenant, 'enabled' => true, 'share_with_workspaces' => $tenant === null, 'provider' => 'dl_deepseek',
        'base_url' => 'https://api.dl.new/v1', 'model' => 'deepseek/deepseek-v4.1-flash-1017', 'sealed_api_key' => Crypt::encryptString('dl_sk_testImportantFixes123456789'), 'created_at' => now(), 'updated_at' => now(),
    ]);
}

/** What the AI plans for a voice command. */
function importantPlan(array $actions, string $transcript = 'as said', bool $inScope = true): string
{
    return json_encode(['in_scope' => $inScope, 'transcript' => $transcript, 'summary' => 'Done', 'actions' => $actions], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
}

/** Both lists of the visit as they are stored, without what changes with every save. */
function importantNotes(object $visit, bool $whole = false): array
{
    $report = json_decode((string) DB::table('lead_tasks')->where('public_id', $visit->public_id)->value('visit_report'), true) ?: [];
    $lists = ['remarks' => $report['visitor_remarks'] ?? [], 'questionnaires' => $report['visitor_questionnaires'] ?? []];

    return $whole ? $lists : [
        'remarks' => array_column($lists['remarks'], 'body'),
        'questionnaires' => array_map(fn (array $entry): array => ['title' => $entry['title'], 'questions' => $entry['questions'], 'answers' => array_values($entry['answers'])], $lists['questionnaires']),
    ];
}

/** Vik's running visit with one remark and one filled questionnaire "Kitchen sizes", and the AI ready. Vik is signed in. */
function importantVisit(TestCase $test, stdClass $ai, string $client = 'Command Client'): object
{
    $visit = Desk::visitAt($test, $ai->studio, Desk::lead($ai->studio, $client), 'started');
    $id = $test->postJson($visit->url.'/notes/questionnaire', ['title' => 'Kitchen sizes', 'questions' => "Area\nBudget\nFinish", 'request_key' => (string) Str::uuid()])->assertOk()->json('id');
    $test->postJson($visit->url.'/notes/answers', ['questionnaire_id' => $id, 'revision' => 1, 'answers' => ['0' => '180', '1' => '350000']])->assertOk();
    $visit->questionnaire = $id;
    $visit->remark = importantNotes($visit, whole: true)['remarks'][0]['id'];

    return $visit;
}

function importantCommand(TestCase $test, object $visit, array $input): TestResponse
{
    return $test->postJson($visit->url.'/ai-command', $input);
}

/** Every kind of step a command can take: what the AI plans, what the person says, whether something is lost by it, and the words in the list. */
dataset('steps', [
    'a remark' => [fn (object $visit): array => [['op' => 'add_remark', 'body' => 'Client wants oak']], 'client wants oak', false, ['Add the remark "Client wants oak"']],
    'a new questionnaire' => [fn (object $visit): array => [['op' => 'create_questionnaire', 'title' => 'Balcony', 'questions' => [['label' => 'Length', 'type' => 'number', 'answer' => '12'], ['label' => 'Tiles', 'type' => 'text']]]], 'new questionnaire Balcony, length 12', false,
        ['Add the new questionnaire "Balcony" with 2 questions', '"Balcony": answer "Length" with "12"']],
    'an empty answer filled' => [fn (object $visit): array => [['op' => 'update_questionnaire', 'questionnaire_id' => $visit->questionnaire, 'answers' => ['2' => 'Matt']]], 'finish matt', false, ['"Kitchen sizes": answer "Finish" with "Matt"']],
    'an answer changed' => [fn (object $visit): array => [['op' => 'update_questionnaire', 'questionnaire_id' => $visit->questionnaire, 'answers' => ['0' => '200']]], 'area 200', false, ['"Kitchen sizes": change "Area" from "180" to "200"']],
    'a question renamed and one added' => [fn (object $visit): array => [['op' => 'update_questionnaire', 'questionnaire_id' => $visit->questionnaire, 'rename_questions' => ['0' => 'Floor area'], 'add_questions' => [['label' => 'Chimney', 'type' => 'text', 'answer' => 'Yes']]]], 'rename area, add chimney', false,
        ['"Kitchen sizes": rename the question "Area" to "Floor area"', '"Kitchen sizes": add the question "Chimney" with the answer "Yes"']],
    'the remark deleted' => [fn (object $visit): array => [['op' => 'delete_remark', 'remark_id' => $visit->remark]], 'delete the remark', true, ['Delete the remark "'.Desk::VISIT_REMARK.'"']],
    'a question deleted' => [fn (object $visit): array => [['op' => 'update_questionnaire', 'questionnaire_id' => $visit->questionnaire, 'remove_questions' => [1]]], 'budget wala question hata do', true, ['"Kitchen sizes": delete the question "Budget" and its answer "350000"']],
    'an answer emptied' => [fn (object $visit): array => [['op' => 'update_questionnaire', 'questionnaire_id' => $visit->questionnaire, 'answers' => ['1' => '']]], 'budget khali kar do', true, ['"Kitchen sizes": delete the answer "350000" of "Budget"']],
    'the questionnaire deleted' => [fn (object $visit): array => [['op' => 'delete_questionnaire', 'questionnaire_id' => $visit->questionnaire]], 'delete the questionnaire', true, ['Delete the questionnaire "Kitchen sizes" and its 2 answers']],
    'a remark added and one deleted' => [fn (object $visit): array => [['op' => 'add_remark', 'body' => 'New sizes taken'], ['op' => 'delete_remark', 'remark_id' => $visit->remark]], 'add a remark and remove the old one', true, ['Add the remark "New sizes taken"', 'Delete the remark "'.Desk::VISIT_REMARK.'"']],
]);

// ---------------------------------------------------------------------------------------------------------------
// A1 Nothing is locked while the AI answers
// ---------------------------------------------------------------------------------------------------------------

test('A1: while the AI thinks, no transaction is open and nothing was locked', function (array $input, bool $audio) {
    $ai = importantAi($this);
    $visit = importantVisit($this, $ai);
    $outside = DB::transactionLevel();
    $locks = [];
    $seen = null;
    DB::listen(function ($query) use (&$locks): void {
        // The counters of the day are single rows of the cache, changed and given back at once.
        if (preg_match('/for update|lock in share mode/i', $query->sql) === 1 && ! str_contains($query->sql, 'cache')) {
            $locks[] = $query->sql;
        }
    });
    $ai->answer = function () use (&$seen, &$locks): string {
        $seen = ['level' => DB::transactionLevel(), 'locks' => count($locks)];

        return importantPlan([['op' => 'add_remark', 'body' => 'Client wants oak']], 'client wants oak');
    };
    if ($audio) {
        config(['services.ai.enabled' => true]);
        DB::table('ai_connections')->where('scope_key', 'tenant:'.$ai->studio['tenant'])->update(['provider' => 'google', 'base_url' => 'https://generativelanguage.googleapis.com/v1beta', 'model' => 'gemini-3-flash']);
        Http::fake(['https://generativelanguage.googleapis.com/*' => fn () => Http::response(['candidates' => [['content' => ['parts' => [['text' => ($ai->answer)()]]]]]])]);
        $input['audio'] = UploadedFile::fake()->createWithContent('note.webm', IMPORTANT_WEBM);
    }
    importantCommand($this, $visit, $input)->assertOk()->assertJsonPath('ok', true);

    expect($seen)->toBe(['level' => $outside, 'locks' => 0])
        ->and($locks)->not->toBe([])  // the save itself is still made with the locks of every other CRM write
        ->and(DB::transactionLevel())->toBe($outside);
})->with([
    'typed, shown first' => [['command' => 'client wants oak'], false], 'typed, saved at once' => [['command' => 'client wants oak', 'auto' => '1'], false],
    'a voice note, shown first' => [[], true], 'a voice note, saved at once' => [['auto' => '1'], true],
]);

test('A1: who may not work on the visit is refused before the AI is asked', function (string $who, string $state, int $status) {
    $ai = importantAi($this);
    $visit = Desk::visitAt($this, $ai->studio, Desk::lead($ai->studio, 'Closed Client'), $state);
    Desk::as($this, $ai->studio, $who);
    foreach ([['command' => 'add remark: oak'], ['command' => 'add remark: oak', 'auto' => '1']] as $input) {
        importantCommand($this, $visit, $input)->assertStatus($status);
    }
    expect($ai->sent)->toBe([])->and(importantNotes($visit)['remarks'])->not->toContain('oak');
})->with([
    'the viewer' => ['vera', 'started', 403], 'a BOQ Maker' => ['esha', 'started', 403], 'Sales, who may not write in a visit' => ['sara', 'started', 422],
    'a submitted visit' => ['vik', 'submitted', 422], 'an approved visit' => ['owner', 'approved', 422], 'a cancelled visit' => ['owner', 'cancelled', 422],
]);

test('A1: a plan that has ended is refused before the AI is asked', function (string $state) {
    $ai = importantAi($this);
    $visit = importantVisit($this, $ai);
    $this->planState($ai->studio['tenant'], $state);
    expect((string) importantCommand($this, $visit, ['command' => 'client wants oak', 'auto' => '1'])->assertForbidden()->json('message'))->not->toBe('')
        ->and($ai->sent)->toBe([])->and(importantNotes($visit)['remarks'])->toBe([Desk::VISIT_REMARK]);
})->with(['trial over long ago', 'paid, over', 'over long ago', 'on hold']);

test('A1: what changed while the AI was thinking is checked again before the save', function (Closure $meanwhile, bool $byHand) {
    $ai = importantAi($this);
    $visit = importantVisit($this, $ai);
    $ai->answer = function () use ($meanwhile, $ai, $visit): string {
        $meanwhile($ai->studio, $visit);

        return importantPlan([['op' => 'add_remark', 'body' => 'Client wants oak'], ['op' => 'update_questionnaire', 'questionnaire_id' => $visit->questionnaire, 'answers' => ['0' => '999']]]);
    };
    $told = importantCommand($this, $visit, ['command' => 'client wants oak, area 999', 'auto' => '1']);
    expect($told->status())->toBeIn([403, 422])->and($told->json('ok') ?? false)->toBeFalse()
        ->and(importantNotes($visit)['remarks'])->toBe([Desk::VISIT_REMARK])
        ->and(json_encode(importantNotes($visit)))->not->toContain('999');
})->with([
    'the visit was submitted' => [fn (array $studio, object $visit) => DB::table('lead_tasks')->where('public_id', $visit->public_id)->update(['visit_submitted_at' => now()]), false],
    'the visit was closed' => [fn (array $studio, object $visit) => DB::table('lead_tasks')->where('public_id', $visit->public_id)->update(['state' => 'cancelled']), false],
    'the visit went to somebody else' => [fn (array $studio, object $visit) => DB::table('lead_tasks')->where('public_id', $visit->public_id)->update(['assignee_id' => $studio['lila']->id]), false],
    'the member was suspended' => [fn (array $studio) => DB::table('memberships')->where('id', $studio['vik']->id)->update(['status' => 'suspended']), false],
    'the plan ended' => [fn (array $studio) => DB::table('tenant_subscriptions')->where('tenant_id', $studio['tenant'])->update(['status' => 'suspended', 'suspended_from' => 'active']), false],
    'somebody changed the questionnaire' => [function (array $studio, object $visit): void {
        $report = json_decode((string) DB::table('lead_tasks')->where('public_id', $visit->public_id)->value('visit_report'), true);
        $report['visitor_questionnaires'][0]['revision']++;
        DB::table('lead_tasks')->where('public_id', $visit->public_id)->update(['visit_report' => json_encode($report)]);
    }, true],
]);

// ---------------------------------------------------------------------------------------------------------------
// A2 Shown first, one confirm, and undo
// ---------------------------------------------------------------------------------------------------------------

test('A2: a command first shows what it would change, and saves exactly that after the confirm', function (Closure $steps, string $said, bool $loses, array $words) {
    $ai = importantAi($this);
    $visit = importantVisit($this, $ai);
    $before = importantNotes($visit, whole: true);
    $ai->answer = importantPlan($steps($visit), $said);

    $shown = importantCommand($this, $visit, ['command' => $said])->assertOk()->assertJsonPath('saved', false)->assertJsonPath('applied', []);
    expect(importantNotes($visit, whole: true))->toBe($before)
        ->and(array_column($shown->json('planned'), 'text'))->toBe($words)
        ->and(in_array(true, array_column($shown->json('planned'), 'deletes'), true))->toBe($loses)
        ->and($shown->json('summary'))->toContain('Nothing is saved yet')
        ->and(DB::table('idempotency_keys')->where('operation', 'ai-command-undo')->where('scope', 'like', 'ai-visit:'.$ai->studio['tenant'].':%')->exists())->toBeFalse();

    $saved = importantCommand($this, $visit, ['confirm' => $shown->json('confirm')])->assertOk()->assertJsonPath('saved', true)->assertJsonPath('confirm', null);
    $after = importantNotes($visit, whole: true);
    expect($after)->not->toBe($before)->and($saved->json('applied'))->not->toBe([])->and($ai->sent)->toHaveCount(1);

    // A second press of the same button, or the page sent twice, saves nothing twice.
    importantCommand($this, $visit, ['confirm' => $shown->json('confirm')])->assertOk()->assertJsonPath('saved', true)->assertJsonPath('applied', $saved->json('applied'));
    expect(importantNotes($visit, whole: true))->toBe($after)->and($ai->sent)->toHaveCount(1);
})->with('steps');

test('A2: with "Auto-execute" on, additions are saved at once and deleting still waits for the confirm', function (Closure $steps, string $said, bool $loses, array $words) {
    $ai = importantAi($this);
    $visit = importantVisit($this, $ai);
    $before = importantNotes($visit, whole: true);
    $ai->answer = importantPlan($steps($visit), $said);

    $told = importantCommand($this, $visit, ['command' => $said, 'auto' => '1'])->assertOk()->assertJsonPath('saved', ! $loses);
    if ($loses) {
        expect(importantNotes($visit, whole: true))->toBe($before)->and($told->json('confirm'))->not->toBeNull()->and($told->json('applied'))->toBe([]);
    } else {
        expect(importantNotes($visit, whole: true))->not->toBe($before)->and($told->json('confirm'))->toBeNull()->and($told->json('applied'))->not->toBe([]);
    }
})->with('steps');

test('A2: undo brings back exactly what was there', function (Closure $steps, string $said) {
    $ai = importantAi($this);
    $visit = importantVisit($this, $ai);
    $this->postJson($visit->url.'/notes/remark', ['body' => 'A later remark', 'request_key' => (string) Str::uuid()])->assertOk();
    $before = importantNotes($visit);
    $ids = fn (): array => array_map(fn (array $list): array => array_column($list, 'id'), importantNotes($visit, whole: true));
    $order = $ids();
    $ai->answer = importantPlan($steps($visit), $said);
    $page = fn (): string => (string) $this->get($visit->url)->assertOk()->getContent();
    expect($page())->not->toContain('data-vq-undo');
    $shown = importantCommand($this, $visit, ['command' => $said])->json('confirm');
    importantCommand($this, $visit, ['confirm' => $shown])->assertOk();
    expect($page())->toContain('data-vq-undo')->toContain('Last Aura command');

    importantCommand($this, $visit, ['undo' => '1'])->assertOk()->assertJsonPath('undone', true);
    expect(importantNotes($visit))->toBe($before)->and($ids())->toBe($order)->and($page())->not->toContain('data-vq-undo');
    // Only once, and the undone list cannot be confirmed again.
    importantCommand($this, $visit, ['undo' => '1'])->assertConflict();
    importantCommand($this, $visit, ['confirm' => $shown])->assertConflict();
    expect(importantNotes($visit))->toBe($before)->and($ai->sent)->toHaveCount(1);
})->with('steps');

test('A2: the undone questionnaire can be filled again, and a page opened before the undo cannot save over it', function () {
    $ai = importantAi($this);
    $visit = importantVisit($this, $ai);
    $ai->answer = importantPlan([['op' => 'update_questionnaire', 'questionnaire_id' => $visit->questionnaire, 'answers' => ['0' => '200']]]);
    importantCommand($this, $visit, ['command' => 'area 200', 'auto' => '1'])->assertOk()->assertJsonPath('saved', true);
    $open = importantNotes($visit, whole: true)['questionnaires'][0]['revision'];
    importantCommand($this, $visit, ['undo' => '1'])->assertOk();
    $save = fn (int $revision, string $area) => $this->postJson($visit->url.'/notes/answers', ['questionnaire_id' => $visit->questionnaire, 'revision' => $revision, 'answers' => ['0' => $area, '1' => '350000']]);
    $save($open, '777')->assertConflict();
    expect(importantNotes($visit)['questionnaires'][0]['answers'][0])->toBe('180');
    $save($open + 1, '190')->assertOk();
    expect(importantNotes($visit)['questionnaires'][0]['answers'][0])->toBe('190');
});

test('A2: undo refuses when it would destroy newer work, and touches nothing', function (Closure $meanwhile, int $status) {
    $ai = importantAi($this);
    $visit = importantVisit($this, $ai);
    $ai->answer = importantPlan([['op' => 'update_questionnaire', 'questionnaire_id' => $visit->questionnaire, 'answers' => ['0' => '200']]]);
    importantCommand($this, $visit, ['command' => 'area 200', 'auto' => '1'])->assertJsonPath('saved', true);
    $meanwhile($this, $ai->studio, $visit);
    $before = importantNotes($visit, whole: true);
    importantCommand($this, $visit, ['undo' => '1'])->assertStatus($status);
    expect(importantNotes($visit, whole: true))->toBe($before);
})->with([
    'the answers were edited since' => [fn (TestCase $test, array $studio, object $visit) => $test->postJson($visit->url.'/notes/answers', ['questionnaire_id' => $visit->questionnaire, 'revision' => 3, 'answers' => ['0' => '210', '1' => '1']])->assertOk(), 409],
    'the questionnaire was deleted since' => [fn (TestCase $test, array $studio, object $visit) => $test->deleteJson($visit->url.'/questionnaires/'.$visit->questionnaire)->assertOk(), 409],
    'somebody else presses it' => [fn (TestCase $test, array $studio) => Desk::as($test, $studio, 'lila'), 409],
    'a person who may not write here' => [fn (TestCase $test, array $studio) => Desk::as($test, $studio, 'vera'), 403],
    'a day later' => [fn () => DB::table('idempotency_keys')->where('operation', 'ai-command-undo')->update(['expires_at' => now()->subMinute()]), 409],
    'the visit was submitted' => [fn (TestCase $test, array $studio, object $visit) => DB::table('lead_tasks')->where('public_id', $visit->public_id)->update(['visit_submitted_at' => now()]), 422],
]);

test('A2: a remark somebody added since does not stop the undo and stays', function () {
    $ai = importantAi($this);
    $visit = importantVisit($this, $ai);
    $ai->answer = importantPlan([['op' => 'add_remark', 'body' => 'By Aura']]);
    importantCommand($this, $visit, ['command' => 'note this', 'auto' => '1'])->assertJsonPath('saved', true);
    $this->postJson($visit->url.'/notes/remark', ['body' => 'By hand', 'request_key' => (string) Str::uuid()])->assertOk();
    importantCommand($this, $visit, ['undo' => '1'])->assertOk();
    expect(importantNotes($visit)['remarks'])->toBe([Desk::VISIT_REMARK, 'By hand']);
});

test('A2: a list can be confirmed only by the same person, for the same visit, unchanged and in time', function (string $case) {
    $ai = importantAi($this);
    $visit = importantVisit($this, $ai);
    $other = Desk::visitAt($this, $ai->studio, Desk::lead($ai->studio, 'Other Client'), 'started');
    $ai->answer = importantPlan([['op' => 'add_remark', 'body' => 'By Aura']]);
    $sealed = (string) importantCommand($this, $visit, ['command' => 'note this'])->json('confirm');
    $target = $visit;
    match ($case) {
        'another person' => Desk::as($this, $ai->studio, 'owner'),
        'another visit' => $target = $other,
        'changed on the way' => $sealed = substr($sealed, 0, -6).'AAAAAA',
        'nonsense' => $sealed = 'add_remark',
        'half an hour later' => $this->travel(31)->minutes(),
    };
    importantCommand($this, $target, ['confirm' => $sealed])->assertConflict();
    expect(importantNotes($visit)['remarks'])->toBe([Desk::VISIT_REMARK])->and(importantNotes($other)['remarks'])->toBe([Desk::VISIT_REMARK]);
})->with(['another person', 'another visit', 'changed on the way', 'nonsense', 'half an hour later']);

test('A2: a wrong questionnaire never means "the only one"', function (array $target, bool $found) {
    $ai = importantAi($this);
    $visit = importantVisit($this, $ai);
    $before = importantNotes($visit);
    foreach ([['op' => 'update_questionnaire', 'answers' => ['0' => '999']], ['op' => 'delete_questionnaire']] as $step) {
        $ai->answer = importantPlan([$step + $target], 'delete the questionnaire');
        $told = importantCommand($this, $visit, ['command' => 'delete the questionnaire, area 999', 'auto' => $step['op'] === 'update_questionnaire' ? '1' : '0'])->assertOk();
        if (! $found) {
            expect($told->json('confirm'))->toBeNull()->and($told->json('planned'))->toBe([])->and($told->json('summary'))->toContain('not found on this visit');
        } else {
            expect($told->json('planned'))->not->toBe([]);
        }
    }
    expect(importantNotes($visit) === $before)->toBe(! $found);
})->with([
    'an invented ID' => [['questionnaire_id' => '01HZZZZZZZZZZZZZZZZZZZZZZZ'], false], 'no ID at all' => [[], false], 'another name' => [['title' => 'Bathroom sizes list'], false], 'a wrong ID with a wrong name' => [['questionnaire_id' => 'x', 'title' => 'Wardrobe'], false],
    'two letters' => [['title' => 'it'], false], 'its exact name' => [['title' => 'kitchen SIZES'], true], 'a part of its name' => [['title' => 'Kitchen'], true], 'the name where the ID belongs' => [['questionnaire_id' => 'Kitchen sizes'], true],
]);

test('A2: a name or question that fits two is not guessed', function () {
    $ai = importantAi($this);
    $visit = importantVisit($this, $ai);
    $this->postJson($visit->url.'/notes/questionnaire', ['title' => 'Kitchen finishes', 'questions' => "Shutter colour\nHandle colour", 'request_key' => (string) Str::uuid()])->assertOk();
    $before = importantNotes($visit);
    $ai->answer = importantPlan([['op' => 'delete_questionnaire', 'title' => 'Kitchen']], 'delete kitchen');
    importantCommand($this, $visit, ['command' => 'delete kitchen'])->assertJsonPath('confirm', null);
    $ai->answer = importantPlan([['op' => 'update_questionnaire', 'title' => 'Kitchen finishes', 'remove_questions' => ['colour'], 'answers' => ['colour' => 'Red']]], 'delete colour');
    importantCommand($this, $visit, ['command' => 'delete colour'])->assertJsonPath('confirm', null);
    expect(importantNotes($visit))->toBe($before);
});

test('A2: a template taken with left out questions loses nothing of value, so it needs no confirm in auto', function () {
    $ai = importantAi($this);
    $visit = importantVisit($this, $ai);
    $template = Desk::inStudio($ai->studio, fn () => app(LeadForms::class)->publish(['kind' => 'questionnaire', 'title' => 'Modular Kitchen', 'questionnaire_for_leads' => false, 'questionnaire_for_site_visits' => true, 'fields' => [
        ['key' => 'field_1', 'label' => 'Area', 'type' => 'number', 'required' => false, 'options' => []], ['key' => 'field_2', 'label' => 'Appliance', 'type' => 'text', 'required' => false, 'options' => []],
    ]]));
    $ai->answer = importantPlan([['op' => 'use_template', 'template_id' => $template->public_id, 'answers' => ['0' => '180'], 'remove_questions' => [1]]], 'x');
    $told = importantCommand($this, $visit, ['command' => 'Modular Kitchen template select karo, area 180, appliance delete kar do', 'auto' => '1'])->assertOk()->assertJsonPath('saved', true);
    expect(array_column($told->json('planned'), 'text'))->toBe(['Add the questionnaire "Modular Kitchen" from your templates', '"Modular Kitchen": answer "Area" with "180"', '"Modular Kitchen": leave out the question "Appliance"'])
        ->and(importantNotes($visit)['questionnaires'][1])->toBe(['title' => 'Modular Kitchen', 'questions' => ['Area'], 'answers' => ['180']]);
    importantCommand($this, $visit, ['undo' => '1'])->assertOk();
    expect(importantNotes($visit)['questionnaires'])->toHaveCount(1)->and(DB::table('lead_forms')->where('public_id', $template->public_id)->whereNull('archived_at')->exists())->toBeTrue();
});

test('A2: "Auto-execute" is not ticked by itself, and every control of before is still there', function (string $who) {
    $ai = importantAi($this);
    $visit = importantVisit($this, $ai);
    Desk::as($this, $ai->studio, $who);
    foreach ([$visit->url, $visit->url.'?modal=1'] as $url) {
        $html = (string) $this->get($url)->assertOk()->getContent();
        expect(preg_match('/<input[^>]*data-vq-auto-execute[^>]*>/', $html, $box))->toBe(1)
            ->and($box[0])->not->toContain('checked')
            ->and($html)->toContain('Record voice')->toContain('Upload audio')->toContain('Auto-execute remarks')->toContain('Save plain remark')->toContain('Run Aura command');
    }
})->with(['vik', 'owner', 'lila']);

test('A2: a confirmed list still needs the AI to be allowed for this company, the undo does not', function () {
    $ai = importantAi($this);
    $visit = importantVisit($this, $ai);
    $ai->answer = importantPlan([['op' => 'add_remark', 'body' => 'By Aura']]);
    $sealed = importantCommand($this, $visit, ['command' => 'note this'])->json('confirm');
    app(AiCompanyControl::class)->set($ai->studio['tenant'], false);
    importantCommand($this, $visit, ['confirm' => $sealed])->assertForbidden()->assertJsonPath('message', AiCompanyControl::SWITCHED_OFF);
    app(AiCompanyControl::class)->set($ai->studio['tenant'], true);
    importantCommand($this, $visit, ['confirm' => $sealed])->assertOk();
    app(AiCompanyControl::class)->set($ai->studio['tenant'], false);
    importantCommand($this, $visit, ['undo' => '1'])->assertOk();
    expect(importantNotes($visit)['remarks'])->toBe([Desk::VISIT_REMARK]);
});

// ---------------------------------------------------------------------------------------------------------------
// A3 The number of the plan
// ---------------------------------------------------------------------------------------------------------------

function importantPlanLimit(stdClass $ai, ?int $limit): void
{
    PlanExtras::setAiPerDay((int) DB::table('tenant_subscriptions')->where('tenant_id', $ai->studio['tenant'])->value('plan_version_id'), $limit);
}

test('A3: the plan decides how many questions a day go to the shared AI', function (?int $limit, bool $shared, int $used, bool $goes, ?string $says) {
    $ai = importantAi($this, $shared);
    importantPlanLimit($ai, $limit);
    DB::table('memberships')->where('tenant_id', $ai->studio['tenant'])->where('role', '<>', 'owner')->update(['status' => 'suspended']);
    if ($used > 0) {
        RateLimiter::increment(AiCompanyControl::dayKey($ai->studio['tenant']), 86400, $used);
    }
    $told = $this->postJson(IMPORTANT_AI.'ask', ['prompt' => 'How many leads do we have?'])->assertStatus($goes ? 200 : 429);
    expect($ai->sent)->toHaveCount($goes ? 1 : 0);
    if ($says !== null) {
        expect((string) $told->json('message'))->toContain($says);
    }
})->with([
    'no number, a normal day' => [null, true, 30, true, null], 'no number, the last one' => [null, true, 399, true, null], 'no number, used up' => [null, true, 400, false, 'This workspace has used'],
    'twenty, the first' => [20, true, 0, true, null], 'twenty, the last one' => [20, true, 19, true, null], 'twenty, used up' => [20, true, 20, false, 'Your plan includes 20 AI questions a day'],
    'one, used up' => [1, true, 1, false, 'Your plan includes 1 AI question a day'], 'none' => [0, true, 0, false, 'Your plan does not include the app\'s shared AI'], 'more than the standard' => [1000, true, 700, true, null],
    'an own key has the standard limit' => [20, false, 300, true, null], 'an own key with a plan without AI' => [0, false, 5, true, null], 'an own key, the standard used up' => [20, false, 400, false, 'This workspace has used'],
]);

test('A3: the number counts for every kind of subscription and every way to the AI together', function (string $status) {
    $ai = importantAi($this, shared: true);
    $visit = importantVisit($this, $ai);
    Desk::as($this, $ai->studio, 'owner');
    DB::table('tenant_subscriptions')->where('tenant_id', $ai->studio['tenant'])->update(['status' => $status]);
    importantPlanLimit($ai, 8);  // the Owner's share of it is 4
    $ai->answer = fn (OutgoingRequest $request): string => str_contains($request->body(), 'CURRENT_VISIT_STATE') ? importantPlan([]) : json_encode(['summary' => 'ok', 'values' => ['name' => 'Rohit']]);
    $ways = [
        fn () => $this->postJson(IMPORTANT_AI.'ask', ['prompt' => 'How many leads do we have?']),
        fn () => $this->postJson(IMPORTANT_AI.'autofill', ['idea' => 'a lead', 'context_type' => 'lead_create', 'fields' => [['name' => 'name', 'type' => 'text']]]),
        fn () => $this->postJson(IMPORTANT_AI.'transcribe', ['polish_text' => 'kitchen chota hai']),
        fn () => importantCommand($this, $visit, ['command' => 'client wants oak']),
    ];
    foreach ($ways as $way) {
        $way()->assertOk();
    }
    foreach ($ways as $way) {
        expect((string) $way()->assertStatus(429)->json('message'))->toContain('your share');
    }
    // Two more people have the other half, then the day of the studio is over for everybody.
    Desk::as($this, $ai->studio, 'mona');
    foreach (range(1, 4) as $ignored) {
        $ways[0]()->assertOk();
    }
    Desk::as($this, $ai->studio, 'sara');
    $told = (string) $ways[0]()->assertStatus(429)->json('message');
    expect($told)->toContain('Your plan includes 8 AI questions a day')->toContain('ask the studio owner')->and($ai->sent)->toHaveCount(8)
        ->and(app(AiCompanyControl::class)->usage($ai->studio['tenant']))->toMatchArray(['today' => 8, 'daily_limit' => 8]);
})->with(['active', 'trial']);

test('A3: a free plan keeps its number too', function (int $limit, bool $goes) {
    $ai = importantAi($this, shared: true);
    DB::table('plan_versions')->where('id', DB::table('tenant_subscriptions')->where('tenant_id', $ai->studio['tenant'])->value('plan_version_id'))->update(['monthly_amount_minor' => 0, 'annual_amount_minor' => 0]);
    importantPlanLimit($ai, $limit);
    $this->postJson(IMPORTANT_AI.'ask', ['prompt' => 'How many leads do we have?'])->assertStatus($goes ? 200 : 429);
})->with([[5, true], [0, false]]);

test('A3: the SaaS admin sets the number in the plan form, and a new version keeps it', function (mixed $typed, bool $sent, ?int $stored) {
    $this->withCredentials();
    ['actor' => $admin, 'plan' => $plan] = $this->entitlementFixture();
    $this->signIntoPanel($admin);
    PlanExtras::setAiPerDay((int) $plan->latest_version_id, 77);
    $terms = ['name' => 'Studio', 'currency' => 'INR', 'monthly_price' => '100.00', 'annual_price' => '1000.00', 'seat_limit' => 3, 'project_limit' => 3, 'storage_limit_bytes' => 100, 'publish_now' => 1];
    $this->patchJson(IMPORTANT_ADMIN.'/plans/'.$plan->public_id, $terms + ($sent ? ['ai_limit' => $typed] : []) + ['request_key' => (string) Str::uuid(), 'revision' => Plan::find($plan->id)->revision, 'admin_password' => 'acceptance-test-passphrase'])->assertSuccessful();
    $version = (int) Plan::find($plan->id)->published_version_id;
    expect($version)->not->toBe((int) $plan->latest_version_id)->and(PlanExtras::aiPerDay($version))->toBe($stored)
        ->and(PlanExtras::aiPerDay((int) $plan->latest_version_id))->toBe(77);  // who bought the old version keeps its number
    $html = (string) $this->get(IMPORTANT_ADMIN.'/plans')->assertOk()->getContent();
    expect($html)->toContain('data-plan-ai="'.($stored ?? '').'"')->toContain('id="qe-ai"');
    $this->get(IMPORTANT_ADMIN.'/plans/'.$plan->public_id)->assertOk()->assertSee('AI questions (shared AI)')->assertSee(AiBudget::label($stored));
})->with(['a number' => [25, true, 25], 'none at all' => [0, true, 0], 'empty is the standard' => [null, true, null], 'an empty text' => ['', true, null], 'not sent stays' => [null, false, 77], 'the largest' => [100000, true, 100000]]);

test('A3: a wrong number is refused', function (mixed $typed) {
    $this->withCredentials();
    ['actor' => $admin, 'plan' => $plan] = $this->entitlementFixture();
    $this->signIntoPanel($admin);
    $this->patchJson(IMPORTANT_ADMIN.'/plans/'.$plan->public_id, ['name' => 'Studio', 'currency' => 'INR', 'monthly_price' => '100.00', 'annual_price' => '1000.00', 'ai_limit' => $typed, 'request_key' => (string) Str::uuid(), 'revision' => 1, 'admin_password' => 'acceptance-test-passphrase'])
        ->assertUnprocessable();
    expect(PlanExtras::aiPerDay((int) $plan->latest_version_id))->toBeNull();
})->with([-1, 100001, 'many', 2.5]);

test('A3: own limits of one company start with the number of its plan and can change it', function (bool $sent, ?int $typed, ?int $stored) {
    $ai = importantAi($this, shared: true);
    importantPlanLimit($ai, 30);
    $admin = PlatformUser::factory()->create(['role' => 'owner', 'password' => 'acceptance-test-passphrase']);
    $this->signIntoPanel($admin);
    $row = DB::table('tenant_subscriptions')->where('tenant_id', $ai->studio['tenant'])->first();
    $company = DB::table('tenants')->where('id', $ai->studio['tenant'])->value('public_id');
    $this->get(IMPORTANT_ADMIN.'/companies/'.$company.'?tab=subscription')->assertOk()->assertSee('In the plan (shared AI)')->assertSee('Up to 30 a day')->assertSee('0 of 30');
    $this->postJson(IMPORTANT_ADMIN.'/companies/'.$company.'/plan', ['request_key' => (string) Str::uuid(), 'revision' => $row->revision, 'admin_password' => 'acceptance-test-passphrase', 'currency' => 'INR', 'monthly_price' => '100.00', 'annual_price' => '1000.00', 'accept_over_limit' => 1]
        + ($sent ? ['ai_limit' => $typed] : []))->assertSuccessful();
    $version = (int) DB::table('tenant_subscriptions')->where('tenant_id', $ai->studio['tenant'])->value('plan_version_id');
    expect($version)->not->toBe((int) $row->plan_version_id)->and(PlanExtras::aiPerDay($version))->toBe($stored)->and(PlanExtras::aiPerDay((int) $row->plan_version_id))->toBe(30);
})->with(['not sent' => [false, null, 30], 'another number' => [true, 90, 90], 'emptied' => [true, null, null]]);

test('A3: hiding a plan and the lead number do not touch the AI number', function () {
    ['plan' => $plan] = $this->entitlementFixture();
    $version = (int) $plan->latest_version_id;
    PlanExtras::setAiPerDay($version, 0);
    PlanExtras::hide((int) $plan->id, true);
    PlanExtras::setLeadsPerMonth($version, 40);
    expect(PlanExtras::aiPerDay($version))->toBe(0)->and(PlanExtras::isHidden((int) $plan->id))->toBeTrue()->and(PlanExtras::savedLeads($version))->toBe(40);
    PlanExtras::setAiPerDay($version, null);
    expect(PlanExtras::aiPerDay($version))->toBeNull()->and(PlanExtras::isHidden((int) $plan->id))->toBeTrue()->and(PlanExtras::savedLeads($version))->toBe(40);
});

// ---------------------------------------------------------------------------------------------------------------
// A4 Voice to text
// ---------------------------------------------------------------------------------------------------------------

test('A4: voice to text is for those who may write a remark', function (string $who, bool $may) {
    $ai = importantAi($this);
    $ai->answer = 'The kitchen is small.';
    Desk::as($this, $ai->studio, $who);
    foreach ([['polish_text' => 'kitchen chota hai'], ['audio' => UploadedFile::fake()->createWithContent('note.webm', IMPORTANT_WEBM)]] as $input) {
        $told = $this->post(IMPORTANT_AI.'transcribe', $input, ['Accept' => 'application/json']);
        expect($told->status() === 403)->toBe(! $may);
    }
    expect($ai->sent === [])->toBe(! $may);
})->with(['the Owner' => ['owner', true], 'the Manager' => ['mona', true], 'Sales' => ['sara', true], 'the Site Visitor' => ['vik', true], 'the Site Visitor Lead' => ['lila', true], 'the Viewer' => ['vera', false], 'a BOQ Maker' => ['esha', false]]);

test('A4: a company whose plan has ended gets the same refusal as from the assistant', function (string $state, bool $goes) {
    $ai = importantAi($this);
    $this->planState($ai->studio['tenant'], $state);
    foreach (['ask' => ['prompt' => 'How many leads do we have?'], 'transcribe' => ['polish_text' => 'kitchen chota hai']] as $path => $input) {
        $told = $this->postJson(IMPORTANT_AI.$path, $input)->assertStatus($goes ? 200 : 403);
        if (! $goes) {
            expect($told->json('message'))->toBe('An active or trial workspace subscription is required to use the AI assistant.');
        }
    }
    expect($ai->sent)->toHaveCount($goes ? 2 : 0);
})->with([['trial', true], ['trial, 2 days left', true], ['paid', true], ['paid, extra days', true], ['extra days', true], ['trial over long ago', false], ['paid, over', false], ['over long ago', false], ['on hold', false]]);

// ---------------------------------------------------------------------------------------------------------------
// A14 The microphone
// ---------------------------------------------------------------------------------------------------------------

test('A14: the microphone is open for the studio\'s own pages only', function () {
    $ai = importantAi($this);
    $visit = importantVisit($this, $ai);
    $policy = fn (string $url): string => (string) $this->get($url)->headers->get('Permissions-Policy');
    // The visit page can be opened from any page of the panel without a new document, so all of them carry the same rule.
    foreach (['http://app.atelier.test/', 'http://app.atelier.test/site-visits', $visit->url, 'http://app.atelier.test/leads'] as $url) {
        expect($policy($url))->toBe('camera=(), microphone=(self), geolocation=(self)');
    }
    foreach ([IMPORTANT_ADMIN.'/', IMPORTANT_ADMIN.'/login'] as $url) {
        expect($policy($url))->toContain('microphone=()')->toContain('camera=()')->toContain('geolocation=()');
    }
    foreach (['http://www.atelier.test/', 'http://forms.atelier.test/'] as $url) {
        expect($policy($url))->not->toContain('microphone=(self)');
    }
});

test('A14: what a browser records is accepted', function (string $name, string $bytes) {
    $ai = importantAi($this);
    $ai->answer = importantPlan([['op' => 'add_remark', 'body' => 'By voice']]);
    $visit = importantVisit($this, $ai);
    DB::table('ai_connections')->where('scope_key', 'tenant:'.$ai->studio['tenant'])->update(['provider' => 'google', 'base_url' => 'https://generativelanguage.googleapis.com/v1beta', 'model' => 'gemini-3-flash']);
    Http::fake(['https://generativelanguage.googleapis.com/*' => fn () => Http::response(['candidates' => [['content' => ['parts' => [['text' => importantPlan([['op' => 'add_remark', 'body' => 'By voice']])]]]]]])]);
    importantCommand($this, $visit, ['audio' => UploadedFile::fake()->createWithContent($name, $bytes)])->assertOk()->assertJsonPath('planned.0.text', 'Add the remark "By voice"');
})->with([
    'Chrome, Edge, Android' => ['site-visit-command.webm', IMPORTANT_WEBM],
    'Safari, iPhone' => ['site-visit-command.m4a', "\x00\x00\x00\x1CftypM4A \x00\x00\x02\x00M4A isommp42".str_repeat("\x00", 400)],
    'Safari, as a video box' => ['site-visit-command.m4a', "\x00\x00\x00\x1Cftypmp42\x00\x00\x02\x00mp42isom".str_repeat("\x00", 400)],
]);

test('A14: the page tells honestly why the microphone did not open', function () {
    $script = (string) file_get_contents(resource_path('js/app.js'));
    expect($script)->not->toContain('Microphone permission denied')
        ->and($script)->toContain('Your browser does not let this site use the microphone')->toContain('No microphone was found on this device')->toContain('Another app may be using it');
});
