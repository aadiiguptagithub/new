<?php

use App\Domain\Integrations\Jobs\PullMetaLeads;
use App\Domain\Integrations\MetaAutoSync;
use App\Models\User;
use App\Support\QueuePump;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\Support\EntitlementFixture;
use Tests\Support\FakeMeta;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

/** What becomes of a Meta form lead in the CRM: its fields, its custom answers, its owner and its place in the list. */
beforeEach(function () {
    $this->company = $this->integrationFixture();
    $this->tenant = (int) $this->company['tenant']->id;
    $this->meta = new FakeMeta;
});

/** One lead with these answers, brought in by the cron job. */
function metaIntake(object $test, array $questions, array $answers, array $more = []): object
{
    $test->meta->form('101', questions: $questions);
    $test->meta->connect($test->tenant);
    $test->meta->lead('101', (string) ($answers['full_name'] ?? ''), $answers + ['full_name' => '', 'phone_number' => ''], $more);
    MetaAutoSync::fromCron();

    return DB::table('leads')->where('tenant_id', $test->tenant)->sole();
}

function metaOpenLead(object $test, object $lead, string $tab = ''): string
{
    $test->withCredentials();
    (fn () => $this->signIntoPanel($this->company['user']))->call($test);

    return html_entity_decode($test->get('http://app.atelier.test/leads/'.$lead->url_reference.$tab)->assertOk()->getContent());
}

// ── Custom answers ──────────────────────────────────────────────────────────────────────────────────────────────────

it('saves every custom answer of the form and shows it on the lead', function (string $question, string|array $answer) {
    $lead = metaIntake($this, ['full_name' => 'Full name', 'phone_number' => 'Phone', $question => 'Question'],
        ['full_name' => 'Asha Verma', 'phone_number' => '+919811100001', $question => $answer]);
    $shown = implode(', ', (array) $answer);

    expect($lead->name)->toBe('Asha Verma')->and($lead->phone)->toBe('+919811100001')
        ->and($lead->requirements)->toContain($shown)
        ->and(json_decode((string) DB::table('integration_webhook_receipts')->where('lead_id', $lead->id)->value('payload_snapshot'), true)[$question] ?? null)->toBe($shown);
    expect(metaOpenLead($this, $lead))->toContain($shown)
        ->and(metaOpenLead($this, $lead, '/requirements'))->toContain($shown);
})->with([
    'a choice' => ['which_type_of_interior_do_you_need?', '3bhk_full_home'],
    'several choices' => ['rooms_to_design', ['Kitchen', 'Living room', 'Master bedroom']],
    'Hindi text' => ['काम_कब_शुरू_करना_है', 'अगले महीने'],
    'the society' => ['society_name', 'Green Valley Tower 7'],
    'the project' => ['project_name', 'DLF Camellias'],
    'a word that looks like a security field' => ['token_amount_ready?', 'Yes, 50000'],
    'a budget in words' => ['your_budget', '10-15 lakhs'],
    'a budget range' => ['what_is_your_budget_for_interior?', '₹8,00,000 – ₹12,00,000'],
    'a number of rooms' => ['how_many_rooms', '4'],
    'a date' => ['possession_date', '15 March 2027'],
    'a long answer' => ['tell_us_more', str_repeat('We would like warm wood and hidden lights. ', 20).'End.'],
]);

it('keeps every custom answer, each on its own line', function () {
    $lead = metaIntake($this, [], ['full_name' => 'Ravi Mehta', 'phone_number' => '9811100002', 'possession' => 'March', 'floor' => '2nd', 'start' => 'Now', 'style' => 'Modern']);
    expect(explode("\n", $lead->requirements))->toEqualCanonicalizing(['possession: March', 'floor: 2nd', 'start: Now', 'style: Modern']);
});

it('keeps custom answers when the same person asks again', function () {
    $this->meta->form('101')->form('102')->connect($this->tenant);
    $this->meta->lead('101', 'Asha Verma', ['phone_number' => '+919811100001', 'kitchen_shape' => 'L-shape']);
    MetaAutoSync::fromCron();
    $this->meta->lead('102', 'Asha Verma', ['phone_number' => '9811100001', 'wardrobe_doors' => 'Sliding']);
    $this->travel(1)->minutes();
    MetaAutoSync::fromCron();

    // One person is one lead: the second enquiry is added to it.
    $lead = DB::table('leads')->where('tenant_id', $this->tenant)->sole();
    expect((int) $lead->submission_count)->toBe(2)->and($lead->requirements)->toContain('L-shape')->toContain('Sliding');
    expect(metaOpenLead($this, $lead))->toContain('L-shape')->toContain('Sliding');
});

