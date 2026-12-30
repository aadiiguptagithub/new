<?php

// The hosted enquiry form (forms host, no session) after a refused submission.
//  1. The visitor sees why it was refused, on the form itself (HTTP 422), and no lead is created.
//  2. Everything they typed is put back, as text only.
//  3. A refusal names the question by its label, never by its key ("answers.field 2").
//  4. A Number question takes decimals in the browser, as the server does.
//  5. Scripts (JSON) keep their JSON answer, and a good submission still becomes a lead.
// Every rule is checked with several cases; the expected result of each case is written out in its dataset.

use App\Domain\Crm\LeadForms;
use App\Domain\Crm\LeadFormSchema;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\EntitlementFixture;
use Tests\TestCase;

uses(DatabaseTransactions::class, EntitlementFixture::class);

const REFUSAL_FORMS = 'http://forms.atelier.test';

/**
 * A studio with one published enquiry form: a required Number, a Select, a Date and a long-text question.
 *
 * @return array{tenant: int, form: string}
 */
function refusalStudio(TestCase $test): array
{
    $fixture = (fn () => $this->integrationFixture())->call($test);
    $tenant = (int) $fixture['tenant']->id;
    $test->withoutMiddleware(ThrottleRequests::class);
    Http::preventStrayRequests();
    app(TenantContext::class)->set($tenant);
    $form = app(LeadForms::class)->publish([
        'kind' => 'lead', 'title' => 'Kitchen enquiry', 'origins' => [], 'theme' => 'orange',
        'fields' => app(LeadFormSchema::class)->fields(
            "Area (sq ft) | number | required\nRoom | select | | Kitchen, Bedroom\nMove-in date | date\nNotes | textarea"
        ),
    ]);
    app(TenantContext::class)->clear();

    return ['tenant' => $tenant, 'form' => $form->public_id];
}

/** What a browser sends when the visitor presses the button (an ordinary form post, not JSON). */
function refusalPost(TestCase $test, array $studio, array $change = [], array $answers = []): TestResponse
{
    $data = array_replace([
        'name' => 'Meera Shah', 'phone' => '+919811100001', 'email' => 'meera@example.test', 'consent' => '1',
        'request_key' => (string) Str::uuid(),
        'answers' => array_replace(['field_1' => '1250', 'field_2' => 'Kitchen', 'field_3' => '2027-01-15', 'field_4' => 'Corner plot'], $answers),
    ], $change);

    return $test->withHeaders(['Origin' => REFUSAL_FORMS])->post(REFUSAL_FORMS.'/widget/'.$studio['form'], array_filter($data, fn ($value) => $value !== null));
}

function refusalLeadCount(array $studio): int
{
    return DB::table('leads')->where('tenant_id', $studio['tenant'])->count();
}

dataset('refused submissions', [
    // case => [changed fields, changed answers, text the visitor must read]
    'phone too short' => [['phone' => '12345'], [], 'phone'],
    'phone with letters' => [['phone' => 'call me'], [], 'phone'],
    'no phone and no e-mail' => [['phone' => null, 'email' => null], [], 'phone'],
    'e-mail without a domain' => [['email' => 'meera@'], [], 'email'],
    'consent not ticked' => [['consent' => null], [], 'consent'],
    'name missing' => [['name' => null], [], 'name'],
    'required number missing' => [[], ['field_1' => ''], 'Area (sq ft)'],
    'number below zero' => [[], ['field_1' => '-5'], 'Area (sq ft)'],
    'number that is a word' => [[], ['field_1' => 'big'], 'Area (sq ft)'],
    'choice that is not offered' => [[], ['field_2' => 'Terrace'], 'Room'],
    'date in the wrong format' => [[], ['field_3' => '15/01/2027'], 'Move-in date'],
    'notes over 4000 characters' => [[], ['field_4' => str_repeat('a', 4001)], 'Notes'],
]);

it('shows the reason on the form and creates no lead', function (array $change, array $answers, string $names) {
    $studio = refusalStudio($this);

    $page = refusalPost($this, $studio, $change, $answers)->assertStatus(422)
        ->assertSee('data-widget-errors', false)
        ->assertSee('Your enquiry was not sent')
        ->assertDontSee('answers.field');
    preg_match('/<div class="pw-error-note".*?<\/div>/s', $page->getContent(), $block);
    expect(Str::lower($block[0] ?? ''))->toContain(Str::lower(e($names)))
        ->and(refusalLeadCount($studio))->toBe(0);
})->with('refused submissions');

