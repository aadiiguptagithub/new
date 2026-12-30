<?php

use App\Domain\Identity\Panel;
use App\Domain\Integrations\ConversionOutbox;
use App\Domain\Integrations\InboundLeadProcessor;
use App\Domain\Integrations\IntegrationCredentialVault;
use App\Support\QueuePump;
use App\Support\UiCatalogue;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

test('renders Integrations in sidebar, 6-channel SmoothSales hub without Wix or Shopify, Setup Lab, and enforces cross-tenant isolation', function () {
    $tenantA = $this->integrationFixture();
    $tenantB = $this->entitlementFixture();

    $this->withCredentials();
    $this->signIntoPanel($tenantA['user']);

    $navGroups = app(UiCatalogue::class)->groups(Panel::Workspace, 'owner');
    expect(collect($navGroups['Integrations'] ?? [])->pluck('label')->all())->toContain('Integrations');

    $this->get('http://app.atelier.test/integrations')
        ->assertOk()
        ->assertSee('Integrations')
        ->assertSee('0 of 6 connected')
        ->assertSee('Meta Lead Ads')
        ->assertSee('Meta Conversions API')
        ->assertSee('Website')
        ->assertSee('Google Ads Lead Forms')
        ->assertSee('Google Ads Conversions')
        ->assertSee('WordPress')
        ->assertDontSee('Wix')
        ->assertDontSee('Shopify')
        ->assertSee('Delivery log');

    $this->get('http://app.atelier.test/integrations/wix')->assertNotFound();
    $this->get('http://app.atelier.test/integrations/shopify')->assertNotFound();

    $this->get('http://app.atelier.test/integrations/setup-lab')
        ->assertOk()
        ->assertSee('Integration Setup Lab & Laravel Guide')
        ->assertSee('Laravel 13 Implementation Reference');

    // Connect a Website under Tenant A
    $this->post('http://app.atelier.test/integrations/website/sites', [
        'origin' => 'https://studio-a.example',
        'name' => 'Studio A Main Site',
        'aliases' => "https://landing.studio-a.example\nhttps://staging-a.example",
    ])->assertRedirect();

    $connA = DB::table('integration_connections')
        ->where('tenant_id', $tenantA['tenant']->id)
        ->where('provider', 'website')
        ->firstOrFail();

    // Sign in as Tenant B and verify Tenant A connection cannot be modified or deleted
    $this->signIntoPanel($tenantB['user']);
    $this->post("http://app.atelier.test/integrations/website/{$connA->public_id}/toggle")
        ->assertNotFound();
    $this->delete("http://app.atelier.test/integrations/website/{$connA->public_id}")
        ->assertNotFound();

    expect(DB::table('integration_connections')->where('id', $connA->id)->exists())->toBeTrue();
});

test('verifies Meta Lead Ads GET challenge, HMAC-SHA256 POST signature, Page scope, Graph retrieval, and replay idempotency', function () {
    $company = $this->integrationFixture();
    $this->withCredentials();
    $this->signIntoPanel($company['user']);

    // Initialize singleton connection & configure credentials
    Http::preventStrayRequests();
    Http::fake(['https://graph.facebook.com/v25.0/100000000000002/leads*' => Http::response(['data' => []])]);
    $this->get('http://app.atelier.test/integrations/meta_ads')->assertOk();

    $this->post('http://app.atelier.test/integrations/meta_ads/save', [
        'page_id' => '100000000000001',
        'form_id' => '100000000000002',
        'app_id' => '100000000000003',
        'app_secret' => 'meta_test_app_secret_999',
        'verify_token' => 'meta_verify_tok_12345',
        'access_token' => 'EAAB_SYSTEM_USER_TOKEN',
    ])->assertRedirect();

    $conn = DB::table('integration_connections')
        ->where('tenant_id', $company['tenant']->id)
        ->where('provider', 'meta_ads')
        ->firstOrFail();

    expect($conn->status)->toBe('connected');

    $webhookUrl = "http://forms.atelier.test/webhooks/lead-intake/meta/{$conn->public_id}";

    // 1. GET verify challenge: wrong token -> 403, right token -> plain text challenge
    $this->get($webhookUrl.'?hub.mode=subscribe&hub.verify_token=wrong&hub.challenge=CHALLENGE_OK')
        ->assertForbidden();

    $this->get($webhookUrl.'?hub.mode=subscribe&hub.verify_token=meta_verify_tok_12345&hub.challenge=CHALLENGE_OK')
        ->assertOk()
        ->assertSeeText('CHALLENGE_OK');

    // 2. POST with invalid HMAC signature -> 403
    $eventBody = json_encode([
        'object' => 'page',
        'entry' => [[
            'id' => '100000000000001',
            'changes' => [[
                'field' => 'leadgen',
                'value' => [
                    'leadgen_id' => '900000000000777',
                    'page_id' => '100000000000001',
                    'form_id' => '100000000000002',
                    'ad_id' => '888000111',
                ],
            ]],
        ]],
    ], JSON_THROW_ON_ERROR);

    $this->call('POST', $webhookUrl, [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => 'sha256=invalidsignature',
    ], $eventBody)->assertForbidden();

    // 3. Valid HMAC signature -> dispatches Graph retrieval job -> creates 1 BOQ lead
    Http::fake([
        'https://graph.facebook.com/v25.0/900000000000777*' => Http::response([
            'id' => '900000000000777',
            'form_id' => '100000000000002',
            'ad_id' => '888000111',
            'campaign_id' => 'CAMP_META_2026',
            'field_data' => [
                ['name' => 'full_name', 'values' => ['Vikramaditya Kapoor']],
                ['name' => 'phone_number', 'values' => ['+919811445566']],
                ['name' => 'email', 'values' => ['vikram.k@example.test']],
                ['name' => 'requirements', 'values' => ['4BHK duplex turnkey BOQ']],
            ],
        ], 200),
    ]);

    $validSig = 'sha256='.hash_hmac('sha256', $eventBody, 'meta_test_app_secret_999');

    $this->call('POST', $webhookUrl, [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => $validSig,
    ], $eventBody)->assertOk()->assertJsonPath('received', true)->assertJsonPath('queued', 1);

    // The fetch started by saving, and the lead of the notification.
    expect(QueuePump::run('integrations', 30))->toBe(2);

    expect(DB::table('leads')->where('tenant_id', $company['tenant']->id)->count())->toBe(1);
    $lead = DB::table('leads')->where('tenant_id', $company['tenant']->id)->firstOrFail();
    expect($lead->name)->toBe('Vikramaditya Kapoor')
        ->and($lead->source)->toBe('meta')
        ->and($lead->campaign_id)->toBe('CAMP_META_2026');

    // 4. Replay exact same leadgen_id -> idempotent, still 1 lead
    $this->call('POST', $webhookUrl, [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => $validSig,
    ], $eventBody)->assertOk();
    $replayJob = Queue::connection('database')->pop('integrations');
    if ($replayJob !== null) {
        $replayJob->fire();
    }

    expect(DB::table('leads')->where('tenant_id', $company['tenant']->id)->count())->toBe(1);

    // 5. Foreign Page ID is ignored even with valid signature
    $foreignBody = json_encode([
        'object' => 'page',
        'entry' => [[
            'id' => '999999999999999',
            'changes' => [[
                'field' => 'leadgen',
                'value' => [
                    'leadgen_id' => '900000000000888',
                    'page_id' => '999999999999999',
                    'form_id' => '100000000000002',
                ],
            ]],
        ]],
    ], JSON_THROW_ON_ERROR);
    $foreignSig = 'sha256='.hash_hmac('sha256', $foreignBody, 'meta_test_app_secret_999');

    $this->call('POST', $webhookUrl, [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => $foreignSig,
    ], $foreignBody)->assertOk()->assertJsonPath('ignored', 1);

    expect(DB::table('leads')->where('tenant_id', $company['tenant']->id)->count())->toBe(1);
});