it('loses no answer that has a place of its own', function (array $answers, array $intake, array $lines) {
    $lead = metaIntake($this, [], $answers + ['full_name' => 'Asha', 'phone_number' => '+919811100001']);
    $page = metaOpenLead($this, $lead);
    expect(array_intersect_key(json_decode($lead->intake, true), $intake))->toEqual($intake)
        ->and(array_values(array_filter(explode("\n", (string) $lead->requirements))))->toEqualCanonicalizing($lines);
    foreach ([...array_values($intake), ...array_values(array_filter($answers, fn ($answer) => mb_strlen($answer) < 60))] as $value) {
        expect($page)->toContain($value);
    }
})->with([
    'the property' => [['property' => 'Villa'], ['property_type' => 'Villa'], []],
    'the city' => [['which_city_do_you_live_in?' => 'Gurugram'], ['city' => 'Gurugram'], []],
    'the company' => [['company_name' => 'Verma Traders'], ['company' => 'Verma Traders'], []],
    'the service' => [['service_needed' => 'Modular kitchen'], ['service' => 'Modular kitchen'], []],
    'two questions about the property' => [['property' => 'Villa', 'property_status' => 'Under construction'], ['property_type' => 'Villa'], ['property_status: Under construction']],
    'two questions about the city' => [['city' => 'Delhi', 'site_location' => 'Sector 45, Gurugram'], ['city' => 'Delhi'], ['site_location: Sector 45, Gurugram']],
    'a yes to a question about requirements' => [['any_special_requirement?' => 'Yes'], [], ['any_special_requirement?: Yes']],
    'more services than the field can hold' => [
        ['service_needed' => $all = implode(', ', ['Modular kitchen', 'Living room', 'Master bedroom', 'Kids bedroom', 'Pooja room', 'Bathrooms', 'Balcony', 'False ceiling', 'Wardrobes', 'Painting'])],
        ['service' => mb_substr($all, 0, 120)], ['service_needed: '.$all],
    ],
]);

it('keeps both answers when the studio sends two questions to one field', function () {
    $this->meta->form('101', questions: ['full_name' => 'Full name', 'phone_number' => 'Phone', 'home' => 'Home', 'office' => 'Office'])->connect($this->tenant);
    DB::table('integration_form_mappings')->insert(['public_id' => (string) Str::ulid(), 'tenant_id' => $this->tenant, 'connection_id' => DB::table('integration_connections')->where('tenant_id', $this->tenant)->value('id'),
        'external_form_id' => '101', 'form_name' => 'Form 101', 'status' => 'creating_leads', 'version' => 1, 'created_at' => now(), 'updated_at' => now(),
        'field_map' => json_encode(['full_name' => 'full_name', 'phone_number' => 'phone', 'home' => 'property_type', 'office' => 'property_type'])]);
    $this->meta->lead('101', 'Asha', ['home' => '3 BHK', 'office' => '2000 sq ft shop']);
    MetaAutoSync::fromCron();
    $lead = DB::table('leads')->where('tenant_id', $this->tenant)->sole();
    expect(json_decode($lead->intake, true)['property_type'])->toBe('3 BHK')->and($lead->requirements)->toBe('office: 2000 sq ft shop');
});

it('exports the custom answers', function () {
    metaIntake($this, [], ['full_name' => 'Export Me', 'phone_number' => '+919811100003', 'false_ceiling' => 'Yes, gypsum']);
    $this->withCredentials();
    $this->signIntoPanel($this->company['user']);
    $answer = $this->get('http://app.atelier.test/leads/export.csv');
    $file = $answer->baseResponse instanceof StreamedResponse ? $answer->streamedContent() : $answer->getContent();
    expect($file)->toContain('Yes, gypsum');
});

// ── Contact details ─────────────────────────────────────────────────────────────────────────────────────────────────

