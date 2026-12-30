<?php

// Website lead forms as a single page or step by step (wizard).
//  1. The builder saves the type and the named steps with the form version; a form from before there were types is a single page.
//  2. Bad step data is refused and nothing is published.
//  3. A wizard sends the same field names as a single page: same lead, same answers, same refusals.
//  4. After a refusal the step with the first mistake is open.
//  5. The popup carries the type, the steps and the design; every design works for both types.
//  6. Copies keep the type; other studios, other roles and archived forms are refused as before.
// Every rule is checked with several cases; the expected result of each case is written out in its dataset.

use App\Domain\Crm\LeadForms;
use App\Domain\Crm\LeadFormSchema;
use App\Domain\Crm\WidgetDesigns;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;
use Tests\TestCase;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

const WIZARD_APP = 'http://app.atelier.test';
const WIZARD_FORMS = 'http://forms.atelier.test';
const WIZARD_TEXT = "== Your home ==\nProperty type | select | required | Flat, Villa\nCity | text\n== Budget & start ==\nBudget | select | required | Low | High, with marble\nArea (sq ft) | number";

/** Signs the owner of a new studio in and returns the studio's id. */
function wizardOwner(TestCase $test, string $role = 'owner'): int
{
    return (function () use ($role): int {
        $this->withCredentials();
        $this->withoutMiddleware(ThrottleRequests::class);
        Http::preventStrayRequests();
        $studio = $this->entitlementFixture();
        DB::table('memberships')->where('tenant_id', $studio['tenant']->id)->where('user_id', $studio['user']->id)->update(['role' => $role]);
        $this->signIntoPanel($studio['user']);

        return (int) $studio['tenant']->id;
    })->call($test);
}

/** @param array<string, mixed> $change */
function wizardPublish(TestCase $test, array $change = [], string $form = ''): TestResponse
{
    return $test->postJson(WIZARD_APP.'/lead-forms'.($form === '' ? '' : '/'.$form), $change + [
        'kind' => 'lead', 'title' => 'Home enquiry', 'definition' => WIZARD_TEXT, 'form_type' => 'wizard', 'contact_step' => 'Reach you',
        'design' => 'split', 'button' => 'Send my plan', 'theme' => 'orange', 'revision' => 0,
    ]);
}

/** @return array<string, mixed> the look of the newest version */
function wizardSaved(string $form): array
{
    $version = DB::table('lead_forms as f')->join('lead_form_versions as v', fn ($join) => $join->on('v.form_id', '=', 'f.id')->on('v.revision', '=', 'f.revision'))->where('f.public_id', $form)->first(['v.appearance', 'v.fields']);

    return ['fields' => json_decode($version->fields, true)] + (json_decode((string) $version->appearance, true) ?: []);
}

/**
 * A form published straight through the domain, for the public pages.
 *
 * @param  array<string, mixed>|null  $appearance
 * @return array{tenant: int, form: string}
 */
function wizardForm(TestCase $test, ?array $appearance, string $text = WIZARD_TEXT): array
{
    $tenant = (int) (fn () => $this->integrationFixture())->call($test)['tenant']->id;
    $test->withoutMiddleware(ThrottleRequests::class);
    Http::preventStrayRequests();
    $schema = app(LeadFormSchema::class);
    app(TenantContext::class)->set($tenant);
    $form = app(LeadForms::class)->publish(array_filter([
        'kind' => 'lead', 'title' => 'Home enquiry', 'origins' => [], 'theme' => 'orange', 'fields' => $schema->fields($text),
        'appearance' => $appearance === null ? null : $appearance + ['steps' => $schema->steps($text)],
    ], fn ($value) => $value !== null));
    app(TenantContext::class)->clear();

    return ['tenant' => $tenant, 'form' => $form->public_id];
}

/** What a browser posts from the hosted page, single page or wizard. */
function wizardSend(TestCase $test, string $form, array $change = [], array $answers = []): TestResponse
{
    return $test->withHeaders(['Origin' => WIZARD_FORMS])->post(WIZARD_FORMS.'/widget/'.$form, array_replace([
        'name' => 'Meera Shah', 'phone' => '+91 98111 00001', 'email' => '', 'consent' => '1', 'request_key' => (string) Str::uuid(),
        'answers' => array_replace(['field_1' => 'Villa', 'field_2' => 'Jaipur', 'field_3' => 'High, with marble', 'field_4' => '1250.5'], $answers),
    ], $change));
}

