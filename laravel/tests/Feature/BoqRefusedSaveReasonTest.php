<?php

// A refused save on the BOQ template pages and in the BOQ builder says why, on the page.
// The toast only says "Check the highlighted fields and try again."; these pages used to show nothing else.
//  1. The template editor lists every reason the server gives for a refused save.
//  2. So does the template list (new template).
//  3. So does the BOQ builder, except for its item drawer and its project-details drawer, which list their own.
// Every rule is checked with several cases; each case is a request the page's own forms can send.

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\BoqDeskFixture as Desk;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;
use Tests\TestCase;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

const REFUSED_APP = 'http://app.atelier.test';

/**
 * A studio with its Owner signed in, a lead BOQ with one line, and a template with one room and one item.
 *
 * @return array{boq: array{scope: string, revision: int, line: string, room: string}, template: string, revision: int, room: string, line: string, version: string}
 */
function refusedSaveStudio(TestCase $test): array
{
    $studio = Desk::studio($test);
    $boq = Desk::boq($studio, Desk::lead($studio, 'Refused Client'));
    Desk::as($test, $studio, 'owner');
    $version = (string) DB::table('boq_catalogue_item_versions')->where('tenant_id', $studio['tenant'])->orderBy('id')->value('public_id');
    $key = fn (): array => ['request_key' => (string) Str::uuid()];
    $template = $test->postJson(REFUSED_APP.'/boq-templates', ['name' => 'Bedroom set', 'kind' => 'template', 'type' => 'room'] + $key())->assertCreated()->json();
    $room = $test->postJson(REFUSED_APP.'/boq-templates/'.$template['document'].'/group', ['name' => 'Bedroom', 'type' => 'room', 'revision' => $template['revision']] + $key())->assertOk()->json();
    $line = $test->postJson(REFUSED_APP.'/boq-templates/'.$template['document'].'/line',
        ['group' => $room['group'], 'catalogue_version' => $version, 'quantity' => '2', 'revision' => $room['revision']] + $key())->assertOk()->json();

    return ['boq' => $boq, 'template' => $template['document'], 'revision' => (int) $line['revision'], 'room' => $room['group'], 'line' => $line['line'], 'version' => $version];
}

/**
 * Sends a save the server refuses, the way the page's form does, and returns the page the member lands on
 * together with every reason the server gives for the refusal.
 *
 * @param  array<string, mixed>  $body
 * @return array{0: TestResponse, 1: list<string>}
 */
function refusedSave(TestCase $test, string $from, string $path, array $body): array
{
    $reasons = Arr::flatten($test->postJson(REFUSED_APP.$path, $body + ['request_key' => (string) Str::uuid()])->assertStatus(422)->json('errors'));
    expect($reasons)->not->toBeEmpty();
    $page = $test->from(REFUSED_APP.$from)->followingRedirects()->post(REFUSED_APP.$path, $body + ['request_key' => (string) Str::uuid()])->assertOk();

    return [$page, $reasons];
}

// ── Rule 1: the template editor ──────────────────────────────────────────────────────────────────────────────────────

it('says in the template editor why a save was refused', function (string $operation, array $change) {
    $s = refusedSaveStudio($this);
    $body = match ($operation) {
        'edit-line' => ['line' => $s['line'], 'quantity' => '3', 'material_rate' => '100', 'labour_rate' => '50', 'markup_percent' => '10'],
        'line' => ['group' => $s['room'], 'catalogue_version' => $s['version'], 'quantity' => '1'],
        'group' => ['name' => 'Kitchen', 'type' => 'room'],
        'move' => ['group' => $s['room'], 'name' => 'Master bedroom'],
        'update' => ['name' => 'Bedroom set', 'status' => 'active'],
        'clone' => ['name' => 'Bedroom set copy'],
    };

    [$page, $reasons] = refusedSave($this, '/boq-templates/'.$s['template'], '/boq-templates/'.$s['template'].'/'.$operation, $change + $body + ['revision' => $s['revision']]);

    $page->assertSee('data-boq-template-errors', false);
    foreach ($reasons as $reason) {
        $page->assertSee($reason);
    }
    expect((int) DB::table('boq_templates')->where('public_id', $s['template'])->value('revision'))->toBe($s['revision']);
})->with([
    'item quantity below zero' => ['edit-line', ['quantity' => '-2']],
    'item quantity that is not a number' => ['edit-line', ['quantity' => 'abc']],
    'item quantity of zero' => ['edit-line', ['quantity' => '0']],
    'item quantity left empty' => ['edit-line', ['quantity' => '']],
    'material rate below zero' => ['edit-line', ['material_rate' => '-5']],
    'labour rate that is not a number' => ['edit-line', ['labour_rate' => 'x']],
    'markup below zero' => ['edit-line', ['markup_percent' => '-1']],
    'markup above 1000' => ['edit-line', ['markup_percent' => '1000.5']],
    'two wrong values at once' => ['edit-line', ['quantity' => '-2', 'material_rate' => 'abc']],
    'new item with a quantity of zero' => ['line', ['quantity' => '0']],
    'new item without a rate item' => ['line', ['catalogue_version' => '']],
    'room without a name' => ['group', ['name' => '']],
    'room name of 141 characters' => ['group', ['name' => 'NNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNN']],
    'group of an unknown kind' => ['group', ['type' => 'zone']],
    'room renamed to nothing' => ['move', ['name' => '']],
    'template renamed to nothing' => ['update', ['name' => '']],
    'duplicate without a name' => ['clone', ['name' => '']],
]);

