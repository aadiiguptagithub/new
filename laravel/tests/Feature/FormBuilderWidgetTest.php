<?php

use App\Support\FriendlyUrl;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

test('C12 publishes versioned lead forms and questionnaire templates with immutable history and CSP origins', function () {
    $company = $this->entitlementFixture();
    $other = $this->entitlementFixture();
    $this->withCredentials();
    $this->signIntoPanel($company['user']);

    $this->postJson('http://app.atelier.test/lead-forms', [
        'kind' => 'lead',
        'title' => 'Unsafe <script>alert(1)</script> Form',
        'definition' => 'Full name | text | required',
        'theme' => 'orange',
        'origins' => 'https://*.wildcard.example',
        'revision' => 0,
    ])->assertUnprocessable()->assertJsonValidationErrors('origins');

    $this->postJson('http://app.atelier.test/lead-forms', [
        'kind' => 'lead',
        'title' => 'Studio Enquiry',
        'definition' => 'Project scope | textarea | required',
        'theme' => 'orange',
        'origins' => "https://studio.example\nhttps://landing.example",
        'pixel_id' => 'invalid-pixel',
        'revision' => 0,
    ])->assertUnprocessable()->assertJsonValidationErrors('pixel_id');

    $leadFormId = $this->postJson('http://app.atelier.test/lead-forms', [
        'kind' => 'lead',
        'title' => 'Studio <script>Enquiry</script>',
        'definition' => "Project scope | textarea | required\nCity | select | required | Mumbai, Delhi",
        'theme' => 'light',
        'origins' => 'https://studio.example',
        'pixel_id' => '1234567890',
        'revision' => 0,
    ])->assertOk()->json('data.id');

    $friendlyFormId = FriendlyUrl::id($leadFormId, Str::slug('Studio <script>Enquiry</script>', '-'));
    $this->get('http://app.atelier.test/lead-forms/'.$leadFormId)
        ->assertOk()
        ->assertDontSee('Studio <script>Enquiry</script>', escape: false)
        ->assertSee('Studio &lt;script&gt;Enquiry&lt;/script&gt;', escape: false)
        ->assertSee('http://forms.atelier.test/widget/'.$friendlyFormId);

    $widgetResponse = $this->get('http://forms.atelier.test/widget/'.$leadFormId)->assertOk();
    $widgetResponse->assertHeader('Content-Security-Policy');
    expect($widgetResponse->headers->get('Content-Security-Policy'))
        ->toContain('frame-ancestors https://studio.example');
    $widgetResponse->assertDontSee('1234567890');

    // Submit against v1 so we can verify v1 remains intact after v2 is published
    $this->withHeaders(['Origin' => 'https://studio.example'])
        ->postJson('http://forms.atelier.test/widget/'.$leadFormId, [
            'name' => 'V1 Lead',
            'email' => 'v1@example.test',
            'consent' => '1',
            'request_key' => (string) Str::uuid(),
            'answers' => ['field_1' => 'Living room', 'field_2' => 'Mumbai'],
        ])->assertCreated();

    $this->resumeWorkspaceRequests();

    // Stale revision rejected with 409
    $this->postJson('http://app.atelier.test/lead-forms/'.$leadFormId, [
        'kind' => 'lead',
        'title' => 'Stale Edit',
        'definition' => 'Scope | text | required',
        'theme' => 'orange',
        'revision' => 0,
    ])->assertConflict();

    // Publish v2
    $this->postJson('http://app.atelier.test/lead-forms/'.$leadFormId, [
        'kind' => 'lead',
        'title' => 'Studio Enquiry V2',
        'definition' => 'Budget | text | required',
        'theme' => 'orange',
        'origins' => '',
        'revision' => 1,
    ])->assertOk()->assertJsonPath('data.revision', 2);

    $formRow = DB::table('lead_forms')->where('tenant_id', $company['tenant']->id)->where('public_id', $leadFormId)->firstOrFail();
    expect(DB::table('lead_form_versions')->where('tenant_id', $company['tenant']->id)->where('form_id', $formRow->id)->count())->toBe(2);

    $v1Response = DB::table('lead_form_responses')->where('tenant_id', $company['tenant']->id)->firstOrFail();
    $v1Version = DB::table('lead_form_versions')->where('id', $v1Response->version_id)->firstOrFail();
    expect($v1Version->revision)->toBe(1)
        ->and($v1Version->title)->toBe('Studio <script>Enquiry</script>');

    // Empty origins locks down framing
    $v2Widget = $this->get('http://forms.atelier.test/widget/'.$leadFormId)->assertOk();
    expect($v2Widget->headers->get('Content-Security-Policy'))->toContain("frame-ancestors 'none'");
    $v2Widget->assertHeader('X-Frame-Options', 'DENY');

    $this->resumeWorkspaceRequests();
    // Questionnaire template creation and listing
    $qId = $this->postJson('http://app.atelier.test/lead-forms', [
        'kind' => 'questionnaire',
        'title' => 'Kitchen Brief',
        'template' => 'brief',
        'theme' => 'orange',
        'revision' => 0,
    ])->assertOk()->json('data.id');

    $this->get('http://app.atelier.test/lead-forms?kind=questionnaire')
        ->assertOk()
        ->assertSee('Kitchen Brief');

    // Member cannot publish
    DB::table('memberships')->where('tenant_id', $company['tenant']->id)->where('user_id', $company['user']->id)->update(['role' => 'member']);
    $this->postJson('http://app.atelier.test/lead-forms', [
        'kind' => 'lead',
        'title' => 'Denied',
        'definition' => 'Scope | text',
        'theme' => 'orange',
        'revision' => 0,
    ])->assertForbidden();

    // Foreign tenant cannot access or publish new version
    $this->signIntoPanel($other['user']);
    $this->get('http://app.atelier.test/lead-forms/'.$qId)->assertNotFound();
    $this->postJson('http://app.atelier.test/lead-forms/'.$leadFormId, [
        'kind' => 'lead',
        'title' => 'Hijack',
        'definition' => 'Scope | text',
        'theme' => 'orange',
        'revision' => 2,
    ])->assertNotFound();
});

test('an unsubscribed workspace cannot publish a website widget', function () {
    $company = $this->entitlementFixture(false);
    $this->withCredentials();
    $this->signIntoPanel($company['user']);
    $this->postJson('http://app.atelier.test/lead-forms', [
        'kind' => 'lead', 'title' => 'Studio enquiry', 'revision' => 0,
        'definition' => 'Project scope | textarea | required',
        'theme' => 'orange', 'origins' => 'https://studio.example',
    ])->assertForbidden();
    $this->assertDatabaseMissing('lead_forms', ['tenant_id' => $company['tenant']->id]);
});
