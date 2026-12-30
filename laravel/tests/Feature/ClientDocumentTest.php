<?php

use App\Domain\Crm\ClientDocuments;
use App\Domain\Crm\ConvertLead;
use App\Domain\Crm\Jobs\ScanClientDocument;
use App\Domain\Platform\Actions\CompanyDocumentScanner;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\ConversionFixture;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

beforeEach(function () {
    $this->studio = $this->entitlementFixture();
    DB::table('plan_versions')->where('id', $this->studio['plan']->latest_version_id)->update(['storage_limit_bytes' => 8 * 1024 * 1024]);
    $state = ConversionFixture::make($this->studio);
    app(TenantContext::class)->set($this->studio['tenant']->id);
    $this->links = app(ConvertLead::class)->convert($this->studio['user'], $state['quote'], $state['input']);
    app(TenantContext::class)->clear();
    $this->root = storage_path('framework/testing/client-documents-'.Str::ulid());
    config(['client_documents.disk.root' => $this->root]);
    $this->scanner = Mockery::mock(CompanyDocumentScanner::class)->makePartial();
    $this->scanner->shouldReceive('configured')->andReturnTrue();
    app()->instance(CompanyDocumentScanner::class, $this->scanner);
    Queue::fake([ScanClientDocument::class]);
    $this->withCredentials();
    $this->signIntoPanel($this->studio['user']);
});

afterEach(function () {
    app(TenantContext::class)->clear();
    File::deleteDirectory($this->root);
});