it('shows no refusal in the template editor after a good save', function (array $change) {
    $s = refusedSaveStudio($this);

    $this->from(REFUSED_APP.'/boq-templates/'.$s['template'])->followingRedirects()->post(REFUSED_APP.'/boq-templates/'.$s['template'].'/edit-line', $change
        + ['line' => $s['line'], 'quantity' => '3', 'material_rate' => '100', 'labour_rate' => '50', 'markup_percent' => '10', 'revision' => $s['revision'], 'request_key' => (string) Str::uuid()])
        ->assertOk()->assertDontSee('data-boq-template-errors', false)->assertSee('Scope saved.');

    expect((int) DB::table('boq_templates')->where('public_id', $s['template'])->value('revision'))->toBe($s['revision'] + 1);
})->with([
    'whole numbers' => [[]],
    'a quantity with decimals' => [['quantity' => '2.5']],
    'a quantity typed with a comma' => [['quantity' => '1,200']],
    'rates of zero' => [['material_rate' => '0', 'labour_rate' => '0', 'markup_percent' => '0']],
]);

// ── Rule 2: the template list ────────────────────────────────────────────────────────────────────────────────────────

it('says on the template list why a new template was refused', function (array $change) {
    refusedSaveStudio($this);
    $before = DB::table('boq_templates')->count();

    [$page, $reasons] = refusedSave($this, '/boq-templates', '/boq-templates', $change + ['name' => 'Kitchen set', 'kind' => 'template', 'type' => 'room']);

    $page->assertSee('data-boq-template-errors', false);
    foreach ($reasons as $reason) {
        $page->assertSee($reason);
    }
    expect(DB::table('boq_templates')->count())->toBe($before);
})->with([
    'no name' => [['name' => '']],
    'a name of 141 characters' => [['name' => 'NNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNN']],
    'an unknown template type' => [['type' => 'zone']],
    'a description of 2001 characters' => [['description' => 'long'.str_repeat('d', 1997)]],
]);

it('shows no refusal on the template list when nothing was refused', function () {
    refusedSaveStudio($this);

    $this->get(REFUSED_APP.'/boq-templates')->assertOk()->assertDontSee('data-boq-template-errors', false);
});

// ── Rule 3: the BOQ builder ──────────────────────────────────────────────────────────────────────────────────────────

it('says in the BOQ builder why a save was refused', function (string $path, array $body) {
    $s = refusedSaveStudio($this);
    $scope = $s['boq']['scope'];
    $revision = (int) DB::table('boq_templates')->where('public_id', $scope)->value('revision');
    $body = array_map(fn (mixed $value): mixed => $value === '{room}' ? $s['boq']['room'] : $value, $body);

    [$page, $reasons] = refusedSave($this, '/boqs/'.$scope, str_replace('{scope}', $scope, $path), $body + ['revision' => $revision]);

    $page->assertSee('data-boq-errors', false);
    foreach ($reasons as $reason) {
        $page->assertSee($reason);
    }
    expect((int) DB::table('boq_templates')->where('public_id', $scope)->value('revision'))->toBe($revision);
})->with([
    'room without a name' => ['/boq-templates/{scope}/group', ['name' => '', 'type' => 'room']],
    'room name of spaces' => ['/boq-templates/{scope}/group', ['name' => '   ', 'type' => 'room']],
    'room name of 141 characters' => ['/boq-templates/{scope}/group', ['name' => 'NNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNN', 'type' => 'room']],
    'room renamed to nothing' => ['/boq-templates/{scope}/move', ['group' => '{room}', 'name' => '']],
    'version note of 501 characters' => ['/boqs/{scope}/snapshot', ['reason' => str_repeat('n', 501)]],
]);