test('verifies Google Ads Lead Forms shared key, isolates is_test deliveries, maps gcl_id, and deduplicates retries', function () {
    $company = $this->integrationFixture();
    $this->withCredentials();
    $this->signIntoPanel($company['user']);

    $this->get('http://app.atelier.test/integrations/google_ads')->assertOk();
    $this->post('http://app.atelier.test/integrations/google_ads/save', [
        'customer_id' => '123-456-7890',
        'form_id' => '200000000001',
        'google_key' => 'gkey_secret_shared_777',
    ])->assertRedirect();

    $conn = DB::table('integration_connections')
        ->where('tenant_id', $company['tenant']->id)
        ->where('provider', 'google_ads')
        ->firstOrFail();

    $url = "http://forms.atelier.test/webhooks/lead-intake/google-ads/{$conn->public_id}";

    // 1. Wrong key -> 403
    $this->postJson($url, [
        'lead_id' => 'GLEAD_01',
        'form_id' => '200000000001',
        'google_key' => 'wrong_key',
        'user_column_data' => [['column_id' => 'FULL_NAME', 'string_value' => 'Test']],
    ])->assertForbidden();

    // 2. is_test = true -> verified receipt, ZERO production leads
    $this->postJson($url, [
        'lead_id' => 'GLEAD_TEST_01',
        'form_id' => '200000000001',
        'campaign_id' => '234567',
        'gcl_id' => 'GCLID_TEST_ABC',
        'google_key' => 'gkey_secret_shared_777',
        'is_test' => true,
        'user_column_data' => [
            ['column_id' => 'FULL_NAME', 'string_value' => 'Test Google Enquiry'],
            ['column_id' => 'EMAIL', 'string_value' => 'test.google@example.test'],
        ],
    ])->assertOk()->assertJsonPath('status', 'test_verified');

    expect(DB::table('leads')->where('tenant_id', $company['tenant']->id)->count())->toBe(0);

    // 3. Production lead -> creates 1 BOQ lead and deduplicates retry
    $prodPayload = [
        'lead_id' => 'GLEAD_PROD_99',
        'form_id' => '200000000001',
        'campaign_id' => '234567',
        'gcl_id' => 'GCLID_LIVE_999',
        'google_key' => 'gkey_secret_shared_777',
        'is_test' => false,
        'user_column_data' => [
            ['column_id' => 'FULL_NAME', 'string_value' => 'Ananya Deshpande'],
            ['column_id' => 'PHONE_NUMBER', 'string_value' => '+919822334455'],
            ['column_id' => 'EMAIL', 'string_value' => 'ananya.d@example.test'],
            ['column_id' => 'ENQUIRY', 'string_value' => 'Modular kitchen quotation'],
        ],
    ];

    $this->postJson($url, $prodPayload)->assertOk()->assertJsonPath('status', 'processed');
    $this->postJson($url, $prodPayload)->assertOk()->assertJsonPath('duplicate', true);

    expect(DB::table('leads')->where('tenant_id', $company['tenant']->id)->count())->toBe(1);
    $lead = DB::table('leads')->where('tenant_id', $company['tenant']->id)->firstOrFail();
    expect($lead->name)->toBe('Ananya Deshpande')
        ->and($lead->source)->toBe('google_ads')
        ->and($lead->campaign_id)->toBe('234567');
});

test('captures Website and WordPress leads with strict CORS origin validation, sensitive-field stripping, and form mapping', function () {
    $company = $this->integrationFixture();
    $this->withCredentials();
    $this->signIntoPanel($company['user']);

    $this->post('http://app.atelier.test/integrations/website/sites', [
        'origin' => 'https://atelier-living.example',
        'name' => 'Atelier Studio Website',
        'aliases' => 'https://landing.atelier-living.example',
    ])->assertRedirect();

    $conn = DB::table('integration_connections')
        ->where('tenant_id', $company['tenant']->id)
        ->where('provider', 'website')
        ->firstOrFail();

    // 1. Serves capture script
    $this->get("http://forms.atelier.test/capture/{$conn->site_key}/forms.js")
        ->assertOk()
        ->assertHeader('Content-Type', 'application/javascript; charset=UTF-8')
        ->assertSee($conn->site_key);

    $captureUrl = "http://forms.atelier.test/lead-capture/{$conn->site_key}";

    // 2. Unapproved browser Origin -> 403
    $this->withHeaders(['Origin' => 'https://evil.example'])
        ->postJson($captureUrl, [
            'request_key' => 'sub-evil-1',
            'form_id' => 'contact-enquiry',
            'fields' => ['name' => 'Evil', 'phone' => '9811000000'],
        ])->assertForbidden();

    // 3. System /cart or /login form is automatically skipped
    $this->withHeaders(['Origin' => 'https://landing.atelier-living.example'])
        ->postJson($captureUrl, [
            'request_key' => 'sub-cart-1',
            'form_id' => 'cart-drawer',
            'page_url' => 'https://landing.atelier-living.example/cart',
            'fields' => ['quantity' => '2'],
        ])->assertOk()->assertJsonPath('status', 'skipped');

    // 4. Approved alias Origin on mapped contact-enquiry creates lead & strips password/token fields
    $this->withHeaders(['Origin' => 'https://landing.atelier-living.example'])
        ->postJson($captureUrl, [
            'request_key' => 'sub-website-001',
            'form_id' => 'contact-enquiry',
            'page_url' => 'https://atelier-living.example/contact',
            'fields' => [
                'name' => 'Neha Kulkarni',
                'phone' => '+919820445566',
                'email' => 'neha.k@example.test',
                'message' => 'Full home interior consultation',
                'password_secret' => 'SHOULD_BE_STRIPPED',
                'csrf_token' => 'SHOULD_BE_STRIPPED',
            ],
            'attribution' => [
                'utm_source' => 'instagram',
                'utm_medium' => 'paid_social',
                'fbclid' => 'FB_CLICK_789',
            ],
            'ad_data_consent' => 'granted',
        ])->assertOk()->assertJsonPath('status', 'processed');

    $receipt = DB::table('integration_webhook_receipts')
        ->where('tenant_id', $company['tenant']->id)
        ->where('external_event_id', 'sub-website-001')
        ->firstOrFail();

    expect((string) $receipt->payload_snapshot)->not->toContain('SHOULD_BE_STRIPPED');
    $lead = DB::table('leads')->where('tenant_id', $company['tenant']->id)->where('id', $receipt->lead_id)->firstOrFail();
    expect($lead->name)->toBe('Neha Kulkarni')
        ->and($lead->source)->toBe('instagram');

    // 5. Server webhook with X-Atelier-Webhook-Key works & rejects wrong key (and removed shopify webhook 404s)
    $secrets = app(IntegrationCredentialVault::class)->decrypt($conn->credentials_encrypted);
    $this->postJson("http://forms.atelier.test/webhooks/lead-intake/shopify/{$conn->public_id}", [])->assertNotFound();
    $webhookUrl = "http://forms.atelier.test/webhooks/lead-intake/website/{$conn->public_id}";

    $this->withHeaders(['X-Atelier-Webhook-Key' => 'wrong'])
        ->postJson($webhookUrl, ['name' => 'Test', 'phone' => '9811223344'])
        ->assertForbidden();

    $this->withHeaders(['X-Atelier-Webhook-Key' => $secrets['webhook_secret']])
        ->postJson($webhookUrl, [
            'submission_id' => 'srv-relay-01',
            'form_id' => 'contact-enquiry',
            'fields' => [
                'name' => 'Raghav Joshi',
                'phone' => '+919833221100',
                'message' => 'Relay enquiry',
            ],
        ])->assertOk()->assertJsonPath('status', 'processed');

    expect(DB::table('leads')->where('tenant_id', $company['tenant']->id)->count())->toBe(2);

    $this->resumeWorkspaceRequests();

    // 6. Form lifecycle quick-status (Pause / Not a lead form / Resume) & form deletion preserve existing receipts
    $mappingRow = DB::table('integration_form_mappings')
        ->where('tenant_id', $company['tenant']->id)
        ->where('connection_id', $conn->id)
        ->firstOrFail();

    $this->patch("http://app.atelier.test/integrations/website/{$conn->public_id}/forms/{$mappingRow->public_id}/status", [
        'status' => 'ignored',
    ])->assertRedirect(route('workspace.integrations.provider', ['provider' => 'website', 'connection' => $conn->public_id]))
        ->assertSessionHasNoErrors();
    expect(DB::table('integration_form_mappings')->where('id', $mappingRow->id)->value('status'))->toBe('ignored');

    $this->withHeaders(['Origin' => 'https://landing.atelier-living.example'])
        ->postJson($captureUrl, [
            'request_key' => 'ignored-contact-002', 'form_id' => 'contact-enquiry',
            'page_url' => 'https://atelier-living.example/contact',
            'fields' => ['name' => 'Ignored contact', 'phone' => '+919820445567'],
        ])->assertOk()->assertJsonPath('status', 'skipped');
    $this->assertDatabaseMissing('leads', ['tenant_id' => $company['tenant']->id, 'name' => 'Ignored contact']);
    $this->resumeWorkspaceRequests();

    $this->delete("http://app.atelier.test/integrations/website/{$conn->public_id}/forms/{$mappingRow->public_id}")
        ->assertRedirect();
    expect(DB::table('integration_form_mappings')->where('id', $mappingRow->id)->exists())->toBeFalse()
        ->and(DB::table('integration_webhook_receipts')->where('id', $receipt->id)->exists())->toBeTrue();
});

