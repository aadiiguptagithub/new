<?php

// The "should be fixed" faults of the test of 29 December 2026, part 2: private documents on a server without a virus
// scanner, a sent quotation after the plan ended, the studio's name on its public pages, and a visit seen by a Manager.

use App\Domain\Boq\QuotationDelivery;
use App\Domain\Crm\LeadForms;
use App\Domain\Crm\LeadFormSchema;
use App\Domain\Platform\Actions\CompanyDocumentScanner;
use App\Domain\Platform\UploadedContents;
use App\Domain\Tenancy\TenantContext;
use App\Support\StudioName;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Tests\Support\BoqDeskFixture as Desk;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

const DOCS_APP = 'http://app.atelier.test';

const DOCS_PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

function docsPdf(string $object = ''): string
{
    return "%PDF-1.5\n1 0 obj\n<</Type/Catalog/Pages 2 0 R {$object}>>\nendobj\ntrailer\n<</Root 1 0 R>>\n%%EOF";
}

// ---------------------------------------------------------------------------------------------------------------------
// Uploads on a server without a virus scanner

test('a server without any scanner takes files, a broken scanner never does', function (?string $scanner, ?string $definitions, mixed $required, bool $taken) {
    config(['company_documents.scanner' => $scanner, 'company_documents.definitions' => $definitions, 'company_documents.required' => $required]);

    expect(app(CompanyDocumentScanner::class)->configured())->toBeFalse()
        ->and(app(CompanyDocumentScanner::class)->available())->toBe($taken);
})->with([
    'ordinary hosting, nothing set' => [null, null, null, true],
    'the lines are there but empty' => ['', '', '', true],
    'the owner insists on a scanner' => [null, null, true, false],
    'insists, written as text' => [null, null, 'true', false],
    'the owner does without' => [null, null, false, true],
    'does without, written as text' => [null, null, 'false', true],
    'the program is gone' => ['C:/no/clamscan.exe', 'C:/no/database', null, false],
    'only the program is set' => ['C:/no/clamscan.exe', null, null, false],
    'only the signatures are set' => [null, 'C:/no/database', null, false],
]);

test('without a scanner the contents themselves are judged', function (string $name, string $bytes, string $mime, bool $safe) {
    $path = tempnam(sys_get_temp_dir(), 'doc');
    file_put_contents($path, $bytes);
    try {
        expect(UploadedContents::safe($path, $mime))->toBe($safe);
    } finally {
        unlink($path);
    }
})->with([
    'a picture' => ['a.png', base64_decode(DOCS_PNG), 'image/png', true],
    'a picture under another name' => ['a.jpg', base64_decode(DOCS_PNG), 'image/jpeg', false],
    'only the first letters of a picture' => ['a.png', "\x89PNG\r\n\x1a\n", 'image/png', false],
    'a PDF' => ['a.pdf', docsPdf(), 'application/pdf', true],
    'a PDF with a script' => ['a.pdf', docsPdf('/OpenAction <</S/JavaScript/JS(1)>>'), 'application/pdf', false],
    'a PDF cut off' => ['a.pdf', '%PDF-1.5 1 0 obj', 'application/pdf', false],
    'a page called PDF' => ['a.pdf', '<html>%%EOF', 'application/pdf', false],
    'nothing' => ['a.png', '', 'image/png', false],
]);

test('a client document is kept without a scanner and says that nobody scanned it', function (string $name, string $bytes, bool $taken) {
    $this->root = storage_path('framework/testing/client-documents-'.Str::ulid());
    config(['client_documents.disk.root' => $this->root, 'company_documents.scanner' => null, 'company_documents.definitions' => null, 'company_documents.required' => null]);
    Queue::fake();
    $studio = Desk::studio($this);
    $lead = Desk::lead($studio, 'Document Client');
    $client = DB::table('clients')->where('id', DB::table('leads')->where('id', $lead->id)->value('client_id'))->value('public_id');
    if ($client === null) {
        [$studio, $lead, , $quote] = Desk::quoted($this, 'accepted');
        Desk::convert($this, $studio, $lead, $quote);
        $client = DB::table('clients')->where('tenant_id', $studio['tenant'])->value('public_id');
    }
    Desk::as($this, $studio, 'owner');

    $answer = $this->postJson(DOCS_APP.'/documents', ['client' => $client, 'label' => 'Floor plan', 'category' => 'drawings', 'file' => UploadedFile::fake()->createWithContent($name, $bytes)]);
    $row = DB::table('client_documents')->where('tenant_id', $studio['tenant'])->first();
    if (! $taken) {
        $answer->assertJsonValidationErrors('file');
        expect($row)->toBeNull();
    } else {
        $answer->assertRedirect();
        expect([$row->state, $row->scanned_at])->toBe(['clean', null]);
        $this->get(DOCS_APP.'/documents')->assertOk()->assertSee('not virus-scanned')->assertDontSee('quarantined until scanning');
        $this->get(URL::temporarySignedRoute('workspace.documents.download', now()->addMinutes(5), ['document' => $row->public_id]))->assertOk();
    }
    File::deleteDirectory($this->root);
})->with([
    'a picture' => ['plan.png', base64_decode(DOCS_PNG), true],
    'a PDF' => ['plan.pdf', docsPdf(), true],
    'a PDF with a script' => ['plan.pdf', docsPdf('/OpenAction <</S/JavaScript/JS(1)>>'), false],
    'a broken picture' => ['plan.png', "\x89PNG\r\n\x1a\nrest", false],
]);