function wizardOpenStep(TestResponse $page): string
{
    preg_match('/<fieldset class="pw-step is-current" data-wizard-step>\s*<legend[^>]*>([^<]*)</', $page->getContent(), $open);

    return html_entity_decode($open[1] ?? '');
}

dataset('what the builder saves', [
    // case => [sent, expected type, expected steps as name => keys]
    'a wizard with named steps' => [[], 'wizard', ['Your home' => ['field_1', 'field_2'], 'Budget & start' => ['field_3', 'field_4']]],
    'a wizard without steps gets them' => [['definition' => "A | text\nB | text\nC | text\nD | text"], 'wizard', ['Your space' => ['field_1', 'field_2', 'field_3'], 'What you need' => ['field_4']]],
    'fields above the first step' => [['definition' => "A | text\n== Rest ==\nB | text"], 'wizard', ['Your space' => ['field_1'], 'Rest' => ['field_2']]],
    'steps written without a type' => [['form_type' => null], 'wizard', ['Your home' => ['field_1', 'field_2'], 'Budget & start' => ['field_3', 'field_4']]],
    'a single page keeps its steps for later' => [['form_type' => 'single'], 'single', ['Your home' => ['field_1', 'field_2'], 'Budget & start' => ['field_3', 'field_4']]],
    'a single page without steps' => [['form_type' => 'single', 'definition' => 'City | text'], 'single', []],
    'no type and no steps, as before' => [['form_type' => null, 'definition' => 'City | text'], null, null],
]);

it('saves the type and the steps with the version', function (array $sent, ?string $type, ?array $steps) {
    wizardOwner($this);
    $form = wizardPublish($this, $sent)->assertOk()->json('data.id');

    $saved = wizardSaved($form);
    expect($saved['type'] ?? null)->toBe($type)
        ->and(isset($saved['steps']) ? array_column($saved['steps'], 'fields', 'title') : null)->toBe($steps)
        ->and(json_encode($saved['fields']))->not->toContain('==');
})->with('what the builder saves');

it('changes the type of a published form both ways', function (string $from, string $to) {
    wizardOwner($this);
    $form = wizardPublish($this, ['form_type' => $from])->assertOk()->json('data.id');
    wizardPublish($this, ['form_type' => $to, 'revision' => 1], $form)->assertOk();

    expect(wizardSaved($form)['type'])->toBe($to)
        ->and(DB::table('lead_form_versions')->whereIn('form_id', DB::table('lead_forms')->where('public_id', $form)->select('id'))->count())->toBe(2);
    // The drawer opens with the chosen type and the steps as they were saved.
    $this->get(WIZARD_APP.'/lead-forms/'.$form.'/drawer')->assertOk()
        ->assertSee('value="'.$to.'" checked', false)->assertSee('== Budget &amp; start ==', false)->assertSee('Low | High, with marble', false);
})->with([['single', 'wizard'], ['wizard', 'single'], ['wizard', 'wizard'], ['single', 'single']]);

it('refuses bad step data and publishes nothing', function (array $sent, string $field, string $message) {
    $tenant = wizardOwner($this);

    wizardPublish($this, $sent)->assertUnprocessable()->assertJsonValidationErrors([$field => $message]);
    expect(DB::table('lead_forms')->where('tenant_id', $tenant)->count())->toBe(0);
})->with([
    'an unknown type' => [['form_type' => 'pages'], 'form_type', 'invalid'],
    'a type that is a list' => [['form_type' => ['wizard']], 'form_type', 'invalid'],
    'a step without a name' => [['definition' => "== ==\nCity | text"], 'definition', 'Give step 1 a name'],
    'a name over 60 characters' => [['definition' => '== '.str_repeat('a', 61)." ==\nCity | text"], 'definition', 'Give step 1 a name'],
    'a step without fields' => [['definition' => "== One ==\nCity | text\n== Two =="], 'definition', 'Step "Two" has no fields'],
    'steps and no field at all' => [['definition' => '== One =='], 'definition', 'Add between one and thirty fields'],
    'nine steps' => [['definition' => implode("\n", array_map(fn (int $n): string => "== S{$n} ==\nQ{$n} | text", range(1, 9)))], 'definition', 'at most 8 steps'],
    'a name for the last step over 60 characters' => [['contact_step' => str_repeat('a', 61)], 'contact_step', '60'],
    'a bad field inside a step' => [['definition' => "== One ==\nCity | colour"], 'definition', 'line 1'],
]);