it('finds the name, phone and email, however the studio worded the question', function (array $answers, array $expected) {
    $lead = metaIntake($this, [], $answers);
    foreach ($expected as $field => $value) {
        expect($lead->{$field})->toBe($value, $field);
    }
})->with([
    'Meta’s own fields' => [['full_name' => 'Asha Verma', 'phone_number' => '+919811100001', 'email' => 'Asha@Example.test'], ['name' => 'Asha Verma', 'phone' => '+919811100001', 'email' => 'asha@example.test']],
    'first and last name' => [['first_name' => 'Asha', 'last_name' => 'Verma', 'phone_number' => '+919811100001'], ['name' => 'Asha Verma']],
    'calling number' => [['full_name' => 'Asha', 'please_share_your_calling_number' => '9811100001'], ['name' => 'Asha', 'phone' => '9811100001']],
    'mob. num.' => [['full_name' => 'Asha', 'mob._num.' => '+91 98111 00001'], ['phone' => '+919811100001']],
    'a question that does not say phone' => [['full_name' => 'Asha', 'where_can_we_reach_you' => '98111-00001'], ['phone' => '9811100001']],
    'an email in a free question' => [['full_name' => 'Asha', 'where_can_we_reach_you' => 'asha@example.test'], ['email' => 'asha@example.test']],
    'only an email' => [['email' => 'asha.verma@example.test'], ['name' => 'Asha.verma', 'email' => 'asha.verma@example.test', 'phone' => null]],
    'only a phone' => [['phone_number' => '+919811100001'], ['name' => 'Enquiry +919811100001', 'phone' => '+919811100001']],
    'society name is not the person' => [['society_name' => 'Green Valley', 'full_name' => 'Asha', 'phone_number' => '+919811100001'], ['name' => 'Asha']],
    'a second number stays readable' => [['full_name' => 'Asha', 'phone_number' => '+919811100001', 'alternate_mobile_number' => '9822200002'], ['phone' => '+919811100001', 'requirements' => 'alternate_mobile_number: 9822200002']],
    'an unusable number stays readable' => [['full_name' => 'Asha', 'email' => 'asha@example.test', 'phone_number' => '12345'], ['phone' => null, 'requirements' => 'phone_number: 12345']],
]);

it('takes a plain amount as the budget and leaves everything else as text', function (string $answer, ?string $budget) {
    $lead = metaIntake($this, [], ['full_name' => 'Asha', 'phone_number' => '+919811100001', 'budget' => $answer]);
    expect(json_decode($lead->intake, true)['budget'] ?? null)->toBe($budget)
        ->and(str_contains((string) $lead->requirements, $answer))->toBe($budget === null);
})->with([
    ['500000', '500000'], ['₹5,00,000', '500000'], ['Rs. 5,00,000/-', '500000'], ['INR 750000.50', '750000.50'],
    ['10-15 lakhs', null], ['5 lakh', null], ['above_10_lakh', null], ['1 crore', null], ['Not sure', null],
]);

// ── Its place in the CRM ────────────────────────────────────────────────────────────────────────────────────────────

it('shows the lead in the list with where it came from', function () {
    $lead = metaIntake($this, [], ['full_name' => 'Listed Lead', 'phone_number' => '+919811100001', 'city' => 'Gurugram'],
        ['campaign_id' => 'C1', 'campaign_name' => 'Diwali Villas', 'adset_id' => 'S1', 'adset_name' => 'Gurugram HNI', 'ad_id' => 'A1', 'ad_name' => 'Kitchen reel', 'platform' => 'ig']);
    $intake = json_decode($lead->intake, true);
    expect($lead->source)->toBe('instagram')->and($lead->campaign_id)->toBe('C1')->and($lead->ad_set_id)->toBe('S1')->and($lead->ad_id)->toBe('A1')->and($lead->form_id)->toBe('101')
        ->and($intake['campaign_name'])->toBe('Diwali Villas')->and($intake['ad_name'])->toBe('Kitchen reel')->and($intake['city'])->toBe('Gurugram')
        ->and($intake['form_name'])->toBe('Form 101')->and($intake['page_name'])->toBe('Studio page');
    $this->withCredentials();
    $this->signIntoPanel($this->company['user']);
    $this->get('http://app.atelier.test/leads')->assertOk()->assertSee('Listed Lead')->assertSee('+919811100001');
    expect(metaOpenLead($this, $lead))->toContain('Diwali Villas')->toContain('Kitchen reel');
});