test('queues Meta CAPI and Google Data Manager conversion deliveries on stage transition, enforces consent, and validates single-use Google OAuth state', function () {
    $company = $this->integrationFixture();
    // Conversion reporting is sent only on plans that include the Conversion API.
    DB::table('plan_versions')->where('id', $company['plan']->latest_version_id)->update(['conversion_api' => true]);
    $this->withCredentials();
    $this->signIntoPanel($company['user']);

    // 1. Configure Meta CAPI with Qualified -> QualifiedLead
    $this->get('http://app.atelier.test/integrations/meta_capi')->assertOk();
    $this->post('http://app.atelier.test/integrations/meta_capi/save', [
        'dataset_id' => '100000000000005',
        'access_token' => 'EAAB_CAPI_DATASET_TOKEN',
        'currency' => 'INR',
        'lead_scope' => 'provider_only',
        'match_keys' => ['lead_id', 'email', 'phone', 'external_id'],
        'require_consent' => '1',
        'report_enabled' => '1',
        'stage_mappings' => [
            'Qualified' => 'QualifiedLead',
        ],
    ])->assertRedirect();

    Http::fake([
        'https://graph.facebook.com/v25.0/100000000000005/events' => Http::response([
            'events_received' => 1,
            'fbtrace_id' => 'FBTRACE_OK_001',
        ], 200),
        'https://oauth2.googleapis.com/token' => Http::response([
            'access_token' => 'ya29.GOOGLE_ACCESS',
            'refresh_token' => '1//GOOGLE_REFRESH',
            'expires_in' => 3600,
        ], 200),
    ]);

    // Create a consented Meta lead & transition it to Qualified
    $leadPublicId = $this->postJson('http://app.atelier.test/api/v1/leads', [
        'name' => 'Consented Meta Client',
        'phone' => '+919811998877',
        'email' => 'meta.client@example.test',
        'source' => 'meta',
        'intake' => ['contact_permission' => 'recorded', 'budget' => '1800000'],
        'request_key' => (string) Str::uuid(),
    ])->assertCreated()->json('data.id');

    $qualifiedStatus = DB::table('lead_statuses')
        ->where('tenant_id', $company['tenant']->id)
        ->where('code', 'qualified')
        ->firstOrFail();

    $this->patchJson("http://app.atelier.test/leads/{$leadPublicId}/quick-status", [
        'status' => $qualifiedStatus->public_id,
    ])->assertOk();

    $queuedCapiJob = Queue::connection('database')->pop('integrations');
    expect($queuedCapiJob)->not->toBeNull();
    $queuedCapiJob->fire();

    $delivery = DB::table('integration_conversion_deliveries')
        ->where('tenant_id', $company['tenant']->id)
        ->where('provider', 'meta_capi')
        ->firstOrFail();

    expect($delivery->status)->toBe('sent')
        ->and($delivery->destination_action)->toBe('QualifiedLead')
        ->and($delivery->provider_request_id)->toBe('FBTRACE_OK_001');

    // 2. Unconsented organic lead transitioning to Qualified is skipped
    $unconsentedLeadId = $this->postJson('http://app.atelier.test/api/v1/leads', [
        'name' => 'Organic Unknown Consent',
        'phone' => '+919877665544',
        'source' => 'organic_website',
        'request_key' => (string) Str::uuid(),
    ])->assertCreated()->json('data.id');

    $this->patchJson("http://app.atelier.test/leads/{$unconsentedLeadId}/quick-status", [
        'status' => $qualifiedStatus->public_id,
    ])->assertOk();

    $skippedDelivery = DB::table('integration_conversion_deliveries')
        ->where('tenant_id', $company['tenant']->id)
        ->where('provider', 'meta_capi')
        ->orderByDesc('id')
        ->firstOrFail();

    expect($skippedDelivery->status)->toBe('skipped');

    // 3. Google OAuth state validation: invalid state fails closed; valid single-use state authorizes & cannot be replayed
    $this->get('http://app.atelier.test/integrations/google_oci')->assertOk();
    $this->post('http://app.atelier.test/integrations/google_oci/save', [
        'oauth_client_id' => 'client-id.apps.googleusercontent.com',
        'oauth_client_secret' => 'GOCSPX-secret-123',
        'customer_id' => '1234567890',
        'currency' => 'INR',
        'lead_scope' => 'provider_only',
        'stage_mappings' => ['Qualified' => '200000002001'],
    ])->assertRedirect();

    $googleConn = DB::table('integration_connections')
        ->where('tenant_id', $company['tenant']->id)
        ->where('provider', 'google_oci')
        ->firstOrFail();

    $this->followingRedirects()
        ->get('http://app.atelier.test/integrations/oauth/google-ads-conversions/callback?state=forged_state&code=abc')
        ->assertOk()
        ->assertSee('Invalid, expired, or replayed Google OAuth state');

    $oauthRedirect = $this->post("http://app.atelier.test/integrations/google_oci/{$googleConn->public_id}/oauth/start")
        ->assertRedirect();
    $targetLocation = (string) $oauthRedirect->headers->get('Location');
    parse_str((string) parse_url($targetLocation, PHP_URL_QUERY), $oauthParams);
    $validState = (string) ($oauthParams['state'] ?? '');
    expect($validState)->not->toBe('');

    $this->followingRedirects()
        ->get("http://app.atelier.test/integrations/oauth/google-ads-conversions/callback?state={$validState}&code=auth_code_123")
        ->assertOk()
        ->assertSee('Google Data Manager OAuth connected.');

    $refreshedGoogleConn = DB::table('integration_connections')->where('id', $googleConn->id)->firstOrFail();
    $decryptedGoogleSecrets = app(IntegrationCredentialVault::class)->decrypt($refreshedGoogleConn->credentials_encrypted);
    expect($decryptedGoogleSecrets['oauth_refresh_token'] ?? '')->toBe('1//GOOGLE_REFRESH');

    // Replaying the exact same single-use state fails closed
    $this->followingRedirects()
        ->get("http://app.atelier.test/integrations/oauth/google-ads-conversions/callback?state={$validState}&code=auth_code_123")
        ->assertOk()
        ->assertSee('Invalid, expired, or replayed Google OAuth state');
});