it('shows the steps to the visitor, and all fields without them', function (?array $appearance, ?string $first, int $steps) {
    $studio = wizardForm($this, $appearance);
    $page = $this->get(WIZARD_FORMS.'/widget/'.$studio['form'])->assertOk()
        ->assertSee('data-widget-type="'.($steps === 0 ? 'single' : 'wizard').'"', false)
        // The names of the fields never depend on the type.
        ->assertSee('name="answers[field_1]"', false)->assertSee('name="answers[field_4]"', false)
        ->assertSee('name="name"', false)->assertSee('name="phone"', false)->assertSee('name="consent"', false);

    expect(substr_count($page->getContent(), 'data-wizard-step'))->toBe($steps)
        ->and(wizardOpenStep($page))->toBe($first ?? '')
        ->and(substr_count($page->getContent(), 'type="submit"'))->toBe(1);
    $page->{$steps === 0 ? 'assertSee' : 'assertDontSee'}('<select class="pw-control" name="answers[field_1]"', false);
})->with([
    'wizard' => [['type' => 'wizard', 'contact_step' => 'Reach you'], 'Your home', 3],
    'wizard whose steps got lost' => [['type' => 'wizard', 'steps' => []], 'Your space', 3],
    'wizard with a step of unknown fields' => [['type' => 'wizard', 'steps' => [['title' => 'Gone', 'fields' => ['field_9']], ['title' => 'Kept', 'fields' => ['field_1']]]], 'Kept', 2],
    'single page with steps kept for later' => [['type' => 'single'], null, 0],
    'version from before there were types' => [['design' => 'minimal', 'steps' => []], null, 0],
    'version without any look' => [null, null, 0],
]);

it('takes the same enquiry from both types', function (string $type, bool $json) {
    $studio = wizardForm($this, ['type' => $type]);
    if ($json) {
        $this->withHeaders(['Origin' => WIZARD_FORMS])->postJson(WIZARD_FORMS.'/widget/'.$studio['form'], [
            'name' => 'Meera Shah', 'phone' => '+919811100001', 'consent' => '1', 'request_key' => (string) Str::uuid(),
            'answers' => ['field_1' => 'Villa', 'field_2' => 'Jaipur', 'field_3' => 'High, with marble', 'field_4' => '1250.5'],
        ])->assertCreated();
    } else {
        wizardSend($this, $studio['form'])->assertRedirect(WIZARD_FORMS.'/widget/'.$studio['form'].'?submitted=1');
    }

    $lead = DB::table('leads')->where('tenant_id', $studio['tenant'])->sole();
    $answers = json_decode(DB::table('lead_form_responses')->where('lead_id', $lead->id)->sole()->answers, true);
    ksort($answers);
    expect($answers)->toBe(['field_1' => 'Villa', 'field_2' => 'Jaipur', 'field_3' => 'High, with marble', 'field_4' => '1250.5']);
})->with(['wizard', 'single'])->with(['from the hosted page' => false, 'from the popup' => true]);

it('opens the step with the first mistake again and keeps what was typed', function (array $change, array $answers, string $step) {
    $studio = wizardForm($this, ['type' => 'wizard', 'contact_step' => 'Reach you']);
    $page = wizardSend($this, $studio['form'], $change, $answers)->assertStatus(422)->assertSee('data-widget-errors', false);

    expect(wizardOpenStep($page))->toBe($step)
        ->and(DB::table('leads')->where('tenant_id', $studio['tenant'])->count())->toBe(0);
    if (! isset($answers['field_1'])) {
        $page->assertSee('name="answers[field_1]" value="Villa" checked', false);
    }
})->with([
    'step 1' => [[], ['field_1' => 'Castle'], 'Your home'],
    'step 2, a choice' => [[], ['field_3' => ''], 'Budget & start'],
    'step 2, a number' => [[], ['field_4' => 'big'], 'Budget & start'],
    'steps 1 and 2' => [[], ['field_1' => '', 'field_4' => '-1'], 'Your home'],
    'the last step' => [['phone' => '12'], [], 'Reach you'],
    'no consent' => [['consent' => ''], [], 'Reach you'],
    'name and step 2: the name is checked first' => [['name' => ''], ['field_3' => ''], 'Reach you'],
]);