function clientDocumentPng(): UploadedFile
{
    return UploadedFile::fake()->createWithContent('drawing.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
}

test('D5-C quarantine clean download archive retention and quota history are enforced', function () {
    $this->post('http://app.atelier.test/documents', ['client' => $this->links['client'], 'project' => $this->links['project'], 'label' => 'Drawing <safe>', 'category' => 'drawings', 'file' => clientDocumentPng()])->assertRedirect();
    $row = DB::table('client_documents')->where('tenant_id', $this->studio['tenant']->id)->first();
    expect($row->state)->toBe('quarantine');
    Queue::assertPushed(ScanClientDocument::class);
    $url = URL::temporarySignedRoute('workspace.documents.download', now()->addMinutes(10), ['document' => $row->public_id]);
    $this->get($url)->assertNotFound();
    $this->scanner->shouldReceive('clean')->once()->andReturnTrue();
    app()->call([new ScanClientDocument($row->tenant_id, $row->public_id), 'handle']);
    expect(fn () => app(TenantContext::class)->id())->toThrow(LogicException::class);
    $this->get($url)->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
    $this->get(URL::temporarySignedRoute('workspace.documents.download', now()->subSecond(), ['document' => $row->public_id]))->assertForbidden();
    $this->post('http://app.atelier.test/documents/'.$row->public_id.'/archive')->assertRedirect();
    $this->get($url)->assertNotFound();
    app(TenantContext::class)->set($row->tenant_id);
    expect(app(ClientDocuments::class)->prune())->toBe(0);
    DB::table('client_documents')->where('id', $row->id)->update(['archived_at' => now()->subDays(31)]);
    expect(app(ClientDocuments::class)->prune())->toBe(1)->and(app(ClientDocuments::class)->prune())->toBe(0);
    expect(DB::table('entitlement_usage')->where('tenant_id', $row->tenant_id)->where('resource', 'storage')->value('used'))->toBe(0);
    expect(DB::table('client_document_events')->where('document_id', $row->id)->count())->toBe(5);
});

test('D5-C unsafe MIME oversized files foreign projects and staff mutations fail closed', function () {
    $data = ['client' => $this->links['client'], 'project' => $this->links['project'], 'label' => 'Unsafe', 'category' => 'other'];
    $this->post('http://app.atelier.test/documents', $data + ['file' => UploadedFile::fake()->createWithContent('evil.png', '<script>bad</script>')], ['Accept' => 'application/json'])->assertUnprocessable();
    $this->post('http://app.atelier.test/documents', $data + ['file' => UploadedFile::fake()->create('large.pdf', 5121)], ['Accept' => 'application/json'])->assertUnprocessable();
    $this->post('http://app.atelier.test/documents', array_replace($data, ['project' => (string) Str::ulid()]) + ['file' => clientDocumentPng()], ['Accept' => 'application/json'])->assertNotFound();
    DB::table('memberships')->where('tenant_id', $this->studio['tenant']->id)->update(['role' => 'viewer']);
    $this->post('http://app.atelier.test/documents', $data + ['file' => clientDocumentPng()])->assertForbidden();
    expect(DB::table('client_documents')->where('tenant_id', $this->studio['tenant']->id)->count())->toBe(0);
});

test('D5-C infection and scanner outage cannot release quarantined files and clear job context', function (bool $outage) {
    $this->post('http://app.atelier.test/documents', ['client' => $this->links['client'], 'label' => 'Test scan', 'category' => 'drawings', 'file' => clientDocumentPng()])->assertRedirect();
    $row = DB::table('client_documents')->where('tenant_id', $this->studio['tenant']->id)->first();
    if ($outage) {
        $this->scanner->shouldReceive('clean')->once()->andThrow(new RuntimeException('Scanner unavailable'));
        expect(fn () => app()->call([new ScanClientDocument($row->tenant_id, $row->public_id), 'handle']))->toThrow(RuntimeException::class);
    } else {
        $this->scanner->shouldReceive('clean')->once()->andReturnFalse();
        app()->call([new ScanClientDocument($row->tenant_id, $row->public_id), 'handle']);
    }
    expect(fn () => app(TenantContext::class)->id())->toThrow(LogicException::class);
    expect(DB::table('client_documents')->where('id', $row->id)->value('state'))->toBe($outage ? 'quarantine' : 'rejected');
})->with([true, false]);

test('D5-C foreign clean file links and tampered file bytes remain denied', function () {
    $this->post('http://app.atelier.test/documents', ['client' => $this->links['client'], 'label' => 'Private', 'category' => 'other', 'file' => clientDocumentPng()])->assertRedirect();
    $row = DB::table('client_documents')->where('tenant_id', $this->studio['tenant']->id)->first();
    DB::table('client_documents')->where('id', $row->id)->update(['state' => 'clean']);
    $url = URL::temporarySignedRoute('workspace.documents.download', now()->addMinutes(10), ['document' => $row->public_id]);
    $other = $this->entitlementFixture();
    $this->signIntoPanel($other['user']);
    $this->get($url)->assertNotFound();
    $this->signIntoPanel($this->studio['user']);
    app(TenantContext::class)->set($row->tenant_id);
    app(ClientDocuments::class)->disk()->put($row->tenant_id.'/'.$row->public_id, 'tampered');
    app(TenantContext::class)->clear();
    $this->get($url)->assertNotFound();
});

// A refusal that has its own reason must reach the member: the 503 page used to say "Atelier BOQ is being updated".
test('an upload that cannot be scanned tells the member why and saves nothing', function (string $referer, string $back) {
    $this->scanner = Mockery::mock(CompanyDocumentScanner::class)->makePartial();
    $this->scanner->shouldReceive('configured')->andReturnFalse();
    app()->instance(CompanyDocumentScanner::class, $this->scanner);
    config(['company_documents.required' => true]);

    $this->withHeader('referer', $referer)->post('http://app.atelier.test/documents', ['client' => $this->links['client'], 'label' => 'Plan', 'category' => 'drawings', 'file' => clientDocumentPng()])
        ->assertStatus(503)
        ->assertSee('Not available right now')
        ->assertSee('Private document scanning is unavailable. Try again later.')
        ->assertSee('href="'.$back.'"', false)
        ->assertSee('Go back')
        ->assertDontSee('being updated')
        ->assertDontSee('Back soon');

    expect(DB::table('client_documents')->where('tenant_id', $this->studio['tenant']->id)->count())->toBe(0);
})->with([
    'from the documents page' => ['http://app.atelier.test/documents', 'http://app.atelier.test/documents'],
    'from a filtered documents page' => ['http://app.atelier.test/documents?client=abc', 'http://app.atelier.test/documents?client=abc'],
    'from another site' => ['https://elsewhere.example/page', 'http://app.atelier.test'],
]);

test('a script that uploads without a scanner still gets the 503 answer with the reason', function () {
    $this->scanner = Mockery::mock(CompanyDocumentScanner::class)->makePartial();
    $this->scanner->shouldReceive('configured')->andReturnFalse();
    app()->instance(CompanyDocumentScanner::class, $this->scanner);
    config(['company_documents.required' => true]);

    $this->postJson('http://app.atelier.test/documents', ['client' => $this->links['client'], 'label' => 'Plan', 'category' => 'drawings', 'file' => clientDocumentPng()])
        ->assertStatus(503)->assertJsonPath('message', 'Private document scanning is unavailable. Try again later.');
});

test('a studio that does not require scanning stores the upload as a clean file', function () {
    $this->scanner = Mockery::mock(CompanyDocumentScanner::class)->makePartial();
    $this->scanner->shouldReceive('configured')->andReturnFalse();
    app()->instance(CompanyDocumentScanner::class, $this->scanner);
    config(['company_documents.required' => false]);

    $this->post('http://app.atelier.test/documents', ['client' => $this->links['client'], 'label' => 'Plan', 'category' => 'drawings', 'file' => clientDocumentPng()])->assertRedirect();

    expect(DB::table('client_documents')->where('tenant_id', $this->studio['tenant']->id)->value('state'))->toBe('clean');
});

test('the 503 page says "Back soon" only for maintenance and gives every other reason as text', function (string $message, bool $maintenance) {
    $page = view('errors.503', ['exception' => new HttpException(503, $message)])->render();

    expect(str_contains($page, 'Back soon'))->toBe($maintenance)
        ->and(str_contains($page, 'being updated right now'))->toBe($maintenance)
        ->and(str_contains($page, 'Not available right now'))->toBe(! $maintenance)
        ->and(str_contains($page, 'Go back'))->toBe(! $maintenance)
        ->and(str_contains($page, '<script>alert(1)</script>'))->toBeFalse();
    if (! $maintenance) {
        expect($page)->toContain(e($message));
    }
})->with([
    'maintenance mode' => ['Service Unavailable', true],
    'no reason at all' => ['', true],
    'only spaces' => ['   ', true],
    'no document scanner' => ['Private document scanning is unavailable. Try again later.', false],
    'a PDF that is not ready' => ['The PDF is not ready. Please try again in a minute.', false],
    'a switched-off checkout' => ['Razorpay checkout is currently disabled by the platform administrator.', false],
    'a reason with markup' => ['<script>alert(1)</script> not ready', false],
]);

// A refused upload used to come back as a closed drawer and "Check the highlighted fields" with nothing highlighted.
test('a refused upload reopens the upload drawer with the reason and what was typed', function (Closure $file, array $change, string $reason) {
    $data = array_replace(['client' => $this->links['client'], 'label' => 'Kitchen plan', 'category' => 'approval', 'remarks' => 'second floor'], $change);
    $upload = $file();

    $page = $this->followingRedirects()->from('http://app.atelier.test/documents')->post('http://app.atelier.test/documents', array_filter($data + ['file' => $upload], fn ($value) => $value !== null))
        ->assertOk()->assertSee($reason)->getContent();

    // The drawer is open again, and the member's other entries are still in it.
    expect($page)->toMatch('/<dialog[^>]*id="upload-client-document"[^>]*\sopen\s/')
        ->and(DB::table('client_documents')->where('tenant_id', $this->studio['tenant']->id)->count())->toBe(0);
    if (($data['label'] ?? '') !== '' && mb_strlen($data['label']) <= 120) {
        expect($page)->toContain('value="'.$data['label'].'"');
    }
    expect($page)->toContain('value="second floor"');
    if ($data['category'] === 'approval') {
        expect($page)->toMatch('/<option value="approval"\s+selected/');
    }
})->with([
    'a GIF picture' => [fn () => UploadedFile::fake()->createWithContent('plan.gif', base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7')), [], ClientDocuments::REFUSED_FILE],
    'text renamed to .png' => [fn () => UploadedFile::fake()->createWithContent('plan.png', 'just some text'), [], ClientDocuments::REFUSED_FILE],
    'a PNG named .pdf' => [fn () => UploadedFile::fake()->createWithContent('plan.pdf', clientDocumentPng()->getContent()), [], ClientDocuments::REFUSED_FILE],
    'a file over 5 MB' => [fn () => UploadedFile::fake()->create('plan.pdf', 5121, 'application/pdf'), [], ClientDocuments::REFUSED_FILE],
    'an empty file' => [fn () => UploadedFile::fake()->createWithContent('plan.png', ''), [], ClientDocuments::REFUSED_FILE],
    'no file at all' => [fn () => null, [], 'The file field is required.'],
    'no label' => [fn () => clientDocumentPng(), ['label' => ''], 'The label field is required.'],
    'a label of 121 characters' => [fn () => clientDocumentPng(), ['label' => str_repeat('x', 121)], 'The label field must not be greater than 120 characters.'],
    'no client' => [fn () => clientDocumentPng(), ['client' => ''], 'The client field is required.'],
    'a category that does not exist' => [fn () => clientDocumentPng(), ['category' => 'secret'], 'The selected category is invalid.'],
]);

test('a taken upload leaves the drawer closed', function () {
    $page = $this->followingRedirects()->from('http://app.atelier.test/documents')
        ->post('http://app.atelier.test/documents', ['client' => $this->links['client'], 'label' => 'Kitchen plan', 'category' => 'drawings', 'file' => clientDocumentPng()])
        ->assertOk()->assertSee('Kitchen plan')->getContent();

    expect($page)->not->toMatch('/<dialog[^>]*id="upload-client-document"[^>]*\sopen\s/')
        ->and(DB::table('client_documents')->where('tenant_id', $this->studio['tenant']->id)->count())->toBe(1);
});