test('captures external website BOQ popup widget submissions with exact page URL, UTMs, auto-mapped profile fields, and displays multi-source provenance on Leads table and Lead Detail', function () {
    $company = $this->integrationFixture();
    $this->withCredentials();
    $this->signIntoPanel($company['user']);

    // Publish only for the approved external website.
    $formPublicId = $this->postJson('http://app.atelier.test/lead-forms', [
        'kind' => 'lead',
        'title' => 'Kitchen Cost Popup',
        'service' => 'Kitchen',
        'definition' => "City / Location | text | required\nEstimated Budget | select | required | ₹6–12 Lakh, ₹12–25 Lakh\nProperty Type | text | required\nProject Requirements | textarea | required",
        'theme' => 'orange',
        'origins' => 'https://external-luxury-homes.in',
        'revision' => 0,
    ])->assertOk()->json('data.id');

    // 2. Verify popup.js includes external page URL + first-touch attribution capture
    $this->get("http://forms.atelier.test/widget/{$formPublicId}/popup.js")
        ->assertOk()
        ->assertSee('capturePageAttribution')
        ->assertSee('page_url')
        ->assertSee('landing_page');

    // 3. Cross-origin submission from external website #1 (Instagram ad -> external-luxury-homes.in/modular-kitchen-estimator)
    $extOrigin = 'https://external-luxury-homes.in';
    $widgetRes = $this->withHeaders(['Origin' => $extOrigin])
        ->postJson("http://forms.atelier.test/widget/{$formPublicId}", [
            'name' => 'Priyanka Malhotra',
            'phone' => '+91 98187 76655',
            'email' => 'priyanka.m@example.test',
            'consent' => '1',
            'request_key' => (string) Str::uuid(),
            'page_url' => 'https://external-luxury-homes.in/modular-kitchen-estimator',
            'page_title' => 'Modular Kitchen Cost Calculator',
            'landing_page' => 'https://external-luxury-homes.in/?utm_source=instagram&utm_medium=paid_social&utm_campaign=luxury_kitchen_2026&fbclid=FB_EXT_991',
            'referrer' => 'https://l.instagram.com/',
            'attribution' => [
                'utm_source' => 'instagram',
                'utm_medium' => 'paid_social',
                'utm_campaign' => 'luxury_kitchen_2026',
                'fbclid' => 'FB_EXT_991',
            ],
            'answers' => [
                'field_1' => 'Gurugram',
                'field_2' => '₹12–25 Lakh',
                'field_3' => '4BHK Villa',
                'field_4' => 'Island modular kitchen with quartz countertop',
            ],
        ])
        ->assertCreated()
        ->assertHeader('Access-Control-Allow-Origin', $extOrigin);

    $widgetLeadId = (string) DB::table('leads')->where('id', DB::table('lead_activity')->where('tenant_id', $company['tenant']->id)->where('kind', 'widget.submitted')->orderByDesc('id')->value('lead_id'))->value('public_id');
    $leadRow = DB::table('leads')->where('tenant_id', $company['tenant']->id)->where('public_id', $widgetLeadId)->firstOrFail();
    $savedIntake = json_decode((string) $leadRow->intake, true);

    expect($leadRow->source)->toBe('instagram')
        ->and($savedIntake['source_platform'])->toBe('WIDGET')
        ->and($savedIntake['form_name'])->toBe('Kitchen Cost Popup')
        ->and($savedIntake['site_domain'])->toBe('external-luxury-homes.in')
        ->and($savedIntake['website_page'])->toBe('https://external-luxury-homes.in/modular-kitchen-estimator')
        ->and($savedIntake['city'])->toBe('Gurugram')
        ->and($savedIntake['budget'])->toBe('2500000')
        ->and($savedIntake['property_type'])->toBe('4BHK Villa')
        ->and((string) $leadRow->requirements)->toContain('Island modular kitchen with quartz countertop');

    // 4. Repeat submission from a 2nd page on the external website updates submission count & latest page
    $this->withHeaders(['Origin' => $extOrigin])
        ->postJson("http://forms.atelier.test/widget/{$formPublicId}", [
            'name' => 'Priyanka Malhotra',
            'phone' => '+919818776655',
            'email' => 'priyanka.m@example.test',
            'consent' => '1',
            'request_key' => (string) Str::uuid(),
            'page_url' => 'https://external-luxury-homes.in/wardrobe-calculator',
            'answers' => [
                'field_1' => 'Gurugram',
                'field_2' => '₹12–25 Lakh',
                'field_3' => '4BHK Villa',
                'field_4' => 'Also add master walk-in wardrobe',
            ],
        ])->assertCreated();

    $this->resumeWorkspaceRequests();
    // 5. Connect a WordPress website too so /leads shows multiple distinct sources & pages side-by-side
    $this->post('http://app.atelier.test/integrations/wordpress/sites', [
        'origin' => 'https://vastustudio.in',
        'name' => 'Vastu WordPress Site',
        'plugin' => 'cf7',
    ])->assertRedirect();

    $wpConn = DB::table('integration_connections')
        ->where('tenant_id', $company['tenant']->id)
        ->where('provider', 'wordpress')
        ->firstOrFail();

    $this->withHeaders(['Origin' => 'https://www.vastustudio.in'])
        ->postJson("http://forms.atelier.test/lead-capture/{$wpConn->site_key}", [
            'request_key' => 'wp-sub-01',
            'form_id' => 'wpforms-form-88',
            'page_url' => 'https://www.vastustudio.in/turnkey-interiors',
            'fields' => [
                'wpforms[fields][0]' => 'Harshvardhan Rao',
                'wpforms[fields][1]' => '+919899112233',
                'wpforms[fields][2]' => 'harsh.rao@example.test',
                'wpforms[fields][3]' => '3BHK turnkey BOQ request',
                'wpforms[id]' => '88',
                '_wpnonce' => 'SHOULD_BE_IGNORED',
                'action' => 'wpforms_submit',
            ],
            'field_labels' => [
                'wpforms[fields][0]' => 'Your Name',
                'wpforms[fields][1]' => 'Mobile Phone',
                'wpforms[fields][2]' => 'Email Address',
                'wpforms[fields][3]' => 'Project Requirement',
            ],
        ])->assertOk()->assertJsonPath('status', 'processed');

    $this->resumeWorkspaceRequests();
    // Verify 1-click "Send test lead to Leads" button creates a live lead & checkbox uncheck pauses capture
    $this->post("http://app.atelier.test/integrations/wordpress/{$wpConn->public_id}/test", [
        'create_live_lead' => '1',
    ])->assertRedirect();
    expect(DB::table('leads')->where('tenant_id', $company['tenant']->id)->count())->toBe(3);

    $this->post('http://app.atelier.test/integrations/wordpress/save', [
        'connection_id' => $wpConn->public_id,
        'name' => 'Vastu WordPress Site',
        'origin' => 'https://vastustudio.in',
        'plugin' => 'custom',
        'capture_forms' => '0',
    ])->assertRedirect();
    expect(DB::table('integration_connections')->where('id', $wpConn->id)->value('status'))->toBe('paused')
        ->and(json_decode((string) DB::table('integration_connections')->where('id', $wpConn->id)->value('settings'), true)['plugin'] ?? null)->toBe('custom');

    $this->get('http://app.atelier.test/integrations/wordpress')
        ->assertOk()
        ->assertSee('Custom HTML / PHP Form (Coded)')
        ->assertSee("add_action('wp_head'")
        ->assertSee("wp_remote_post('");

    // 6. Verify /leads renders distinct source + platform badges AND exact originating website/page URLs
    $this->get('http://app.atelier.test/leads')
        ->assertOk()
        ->assertSee('Priyanka Malhotra')
        ->assertSeeInOrder(['ld-src-instagram"', '>META</button>'], false)
        ->assertSee('instagram / paid_social')
        ->assertSee('POPUP WIDGET')
        ->assertSee('external-luxury-homes.in/wardrobe-calculator')
        ->assertSee('Kitchen Cost Popup')
        ->assertSee('FBC')
        ->assertSee('Harshvardhan Rao')
        ->assertSee('WORDPRESS')
        ->assertSee('www.vastustudio.in/turnkey-interiors');

    // Searchable by originating external domain or platform
    $this->get('http://app.atelier.test/leads?search=external-luxury-homes.in')
        ->assertOk()
        ->assertSee('Priyanka Malhotra')
        ->assertDontSee('Harshvardhan Rao');

    // 7. Verify Lead Detail Overview displays full page URLs, referrer, UTMs, click IDs, and widget answers
    $this->resumeWorkspaceRequests();
    $this->followingRedirects()->get("http://app.atelier.test/leads/{$widgetLeadId}")
        ->assertOk()
        ->assertSee('Widget: Kitchen Cost Popup')
        ->assertSee('Form & integration submissions (2)')
        ->assertSee('https://external-luxury-homes.in/wardrobe-calculator')
        ->assertSee('https://l.instagram.com/')
        ->assertSee('instagram / paid_social')
        ->assertSee('luxury_kitchen_2026')
        ->assertSee('FB_EXT_991')
        ->assertSee('Island modular kitchen with quartz countertop');
});