test('SaaS Admin keeps a company document without a scanner', function (string $name, string $bytes, bool $taken) {
    config(['company_documents.scanner' => null, 'company_documents.definitions' => null, 'company_documents.required' => null]);
    Storage::fake('company-documents');
    ['actor' => $actor, 'tenant' => $tenant] = $this->entitlementFixture();
    $this->withCredentials();
    $this->signIntoPanel($actor);
    $page = 'http://admin.atelier.test/companies/'.$tenant->public_id;
    $this->get($page.'?tab=documents')->assertOk()->assertSee('data-dialog-open="company-document-upload"', false);

    $answer = $this->postJson($page.'/documents', ['label' => 'GST paper', 'document' => UploadedFile::fake()->createWithContent($name, $bytes)]);
    if (! $taken) {
        $answer->assertJsonValidationErrors('document');
        $this->assertDatabaseMissing('company_documents', ['tenant_id' => $tenant->id]);

        return;
    }
    $answer->assertRedirect();
    $this->assertDatabaseHas('company_documents', ['tenant_id' => $tenant->id, 'state' => 'clean', 'scanned_at' => null]);
    $this->get($page.'?tab=documents')->assertOk()->assertSee('not virus-scanned');
})->with(['a picture' => ['gst.png', base64_decode(DOCS_PNG), true], 'a PDF with a script' => ['gst.pdf', docsPdf('/AA <</O<</S/Launch/F(cmd.exe)>>>>'), false]]);

// ---------------------------------------------------------------------------------------------------------------------
// A sent quotation outlives the plan

/** @return array{0: array<string, mixed>, 1: object, 2: string, 3: array<string, string>} studio, quotation, address, key */
function docsLink($test, string $state): array
{
    Desk::fakeSending();
    [$studio, , , $quote] = Desk::quoted($test, 'sent');
    $url = Desk::inStudio($studio, fn () => app(QuotationDelivery::class)->request($studio['owner']->user, $quote->public_id, 'link',
        ['request_key' => (string) Str::uuid(), 'revision' => (int) $quote->revision])['url']);
    DB::table('boq_quotations')->where('id', $quote->id)->update(['status' => $state]);
    $test->flushSession();
    auth()->forgetGuards();

    return [$studio, Desk::quoteRow($quote->public_id), 'http://forms.atelier.test/quotation/'.basename(parse_url($url, PHP_URL_PATH)), ['Authorization' => 'Bearer '.parse_url($url, PHP_URL_FRAGMENT)]];
}

test('the client reads the quotation they were sent, whatever happened to the plan of the studio', function (array $plan, string $company, string $state, int $status) {
    [$studio, , $public, $key] = docsLink($this, $state);
    $plan === [] ? null : DB::table('tenant_subscriptions')->where('tenant_id', $studio['tenant'])->update($plan);
    DB::table('tenants')->where('id', $studio['tenant'])->update(['status' => $company]);

    $document = $this->post($public.'/document', [], $key);
    $document->assertStatus($status);
    $this->postJson($public.'/remark', ['remark' => 'Please call me'], $key)->assertStatus($status === 200 ? ($state === 'sent' ? 201 : $this->postJson($public.'/remark', ['remark' => 'Again'], $key)->status()) : $status);
})->with([
    'plan runs' => [[], 'active', 'sent', 200],
    'plan ended' => [['status' => 'expired'], 'active', 'sent', 200],
    'plan ended by date' => [['status' => 'active', 'starts_at' => '2026-01-01 00:00:00', 'ends_at' => '2026-02-01 00:00:00', 'grace_ends_at' => '2026-02-08 00:00:00'], 'active', 'sent', 200],
    'accepted, plan ended' => [['status' => 'expired'], 'active', 'accepted', 200],
    'company switched off by SaaS Admin' => [[], 'suspended', 'sent', 404],
    'quotation taken back' => [['status' => 'expired'], 'active', 'draft', 404],
]);