it('gives the popup the type, the steps and the design', function (string $design, string $type) {
    $studio = wizardForm($this, ['type' => $type, 'design' => $design, 'contact_step' => 'Reach you']);
    $script = $this->get(WIZARD_FORMS.'/widget/'.$studio['form'].'/popup.js')->assertOk()->getContent();
    preg_match('/^startPopup\((.*)\);$/m', $script, $config);
    $config = json_decode($config[1] ?? '', true);

    expect($config['design'])->toBe($design)
        ->and(array_column($config['steps'], 'title'))->toBe($type === 'wizard' ? ['Your home', 'Budget & start'] : [])
        ->and($config['contactStep'])->toBe('Reach you')
        ->and(array_column($config['fields'], 'key'))->toBe(['field_1', 'field_2', 'field_3', 'field_4'])
        ->and($config['css'])->toContain("[data-widget-design='{$design}']")->toContain('.pw-dialog')
        // One plain script: nothing a browser would only accept in a module.
        ->and($script)->not->toMatch('/^\s*(?:import|export)\s/m');
    $this->get(WIZARD_FORMS.'/widget/'.$studio['form'])->assertOk()->assertSee('data-widget-design="'.$design.'"', false);
})->with(WidgetDesigns::keys())->with(['wizard', 'single']);

it('copies a form with its type and steps', function (string $type) {
    wizardOwner($this);
    $form = wizardPublish($this, ['form_type' => $type])->assertOk()->json('data.id');
    $copy = $this->postJson(WIZARD_APP.'/lead-forms/'.$form.'/duplicate')->assertCreated()->json('data.id');

    expect($copy)->not->toBe($form)->and(wizardSaved($copy))->toEqual(wizardSaved($form));
})->with(['wizard', 'single']);

it('says in the list which type a form is', function (array $sent, string $label) {
    wizardOwner($this);
    wizardPublish($this, $sent)->assertOk();

    $this->get(WIZARD_APP.'/lead-forms')->assertOk()->assertSeeInOrder(['Home enquiry', $label, 'Header Popup Code', 'Preview', 'Edit', 'Archive']);
})->with([
    'wizard' => [[], 'Wizard · 3 steps'],
    'single page' => [['form_type' => 'single'], 'Single page'],
    'without a type' => [['form_type' => null, 'definition' => 'City | text'], 'Single page'],
]);

it('keeps the type when only the design is changed in the popup designer', function () {
    wizardOwner($this);
    $form = wizardPublish($this)->assertOk()->json('data.id');
    $this->get(WIZARD_APP.'/lead-forms/popup-designer?form='.$form)->assertOk()->assertSee('Step 1 of 3')->assertSee('Budget &amp; start', false);
    $this->post(WIZARD_APP.'/lead-forms/popup-designer/'.$form, ['revision' => 1, 'design' => 'minimal', 'font' => 'outfit', 'button' => 'Send', 'success' => 'Thanks'])->assertRedirect();

    expect(wizardSaved($form))->toMatchArray(['type' => 'wizard', 'design' => 'minimal', 'contact_step' => 'Reach you'])
        ->and(array_column(wizardSaved($form)['steps'], 'title'))->toBe(['Your home', 'Budget & start']);
});

it('refuses a wizard of another studio, and every role but the owner', function (string $role) {
    $studio = wizardForm($this, ['type' => 'wizard']);
    wizardOwner($this, $role);

    wizardPublish($this, ['revision' => 1], $studio['form'])->assertStatus($role === 'owner' ? 404 : 403);
    $this->get(WIZARD_APP.'/lead-forms/'.$studio['form'].'/drawer')->assertStatus($role === 'owner' ? 404 : 403);
    wizardPublish($this)->assertStatus($role === 'owner' ? 200 : 403);
    expect(DB::table('lead_form_versions')->where('tenant_id', $studio['tenant'])->count())->toBe(1);
})->with(['owner', 'manager', 'sales', 'site_visitor', 'estimator', 'viewer']);

it('answers 404 for an archived wizard', function (string $path, string $method) {
    $studio = wizardForm($this, ['type' => 'wizard']);
    DB::table('lead_forms')->where('public_id', $studio['form'])->update(['archived_at' => now()]);

    ($method === 'POST' ? wizardSend($this, $studio['form']) : $this->get(WIZARD_FORMS.'/widget/'.$studio['form'].$path))->assertNotFound();
})->with([['', 'GET'], ['/popup.js', 'GET'], ['/palette.css', 'GET'], ['', 'POST']]);