test('captures full Google Ads ValueTrack parameters across website capture and widgets while classifying direct visits without ad params as organic website', function () {
    $company = $this->integrationFixture();
    $this->withCredentials();
    $this->signIntoPanel($company['user']);

    // Connect a Website Script integration
    $this->post('http://app.atelier.test/integrations/website/sites', [
        'origin' => 'https://campaigns.example.test',
        'name' => 'Campaigns Landing Site',
    ])->assertRedirect();

    $siteConn = DB::table('integration_connections')
        ->where('tenant_id', $company['tenant']->id)
        ->where('provider', 'website')
        ->firstOrFail();

    // 1. Capture script (forms.js) lists Google Ads ValueTrack keys & strips unexpanded {placeholder} tokens
    $this->get("http://forms.atelier.test/capture/{$siteConn->site_key}/forms.js")
        ->assertOk()
        ->assertSee('gad_campaignid')
        ->assertSee('adgroupid')
        ->assertSee('adgroupname')
        ->assertSee('matchtype')
        ->assertSee('gbraid');

    // 2. Paid Google Ads landing URL with full ValueTrack query params (empty values & {term} should be ignored)
    $adLandingUrl = 'https://campaigns.example.test/interior-sem?utm_source=digitalleads&utm_medium=search&utm_campaign=mtechds&adgroupname=generic&utm_content=rsa&keyword=online+certificate+course+in+data+science&term=%7Bterm%7D&adgroupid=199396963575&creative=830621000837&devicemodel=&target=&device=c&network=g&matchtype=p&placement=&extension=&gad_source=1&gad_campaignid=19568477235&gbraid=0AAAAADLm0dkSvTh0k6y0o8Zd6278G0ROr&gclid=Cj0KCQiAionZBhDdARIs_TEST_GCLID';

    $adRes = $this->withHeaders(['Origin' => 'https://campaigns.example.test'])
        ->postJson("http://forms.atelier.test/lead-capture/{$siteConn->site_key}", [
            'request_key' => 'gads-vt-01',
            'form_id' => 'sem-hero-form',
            'page_url' => $adLandingUrl,
            'landing_page' => $adLandingUrl,
            'fields' => [
                'full_name' => 'Siddharth Kulkarni',
                'phone' => '+919822334455',
                'email' => 'siddharth.k@example.test',
            ],
            'attribution' => [
                'utm_source' => 'digitalleads',
                'utm_medium' => 'search',
                'utm_campaign' => 'mtechds',
                'adgroupname' => 'generic',
                'utm_content' => 'rsa',
                'keyword' => 'online certificate course in data science',
                'term' => '{term}',
                'adgroupid' => '199396963575',
                'creative' => '830621000837',
                'devicemodel' => '',
                'target' => '',
                'device' => 'c',
                'network' => 'g',
                'matchtype' => 'p',
                'placement' => '',
                'extension' => '',
                'gad_source' => '1',
                'gad_campaignid' => '19568477235',
                'gbraid' => '0AAAAADLm0dkSvTh0k6y0o8Zd6278G0ROr',
                'gclid' => 'Cj0KCQiAionZBhDdARIs_TEST_GCLID',
            ],
        ])->assertOk()->assertJsonPath('status', 'processed');

    $adLead = DB::table('leads')
        ->where('tenant_id', $company['tenant']->id)
        ->where('id', DB::table('integration_webhook_receipts')->where('tenant_id', $company['tenant']->id)->orderByDesc('id')->value('lead_id'))
        ->firstOrFail();
    $adIntake = json_decode((string) $adLead->intake, true);

    expect($adLead->source)->toBe('google_ads')
        ->and($adLead->campaign_id)->toBe('19568477235')
        ->and($adLead->ad_group_id)->toBe('199396963575')
        ->and($adLead->ad_id)->toBe('830621000837')
        ->and($adIntake['traffic'])->toBe('paid')
        ->and($adIntake['utm_source'])->toBe('digitalleads')
        ->and($adIntake['utm_medium'])->toBe('search')
        ->and($adIntake['utm_campaign'])->toBe('mtechds')
        ->and($adIntake['utm_content'])->toBe('rsa')
        ->and($adIntake['utm_term'])->toBe('online certificate course in data science')
        ->and($adIntake['keyword'])->toBe('online certificate course in data science')
        ->and($adIntake['adgroupname'])->toBe('generic')
        ->and($adIntake['adgroupid'])->toBe('199396963575')
        ->and($adIntake['creative'])->toBe('830621000837')
        ->and($adIntake['device'])->toBe('c')
        ->and($adIntake['network'])->toBe('g')
        ->and($adIntake['matchtype'])->toBe('p')
        ->and($adIntake['gad_source'])->toBe('1')
        ->and($adIntake['gad_campaignid'])->toBe('19568477235')
        ->and($adIntake['gbraid'])->toBe('0AAAAADLm0dkSvTh0k6y0o8Zd6278G0ROr')
        ->and($adIntake['gclid'])->toBe('Cj0KCQiAionZBhDdARIs_TEST_GCLID')
        ->and(array_key_exists('devicemodel', $adIntake))->toBeFalse()
        ->and(array_key_exists('target', $adIntake))->toBeFalse();

    $this->resumeWorkspaceRequests();
    $this->followingRedirects()->get("http://app.atelier.test/leads/{$adLead->public_id}")
        ->assertOk()
        ->assertSee('Google Ads')
        ->assertSee('19568477235')
        ->assertSee('199396963575')
        ->assertSee('830621000837')
        ->assertSee('online certificate course in data science')
        ->assertSee('generic')
        ->assertSee('gbraid');

    // 3. Direct website visit without ad/UTM parameters resolves as Organic website (not Google Ads)
    $directRes = $this->withHeaders(['Origin' => 'https://campaigns.example.test'])
        ->postJson("http://forms.atelier.test/lead-capture/{$siteConn->site_key}", [
            'request_key' => 'direct-org-01',
            'form_id' => 'contact-form',
            'page_url' => 'https://campaigns.example.test/contact',
            'fields' => [
                'full_name' => 'Aarav Joshi',
                'phone' => '+919822334466',
                'email' => 'aarav.j@example.test',
            ],
        ])->assertOk()->assertJsonPath('status', 'processed');

    $directLead = DB::table('leads')
        ->where('tenant_id', $company['tenant']->id)
        ->where('id', DB::table('integration_webhook_receipts')->where('tenant_id', $company['tenant']->id)->orderByDesc('id')->value('lead_id'))
        ->firstOrFail();
    $directIntake = json_decode((string) $directLead->intake, true);

    expect($directLead->source)->toBe('organic_website')
        ->and($directIntake['traffic'])->toBe('organic');

    // 4. Published widget with Google Ads ValueTrack attribution stores campaign/ad_group/ad IDs and skips {term}
    $widgetId = $this->postJson('http://app.atelier.test/lead-forms', [
        'kind' => 'lead',
        'title' => 'SEM Popup Estimator',
        'service' => 'Full Home',
        'definition' => 'City | text | required',
        'theme' => 'orange',
        'origins' => 'https://campaigns.example.test',
        'revision' => 0,
    ])->assertOk()->json('data.id');

    $widgetRes = $this->withHeaders(['Origin' => 'https://campaigns.example.test'])
        ->postJson("http://forms.atelier.test/widget/{$widgetId}", [
            'name' => 'Devika Menon',
            'phone' => '+919822334477',
            'email' => 'devika.m@example.test',
            'consent' => '1',
            'request_key' => (string) Str::uuid(),
            'page_url' => $adLandingUrl,
            'attribution' => [
                'utm_source' => 'digitalleads',
                'utm_medium' => 'search',
                'utm_campaign' => 'mtechds',
                'adgroupname' => 'generic',
                'utm_content' => 'rsa',
                'keyword' => 'online certificate course in data science',
                'term' => '{term}',
                'adgroupid' => '199396963575',
                'creative' => '830621000837',
                'gad_source' => '1',
                'gad_campaignid' => '19568477235',
                'gbraid' => '0AAAAADLm0dkSvTh0k6y0o8Zd6278G0ROr',
                'gclid' => 'Cj0KCQiAionZBhDdARIs_WIDGET_GCLID',
            ],
            'answers' => [
                'field_1' => 'Pune',
            ],
        ])->assertCreated();

    $widgetLead = DB::table('leads')
        ->where('tenant_id', $company['tenant']->id)
        ->where('public_id', (string) DB::table('leads')->where('id', DB::table('lead_activity')->where('tenant_id', $company['tenant']->id)->where('kind', 'widget.submitted')->orderByDesc('id')->value('lead_id'))->value('public_id'))
        ->firstOrFail();
    $widgetIntake = json_decode((string) $widgetLead->intake, true);

    expect($widgetLead->source)->toBe('google_ads')
        ->and($widgetLead->campaign_id)->toBe('19568477235')
        ->and($widgetLead->ad_group_id)->toBe('199396963575')
        ->and($widgetLead->ad_id)->toBe('830621000837')
        ->and($widgetIntake['utm_term'])->toBe('online certificate course in data science')
        ->and($widgetIntake['adgroupname'])->toBe('generic');

    // 5. Outbound ConversionOutbox preserves gclid & gbraid from widget lead intake (even without webhook receipt row)
    $provenance = app(ConversionOutbox::class)
        ->resolveLeadProvenance((int) $company['tenant']->id, $widgetLead);
    expect($provenance['consent'])->toBe('granted')
        ->and($provenance['gclid'])->toBe('Cj0KCQiAionZBhDdARIs_WIDGET_GCLID')
        ->and($provenance['gbraid'])->toBe('0AAAAADLm0dkSvTh0k6y0o8Zd6278G0ROr');

    // 6. Cross-origin 422 validation errors on widget submit preserve CORS headers so popup.js can display field errors
    $this->withHeaders(['Origin' => 'https://campaigns.example.test'])
        ->postJson("http://forms.atelier.test/widget/{$widgetId}", [
            'name' => '',
            'phone' => '123',
            'consent' => '1',
            'request_key' => (string) Str::uuid(),
        ])
        ->assertStatus(422)
        ->assertHeader('Access-Control-Allow-Origin', 'https://campaigns.example.test');

    // 7. Custom WordPress *_nonce and honeypot system keys are stripped server-side
    $sanitized = app(InboundLeadProcessor::class)->sanitizeFields([
        'cs_name' => 'Karan Malhotra',
        'cs_contact_nonce' => '9988aabbcc',
        'cs_contact_action' => 'submit_enquiry',
        'cs_website_url' => '',
    ]);
    expect($sanitized)->toHaveKey('cs_name')
        ->not->toHaveKey('cs_contact_nonce')
        ->not->toHaveKey('cs_contact_action')
        ->not->toHaveKey('cs_website_url');

    // 8. Editing Lead Profile preserves all stored UTM/ValueTrack/click-ID attribution keys in intake
    $this->patch("http://app.atelier.test/leads/{$widgetLead->public_id}/profile", [
        'name' => 'Devika Menon',
        'phone' => '+919822334477',
        'email' => 'devika.m@example.test',
        'revision' => (int) $widgetLead->revision,
        'intake' => [
            'city' => 'Mumbai',
            'budget' => '1800000',
            'service' => 'Turnkey Home',
        ],
    ])->assertRedirect();

    $afterProfileEdit = DB::table('leads')->where('id', $widgetLead->id)->firstOrFail();
    $afterIntake = json_decode((string) $afterProfileEdit->intake, true);
    expect($afterIntake['city'])->toBe('Mumbai')
        ->and($afterIntake['budget'])->toBe('1800000')
        ->and($afterIntake['gclid'])->toBe('Cj0KCQiAionZBhDdARIs_WIDGET_GCLID')
        ->and($afterIntake['gbraid'])->toBe('0AAAAADLm0dkSvTh0k6y0o8Zd6278G0ROr')
        ->and($afterIntake['gad_campaignid'])->toBe('19568477235')
        ->and($afterIntake['adgroupname'])->toBe('generic')
        ->and($afterIntake['source_platform'])->toBe('WIDGET');

    // 9. Setup Lab renders intact formsHostUrl (no rtrim '.tes' corruption)
    $this->get('http://app.atelier.test/integrations/setup-lab')
        ->assertOk()
        ->assertSee('http://forms.atelier.test/webhooks/lead-intake/website/')
        ->assertDontSee('http://forms.atelier.tes/');

    // 10. Hero quick-status on Lead Detail redirects back to Lead Detail (not /leads), and archived lead resubmission unarchives cleanly
    $contactedStatus = DB::table('lead_statuses')
        ->where('tenant_id', $company['tenant']->id)
        ->where('stage', '<>', 'new')
        ->orderBy('position')
        ->value('public_id');

    $this->patch("http://app.atelier.test/leads/{$widgetLead->public_id}/quick-status", [
        'status' => $contactedStatus,
    ])->assertRedirect("http://app.atelier.test/leads/{$afterProfileEdit->url_reference}");

    // Archive lead, then receive repeat submission -> unarchives single lead with submission_count = 2
    $this->patch("http://app.atelier.test/leads/{$afterProfileEdit->url_reference}/archive")->assertRedirect();
    expect(DB::table('leads')->where('id', $widgetLead->id)->value('archived_at'))->not->toBeNull();

    $longPathUrl = 'https://campaigns.example.test/'.str_repeat('google-search-interior-campaign-segment/', 5).'enquiry';
    $this->withHeaders(['Origin' => 'https://campaigns.example.test'])
        ->postJson("http://forms.atelier.test/lead-capture/{$siteConn->site_key}", [
            'request_key' => str_repeat('evt-long-key-', 16),
            'page_url' => $longPathUrl,
            'fields' => [
                'full_name' => 'Devika Menon',
                'phone' => '+919822334477',
                'email' => 'devika.m@example.test',
            ],
        ])->assertOk()->assertJsonPath('status', 'processed');

    $unarchivedLead = DB::table('leads')->where('id', $widgetLead->id)->firstOrFail();
    expect($unarchivedLead->archived_at)->toBeNull()
        ->and((int) $unarchivedLead->submission_count)->toBe(2);
});