it('leaves the reasons to the drawer that sent the save', function (string $operation, array $body, string $marker) {
    $s = refusedSaveStudio($this);
    $scope = $s['boq']['scope'];
    $revision = (int) DB::table('boq_templates')->where('public_id', $scope)->value('revision');

    [$page, $reasons] = refusedSave($this, '/boqs/'.$scope, '/boqs/'.$scope.'/'.$operation, $body + [$marker => '1', 'revision' => $revision]);

    // The drawer lists the reasons itself: the page does not list them a second time.
    $page->assertDontSee('data-boq-errors', false);
    foreach ($reasons as $reason) {
        $page->assertSee($reason);
    }
})->with([
    'item drawer, item without a name' => ['item', ['name' => '', 'group' => 'x'], 'boq_editor'],
    'project details, budget that is not a number' => ['settings', ['budget' => 'abc'], 'boq_settings'],
]);

it('shows no refusal in the BOQ builder when nothing was refused', function () {
    $s = refusedSaveStudio($this);

    $this->get(REFUSED_APP.'/boqs/'.$s['boq']['scope'])->assertOk()->assertDontSee('data-boq-errors', false);
});

// ── Rule 4: "Add to BOQ" on the rate catalogue ───────────────────────────────────────────────────────

const REFUSED_ADD = '/line?catalogue=1&from_rate_catalogue=1';

it('says on the rate catalogue why an item was not added to the BOQ', function (array $body) {
    $s = refusedSaveStudio($this);
    $scope = $s['boq']['scope'];
    $row = DB::table('boq_templates')->where('public_id', $scope)->first(['id', 'revision']);
    $items = fn (): int => DB::table('boq_template_lines')->where('template_id', $row->id)->count();
    $before = $items();
    $body = array_map(fn (mixed $value): mixed => $value === '{room}' ? $s['boq']['room'] : $value, $body);

    [$page, $reasons] = refusedSave($this, '/rate-catalogue?scope='.$scope, '/boq-templates/'.$scope.REFUSED_ADD,
        $body + ['catalogue_version' => $s['version'], 'revision' => (int) $row->revision]);

    $page->assertSee('data-catalogue-errors', false);
    foreach ($reasons as $reason) {
        $page->assertSee($reason);
    }
    expect($items())->toBe($before);
})->with([
    'quantity 0' => [['group' => '{room}', 'quantity' => '0']],
    'quantity that is not a number' => [['group' => '{room}', 'quantity' => 'abc']],
    'quantity below zero' => [['group' => '{room}', 'quantity' => '-2']],
    'quantity with a comma' => [['group' => '{room}', 'quantity' => '1,5']],
    'no quantity' => [['group' => '{room}', 'quantity' => '']],
    'quantity of spaces' => [['group' => '{room}', 'quantity' => '   ']],
    'no room' => [['group' => '', 'quantity' => '2']],
    'no room and no quantity' => [['group' => '', 'quantity' => '']],
]);

it('adds the item from the rate catalogue and shows no refusal', function (string $quantity) {
    $s = refusedSaveStudio($this);
    $scope = $s['boq']['scope'];
    $row = DB::table('boq_templates')->where('public_id', $scope)->first(['id', 'revision']);
    $before = DB::table('boq_template_lines')->where('template_id', $row->id)->count();

    $this->from(REFUSED_APP.'/rate-catalogue?scope='.$scope)->followingRedirects()->post(REFUSED_APP.'/boq-templates/'.$scope.REFUSED_ADD, [
        'group' => $s['boq']['room'], 'quantity' => $quantity, 'catalogue_version' => $s['version'],
        'revision' => (int) $row->revision, 'request_key' => (string) Str::uuid(),
    ])->assertOk()->assertSee('Item added and calculated in room.')->assertDontSee('data-catalogue-errors', false);

    expect(DB::table('boq_template_lines')->where('template_id', $row->id)->count())->toBe($before + 1);
})->with(['1', '2.5', '0.25', '120']);

it('leaves the reasons on the rate catalogue to the drawer that sent the save', function (string $path, array $body) {
    $s = refusedSaveStudio($this);

    [$page, $reasons] = refusedSave($this, '/rate-catalogue', $path, $body);

    // The drawer opens again with its own reasons: the page does not list them a second time.
    $page->assertDontSee('data-catalogue-errors', false);
    expect($reasons)->not->toBeEmpty();
})->with([
    'new item without a name' => ['/rate-catalogue/items', ['name' => '']],
    'new item with a rate that is not a number' => ['/rate-catalogue/items', ['name' => 'Refused item', 'material_rate' => 'abc']],
    'import without a file' => ['/rate-catalogue/import', []],
]);

