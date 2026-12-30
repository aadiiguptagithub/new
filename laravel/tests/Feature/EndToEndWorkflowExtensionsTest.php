<?php

use App\Domain\Boq\QuotationPdf;
use App\Domain\Identity\Permission;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Support\BoqWorkspaceFixture;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

test('site visits support multi-file PDF and photo uploads with WebP auto-conversion and tenant isolation', function () {
    $tenantA = $this->entitlementFixture();
    DB::table('plan_versions')->where('id', $tenantA['plan']->published_version_id)->update(['storage_limit_bytes' => 10_485_760]);
    $tenantB = $this->entitlementFixture();
    $this->withCredentials();
    $this->signIntoPanel($tenantA['user']);

    $leadId = $this->postJson('http://app.atelier.test/api/v1/leads', [
        'name' => 'Visit Media Lead',
        'phone' => '+919876500111',
        'source' => 'manual',
        'request_key' => (string) Str::uuid(),
    ])->assertCreated()->json('data.id');

    $memberPublicId = DB::table('memberships')->where('tenant_id', $tenantA['tenant']->id)->value('public_id');
    $visitId = $this->postJson("http://app.atelier.test/api/v1/leads/{$leadId}/tasks", [
        'kind' => 'site_visit',
        'starts_at' => now('Asia/Kolkata')->addDay()->format('Y-m-d\TH:i'),
        'assignee' => $memberPublicId,
        'location' => 'Gomti Nagar, Lucknow',
        'request_key' => (string) Str::uuid(),
    ])->assertCreated()->json('data.id');

    // Create a valid tiny PNG image using GD
    $img = imagecreatetruecolor(16, 16);
    $orange = imagecolorallocate($img, 224, 92, 26);
    imagefill($img, 0, 0, $orange);
    ob_start();
    imagepng($img);
    $pngBytes = (string) ob_get_clean();
    imagedestroy($img);

    $pngFile = UploadedFile::fake()->createWithContent('living-room.png', $pngBytes);
    $pdfFile = UploadedFile::fake()->createWithContent('floorplan.pdf', "%PDF-1.4\n1 0 obj <<>> endobj\ntrailer <<>>\n%%EOF");

    $upload = $this->postJson("http://app.atelier.test/site-visits/{$leadId}/{$visitId}/attachments", [
        'files' => [$pngFile, $pdfFile],
    ])->assertCreated()->json('attachments');

    expect($upload)->toHaveCount(2);
    expect($upload[0]['kind'])->toBe('photo');
    expect($upload[0]['mime_type'])->toBe('image/webp');
    expect($upload[0]['name'])->toEndWith('.webp');
    expect($upload[1]['kind'])->toBe('pdf');
    expect($upload[1]['mime_type'])->toBe('application/pdf');

    $photoId = $upload[0]['id'];
    $pdfId = $upload[1]['id'];

    // Inline WebP serves valid RIFF...WEBP bytes
    $photoResp = $this->get("http://app.atelier.test/site-visits/{$leadId}/{$visitId}/attachments/{$photoId}?inline=1")
        ->assertOk()
        ->assertHeader('Content-Type', 'image/webp');
    $servedBytes = file_get_contents($photoResp->baseResponse->getFile()->getPathname());
    expect(substr((string) $servedBytes, 0, 4))->toBe('RIFF');
    expect(substr((string) $servedBytes, 8, 4))->toBe('WEBP');

    // Site visits page displays uploaded file count and filenames
    $this->get('http://app.atelier.test/site-visits')
        ->assertOk()
        ->assertSee('2 files')
        ->assertSee('living-room.webp')
        ->assertSee('floorplan.pdf');

    // Cross-tenant isolation: tenantB gets 404
    $this->signIntoPanel($tenantB['user']);
    $this->get("http://app.atelier.test/site-visits/{$leadId}/{$visitId}/attachments/{$photoId}")->assertNotFound();
    $this->deleteJson("http://app.atelier.test/site-visits/{$leadId}/{$visitId}/attachments/{$photoId}")->assertNotFound();

    // Owner deletes attachment cleanly
    $this->signIntoPanel($tenantA['user']);
    $this->deleteJson("http://app.atelier.test/site-visits/{$leadId}/{$visitId}/attachments/{$pdfId}")->assertOk();
    $this->get("http://app.atelier.test/site-visits/{$leadId}/{$visitId}/attachments/{$pdfId}")->assertNotFound();
});