it('reads the lead with fewer details when the ads may not be read', function () {
    $this->meta->form('101')->connect($this->tenant);
    $this->meta->lead('101', 'No Ad Access');
    $asked = 0;
    // The full question is refused, the shorter one is answered.
    Http::globalRequestMiddleware(function ($request) use (&$asked) {
        if (str_contains($request->getUri()->getQuery(), 'campaign_name') && $asked++ === 0) {
            $this->meta->broken = ['leads' => [400, FakeMeta::error(100, 'Tried accessing nonexisting field')]];
        } else {
            $this->meta->broken = [];
        }

        return $request;
    });
    MetaAutoSync::fromCron();
    expect(DB::table('leads')->where('tenant_id', $this->tenant)->pluck('name')->all())->toBe(['No Ad Access'])->and($asked)->toBe(1);
});

it('gives the lead to a salesperson when automatic distribution is on, and to nobody when it is off', function (bool $on) {
    $user = User::factory()->create();
    $seller = DB::table('memberships')->insertGetId(['public_id' => (string) Str::ulid(), 'tenant_id' => $this->tenant, 'user_id' => $user->id, 'role' => 'sales', 'status' => 'active']);
    DB::table('plan_versions')->where('id', $this->company['plan']->latest_version_id)->update(['automation_level' => 'standard']);
    $rule = DB::table('lead_distribution_rules')->insertGetId(['public_id' => (string) Str::ulid(), 'tenant_id' => $this->tenant, 'name' => 'Meta leads', 'priority' => 10, 'is_active' => $on, 'match_mode' => 'all', 'method' => 'round_robin', 'created_at' => now(), 'updated_at' => now()]);
    DB::table('lead_distribution_targets')->insert(['tenant_id' => $this->tenant, 'rule_id' => $rule, 'membership_id' => $seller, 'weight' => 0, 'is_active' => true]);
    $lead = metaIntake($this, [], ['full_name' => 'For Sales', 'phone_number' => '+919811100001']);
    expect($lead->assignee_id)->toBe($on ? $seller : null);
})->with(['on' => true, 'off' => false]);

// ── Never twice ─────────────────────────────────────────────────────────────────────────────────────────────────────

it('adds a lead once, whichever ways it comes in', function (array $ways) {
    $connection = $this->meta->form('101')->connect($this->tenant, secrets: ['app_secret' => 'app-secret']);
    $lead = $this->meta->lead('101', 'Only Once');
    foreach ($ways as $way) {
        $this->travel(1)->minutes();
        match ($way) {
            'check' => MetaAutoSync::fromCron(),
            'last 30 days' => PullMetaLeads::start($connection, '500', manual: true),
            'notification' => metaAnnounce($this, $connection, $lead)->assertOk(),
        };
        QueuePump::run('integrations', 20);
    }
    $saved = DB::table('leads')->where('tenant_id', $this->tenant)->sole();
    expect($saved->name)->toBe('Only Once')->and((int) $saved->submission_count)->toBe(1)
        ->and(DB::table('integration_webhook_receipts')->where('tenant_id', $this->tenant)->count())->toBe(1);
})->with([
    'notification, then check' => [['notification', 'check']], 'check, then notification' => [['check', 'notification']],
    'notification twice' => [['notification', 'notification']], 'check, then last 30 days' => [['check', 'last 30 days', 'last 30 days']],
    'everything' => [['last 30 days', 'notification', 'check', 'notification']],
]);

function metaAnnounce(object $test, object $connection, string $lead, string $form = '101', string $secret = 'app-secret'): TestResponse
{
    $body = json_encode(['object' => 'page', 'entry' => [['id' => '500', 'changes' => [['field' => 'leadgen', 'value' => ['page_id' => '500', 'form_id' => $form, 'leadgen_id' => $lead]]]]]]);

    return $test->call('POST', 'http://forms.atelier.test/webhooks/lead-intake/meta/'.$connection->public_id, [], [], [],
        ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, $secret)], $body);
}