it('shows no refusal on the rate catalogue when nothing was refused', function (string $query) {
    $s = refusedSaveStudio($this);

    $this->get(REFUSED_APP.'/rate-catalogue'.str_replace('{scope}', $s['boq']['scope'], $query))->assertOk()->assertDontSee('data-catalogue-errors', false);
})->with(['', '?scope={scope}']);

// ── Rule 5: a refused unit opens the units drawer again, not the new-item drawer ─────────────────────

/** Whether the page comes back with this drawer open. */
function refusedDrawerOpen(TestResponse $page, string $drawer): bool
{
    return preg_match('/<dialog[^>]*\sid="'.preg_quote($drawer, '/').'"[^>]*\sdata-initial-dialog/', (string) $page->getContent()) === 1;
}

it('opens the units drawer again when a new unit is refused', function (array $body) {
    $s = refusedSaveStudio($this);
    $used = (string) DB::table('boq_units')->orderByDesc('id')->value('code');
    $units = DB::table('boq_units')->count();
    $body = array_map(fn (mixed $value): mixed => $value === '{used}' ? $used : $value, $body);

    // Each field of the drawer shows its first reason.
    $errors = $this->postJson(REFUSED_APP.'/rate-catalogue/units', $body)->assertStatus(422)->json('errors');
    $page = $this->from(REFUSED_APP.'/rate-catalogue')->followingRedirects()->post(REFUSED_APP.'/rate-catalogue/units', $body + ['unit_form' => '1'])->assertOk();

    expect(refusedDrawerOpen($page, 'catalogue-units'))->toBeTrue()
        ->and(refusedDrawerOpen($page, 'new-catalogue-item'))->toBeFalse()
        ->and(DB::table('boq_units')->count())->toBe($units)
        ->and($errors)->not->toBeEmpty();
    foreach ($errors as $list) {
        $page->assertSee($list[0]);
    }
    $page->assertDontSee('data-catalogue-errors', false);
})->with([
    'code already used' => [['code' => '{used}', 'name' => 'Again', 'measurement_type' => 'area']],
    'no name' => [['code' => 'rfx', 'name' => '', 'measurement_type' => 'length']],
    'name of spaces' => [['code' => 'rfx', 'name' => '   ', 'measurement_type' => 'length']],
    'no code' => [['code' => '', 'name' => 'Running feet', 'measurement_type' => 'length']],
    'code with a space' => [['code' => 'r ft', 'name' => 'Running feet', 'measurement_type' => 'length']],
    'code of 21 characters' => [['code' => 'abcdefghijklmnopqrstu', 'name' => 'Running feet', 'measurement_type' => 'length']],
    'name of 61 characters' => [['code' => 'rfx', 'name' => 'NNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNNN', 'measurement_type' => 'length']],
    'measurement type that does not exist' => [['code' => 'rfx', 'name' => 'Running feet', 'measurement_type' => 'smell']],
    'nothing filled in' => [['code' => '', 'name' => '', 'measurement_type' => '']],
]);

it('opens the new-item drawer, not the units drawer, when a new item is refused', function (array $body) {
    $s = refusedSaveStudio($this);

    [$page] = refusedSave($this, '/rate-catalogue', '/rate-catalogue/items', $body);

    expect(refusedDrawerOpen($page, 'new-catalogue-item'))->toBeTrue()
        ->and(refusedDrawerOpen($page, 'catalogue-units'))->toBeFalse();
})->with([
    'no name' => [['name' => '', 'code' => 'NEW-1']],
    'no code' => [['name' => 'New item', 'code' => '']],
    'rate that is not a number' => [['name' => 'New item', 'code' => 'NEW-1', 'material_rate' => 'abc']],
]);

it('saves a good unit and opens no drawer', function (string $code, string $name, string $type) {
    $s = refusedSaveStudio($this);
    $units = DB::table('boq_units')->count();

    $page = $this->from(REFUSED_APP.'/rate-catalogue')->followingRedirects()
        ->post(REFUSED_APP.'/rate-catalogue/units', ['code' => $code, 'name' => $name, 'measurement_type' => $type, 'unit_form' => '1'])
        ->assertOk()->assertSee('Unit created.');

    expect(refusedDrawerOpen($page, 'catalogue-units'))->toBeFalse()
        ->and(refusedDrawerOpen($page, 'new-catalogue-item'))->toBeFalse()
        ->and(DB::table('boq_units')->count())->toBe($units + 1);
})->with([
    ['rfx', 'Running feet', 'length'],
    ['box.12', 'Box of 12', 'count'],
    ['cu-m', 'Cubic metre', 'volume'],
]);