test('quotation direct web link tracks client open count and revokes cleanly', function () {
    $fixture = $this->entitlementFixture();
    $state = BoqWorkspaceFixture::make($fixture);
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);

    $scopeId = $state['scope']['document'];
    $snap = $this->postJson("http://app.atelier.test/api/v1/boqs/{$scopeId}/snapshot", [
        'revision' => 4, 'reason' => 'Initial quote', 'request_key' => (string) Str::uuid(),
    ])->assertOk()->json();

    $quote = $this->postJson('http://app.atelier.test/api/v1/quotations', [
        'version' => $snap['version'], 'request_key' => (string) Str::uuid(),
    ])->assertCreated()->json();

    $quoteId = $quote['quotation'];

    // Switch quotation A4 design template to executive
    $updated = $this->patchJson("http://app.atelier.test/api/v1/quotations/{$quoteId}/template", [
        'template' => 'executive',
    ])->assertOk()->assertJsonPath('template', 'executive');

    $this->postJson("http://app.atelier.test/api/v1/quotations/{$quoteId}/delivery/link", [
        'revision' => 1, 'request_key' => (string) Str::uuid(),
    ])->assertConflict();

    // Generate direct web link without SMTP
    $linkRes = $this->postJson("http://app.atelier.test/api/v1/quotations/{$quoteId}/delivery/link", [
        'revision' => $updated->json('revision'),
        'request_key' => (string) Str::uuid(),
    ])->assertCreated()->json();

    expect($linkRes['url'])->toContain('http://forms.atelier.test/quotation/');
    $parts = parse_url($linkRes['url']);
    $shareId = basename($parts['path']);
    $token = $parts['fragment'];

    // Client opens the public quotation web link twice and sees the chosen executive A4 design
    $this->post("http://forms.atelier.test/quotation/{$shareId}/document", [], [
        'Authorization' => 'Bearer '.$token,
    ])->assertOk()
        ->assertHeader('X-Pdf-Available', app(QuotationPdf::class)->hasRenderer() ? '1' : '0')
        ->assertSee('data-quote-template="executive"', false);

    $this->post("http://forms.atelier.test/quotation/{$shareId}/document", [], [
        'Authorization' => 'Bearer '.$token,
    ])->assertOk();

    // Workspace Quotation API & UI display open_count = 2
    $this->getJson("http://app.atelier.test/api/v1/quotations/{$quoteId}")
        ->assertOk()
        ->assertJsonPath('open_count', 2)
        ->assertJsonPath('quotation.status', 'sent');

    $this->get("http://app.atelier.test/quotations/{$quoteId}")
        ->assertOk()
        ->assertSee('2 opens')
        ->assertSee($linkRes['url'], false);

    $this->get('http://app.atelier.test/quotations')
        ->assertOk()
        ->assertSee('2 opens');

    // Revoking link stops further client opens
    $this->postJson("http://app.atelier.test/api/v1/quotations/{$quoteId}/documents/{$linkRes['delivery']}/revoke")
        ->assertOk();

    $this->post("http://forms.atelier.test/quotation/{$shareId}/document", [], [
        'Authorization' => 'Bearer '.$token,
    ])->assertNotFound();
});

