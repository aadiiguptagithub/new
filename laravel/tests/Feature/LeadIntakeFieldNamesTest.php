<?php

// A refused lead form names the field the way the person sees it on the form.
//  1. Every intake field has a readable name: "intake.budget" is never shown; the message says "Estimated budget".
//  2. This holds on both forms that take the intake fields: Add New Lead and the lead's Edit profile form.
//  3. A refused form saves nothing; a valid value in the same field is accepted.
// Every rule is checked with one case per intake field.

use App\Domain\Crm\LeadIntake;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

const INTAKE_NAMES_APP = 'http://app.atelier.test';

// field => [a value the form refuses, the name the message must carry]
const INTAKE_NAMES_REFUSED = [
    'whatsapp' => ['abc', 'WhatsApp number'],
    'service' => ['LONG:121', 'Service required'],
    'property_type' => ['LONG:81', 'Property type'],
    'property_area' => ['-12', 'property area'],
    'company' => ['LONG:121', 'Company'],
    'budget' => ['-5', 'estimated budget'],
    'city' => ['LONG:81', 'City'],
    'website_page' => ['not a link', 'Website page'],
    'traffic' => ['sideways', 'Traffic type'],
    'property_address' => ['LONG:1001', 'Property address'],
    'internal_notes' => ['LONG:4001', 'Internal notes'],
    'contact_permission' => ['maybe', 'Contact permission'],
    'assignee' => ['not-a-member', 'Assignee'],
    'property_lat' => ['91', 'Property latitude'],
    'property_lng' => ['181', 'Property longitude'],
    'utm_campaign' => ['LONG:161', 'Utm campaign'],
];

// field => a value the form accepts
const INTAKE_NAMES_ACCEPTED = [
    'whatsapp' => '+91 98110 00123',
    'service' => 'Full home interiors',
    'property_type' => '3BHK apartment',
    'property_area' => '1450.5',
    'company' => 'Verma & Sons',
    'budget' => '2500000',
    'city' => 'जयपुर',
    'website_page' => 'https://example.test/kitchens',
    'traffic' => 'paid',
    'property_address' => '12 Park Lane, Jaipur',
    'internal_notes' => 'Prefers evening calls',
    'contact_permission' => 'recorded',
];

beforeEach(function () {
    $this->withCredentials();
    $this->withoutMiddleware(ThrottleRequests::class);
    $this->intakeFixture = $this->entitlementFixture();
    $this->signIntoPanel($this->intakeFixture['user']);
});

function intakeNamesValue(string $value): string
{
    return str_starts_with($value, 'LONG:') ? str_repeat('x', (int) substr($value, 5)) : $value;
}

/** The lead of the test, saved through the Add New Lead form. */
function intakeNamesLead(object $test, string $phone = '9811200001'): object
{
    $test->post(INTAKE_NAMES_APP.'/leads', [
        'name' => 'Intake Names Lead', 'phone' => $phone, 'source' => 'referral', 'request_key' => (string) Str::uuid(),
    ])->assertRedirect();

    return DB::table('leads')->where('tenant_id', $test->intakeFixture['tenant']->id)->where('phone', $phone)->sole();
}

test('every intake field has a name a person can read', function () {
    $names = LeadIntake::attributes();
    $fields = array_filter(array_keys(LeadIntake::rules()), fn (string $key) => str_starts_with($key, 'intake.'));

    expect($fields)->not->toBeEmpty();
    foreach ($fields as $key) {
        expect($names)->toHaveKey($key);
        expect($names[$key])->not->toContain('intake')->not->toContain('_')->not->toContain('.')->not->toBe('');
    }
    foreach (LeadIntake::LABELS as $field => $label) {
        // The name is the form's label without its unit: "Estimated budget (₹)" is named "Estimated budget".
        expect($label)->toStartWith($names['intake.'.$field]);
    }
    foreach (array_keys(LeadIntake::messages()) as $key) {
        expect(LeadIntake::rules())->toHaveKey(Str::beforeLast($key, '.'));
    }
});

test('the message of a refused intake field carries the field\'s name, never its technical key', function (string $field) {
    [$value, $name] = INTAKE_NAMES_REFUSED[$field];
    $validator = Validator::make(['intake' => [$field => intakeNamesValue($value)]], LeadIntake::rules(), LeadIntake::messages(), LeadIntake::attributes());

    expect($validator->fails())->toBeTrue();
    $message = $validator->errors()->first('intake.'.$field);
    expect(Str::lower($message))->toContain(Str::lower($name));
    expect($message)->not->toContain('intake.')->not->toContain('intake ')->not->toContain('_');
})->with(array_keys(INTAKE_NAMES_REFUSED));

