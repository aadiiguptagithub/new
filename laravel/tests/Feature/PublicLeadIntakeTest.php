<?php

use App\Domain\Crm\LeadForms;
use App\Domain\Crm\LeadFormSchema;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

test('C04 enforces published widget origins, consent, attribution, idempotency and rate limits', function () {
    $company = $this->entitlementFixture();
    $context = app(TenantContext::class);
    $context->set($company['tenant']->id);
    try {
        $form = app(LeadForms::class)->publish([
            'kind' => 'lead',
            'title' => 'Website Enquiry',
            'fields' => app(LeadFormSchema::class)->fields("Project scope | textarea | required\nBudget | select | required | 5L-10L, 10L+"),
            'origins' => ['https://studio.example'],
            'theme' => 'light',
        ]);
    } finally {
        $context->clear();
    }

    $widgetUrl = 'http://forms.atelier.test/widget/'.$form->public_id;
    $this->get($widgetUrl)->assertOk()
        ->assertSee('Website Enquiry')
        ->assertSee('name="consent"', escape: false)
        ->assertDontSee('name="interested"', escape: false)
        ->assertDontSee((string) $company['tenant']->id);

    $payload = [
        'name' => 'Public Prospect',
        'email' => 'prospect@example.test',
        'phone' => '+91 98765 43210',
        'consent' => '1',
        'request_key' => (string) Str::uuid(),
        'answers' => [
            'field_1' => 'Full apartment interior',
            'field_2' => '10L+',
        ],
    ];

    $this->withHeaders(['Origin' => 'https://evil.example'])
        ->postJson($widgetUrl, $payload)
        ->assertForbidden();

    $this->withHeaders(['Origin' => 'https://studio.example'])
        ->postJson($widgetUrl, array_diff_key($payload, ['consent' => true]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('consent');

    $this->withHeaders(['Origin' => 'https://studio.example'])
        ->postJson($widgetUrl, $payload + ['tenant_id' => 999])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('tenant_id');

    $this->withHeaders(['Origin' => 'https://studio.example'])
        ->postJson($widgetUrl, $payload + ['campaign_id' => 'invalid-for-organic'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('campaign_id');

    // The public response carries an opaque receipt, never the lead's own ID.
    $receipt = $this->withHeaders(['Origin' => 'https://studio.example'])
        ->postJson($widgetUrl, $payload)
        ->assertCreated()
        ->assertJsonMissingPath('lead')
        ->json('reference');
    $firstLead = DB::table('leads')->where('id', DB::table('lead_activity')->where('tenant_id', $company['tenant']->id)->where('kind', 'widget.submitted')->orderByDesc('id')->value('lead_id'))->value('public_id');

    $this->withHeaders(['Origin' => 'https://studio.example'])
        ->postJson($widgetUrl, $payload)
        ->assertCreated()
        ->assertJsonPath('reference', $receipt);

    $this->withHeaders(['Origin' => 'https://studio.example'])
        ->postJson($widgetUrl, array_replace($payload, ['name' => 'Tampered Name']))
        ->assertConflict();

    $this->withHeaders(['Origin' => 'https://studio.example'])
        ->postJson($widgetUrl, array_replace($payload, [
            'request_key' => (string) Str::uuid(),
            'source' => 'facebook',
            'campaign_id' => 'spring-launch',
            'ad_set_id' => 'mumbai-high-intent',
        ]))
        ->assertCreated();
    $secondLead = DB::table('leads')->where('id', DB::table('lead_activity')->where('tenant_id', $company['tenant']->id)->where('kind', 'widget.submitted')->orderByDesc('id')->value('lead_id'))->value('public_id');

    expect($secondLead)->toBe($firstLead)
        ->and(DB::table('leads')->where('tenant_id', $company['tenant']->id)->count())->toBe(1)
        ->and((int) DB::table('leads')->where('tenant_id', $company['tenant']->id)->value('submission_count'))->toBe(2)
        ->and(DB::table('lead_form_responses')->where('tenant_id', $company['tenant']->id)->count())->toBe(2);

    for ($i = 0; $i < 24; $i++) {
        $this->withHeaders(['Origin' => 'https://evil.example'])->postJson($widgetUrl, $payload);
    }
    $this->withHeaders(['Origin' => 'https://studio.example'])
        ->postJson($widgetUrl, $payload)
        ->assertTooManyRequests();
});

test('C04 enforces questionnaire share token expiry, revocation and idempotent submission', function () {
    $company = $this->entitlementFixture();
    $this->withCredentials();
    $this->signIntoPanel($company['user']);

    $leadId = $this->postJson('http://app.atelier.test/api/v1/leads', [
        'name' => 'Share Prospect',
        'phone' => '+919876543210',
        'source' => 'manual',
        'request_key' => (string) Str::uuid(),
    ])->assertCreated()->json('data.id');

    $link = $this->postJson('http://app.atelier.test/api/v1/leads/'.$leadId.'/call-outcome', [
        'outcome' => 'connected',
        'questionnaire' => 'brief',
        'request_key' => (string) Str::uuid(),
    ])->assertOk()->json('url');

    $path = parse_url($link, PHP_URL_PATH);
    $token = parse_url($link, PHP_URL_FRAGMENT);
    $shareId = basename((string) $path);

    $this->withHeaders(['Origin' => 'http://forms.atelier.test'])
        ->postJson('http://forms.atelier.test/q/'.$shareId.'/fields', ['token' => str_repeat('0', 64)])
        ->assertNotFound();

    $extraLink = $this->postJson('http://app.atelier.test/api/v1/leads/'.$leadId.'/call-outcome', [
        'outcome' => 'no_answer',
        'questionnaire' => 'brief',
        'request_key' => (string) Str::uuid(),
    ])->assertOk()->json('url');
    $extraShareId = basename((string) parse_url($extraLink, PHP_URL_PATH));
    $this->delete('http://app.atelier.test/leads/'.$leadId.'/questionnaires/'.$extraShareId)
        ->assertRedirect('http://app.atelier.test/leads/'.$leadId);

    $this->withHeaders(['Origin' => 'http://forms.atelier.test'])
        ->postJson('http://forms.atelier.test/q/'.$shareId.'/fields', ['token' => $token])
        ->assertOk()
        ->assertJsonPath('title', 'Project requirements brief');

    $answers = ['field_1' => 'Kitchen and wardrobe', 'field_2' => '3BHK'];
    $this->withHeaders(['Origin' => 'http://forms.atelier.test'])
        ->postJson('http://forms.atelier.test/q/'.$shareId.'/answers', ['token' => $token, 'answers' => $answers])
        ->assertOk()
        ->assertJsonPath('received', true);

    $this->withHeaders(['Origin' => 'http://forms.atelier.test'])
        ->postJson('http://forms.atelier.test/q/'.$shareId.'/answers', ['token' => $token, 'answers' => $answers])
        ->assertOk();

    $this->withHeaders(['Origin' => 'http://forms.atelier.test'])
        ->postJson('http://forms.atelier.test/q/'.$shareId.'/answers', ['token' => $token, 'answers' => ['field_1' => 'Changed']])
        ->assertConflict();

    $context = app(TenantContext::class);
    $context->set($company['tenant']->id);
    try {
        app(LeadForms::class)->revoke($leadId, $shareId, $company['user']->id);
    } finally {
        $context->clear();
    }

    $this->withHeaders(['Origin' => 'http://forms.atelier.test'])
        ->postJson('http://forms.atelier.test/q/'.$shareId.'/fields', ['token' => $token])
        ->assertNotFound();

    DB::table('lead_questionnaire_shares')->where('public_id', $shareId)->update([
        'revoked_at' => null,
        'expires_at' => now()->subMinute(),
    ]);

    $this->withHeaders(['Origin' => 'http://forms.atelier.test'])
        ->postJson('http://forms.atelier.test/q/'.$shareId.'/fields', ['token' => $token])
        ->assertNotFound();
});
