<?php

use App\Domain\Boq\BoqQuotations;
use App\Domain\Boq\BoqWorkspace;
use App\Domain\Boq\Jobs\PrepareQuotation;
use App\Domain\Boq\QuotationBranding;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\BoqWorkspaceFixture;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

/** A quotation of the fixture studio, ready to preview and share. */
function logoQuote(array $fixture): array
{
    Bus::fake([PrepareQuotation::class]);
    $state = BoqWorkspaceFixture::make($fixture);
    app(TenantContext::class)->set($fixture['tenant']->id);
    $saved = app(BoqWorkspace::class)->mutate($fixture['user'], $state['scope']['document'], 'snapshot', ['revision' => 4, 'request_key' => (string) Str::uuid()]);
    $quote = app(BoqQuotations::class)->create($fixture['user'], $saved['version'], ['request_key' => (string) Str::uuid()]);
    app(TenantContext::class)->clear();

    return $quote;
}

/** Store a logo file in a studio's own folder, the way the Appearance page does. */
function logoFile(int $tenantId, string $file, int $width = 900, int $height = 300): string
{
    $image = imagecreatetruecolor($width, $height);
    imagefill($image, 0, 0, (int) imagecolorallocate($image, 200, 90, 40));
    ob_start();
    imagepng($image);
    $bytes = (string) ob_get_clean();
    $path = 'workspace-logos/'.$tenantId.'/'.$file;
    Storage::disk('local')->put($path, $bytes);

    return $path;
}

/** Point the studio's settings at a logo path. */
function logoSetting(array $fixture, string $path): void
{
    DB::table('workspace_settings')->upsert([
        'tenant_id' => $fixture['tenant']->id,
        'preferences' => json_encode(['brand_logo_path' => $path, 'brand_logo_v' => 1]),
        'updated_by' => $fixture['user']->id,
        'created_at' => now(), 'updated_at' => now(),
    ], ['tenant_id'], ['preferences', 'updated_at']);
}

test('a quotation shows the studio initial until the studio uploads its own logo', function () {
    $fixture = $this->entitlementFixture();
    $quote = logoQuote($fixture);
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);

    expect(app(QuotationBranding::class)->logoDataUri((int) $fixture['tenant']->id))->toBeNull();
    $this->get('http://app.atelier.test/quotations/'.$quote['quotation'])
        ->assertOk()
        ->assertSee('class="qa4-mark"', false)
        ->assertDontSee('class="qa4-logo"', false);
});

test('the studio logo is on the workspace preview, the print view and the client web link', function () {
    Storage::fake('local');
    $fixture = $this->entitlementFixture();
    $tenantId = (int) $fixture['tenant']->id;
    $quote = logoQuote($fixture);
    logoSetting($fixture, logoFile($tenantId, 'studio-logo.png'));
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);

    $logo = app(QuotationBranding::class)->logoDataUri($tenantId);
    expect($logo)->toStartWith('data:image/png;base64,');
    // A large upload is scaled down to what the document needs.
    $size = getimagesizefromstring((string) base64_decode(substr((string) $logo, strlen('data:image/png;base64,')), true));
    expect($size[0])->toBeLessThanOrEqual(600)->and($size[1])->toBeLessThanOrEqual(240);

    $image = 'class="qa4-logo" src="'.$logo.'"';
    $this->get('http://app.atelier.test/quotations/'.$quote['quotation'])
        ->assertOk()
        ->assertSee($image, false)
        ->assertDontSee('class="qa4-mark"', false);

    $html = view('workspace.quotations.print', [
        'snapshot' => json_decode((string) DB::table('boq_quotations')->where('public_id', $quote['quotation'])->value('snapshot'), true),
        'fontData' => '', 'templateKey' => 'obsidian', 'sourceRevision' => 1, 'statusLabel' => 'Draft', 'companyLogo' => $logo,
    ])->render();
    expect($html)->toContain($image)->not->toContain('class="qa4-mark"');

    $link = $this->postJson('http://app.atelier.test/api/v1/quotations/'.$quote['quotation'].'/delivery/link', [
        'revision' => 1, 'request_key' => (string) Str::uuid(),
    ])->assertCreated()->json();
    $parts = parse_url((string) $link['url']);
    $this->post('http://forms.atelier.test/quotation/'.basename((string) ($parts['path'] ?? '')).'/document', [], [
        'Authorization' => 'Bearer '.($parts['fragment'] ?? ''),
    ])->assertOk()
        ->assertSee($image, false)
        // The client never gets an address inside the studio's workspace.
        ->assertDontSee('workspace-logos/', false);
});

test('a logo path outside the studio\'s own folder is never used', function (string $path) {
    Storage::fake('local');
    $fixture = $this->entitlementFixture();
    $tenantId = (int) $fixture['tenant']->id;
    $other = $tenantId + 1;
    logoFile($other, 'other-studio.png', 200, 80);
    Storage::disk('local')->put('workspace-logos/'.$tenantId.'/notes.txt', 'not an image');

    logoSetting($fixture, str_replace(['{tenant}', '{other}'], [(string) $tenantId, (string) $other], $path));

    expect(app(QuotationBranding::class)->logoDataUri($tenantId))->toBeNull();
})->with([
    'another studio' => ['workspace-logos/{other}/other-studio.png'],
    'path traversal' => ['workspace-logos/{tenant}/../{other}/other-studio.png'],
    'not an image' => ['workspace-logos/{tenant}/notes.txt'],
    'missing file' => ['workspace-logos/{tenant}/gone.png'],
]);