test('Add New Lead refuses a wrong WhatsApp number, says so in words and saves nothing', function (string $value) {
    $before = DB::table('leads')->where('tenant_id', $this->intakeFixture['tenant']->id)->count();

    $this->from(INTAKE_NAMES_APP.'/leads')->post(INTAKE_NAMES_APP.'/leads', [
        'name' => 'Refused Lead', 'phone' => '9811200002', 'source' => 'referral', 'request_key' => (string) Str::uuid(),
        'intake' => ['whatsapp' => $value],
    ])->assertRedirect(INTAKE_NAMES_APP.'/leads');

    $page = $this->get(INTAKE_NAMES_APP.'/leads')->assertOk()->getContent();
    expect(str_contains($page, 'Enter a valid WhatsApp number'))->toBeTrue();
    expect(str_contains($page, 'intake.whatsapp field') || str_contains($page, 'intake whatsapp'))->toBeFalse();
    expect(DB::table('leads')->where('tenant_id', $this->intakeFixture['tenant']->id)->count())->toBe($before);
})->with(['abc', '12345', '98110001234567890123456789', '+91-98x10']);

test('Edit profile refuses a wrong value, names the field as the form does and saves nothing', function (string $field) {
    [$value, $name] = INTAKE_NAMES_REFUSED[$field];
    $lead = intakeNamesLead($this);
    $show = INTAKE_NAMES_APP.'/leads/'.($lead->url_reference ?? $lead->public_id);

    $this->from($show)->patch(INTAKE_NAMES_APP.'/leads/'.$lead->public_id.'/profile', [
        'lead_form' => 'profile', 'name' => 'Changed Name', 'phone' => '9811200001', 'revision' => $lead->revision,
        'intake' => [$field => intakeNamesValue($value)],
    ])->assertRedirect();

    $page = $this->get($show)->assertOk()->getContent();
    $expected = LeadIntake::messages()['intake.'.$field.'.regex'] ?? null;
    expect(str_contains($page, 'intake.'.$field.' ') || str_contains($page, 'intake '.str_replace('_', ' ', $field).' '))->toBeFalse();
    expect((bool) preg_match('/class="field-error"[^>]*>[^<]*'.preg_quote(e($expected ?? $name), '/').'/i', $page))->toBeTrue();
    $after = DB::table('leads')->where('id', $lead->id)->sole();
    expect($after->name)->toBe('Intake Names Lead');
    expect($after->intake)->toBe($lead->intake);
})->with(['whatsapp', 'service', 'property_type', 'property_area', 'company', 'budget', 'city', 'website_page', 'traffic', 'internal_notes', 'contact_permission']);

test('a valid value in the same field is accepted on both forms', function (string $field) {
    $value = INTAKE_NAMES_ACCEPTED[$field];

    $this->post(INTAKE_NAMES_APP.'/leads', [
        'name' => 'Accepted Lead', 'phone' => '9811200003', 'source' => 'referral', 'request_key' => (string) Str::uuid(),
        'intake' => [$field => $value],
    ])->assertRedirect();
    $created = DB::table('leads')->where('tenant_id', $this->intakeFixture['tenant']->id)->where('phone', '9811200003')->sole();
    expect(json_decode((string) $created->intake, true))->toHaveKey($field);

    $lead = intakeNamesLead($this, '9811200004');
    $this->patch(INTAKE_NAMES_APP.'/leads/'.$lead->public_id.'/profile', [
        'name' => 'Intake Names Lead', 'phone' => '9811200004', 'revision' => $lead->revision,
        'intake' => [$field => $value],
    ])->assertRedirect();
    $after = DB::table('leads')->where('id', $lead->id)->sole();
    expect(json_decode((string) $after->intake, true))->toHaveKey($field);
})->with(array_keys(INTAKE_NAMES_ACCEPTED));

test('the format messages say what to type', function (string $field, string $value, string $message) {
    $lead = intakeNamesLead($this, '9811200005');
    $show = INTAKE_NAMES_APP.'/leads/'.($lead->url_reference ?? $lead->public_id);

    $this->from($show)->patch(INTAKE_NAMES_APP.'/leads/'.$lead->public_id.'/profile', [
        'lead_form' => 'profile', 'name' => 'Intake Names Lead', 'phone' => '9811200005', 'revision' => $lead->revision,
        'intake' => [$field => $value],
    ])->assertRedirect();

    expect(str_contains($this->get($show)->assertOk()->getContent(), $message))->toBeTrue();
    expect(DB::table('leads')->where('id', $lead->id)->value('intake'))->toBe($lead->intake);
})->with([
    'budget, negative' => ['budget', '-5', 'Enter the estimated budget as a number in rupees'],
    'budget, words' => ['budget', 'twenty lakh', 'Enter the estimated budget as a number in rupees'],
    'budget, three decimals' => ['budget', '100.123', 'Enter the estimated budget as a number in rupees'],
    'budget, eleven digits' => ['budget', '12345678901', 'Enter the estimated budget as a number in rupees'],
    'area, negative' => ['property_area', '-1', 'Enter the property area as a number in sq.ft'],
    'area, words' => ['property_area', 'big', 'Enter the property area as a number in sq.ft'],
    'area, eight digits' => ['property_area', '12345678', 'Enter the property area as a number in sq.ft'],
    'whatsapp, letters' => ['whatsapp', 'call me', 'Enter a valid WhatsApp number'],
    'whatsapp, too short' => ['whatsapp', '12345', 'Enter a valid WhatsApp number'],
]);
