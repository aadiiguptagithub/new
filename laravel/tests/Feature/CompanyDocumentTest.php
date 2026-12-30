<?php

use App\Domain\Platform\Actions\CompanyDocumentScanner;
use App\Domain\Platform\Jobs\ScanCompanyDocument;
use App\Domain\Tenancy\Models\Tenant;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

test('S04 private files leave quarantine only after the scanner checks their contents', function () {
    if (! app(CompanyDocumentScanner::class)->configured()) {
        $this->markTestSkipped('ClamAV executable and official definitions are required for this integration test.');
    }
    Storage::fake('company-documents');
    Queue::fake([ScanCompanyDocument::class]);
    ['actor' => $actor, 'tenant' => $tenant] = $this->entitlementFixture();
    $foreign = Tenant::create(['name' => 'Foreign document company', 'slug' => 'foreign-'.Str::ulid()]);
    $this->signIntoPanel($actor);
    $base = 'http://admin.atelier.test/companies/';
    $url = $base.$tenant->public_id.'/documents';
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jR1sAAAAASUVORK5CYII=', true);
    $fake = UploadedFile::fake()->createWithContent('unsafe.html', '<html></html>');
    $this->withCredentials()->post($url, ['label' => 'Unsafe file', 'document' => $fake], ['Accept' => 'application/json'])->assertUnprocessable();
    $file = UploadedFile::fake()->createWithContent('proof.png', $png);
    $this->post($url, ['label' => 'Registration proof', 'document' => $file])->assertRedirect($base.$tenant->public_id.'?tab=documents');
    $row = DB::table('company_documents')->where('tenant_id', $tenant->id)->firstOrFail();
    $download = $url.'/'.$row->public_id;
    expect($row->state)->toBe('quarantine');
    $this->get($download)->assertNotFound();
    $this->get($base.$foreign->public_id.'/documents/'.$row->public_id)->assertNotFound();
    $this->get($base.$tenant->public_id.'?tab=documents')->assertOk()->assertSee('Quarantine');
    Queue::assertPushed(ScanCompanyDocument::class, fn ($job) => $job->document === $row->public_id);

    $this->travel((int) config('company_documents.max_signature_age_hours') + 1)->hours();
    expect(fn () => app()->call([(new ScanCompanyDocument($tenant->id, $row->public_id)), 'handle']))
        ->toThrow(RuntimeException::class, 'Company document scanner unavailable.');
    $this->assertDatabaseHas('company_documents', ['id' => $row->id, 'state' => 'quarantine', 'scanned_at' => null]);
    $this->travelBack();

    app()->call([(new ScanCompanyDocument($tenant->id, $row->public_id)), 'handle']);
    app()->call([(new ScanCompanyDocument($tenant->id, $row->public_id)), 'handle']);
    expect(DB::table('company_documents')->where('id', $row->id)->value('state'))->toBe('clean');
    $this->get($download)->assertOk()->assertDownload('company-registration-proof-'.substr($row->public_id, -6).'.png')->assertHeader('Content-Type', 'application/octet-stream');
    expect(DB::table('platform_audit_events')->where('tenant_id', $tenant->id)->pluck('action')->sort()->values()->all())->toBe(['document.downloaded', 'document.scanned', 'document.uploaded']);
    Storage::disk('company-documents')->put($tenant->id.'/'.$row->public_id, 'changed');
    $this->get($download)->assertNotFound();
    $actor->forceFill(['role' => 'operations'])->save();
    $this->get($base.$tenant->public_id.'?tab=documents')->assertForbidden();
    $this->get($download)->assertForbidden();
});

test('S04 the upload path is unavailable without an approved scanner', function () {
    ['actor' => $actor, 'tenant' => $tenant] = $this->entitlementFixture();
    config(['company_documents.scanner' => null, 'company_documents.required' => true]);
    $this->signIntoPanel($actor);
    $this->post('http://admin.atelier.test/companies/'.$tenant->public_id.'/documents', ['label' => 'Unsafe write'])->assertServiceUnavailable();
    $this->assertDatabaseMissing('company_documents', ['tenant_id' => $tenant->id]);
});