test('client admin team roles, custom permissions, lead co-worker assignment, and todays work call drawer work end-to-end', function () {
    $fixture = $this->entitlementFixture();
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);

    // 1. Create custom role with Leads + BOQ only (NO team.manage, NO quotation.finalize)
    $roleRes = $this->postJson('http://app.atelier.test/team/roles', [
        'name' => 'Site Coordinator',
        'description' => 'Handles leads, visits, and BOQ drafts',
        'permissions' => [Permission::EditLeads->value, Permission::EditBoq->value],
    ])->assertCreated()->json('role');

    expect($roleRes['name'])->toBe('Site Coordinator');

    // 2. Add a new co-worker with that custom role (gets one-time setup link, no default password)
    $memberRes = $this->postJson('http://app.atelier.test/team/members', [
        'name' => 'Rohan Verma',
        'email' => 'rohan.verma@example.test',
        'role_choice' => 'custom:'.$roleRes['public_id'],
    ])->assertCreated()->json();

    expect($memberRes['created_user'])->toBeTrue();
    expect($memberRes['setup_url'])->toBeNull();

    // Cannot delete an in-use custom role
    $this->deleteJson("http://app.atelier.test/team/roles/{$roleRes['public_id']}")->assertConflict();

    // Cannot suspend the last active owner
    $ownerMemberId = DB::table('memberships')->where('tenant_id', $fixture['tenant']->id)->where('role', 'owner')->value('public_id');
    $this->patchJson("http://app.atelier.test/team/members/{$ownerMemberId}", [
        'role_choice' => 'sales',
        'status' => 'active',
    ])->assertConflict();

    // 3. Create lead and assign to Co-worker Rohan Verma
    $leadId = $this->postJson('http://app.atelier.test/api/v1/leads', [
        'name' => 'Assigned Luxury Flat',
        'phone' => '+919876500333',
        'source' => 'manual',
        'assignee' => $memberRes['membership_public_id'],
        'request_key' => (string) Str::uuid(),
    ])->assertCreated()->json('data.id');

    $this->get('http://app.atelier.test/leads')
        ->assertOk()
        ->assertSee('Co-worker')
        ->assertSee('Rohan Verma');

    // Filter leads by assigned co-worker
    $this->get('http://app.atelier.test/leads?assignee='.$memberRes['membership_public_id'])
        ->assertOk()
        ->assertSee('Assigned Luxury Flat');

    // Reassign lead to Self (Owner)
    $this->patchJson("http://app.atelier.test/api/v1/leads/{$leadId}/assign", [
        'assignee' => $ownerMemberId,
    ])->assertOk()->assertJsonPath('data.assignee', $ownerMemberId);

    // 4. Schedule follow-up and confirm Today's Work renders Call button wired to log-call-drawer
    $this->postJson("http://app.atelier.test/api/v1/leads/{$leadId}/tasks", [
        'kind' => 'follow_up',
        'starts_at' => now()->toDateString().'T09:00',
        'assignee' => $ownerMemberId,
        'request_key' => (string) Str::uuid(),
    ])->assertCreated();

    $this->get('http://app.atelier.test/work?due=all')
        ->assertOk()
        ->assertSee('data-dialog-open="log-call-drawer"', false)
        ->assertSee('data-dial-phone="+919876500333"', false);

    // Restore the assignment before testing a role without view-all permission.
    $this->patchJson("http://app.atelier.test/api/v1/leads/{$leadId}/assign", [
        'assignee' => $memberRes['membership_public_id'],
    ])->assertOk()->assertJsonPath('data.assignee', $memberRes['membership_public_id']);

    // 5. Sign out owner, set co-worker password, sign in as custom-role co-worker and verify RBAC enforcement
    $this->post('http://app.atelier.test/logout')->assertRedirect();
    $coworker = User::query()->where('email', 'rohan.verma@example.test')->firstOrFail();
    expect($coworker->email_verified_at)->toBeNull();
    $coworker->forceFill(['password' => Hash::make('acceptance-test-passphrase'), 'email_verified_at' => now()])->save();
    $this->signIntoPanel($coworker);

    $this->get('http://app.atelier.test/leads')->assertOk()->assertSee('Assigned Luxury Flat');
    $this->get('http://app.atelier.test/boqs')->assertOk();
    $this->get('http://app.atelier.test/team')->assertForbidden();
    $this->get(route('workspace.settings.edit'))->assertForbidden();
});

test('friendly SEO-style slug URLs and nested inner routes resolve cleanly alongside legacy ULIDs', function () {
    $fixture = $this->entitlementFixture();
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);

    $leadId = $this->postJson('http://app.atelier.test/api/v1/leads', [
        'name' => 'Kavita Rao Penthouse',
        'phone' => '+919811223344',
        'email' => 'kavita.penthouse@example.test',
        'source' => 'manual',
        'request_key' => (string) Str::uuid(),
    ])->assertCreated()->json('data.id');

    $leadRef = DB::table('leads')->where('public_id', $leadId)->value('url_reference');
    expect($leadRef)->toBe('kavita-rao-penthouse');

    // Friendly nested lead tabs + legacy enquiry-short12 & raw ULID canonical redirects
    $legacyEnquiryRef = 'enquiry-'.substr(strtolower($leadId), -12);
    $this->get("http://app.atelier.test/leads/{$leadId}")->assertRedirect("http://app.atelier.test/leads/{$leadRef}");
    $this->get("http://app.atelier.test/leads/{$legacyEnquiryRef}")->assertRedirect("http://app.atelier.test/leads/{$leadRef}");
    $this->get("http://app.atelier.test/leads/{$leadRef}")->assertOk()->assertSee('Kavita Rao Penthouse');
    $this->get("http://app.atelier.test/leads/{$leadRef}/conversations")->assertOk();
    $this->get("http://app.atelier.test/leads/{$leadRef}/requirements")->assertOk();
    $this->get("http://app.atelier.test/leads/{$leadRef}/commercial")->assertOk();

    // Friendly top-level workspace sections
    $this->get('http://app.atelier.test/todays-work')->assertOk();
    $this->get('http://app.atelier.test/call-questionnaires')->assertOk();
    $this->get('http://app.atelier.test/lead-forms/popup-designer')->assertOk();
    $this->get('http://app.atelier.test/catalogue/categories')->assertOk();
    $this->get('http://app.atelier.test/rate-catalogue')->assertOk();
    $this->get('http://app.atelier.test/reports/cost-margins')->assertOk();
    $this->get('http://app.atelier.test/support-tickets')->assertOk();
    $this->get('http://app.atelier.test/settings/team-and-roles')->assertOk();
    $this->get('http://app.atelier.test/settings/company-profile')->assertOk();
    $this->get('http://app.atelier.test/account/workspaces')->assertOk();
    // The workspace has no Account Security page.
    $this->get('http://app.atelier.test/account/security')->assertNotFound();

    // Public storefront friendly aliases
    $this->get('http://www.atelier.test/pricing')->assertOk();
    $this->get('http://www.atelier.test/get-started')->assertRedirect('http://app.atelier.test/register');

    // Ensure all routes serialize cleanly for route:cache
    foreach (app('router')->getRoutes() as $route) {
        if (! str_starts_with($route->uri(), 'storage/')) {
            (clone $route)->prepareForSerialization();
        }
    }
});