test('supports Meta Save & check auto-fetch, permissions health, archived Instant Forms, custom question & campaign metadata capture, Page/Ad-Account delete, focused Setup Lab, and conversion retries', function () {
    $company = $this->integrationFixture();
    $this->withCredentials();
    $this->signIntoPanel($company['user']);

    // Focused Setup Lab renders requested connector cleanly
    $this->get('http://app.atelier.test/integrations/setup-lab?connector=metaLead')
        ->assertOk()
        ->assertSee('Meta Lead Ads Setup Guide')
        ->assertSee('Meta Lead Ads — Laravel 13 Architecture');

    // 1. Initialize Meta Lead Ads & verify missing App Secret warning appears before App Secret is saved
    $this->get('http://app.atelier.test/integrations/meta_ads')
        ->assertOk()
        ->assertSee('App ID and App Secret are not needed for new leads: the automatic fetch brings them in without them.')
        ->assertDontSee('&amp;');

    $metaConn = DB::table('integration_connections')
        ->where('tenant_id', $company['tenant']->id)
        ->where('provider', 'meta_ads')
        ->firstOrFail();

    Http::fake([
        'https://graph.facebook.com/v25.0/me?*' => Http::response(['id' => '7001', 'name' => 'Conversions API System User'], 200),
        'https://graph.facebook.com/v25.0/debug_token*' => Http::response(['data' => []]),
        'https://graph.facebook.com/v25.0/me/permissions*' => Http::response([
            'data' => [
                ['permission' => 'leads_retrieval', 'status' => 'granted'],
                ['permission' => 'pages_show_list', 'status' => 'granted'],
                ['permission' => 'pages_read_engagement', 'status' => 'granted'],
                ['permission' => 'pages_manage_metadata', 'status' => 'granted'],
                ['permission' => 'ads_read', 'status' => 'granted'],
            ],
        ], 200),
        'https://graph.facebook.com/v25.0/me/accounts*' => Http::response([
            'data' => [[
                'id' => '555000111',
                'name' => 'Atelier Luxury Interiors Page',
                'access_token' => 'EAAB_PAGE_TOKEN_555',
                'is_webhooks_subscribed' => false,
            ]],
        ], 200),
        'https://graph.facebook.com/v25.0/555000111/leadgen_forms*' => Http::response([
            'data' => [
                [
                    'id' => '666000111',
                    'name' => 'Villa Turnkey Form',
                    'status' => 'ACTIVE',
                    'leads_count' => 14,
                    'questions' => [
                        ['key' => 'full_name', 'label' => 'Full Name'],
                        ['key' => 'phone_number', 'label' => 'Phone Number'],
                        ['key' => 'email', 'label' => 'Email'],
                        ['key' => 'preferred_bhk', 'label' => 'Preferred Configuration'],
                    ],
                ],
                [
                    'id' => '666000222',
                    'name' => 'Archived Monsoon Offer Form',
                    'status' => 'ARCHIVED',
                    'leads_count' => 3,
                ],
            ],
        ], 200),
        'https://graph.facebook.com/v25.0/me/adaccounts*' => Http::response([
            'data' => [
                ['id' => 'act_777000111', 'account_id' => '777000111', 'name' => 'Atelier Meta Ads', 'account_status' => 1],
                ['id' => 'act_777000222', 'account_id' => '777000222', 'name' => 'Secondary Ads Account', 'account_status' => 1],
            ],
        ], 200),
        'https://graph.facebook.com/v25.0/555000111/subscribed_apps*' => Http::response(['success' => true], 200),
        'https://graph.facebook.com/v25.0/666000111/leads*' => Http::response([
            'data' => [[
                'id' => '999000111223',
                'created_time' => now()->subMinutes(2)->toIso8601String(),
                'form_id' => '666000111',
                'field_data' => [
                    ['name' => 'full_name', 'values' => ['Recent Meta Enquiry']],
                    ['name' => 'phone_number', 'values' => ['+919810112234']],
                ],
            ], [
                'id' => '999000111222',
                'created_time' => now()->subDays(2)->toIso8601String(),
                'form_id' => '666000111',
                'ad_id' => '881122',
                'ad_name' => 'Villa Carousel Ad 01',
                'adset_id' => '771122',
                'adset_name' => 'Gurugram HNI Lookalike',
                'campaign_id' => 'CAMP_BACKFILL_01',
                'campaign_name' => 'Turnkey Luxury Villas Q4',
                'platform' => 'ig',
                'field_data' => [
                    ['name' => 'full_name', 'values' => ['Kabir Oberoi']],
                    ['name' => 'phone_number', 'values' => ['+919810112233']],
                    ['name' => 'email', 'values' => ['kabir.oberoi@example.test']],
                    ['name' => 'preferred_bhk', 'values' => ['4BHK Villa', 'Penthouse']],
                ],
            ]],
        ], 200),
        'https://graph.facebook.com/v25.0/100000000000999/events' => Http::response(['events_received' => 1, 'fbtrace_id' => 'RETRY_OK_1'], 200),
    ]);

    // Save & check in ONE step auto-fetches Pages, Instant Forms (active + archived + questions), permissions, and Ad Accounts!
    $this->post('http://app.atelier.test/integrations/meta_ads/save', [
        'connection_id' => $metaConn->public_id,
        'save_mode' => 'access_token',
        'access_token' => 'EAAB_SYS_TOKEN_PARITY',
    ])->assertRedirect();

    // Save App ID + App Secret + Verify Token via "Meta app and webhook" card
    $this->post('http://app.atelier.test/integrations/meta_ads/save', [
        'connection_id' => $metaConn->public_id,
        'save_mode' => 'app_webhook',
        'app_id' => '3000000000001',
        'app_secret' => 'meta_app_secret_parity',
        'verify_token' => 'meta_verify_parity',
    ])->assertRedirect();

    // Subscribe Page & pause 2nd archived form
    $this->post("http://app.atelier.test/integrations/meta_ads/{$metaConn->public_id}/pages/555000111/subscribe")->assertRedirect();
    $this->post("http://app.atelier.test/integrations/meta_ads/{$metaConn->public_id}/pages/555000111/forms/toggle", [
        'form_id' => '666000222',
        'capture' => '0',
    ])->assertRedirect();

    $recent = Queue::connection('database')->pop('integrations');
    expect($recent)->not->toBeNull();
    $recent->fire();
    expect(DB::table('leads')->where('tenant_id', $company['tenant']->id)->where('name', 'Recent Meta Enquiry')->count())->toBe(1);
    Http::assertSent(fn ($req) => str_contains($req->url(), '/666000111/leads')
        && json_decode($req['filtering'], true)[0]['value'] >= now()->subDay()->subMinute()->timestamp);
    expect(DB::table('leads')->where('tenant_id', $company['tenant']->id)->where('name', 'Kabir Oberoi')->count())->toBe(0);

    // Render Meta Lead Ads screen and verify Udified health, live page, archived form badge, and ad accounts
    $this->get('http://app.atelier.test/integrations/meta_ads')
        ->assertOk()
        ->assertSee('Works, owned by Conversions API System User')
        ->assertSee('All granted')
        ->assertSee('1 of 1 page subscribed.')
        ->assertSee('Fetch last 30 days')
        ->assertSee('data-meta-live')
        ->assertSee('Atelier Luxury Interiors Page')
        ->assertSee('Villa Turnkey Form')
        ->assertSee('Archived Monsoon Offer Form')
        ->assertSee('archived in Meta')
        ->assertSee('Atelier Meta Ads')
        ->assertSee('Object: Page. Sends every new lead.');

    // Paused form_id 666000222 is ignored on live Meta webhook even when signed for Page 555000111
    $pausedWebhookBody = json_encode([
        'object' => 'page',
        'entry' => [[
            'id' => '555000111',
            'changes' => [[
                'field' => 'leadgen',
                'value' => ['leadgen_id' => '999000999888', 'page_id' => '555000111', 'form_id' => '666000222'],
            ]],
        ]],
    ], JSON_THROW_ON_ERROR);
    $pausedSig = 'sha256='.hash_hmac('sha256', $pausedWebhookBody, 'meta_app_secret_parity');
    $this->call('POST', "http://forms.atelier.test/webhooks/lead-intake/meta/{$metaConn->public_id}", [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => $pausedSig,
    ], $pausedWebhookBody)->assertOk()->assertJsonPath('ignored', 1);

    // 30-day backfill imports active form 666000111 leads idempotently with ALL custom questions + campaign/adset/ad names
    $url = "http://app.atelier.test/integrations/meta_ads/{$metaConn->public_id}/pages/555000111/backfill";
    $this->postJson($url)->assertAccepted();
    $this->postJson($url)->assertAccepted();
    $manual = Queue::connection('database')->pop('integrations');
    expect($manual)->not->toBeNull();
    $manual->fire();
    expect(Queue::connection('database')->pop('integrations'))->toBeNull();
    $this->post($url)->assertRedirect();
    Queue::connection('database')->pop('integrations')->fire();
    expect(DB::table('leads')->where('tenant_id', $company['tenant']->id)->where('name', 'Kabir Oberoi')->count())->toBe(1);
    $this->getJson('http://app.atelier.test/integrations/meta_ads', ['X-Meta-Ping' => '1'])
        ->assertOk()->assertJsonPath('pages.555000111.done', true)->assertJsonPath('pages.555000111.failed', 0);

    expect(DB::table('leads')->where('tenant_id', $company['tenant']->id)->where('name', 'Recent Meta Enquiry')->count())->toBe(1);
    $kabirLead = DB::table('leads')->where('tenant_id', $company['tenant']->id)->where('name', 'Kabir Oberoi')->firstOrFail();
    $kabirIntake = json_decode((string) $kabirLead->intake, true);
    expect($kabirLead->source)->toBe('instagram')
        ->and($kabirLead->campaign_id)->toBe('CAMP_BACKFILL_01')
        ->and($kabirIntake['form_name'])->toBe('Villa Turnkey Form')
        ->and($kabirIntake['page_name'])->toBe('Atelier Luxury Interiors Page')
        ->and($kabirIntake['campaign_name'])->toBe('Turnkey Luxury Villas Q4')
        ->and($kabirIntake['ad_set_name'])->toBe('Gurugram HNI Lookalike')
        ->and($kabirIntake['ad_name'])->toBe('Villa Carousel Ad 01')
        ->and((string) $kabirLead->requirements)->toContain('4BHK Villa, Penthouse');

    // Delete secondary ad account & manually added page cleanly
    $this->delete("http://app.atelier.test/integrations/meta_ads/{$metaConn->public_id}/ad-accounts/act_777000222")->assertRedirect();
    $this->post("http://app.atelier.test/integrations/meta_ads/{$metaConn->public_id}/discover", [
        'manual_page_id' => '888000999',
        'manual_page_name' => 'Temp Test Page',
    ])->assertRedirect();
    $this->delete("http://app.atelier.test/integrations/meta_ads/{$metaConn->public_id}/pages/888000999")->assertRedirect();
    $updatedSettings = json_decode((string) DB::table('integration_connections')->where('id', $metaConn->id)->value('settings'), true);
    expect($updatedSettings['ad_accounts'])->not->toHaveKey('act_777000222')
        ->and($updatedSettings['pages'])->not->toHaveKey('888000999');

    // 2. Multi-account Google Ads Lead Forms
    $this->get('http://app.atelier.test/integrations/google_ads')->assertOk();
    $this->post('http://app.atelier.test/integrations/google_ads/accounts', [
        'name' => 'Google Search · Luxury Villas',
        'customer_id' => '444-555-6666',
    ])->assertRedirect();
    expect(DB::table('integration_connections')->where('tenant_id', $company['tenant']->id)->where('provider', 'google_ads')->count())->toBe(2);

    // 3. Unified Google OAuth Save & Sign-In in one submit
    $this->get('http://app.atelier.test/integrations/google_oci')->assertOk();
    $gOciConn = DB::table('integration_connections')
        ->where('tenant_id', $company['tenant']->id)
        ->where('provider', 'google_oci')
        ->firstOrFail();

    $inlineOauthRes = $this->post("http://app.atelier.test/integrations/google_oci/{$gOciConn->public_id}/oauth/start", [
        'oauth_client_id' => 'unified-client.apps.googleusercontent.com',
        'oauth_client_secret' => 'GOCSPX-unified-secret',
    ])->assertRedirect();
    expect((string) $inlineOauthRes->headers->get('Location'))->toContain('accounts.google.com/o/oauth2/v2/auth');

    // 4. Meta Conversions API screen matches Udified copy & retries rejected conversion delivery
    $this->get('http://app.atelier.test/integrations/meta_capi')
        ->assertOk()
        ->assertSee('Strongest match for Meta lead-form leads. Sent as is.')
        ->assertSee('The test code is only used by')
        ->assertSee('What to send');

    $this->post('http://app.atelier.test/integrations/meta_capi/save', [
        'dataset_id' => '100000000000999',
        'access_token' => 'EAAB_CAPI_RETRY_TOK',
        'currency' => 'INR',
        'lead_scope' => 'all_leads',
        'report_enabled' => '1',
        'stage_mappings' => ['Qualified' => 'QualifiedLead'],
    ])->assertRedirect();

    $capiConn = DB::table('integration_connections')
        ->where('tenant_id', $company['tenant']->id)
        ->where('provider', 'meta_capi')
        ->firstOrFail();

    $rejectedPublicId = (string) Str::ulid();
    DB::table('integration_conversion_deliveries')->insert([
        'public_id' => $rejectedPublicId,
        'tenant_id' => $company['tenant']->id,
        'connection_id' => $capiConn->id,
        'lead_id' => DB::table('leads')->where('tenant_id', $company['tenant']->id)->firstOrFail()->id,
        'provider' => 'meta_capi',
        'stage_name' => 'Qualified',
        'destination_action' => 'QualifiedLead',
        'event_key' => 'retry-evt-01',
        'consent_state' => 'granted',
        'is_test' => false,
        'status' => 'rejected',
        'attempts' => 1,
        'diagnostics' => 'Temporary HTTP 500',
        'payload_preview' => json_encode(['data' => [['event_name' => 'QualifiedLead', 'event_time' => time(), 'event_id' => 'retry-evt-01', 'action_source' => 'system_generated', 'user_data' => ['lead_id' => '999000111222'], 'custom_data' => ['event_source' => 'crm', 'lead_event_source' => 'Atelier BOQ']]]], JSON_THROW_ON_ERROR),
        'occurred_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->post('http://app.atelier.test/integrations/conversions/retry', [
        'connection_id' => $capiConn->public_id,
    ])->assertRedirect();

    QueuePump::run('integrations', 30);

    $retriedRow = DB::table('integration_conversion_deliveries')->where('public_id', $rejectedPublicId)->firstOrFail();
    expect($retriedRow->status)->toBe('sent')
        ->and($retriedRow->provider_request_id)->toBe('RETRY_OK_1');
});