test('after the plan ended an existing PDF still opens and a new one is not promised', function (bool $made) {
    [$studio, $quote, $public, $key] = docsLink($this, 'sent');
    if ($made) {
        Desk::inStudio($studio, fn () => app(QuotationDelivery::class)->ensureDirectPdf($studio['owner']->user, $quote->public_id));
    }
    DB::table('tenant_subscriptions')->where('tenant_id', $studio['tenant'])->update(['status' => 'expired']);

    $this->post($public.'/document', [], $key)->assertOk()->assertHeader('X-Pdf-Available', $made ? '1' : '0');
    $this->post($public.'/download', [], $key)->assertStatus($made ? 200 : 404);
})->with(['made before' => [true], 'never made' => [false]]);

test('the studio itself still cannot send with an ended plan', function () {
    [$studio, , , $quote] = Desk::quoted($this, 'approved');
    DB::table('tenant_subscriptions')->where('tenant_id', $studio['tenant'])->update(['status' => 'expired']);

    expect(fn () => Desk::inStudio($studio, fn () => app(QuotationDelivery::class)->request($studio['owner']->user, $quote->public_id, 'link',
        ['request_key' => (string) Str::uuid(), 'revision' => (int) $quote->revision])))->toThrow(Exception::class);
});

// ---------------------------------------------------------------------------------------------------------------------
// The studio's name on its public pages

test('a studio shows its own name to its clients', function (?string $brand, string $shown) {
    $studio = $this->entitlementFixture();
    $tenant = (int) $studio['tenant']->id;
    DB::table('tenants')->where('id', $tenant)->update(['name' => 'Carbon Interiors Pvt Ltd']);
    if ($brand !== null) {
        DB::table('workspace_settings')->updateOrInsert(['tenant_id' => $tenant], ['revision' => 1, 'updated_by' => $studio['user']->id, 'preferences' => json_encode(['brand_name' => $brand]), 'created_at' => now(), 'updated_at' => now()]);
    }
    expect(StudioName::of($tenant))->toBe($shown);

    app(TenantContext::class)->set($tenant);
    $form = app(LeadForms::class)->publish(['kind' => 'lead', 'title' => 'Enquiry form', 'fields' => app(LeadFormSchema::class)->fields('City | text | required'), 'origins' => ['https://studio.example'], 'theme' => 'light']);
    app(TenantContext::class)->clear();
    $this->get('http://forms.atelier.test/widget/'.$form->public_id)->assertOk()
        ->assertSee('<title>Enquiry form · '.e($shown).'</title>', false)->assertDontSee('Atelier BOQ');
})->with([
    'no settings yet' => [null, 'Carbon Interiors Pvt Ltd'],
    'brand name left empty' => ['', 'Carbon Interiors Pvt Ltd'],
    'only spaces' => ['   ', 'Carbon Interiors Pvt Ltd'],
    'a brand name' => ['Carbon Studio', 'Carbon Studio'],
    'signs in the name' => ['Rao & Sons <Studio>', 'Rao & Sons <Studio>'],
]);

test('the questionnaire page itself names nobody, the opened questions name the studio', function () {
    $this->get('http://forms.atelier.test/q/'.Str::ulid())->assertOk()->assertDontSee('Atelier BOQ')->assertSee('data-questionnaire-studio', false);
});

// ---------------------------------------------------------------------------------------------------------------------
// A visit in Today's Work

test('the visit button of Today\'s Work opens a page the member may see', function (string $who, bool $visits) {
    $studio = Desk::studio($this);
    $lead = Desk::lead($studio, 'Visit Client');
    $visit = Desk::visit($studio, $lead, ['starts_at' => now()->addMinute()->toDateTimeString()]);
    Desk::as($this, $studio, $who);

    $page = $this->get(DOCS_APP.'/todays-work?due=open')->assertOk();
    $button = $visits ? DOCS_APP.'/site-visits?open_visit='.$visit->public_id : DOCS_APP.'/leads/'.$lead->public_id.'/site-visit';
    $page->assertSee($visits ? 'Start / Final Submit' : 'See visit')->assertSee('href="'.$button.'"', false);
    $this->followingRedirects()->get($button)->assertOk();
})->with(['owner' => ['owner', true], 'manager' => ['mona', false]]);