test('performance optimizations throttle GET session writes, lazy-load drawers, and isolate dual-table pagination', function () {
    $fixture = $this->entitlementFixture();
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);

    // 1. Back-to-back GET and X-Panel-Prefetch requests skip redundant UPDATE sessions
    $this->get('http://app.atelier.test/leads')->assertOk();
    DB::flushQueryLog();
    DB::enableQueryLog();
    $this->withHeaders(['X-Panel-Prefetch' => '1'])->get('http://app.atelier.test/quotations')->assertOk();
    $sessionUpdates = array_filter(
        DB::getQueryLog(),
        fn (array $q) => str_starts_with(strtolower(trim($q['query'])), 'update') && str_contains($q['query'], 'sessions')
    );
    DB::disableQueryLog();
    DB::flushQueryLog();
    expect($sessionUpdates)->toHaveCount(0);

    // 2. Lazy drawer endpoints for lead forms & site visits render escaped fragments cleanly
    $formId = $this->postJson('http://app.atelier.test/lead-forms', [
        'kind' => 'lead',
        'title' => 'Lazy Drawer Form',
        'definition' => 'Room | text | required',
        'theme' => 'orange',
        'revision' => 0,
    ])->assertOk()->json('data.id');

    $this->get("http://app.atelier.test/lead-forms/{$formId}/drawer")
        ->assertOk()
        ->assertSee('Lazy Drawer Form')
        ->assertSee('Save changes');

    // 3. Dual-table pagination uses separate page query params and unified per_page selector
    for ($i = 1; $i <= 12; $i++) {
        $this->postJson('http://app.atelier.test/api/v1/leads', [
            'name' => "Paginated Lead {$i}",
            'phone' => sprintf('+919800000%03d', $i),
            'source' => 'manual',
            'request_key' => (string) Str::uuid(),
        ])->assertCreated();
    }

    $this->get('http://app.atelier.test/leads?per_page=10&source=manual')
        ->assertOk()
        ->assertSee('data-per-page-select', false)
        ->assertSee('per_page=10')
        ->assertSee('source=manual');

    $this->get('http://app.atelier.test/catalogue/categories?categories_page=2&subcategories_page=3')
        ->assertOk()
        ->assertViewHas('categories', fn ($page) => $page->currentPage() === 2 && str_contains($page->url(1), 'categories_page=1'))
        ->assertViewHas('subcategories', fn ($page) => $page->currentPage() === 3 && str_contains($page->url(1), 'subcategories_page=1'));

    $this->get('http://app.atelier.test/rate-catalogue?status=active')
        ->assertOk()
        ->assertSee('Configured units')
        ->assertSee('<option value="active" selected>Active</option>', false);

    // 4. X-Panel-Fragment skips full shell / sidebar and uses SVG symbol references
    $fragment = $this->withHeaders(['X-Panel-Fragment' => '1'])->get('http://app.atelier.test/leads');
    $fragment->assertOk()
        ->assertHeader('Vary', 'X-Panel-Fragment')
        ->assertSee('data-panel-body', false)
        ->assertSee('<use href="#i-', false)
        ->assertDontSee('<aside class="sidebar">', false);
});
