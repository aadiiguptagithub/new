<?php

use App\Domain\Boq\BoqCatalogueService;
use App\Domain\Boq\Models\BoqCatalogueItem;
use App\Domain\Boq\Models\BoqCategory;
use App\Domain\Crm\LeadDirectory;
use App\Domain\Entitlements\PlanConflict;
use App\Domain\Identity\Models\PlatformUser;
use App\Domain\Identity\Panel;
use App\Domain\Platform\Actions\DatabaseBackups;
use App\Domain\Support\SupportTickets;
use App\Domain\Tenancy\TenantContext;
use App\Infrastructure\Billing\RazorpayAccount;
use App\Support\PerPage;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

test('F-06 PerPage caps per_page=all at 100 and H-07 DatabaseBackups accepts Hostinger prefixed restore DB names', function () {
    $req = Request::create('http://app.atelier.test/leads?per_page=all', 'GET');
    expect(PerPage::ALL_LIMIT)->toBe(100)
        ->and(PerPage::resolve(25, $req))->toBe(100);

    config([
        'backup.key' => base64_encode(random_bytes(32)),
        'backup.restore_database' => 'u916428417_atelier_restore_verify',
        'backup.restore_username' => 'u916428417_restore',
        'backup.restore_password' => 'restore-only-secret-123',
    ]);
    expect(app(DatabaseBackups::class)->canRestore())->toBeTrue();
});

test('S-13 backup download returns 404 on non-ULID archive token instead of 500, and S-16 audit action filter accepts underscores', function () {
    $this->withCredentials();
    $owner = PlatformUser::factory()->create(['role' => 'owner']);
    $this->signIntoPanel($owner, 'test-only-long-passphrase');

    // S-13: Non-ULID archive token must 404 at route boundary, never 500
    $this->post('http://admin.atelier.test/settings/backup/not-a-valid-ulid/download', [
        'password' => 'test-only-long-passphrase',
    ])->assertNotFound();

    // S-16: Audit log filter with underscore (e.g. platform.work_task) succeeds
    $this->get('http://admin.atelier.test/audit?action=platform.work_task')
        ->assertOk();
});