it('puts back what the visitor typed', function (array $change, array $answers) {
    $studio = refusalStudio($this);

    $page = refusalPost($this, $studio, $change, $answers)->assertStatus(422);
    // Each field comes back exactly as it was sent; one that was left empty stays empty.
    $sent = array_replace(['name' => 'Meera Shah', 'phone' => '+919811100001', 'email' => 'meera@example.test'], $change);
    // The form drops spaces, brackets, dots and dashes from a phone number before it checks it.
    $sent['phone'] = preg_replace('/[ ().-]/', '', (string) $sent['phone']);
    foreach (['name', 'phone', 'email'] as $field) {
        $page->assertSee('name="'.$field.'"', false);
        expect($page->getContent())->toMatch('/name="'.$field.'"[^>]*value="'.preg_quote(e((string) $sent[$field]), '/').'"/');
    }
    if (! array_key_exists('field_4', $answers)) {
        $page->assertSee('>Corner plot</textarea>', false);
    }
    if (! array_key_exists('field_1', $answers)) {
        $page->assertSee('value="1250"', false);
    }
    if (! array_key_exists('field_2', $answers)) {
        $page->assertSee('<option value="Kitchen" selected', false);
    }
    if (! array_key_exists('consent', $change)) {
        $page->assertSee('name="consent" value="1" required checked', false);
    }
})->with('refused submissions');

dataset('hostile text', [
    'script tag in the name' => ['name', '<script>alert(1)</script>'],
    'quote that closes the attribute' => ['name', '"><img src=x onerror=alert(1)>'],
    'script tag in the phone' => ['phone', '<script>alert(2)</script>'],
    'markup in the e-mail' => ['email', '"><svg onload=alert(3)>'],
]);

it('shows typed text as text only', function (string $field, string $value) {
    $studio = refusalStudio($this);

    $shown = $field === 'phone' ? preg_replace('/[ ().-]/', '', $value) : $value;
    refusalPost($this, $studio, [$field => $value, 'consent' => null])->assertStatus(422)
        ->assertDontSee($value, false)
        ->assertDontSee($shown, false)
        ->assertSee(e($shown), false);
    expect(refusalLeadCount($studio))->toBe(0);
})->with('hostile text');

dataset('answers that are not text', [
    'a list instead of a value' => [['field_1' => ['1', '2']]],
    'a nested list in the notes' => [['field_4' => ['a' => ['b' => 'c']]]],
    'a question the form does not have' => [['field_9' => 'x']],
]);

it('refuses a tampered answer without an error page', function (array $answers) {
    $studio = refusalStudio($this);

    refusalPost($this, $studio, [], $answers)->assertStatus(422)->assertSee('data-widget-errors', false);
    expect(refusalLeadCount($studio))->toBe(0);
})->with('answers that are not text');

it('shows no message on a form that was only opened, and lets a Number question take decimals', function () {
    $studio = refusalStudio($this);

    $this->get(REFUSAL_FORMS.'/widget/'.$studio['form'])->assertOk()
        ->assertDontSee('data-widget-errors', false)
        ->assertSee('type="number" name="answers[field_1]" maxlength="250"  step="any" min="0"', false)
        ->assertSee('type="date" name="answers[field_3]" maxlength="250"  value=""', false);
    $this->get(REFUSAL_FORMS.'/widget/'.$studio['form'].'/popup.js')->assertOk()->assertSee("ctrl.step = 'any'", false);
});

dataset('accepted numbers', ['whole' => ['1250'], 'decimal' => ['1250.5'], 'zero' => ['0'], 'small decimal' => ['0.25']]);

it('still turns a good submission into one lead', function (string $area) {
    $studio = refusalStudio($this);

    refusalPost($this, $studio, [], ['field_1' => $area])->assertRedirect();
    expect(refusalLeadCount($studio))->toBe(1);
})->with('accepted numbers');

it('keeps the JSON answer for scripts, with the question named by its label', function (array $answers, string $key, string $label) {
    $studio = refusalStudio($this);

    $answer = $this->withHeaders(['Origin' => REFUSAL_FORMS])->postJson(REFUSAL_FORMS.'/widget/'.$studio['form'], [
        'name' => 'Meera Shah', 'phone' => '+919811100001', 'consent' => '1', 'request_key' => (string) Str::uuid(),
        'answers' => array_replace(['field_1' => '1250'], $answers),
    ])->assertStatus(422)->assertJsonValidationErrors([$key]);
    expect((string) ($answer->json('errors')[$key][0] ?? ''))->toContain($label)->not->toContain('answers.field');
})->with([
    'number below zero' => [['field_1' => '-5'], 'answers.field_1', 'Area (sq ft)'],
    'choice that is not offered' => [['field_2' => 'Terrace'], 'answers.field_2', 'Room'],
    'date in the wrong format' => [['field_3' => 'tomorrow'], 'answers.field_3', 'Move-in date'],
]);