test('captures full Meta Ads URL with utm_id, >220-char fbclid, Meta 8 dynamic macros, numeric ID auto-fill, custom URL params, CSV export, and direct Page Access Token auto-fetch', function () {
    $company = $this->integrationFixture();
    $this->withCredentials();
    $this->signIntoPanel($company['user']);

    // 1. Direct Page Access Token pasted into Meta Lead Ads Save & check (/me/accounts returns 400 on Page node)
    $this->get('http://app.atelier.test/integrations/meta_ads')->assertOk();
    $metaConn = DB::table('integration_connections')
        ->where('tenant_id', $company['tenant']->id)
        ->where('provider', 'meta_ads')
        ->firstOrFail();

    Http::fake([
        'https://graph.facebook.com/v25.0/me?*' => Http::response(['id' => '600080559864849', 'name' => 'Udified Interior Studio Page'], 200),
        'https://graph.facebook.com/v25.0/debug_token*' => Http::response(['data' => []]),
        'https://graph.facebook.com/v25.0/me/permissions*' => Http::response(['data' => []], 200),
        'https://graph.facebook.com/v25.0/me/accounts*' => Http::response([
            'error' => ['message' => '(#100) Tried accessing nonexisting field (accounts) on node type (Page)', 'code' => 100],
        ], 400),
        'https://graph.facebook.com/v25.0/600080559864849/leadgen_forms*' => Http::response([
            'data' => [
                [
                    'id' => '27765615183107593',
                    'name' => 'Turnkey Interior Consultation Form',
                    'status' => 'ACTIVE',
                    'leads_count' => 88,
                    'questions' => [
                        ['key' => 'full_name', 'label' => 'Full Name'],
                        ['key' => 'phone_number', 'label' => 'Phone Number'],
                        ['key' => 'property_size', 'label' => 'Carpet Area (Sqft)'],
                    ],
                ],
            ],
        ], 200),
        'https://graph.facebook.com/v25.0/me/adaccounts*' => Http::response(['error' => ['code' => 100]], 400),
    ]);

    $this->post('http://app.atelier.test/integrations/meta_ads/save', [
        'connection_id' => $metaConn->public_id,
        'save_mode' => 'access_token',
        'access_token' => 'EAAB_DIRECT_PAGE_ACCESS_TOKEN',
    ])->assertRedirect();

    $reloadedMeta = DB::table('integration_connections')->where('id', $metaConn->id)->firstOrFail();
    $vaultSecrets = app(IntegrationCredentialVault::class)->decrypt($reloadedMeta->credentials_encrypted);
    $metaSettings = json_decode((string) $reloadedMeta->settings, true);

    expect($vaultSecrets['page_token_600080559864849'] ?? '')->toBe('EAAB_DIRECT_PAGE_ACCESS_TOKEN')
        ->and($metaSettings['pages']['600080559864849']['forms']['27765615183107593']['name'] ?? '')->toBe('Turnkey Interior Consultation Form');

    $this->get('http://app.atelier.test/integrations/meta_ads')
        ->assertOk()
        ->assertSee('Udified Interior Studio Page')
        ->assertSee('Turnkey Interior Consultation Form')
        ->assertSee('Carpet Area (Sqft)');

    // 2. Full Meta Ads landing URL with 240-char fbclid, utm_id, numeric utm_term/utm_content, Meta dynamic macros & custom URL params
    $this->post('http://app.atelier.test/integrations/website/sites', [
        'origin' => 'https://studio-landing.example.test',
        'name' => 'Studio Ads Landing',
    ])->assertRedirect();

    $siteConn = DB::table('integration_connections')
        ->where('tenant_id', $company['tenant']->id)
        ->where('provider', 'website')
        ->firstOrFail();

    $longFbclid = 'IwZXh0bgNhZW0BMABwZG9mBGFkaWQBqzf7OCyDVHNydGMGYXBwX2lkDzQwOTk2MjYyMzA4NTYwOQABH1Xu_10j8fshC0R5QQMlM22zrub410_nPI4RtyeL1IksoWjcFXsJgbxV64rD_aem_nQAVI59_wSiRVpUZ7HIyMA_EXTENDED_AEM_PAYLOAD_99887766554433221100998877665544332211';
    expect(strlen($longFbclid))->toBeGreaterThan(220);

    $metaLandingUrl = 'https://studio-landing.example.test/?utm_source=instagram&utm_medium=paid&fbclid='.$longFbclid.'&utm_id=120251363128150388&utm_content=120251363128240388&utm_term=120251363128200388&utm_campaign=120251363128150388&placement=Instagram_Reels&site_source_name=ig&offer_code=diwali_turnkey&audience_segment=hni_gurugram';

    $capRes = $this->withHeaders(['Origin' => 'https://studio-landing.example.test'])
        ->postJson("http://forms.atelier.test/lead-capture/{$siteConn->site_key}", [
            'request_key' => 'meta-url-full-01',
            'form_id' => 'contact-enquiry',
            'page_url' => $metaLandingUrl,
            'landing_page' => $metaLandingUrl,
            'fields' => [
                'name' => 'Raghavendra Singhania',
                'phone' => '+919811556677',
                'email' => 'raghav.s@example.test',
                'message' => '5BHK penthouse interior turnkey BOQ',
                'carpet_area_sqft' => '4800',
            ],
            'attribution' => [
                'utm_source' => 'instagram',
                'utm_medium' => 'paid',
                'fbclid' => $longFbclid,
                'utm_id' => '120251363128150388',
                'utm_content' => '120251363128240388',
                'utm_term' => '120251363128200388',
                'utm_campaign' => '120251363128150388',
                'placement' => 'Instagram_Reels',
                'site_source_name' => 'ig',
            ],
            'ad_data_consent' => 'granted',
        ])->assertOk()->assertJsonPath('status', 'processed');

    $lead = DB::table('leads')
        ->where('tenant_id', $company['tenant']->id)
        ->where('id', DB::table('integration_webhook_receipts')->where('tenant_id', $company['tenant']->id)->orderByDesc('id')->value('lead_id'))
        ->firstOrFail();
    $intake = json_decode((string) $lead->intake, true);
    $customUrlMap = json_decode((string) ($intake['custom_url_params'] ?? '{}'), true);

    expect($lead->source)->toBe('instagram')
        ->and($lead->campaign_id)->toBe('120251363128150388')
        ->and($lead->ad_set_id)->toBe('120251363128200388')
        ->and($lead->ad_id)->toBe('120251363128240388')
        ->and($intake['utm_id'])->toBe('120251363128150388')
        ->and($intake['fbclid'])->toBe($longFbclid)
        ->and((string) $intake['fbc'])->toContain($longFbclid)
        ->and($intake['placement'])->toBe('Instagram_Reels')
        ->and($intake['site_source_name'])->toBe('ig')
        ->and($customUrlMap['offer_code'] ?? null)->toBe('diwali_turnkey')
        ->and($customUrlMap['audience_segment'] ?? null)->toBe('hni_gurugram');

    // Lead Detail renders UTM ID, long fbclid, placement, and custom URL parameters
    $this->resumeWorkspaceRequests();
    $this->followingRedirects()->get("http://app.atelier.test/leads/{$lead->public_id}")
        ->assertOk()
        ->assertSee('120251363128150388')
        ->assertSee('120251363128200388')
        ->assertSee('120251363128240388')
        ->assertSee('Instagram_Reels')
        ->assertSee('diwali_turnkey')
        ->assertSee('hni_gurugram');

    // Marketing CSV export includes Campaign/AdSet/Ad IDs, UTM ID, long fbclid, custom URL params & custom form answers
    $csvContent = $this->get('http://app.atelier.test/leads/export.csv')
        ->assertOk()
        ->streamedContent();

    expect($csvContent)
        ->toContain('120251363128150388')
        ->toContain('120251363128200388')
        ->toContain('120251363128240388')
        ->toContain($longFbclid)
        ->toContain('diwali_turnkey')
        ->toContain('4800');
});