test('F-11 captureScript returns cacheable header and heartbeat throttles DB writes to 5 minutes', function () {
    $fixture = $this->entitlementFixture(true);
    $siteKey = 'ssk_'.Str::lower(Str::random(20));

    $connId = DB::table('integration_connections')->insertGetId([
        'public_id' => (string) Str::ulid(),
        'tenant_id' => $fixture['tenant']->id,
        'provider' => 'website',
        'name' => 'Cache Test Site',
        'status' => 'connected',
        'site_key' => $siteKey,
        'external_account_id' => 'https://cache-test.example.test',
        'settings' => json_encode(['capture_forms' => true], JSON_THROW_ON_ERROR),
        'credentials_encrypted' => Crypt::encryptString(json_encode(['webhook_secret' => 'sec_123'], JSON_THROW_ON_ERROR)),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $jsRes = $this->get("http://forms.atelier.test/capture/{$siteKey}/forms.js")->assertOk();
    expect((string) $jsRes->headers->get('Cache-Control'))->toContain('max-age=300');

    Cache::store('database')->forget('atelier:'.config('app.env').':site-hb:'.$connId);
    $this->withHeaders(['Origin' => 'https://cache-test.example.test'])
        ->postJson("http://forms.atelier.test/lead-capture/{$siteKey}", [
            'type' => 'heartbeat',
            'path' => '/first-page',
        ])->assertOk();
    expect(DB::table('integration_connections')->where('id', $connId)->value('script_last_seen_path'))->toBe('/first-page');

    // Second heartbeat within 5 minutes succeeds 200 without rewriting DB path
    $this->withHeaders(['Origin' => 'https://cache-test.example.test'])
        ->postJson("http://forms.atelier.test/lead-capture/{$siteKey}", [
            'type' => 'heartbeat',
            'path' => '/second-page',
        ])->assertOk();
    expect(DB::table('integration_connections')->where('id', $connId)->value('script_last_seen_path'))->toBe('/first-page');
});

test('U-10 moving a subcategory syncs catalogue items category_id and deleteCategory blocks archived target', function () {
    $fixture = $this->entitlementFixture(true);
    app(TenantContext::class)->set($fixture['tenant']->id);
    try {
        $catalogue = app(BoqCatalogueService::class);
        $catA = $catalogue->createCategory(['name' => 'Cat Alpha']);
        $catB = $catalogue->createCategory(['name' => 'Cat Beta']);
        $catArchived = $catalogue->createCategory(['name' => 'Cat Archived']);
        DB::table('boq_categories')->where('id', $catArchived->id)->update(['status' => 'archived']);

        $sub = $catalogue->createSubcategory(['category' => $catA->public_id, 'name' => 'Sub One']);
        $unit = $catalogue->createUnit(['code' => 'sqft', 'name' => 'Sqft', 'measurement_type' => 'area']);
        $item = $catalogue->createItem($fixture['user'], [
            'name' => 'Moved Item',
            'code' => 'MV-01',
            'category' => $catA->public_id,
            'subcategory' => $sub->public_id,
            'unit' => $unit->public_id,
            'material_rate' => '100',
            'labour_rate' => '20',
            'default_waste_pct' => '0',
        ]);

        // Move subcategory from Cat Alpha to Cat Beta -> item category_id must follow
        $catalogue->updateSubcategory($sub, ['category' => $catB->public_id, 'name' => 'Sub One'], 1);
        expect((int) BoqCatalogueItem::query()->whereKey($item->id)->value('category_id'))->toBe((int) $catB->id);

        // Attempting to delete Cat Beta while reassigning items to an archived category must fail validation
        $freshCatB = BoqCategory::query()->findOrFail($catB->id);
        expect(fn () => $catalogue->deleteCategory($freshCatB, $catArchived->public_id))
            ->toThrow(ValidationException::class);
    } finally {
        app(TenantContext::class)->clear();
    }
});

test('SEC-12 blocks workspace members from reopening closed support tickets and SEC-13 rejects empty Razorpay webhook secret', function () {
    $account = new RazorpayAccount('rzp_test_key', 'rzp_secret', 'acc_123', '', [], 'test');
    expect($account->canReceiveWebhooks())->toBeFalse()
        ->and($account->matchesWebhookSignature('payload', 'sig'))->toBeFalse();

    $fixture = $this->entitlementFixture(true);
    app(TenantContext::class)->set($fixture['tenant']->id);
    try {
        $tickets = app(SupportTickets::class);
        $ticketPub = $tickets->create($fixture['user']->id, (string) Str::uuid(), 'Billing Help', 'Need invoice copy');
        $ticketRow = DB::table('support_tickets')->where('public_id', $ticketPub)->firstOrFail();
        DB::table('support_tickets')->where('id', $ticketRow->id)->update(['state' => 'closed', 'revision' => 2]);

        expect(fn () => $tickets->changeState($ticketPub, 'open', 2, Panel::Workspace, $fixture['user']->id))
            ->toThrow(PlanConflict::class);
    } finally {
        app(TenantContext::class)->clear();
    }
});

test('F-07 streamed leads CSV export returns CSV with nosniff and no-store headers', function () {
    $this->withCredentials();
    $fixture = $this->entitlementFixture(true);
    $this->signIntoPanel($fixture['user']);

    app(TenantContext::class)->set($fixture['tenant']->id);
    app(LeadDirectory::class)->record(['name' => 'Streamed CSV Lead', 'phone' => '+919870001122', 'source' => 'website'], 'manual:'.Str::uuid(), $fixture['user']->id);
    app(TenantContext::class)->clear();

    $res = $this->get('http://app.atelier.test/leads?export=csv')->assertOk();
    expect($res->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and((string) $res->headers->get('Cache-Control'))->toContain('no-store')
        ->and($res->streamedContent())->toContain('Streamed CSV Lead');
});

test('H-01 and H-02 verify production webroot has no public_html.zip and hardened index.php/.htaccess', function () {
    // The newest package; a copy of the project without one has nothing to check.
    $prodWebroot = collect(glob(dirname(base_path()).'/production/*/public_html', GLOB_ONLYDIR))->sort()->last();
    if ($prodWebroot === null) {
        $this->markTestSkipped('No production package in this copy of the project.');
    }
    expect(is_file($prodWebroot.DIRECTORY_SEPARATOR.'public_html.zip'))->toBeFalse();

    $indexPhp = file_get_contents($prodWebroot.DIRECTORY_SEPARATOR.'index.php');
    expect($indexPhp)->not->toContain('laravel-boot-error.log')
        ->and($indexPhp)->not->toContain("__DIR__.'/private-app'");

    $htaccess = file_get_contents($prodWebroot.DIRECTORY_SEPARATOR.'.htaccess');
    expect($htaccess)->toContain('CacheDisable public /')
        ->and($htaccess)->toContain('VITE_HASHED_ASSET')
        ->and($htaccess)->toContain('Require all denied');
});
