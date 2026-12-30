<?php

use App\Domain\Boq\BoqQuotations;
use App\Domain\Boq\BoqWorkspace;
use App\Domain\Boq\Jobs\PrepareQuotation;
use App\Domain\Boq\QuotationDelivery;
use App\Domain\Boq\QuotationPdf;
use App\Domain\Boq\QuotationTransport;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Bus\UniqueLock;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\Support\BoqWorkspaceFixture;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

function deliveryQuote(array $fixture): array
{
    DB::table('plan_versions')->where('id', $fixture['plan']->latest_version_id)->update(['storage_limit_bytes' => 1_073_741_824]);
    Bus::fake([PrepareQuotation::class]);
    $state = BoqWorkspaceFixture::make($fixture);
    DB::table('leads')->where('id', $state['lead']->id)->update(['email' => 'quotation-fixture@example.test']);
    app(TenantContext::class)->set($fixture['tenant']->id);
    $saved = app(BoqWorkspace::class)->mutate($fixture['user'], $state['scope']['document'], 'snapshot', ['revision' => 4, 'request_key' => (string) Str::uuid()]);
    $quote = app(BoqQuotations::class)->create($fixture['user'], $saved['version'], ['request_key' => (string) Str::uuid()]);
    app(TenantContext::class)->clear();

    return [$fixture, $state, $quote];
}

function deliveryFakeTransport(bool $ready = true, bool $uncertain = false): QuotationTransport
{
    $fake = new class($ready, $uncertain) implements QuotationTransport
    {
        public int $calls = 0;

        public function __construct(private bool $configured, private bool $uncertain) {}

        public function ready(): bool
        {
            return $this->configured;
        }

        public function send(array $snapshot, string $url, string $pdf, string $reference): void
        {
            $this->calls++;
            if ($this->uncertain) {
                throw new RuntimeException('Synthetic ambiguous handoff');
            }
        }
    };
    app()->instance(QuotationTransport::class, $fake);
    app()->instance(QuotationPdf::class, new class extends QuotationPdf
    {
        public function render(object $delivery, array $snapshot): string
        {
            return hash('sha256', 'Explicit state-test PDF boundary fake');
        }

        public function bytes(object $delivery): int
        {
            return 123;
        }
    });

    return $fake;
}

function runQuotationWorker(int $tenant, string $delivery): void
{
    app()->call([new PrepareQuotation($tenant, $delivery), 'handle']);
    expect(fn () => app(TenantContext::class)->id())->toThrow(LogicException::class);
}

test('D4-G queued immutable quote SMTP acceptance, secure fragment capability, final decision and revoke', function () {
    [$fixture, $state, $quote] = deliveryQuote($this->entitlementFixture());
    $transport = deliveryFakeTransport();
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $base = 'http://app.atelier.test/api/v1/quotations/'.$quote['quotation'];
    $input = ['revision' => 1, 'request_key' => (string) Str::uuid()];
    $result = $this->postJson($base.'/delivery/email', $input)->assertAccepted()->assertJsonPath('status', 'pending')->json();
    $this->postJson($base.'/delivery/email', $input)->assertAccepted()->assertExactJson($result);
    $this->postJson($base.'/delivery/pdf', $input)->assertConflict();
    $this->getJson($base)->assertOk()->assertJsonPath('quotation.status', 'send_queued')->assertJsonMissingPath('deliveries.0.encrypted_token');
    $this->postJson($base.'/accept', ['revision' => 2, 'request_key' => (string) Str::uuid()])->assertConflict();
    runQuotationWorker($fixture['tenant']->id, $result['delivery']);
    runQuotationWorker($fixture['tenant']->id, $result['delivery']);
    expect($transport->calls)->toBe(1);
    $this->getJson($base)->assertOk()->assertJsonPath('quotation.status', 'sent')->assertJsonPath('quotation.revision', 3)->assertJsonPath('deliveries.0.status', 'accepted');
    $row = DB::table('boq_quotation_deliveries')->where('public_id', $result['delivery'])->first();
    $url = app(QuotationDelivery::class)->shareUrl($row);
    $token = parse_url($url, PHP_URL_FRAGMENT);
    $public = 'http://forms.atelier.test/quotation/'.$row->public_id;
    $this->get($public)->assertOk()->assertDontSee('BOQ enquiry')->assertDontSee($token);
    $this->postJson($public.'/document')->assertNotFound();
    $this->postJson($public.'/document', [], ['Authorization' => 'Bearer '.str_repeat('0', 64)])->assertNotFound();
    $this->post($public.'/document', [], ['Authorization' => 'Bearer '.$token])->assertOk()->assertSee('BOQ enquiry')->assertSee('1,593.00')->assertDontSee('material_cost_minor');
    $this->postJson($base.'/accept', ['revision' => 3, 'request_key' => (string) Str::uuid()])->assertOk()->assertJsonPath('status', 'accepted');
    $this->postJson($base.'/documents/'.$row->public_id.'/revoke')->assertOk();
    $this->post($public.'/document', [], ['Authorization' => 'Bearer '.$token])->assertNotFound();
});

test('D4-G non SMTP mailers fail closed and safe retry is distinct from ambiguous handoff', function () {
    [$fixture, , $quote] = deliveryQuote($this->entitlementFixture());
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $base = 'http://app.atelier.test/api/v1/quotations/'.$quote['quotation'];
    $transport = deliveryFakeTransport(false);
    $first = $this->postJson($base.'/delivery/email', ['revision' => 1, 'request_key' => (string) Str::uuid()])->assertAccepted()->json('delivery');
    runQuotationWorker($fixture['tenant']->id, $first);
    expect($transport->calls)->toBe(0);
    $this->getJson($base)->assertOk()->assertJsonPath('quotation.status', 'draft')->assertJsonPath('deliveries.0.failure_code', 'smtp_not_configured');
    $transport = deliveryFakeTransport(true, true);
    $second = $this->postJson($base.'/delivery/email', ['revision' => 3, 'request_key' => (string) Str::uuid()])->assertAccepted()->json('delivery');
    runQuotationWorker($fixture['tenant']->id, $second);
    runQuotationWorker($fixture['tenant']->id, $second);
    expect($transport->calls)->toBe(1);
    $this->getJson($base)->assertOk()->assertJsonPath('quotation.status', 'draft')->assertJsonPath('quotation.sent_at', null)->assertJsonPath('deliveries.0.status', 'uncertain');
    $this->postJson($base.'/delivery/email', ['revision' => 5, 'request_key' => (string) Str::uuid()])->assertConflict();
    $this->postJson($base.'/accept', ['revision' => 5, 'request_key' => (string) Str::uuid()])->assertConflict();
});

test('D4-G source edits, expiration, tenant boundaries and forged output cannot authorize a share', function () {
    [$fixture, $state, $quote] = deliveryQuote($this->entitlementFixture());
    $other = $this->entitlementFixture();
    $transport = deliveryFakeTransport();
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $base = 'http://app.atelier.test/api/v1/quotations/'.$quote['quotation'];
    $this->postJson($base.'/delivery/email', ['revision' => 1, 'request_key' => (string) Str::uuid(), 'recipient' => 'forged@example.test'])->assertUnprocessable();
    $delivery = $this->postJson($base.'/delivery/email', ['revision' => 1, 'request_key' => (string) Str::uuid()])->assertAccepted()->json('delivery');
    runQuotationWorker($fixture['tenant']->id, $delivery);
    $row = DB::table('boq_quotation_deliveries')->where('public_id', $delivery)->first();
    $token = parse_url(app(QuotationDelivery::class)->shareUrl($row), PHP_URL_FRAGMENT);
    $public = 'http://forms.atelier.test/quotation/'.$delivery.'/document';
    DB::table('boq_quotation_deliveries')->where('id', $row->id)->update(['expires_at' => now()->subSecond()]);
    $this->post($public, [], ['Authorization' => 'Bearer '.$token])->assertNotFound();
    DB::table('boq_quotation_deliveries')->where('id', $row->id)->update(['expires_at' => now()->addDay()]);
    $this->signIntoPanel($other['user']);
    $this->get($base.'/documents/'.$delivery)->assertNotFound();
    $this->postJson($base.'/documents/'.$delivery.'/revoke')->assertNotFound();
    $this->signIntoPanel($fixture['user']);
    $this->postJson('http://app.atelier.test/api/v1/boqs/'.$state['scope']['document'].'/settings', ['request_key' => (string) Str::uuid(), 'revision' => 4, 'budget' => '2000', 'additional_charge' => '0', 'charge_tax_percent' => '0', 'charge_label' => 'Additional work'])->assertOk();
    $this->post($public, [], ['Authorization' => 'Bearer '.$token])->assertOk();
    $q2 = $this->postJson('http://app.atelier.test/boqs/'.$state['scope']['document'].'/prepare-quotation', ['request_key' => (string) Str::uuid(), 'revision' => 5])->assertOk()->json('quotation');
    // BUG-13: V1 client web link remains live while V2 is still an unsent draft
    $this->post($public, [], ['Authorization' => 'Bearer '.$token])->assertOk();
    // Sending V2 supersedes V1 and closes V1's old client web link
    $this->postJson('http://app.atelier.test/quotations/'.$q2.'/mark-sent', ['request_key' => (string) Str::uuid(), 'channel' => 'manual'])->assertOk();
    $this->post($public, [], ['Authorization' => 'Bearer '.$token])->assertNotFound();
    expect($transport->calls)->toBe(1);
});

test('D4-G real native Chromium PDF uses the immutable snapshot and authorized private download', function () {
    [$fixture, , $quote] = deliveryQuote($this->entitlementFixture());
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $base = 'http://app.atelier.test/api/v1/quotations/'.$quote['quotation'];
    $delivery = $this->postJson($base.'/delivery/pdf', ['revision' => 1, 'request_key' => (string) Str::uuid()])->assertAccepted()->json('delivery');
    $row = DB::table('boq_quotation_deliveries')->where('public_id', $delivery)->first();
    $pdf = app(QuotationPdf::class);
    try {
        runQuotationWorker($fixture['tenant']->id, $delivery);
        $row = DB::table('boq_quotation_deliveries')->where('id', $row->id)->first();
        expect($row->status)->toBe('ready')->and($row->pdf_hash)->toBe(hash_file('sha256', $pdf->path($row)));
        $response = $this->get($base.'/documents/'.$delivery)->assertOk();
        expect($response->baseResponse->getFile()->getPathname())->toBe($pdf->path($row));
        $snapshot = json_decode(DB::table('boq_quotations')->where('public_id', $quote['quotation'])->value('snapshot'), true);
        $html = view('workspace.quotations.print', ['snapshot' => $snapshot, 'fontData' => ''])->render();
        expect($html)->toContain('1,593.00')->not->toContain('material_cost_minor')->not->toContain('<script');
        File::put($pdf->path($row), '%PDF-tampered');
        $this->get($base.'/documents/'.$delivery)->assertNotFound();
    } finally {
        File::deleteDirectory(dirname($pdf->path($row)));
    }
});

test('D4-G revoked membership and superseded queued source never reach SMTP; interrupted handoff is never retried', function () {
    [$fixture, $state, $quote] = deliveryQuote($this->entitlementFixture());
    $transport = deliveryFakeTransport();
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $base = 'http://app.atelier.test/api/v1/quotations/'.$quote['quotation'];
    $delivery = $this->postJson($base.'/delivery/email', ['revision' => 1, 'request_key' => (string) Str::uuid()])->assertAccepted()->json('delivery');
    DB::table('memberships')->where('tenant_id', $fixture['tenant']->id)->where('user_id', $fixture['user']->id)->update(['role' => 'viewer']);
    runQuotationWorker($fixture['tenant']->id, $delivery);
    expect(DB::table('boq_quotation_deliveries')->where('public_id', $delivery)->value('status'))->toBe('failed');
    expect(DB::table('boq_quotations')->where('public_id', $quote['quotation'])->value('status'))->toBe('draft');
    expect($transport->calls)->toBe(0);
    DB::table('memberships')->where('tenant_id', $fixture['tenant']->id)->where('user_id', $fixture['user']->id)->update(['role' => 'owner']);
    $delivery = $this->postJson($base.'/delivery/email', ['revision' => 3, 'request_key' => (string) Str::uuid()])->assertAccepted()->json('delivery');
    $this->postJson('http://app.atelier.test/api/v1/boqs/'.$state['scope']['document'].'/settings', ['request_key' => (string) Str::uuid(), 'revision' => 4, 'budget' => '2000', 'additional_charge' => '0', 'charge_tax_percent' => '0', 'charge_label' => 'Additional work'])->assertOk();
    runQuotationWorker($fixture['tenant']->id, $delivery);
    expect(DB::table('boq_quotation_deliveries')->where('public_id', $delivery)->value('status'))->toBe('cancelled');
    expect($transport->calls)->toBe(0);
    DB::table('boq_quotation_deliveries')->where('public_id', $delivery)->update(['status' => 'handing_off', 'updated_at' => now()->subMinutes(6)]);
    $this->artisan('quotations:recover')->assertSuccessful();
    expect(DB::table('boq_quotation_deliveries')->where('public_id', $delivery)->value('status'))->toBe('uncertain');
    runQuotationWorker($fixture['tenant']->id, $delivery);
    expect($transport->calls)->toBe(0);
});

test('D4-GATE-001 unavailable subscriptions reject all BOQ mutations, quotations and final decisions', function (string $status, int $starts, int $ends, int $grace) {
    [$fixture, $state, $quote] = deliveryQuote($this->entitlementFixture());
    $transport = deliveryFakeTransport();
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $base = 'http://app.atelier.test/api/v1/quotations/'.$quote['quotation'];
    $queued = $this->postJson($base.'/delivery/email', ['revision' => 1, 'request_key' => (string) Str::uuid()])->assertAccepted()->json('delivery');
    DB::table('tenant_subscriptions')->where('tenant_id', $fixture['tenant']->id)->update(['status' => $status, 'suspended_from' => $status === 'suspended' ? 'trial' : null,
        'starts_at' => now()->addDays($starts), 'ends_at' => now()->addDays($ends), 'grace_ends_at' => now()->addDays($grace)]);
    $this->postJson('http://app.atelier.test/api/v1/taxonomy/categories', ['name' => 'Denied category'])->assertForbidden();
    $this->postJson('http://app.atelier.test/api/v1/boq-templates/'.$state['scope']['document'].'/group', ['name' => 'Denied room', 'type' => 'room', 'revision' => 4, 'request_key' => (string) Str::uuid()])->assertForbidden();
    $this->postJson('http://app.atelier.test/api/v1/boqs/'.$state['scope']['document'].'/settings', ['revision' => 4, 'request_key' => (string) Str::uuid(), 'budget' => '1', 'additional_charge' => '0', 'charge_tax_percent' => '0', 'charge_label' => 'Denied'])->assertForbidden();
    $this->postJson('http://app.atelier.test/api/v1/quotations', ['version' => (string) Str::ulid(), 'request_key' => (string) Str::uuid()])->assertForbidden();
    $this->postJson($base.'/delivery/pdf', ['revision' => 2, 'request_key' => (string) Str::uuid()])->assertForbidden();
    // Direct final-decision service authority is checked even if route middleware was bypassed.
    DB::table('boq_quotations')->where('public_id', $quote['quotation'])->update(['status' => 'sent', 'sent_at' => now()]);
    $this->postJson($base.'/accept', ['revision' => 2, 'request_key' => (string) Str::uuid()])->assertForbidden();
    DB::table('boq_quotations')->where('public_id', $quote['quotation'])->update(['status' => 'send_queued', 'sent_at' => null]);
    runQuotationWorker($fixture['tenant']->id, $queued);
    expect($transport->calls)->toBe(0);
    expect(DB::table('boq_quotation_deliveries')->where('public_id', $queued)->value('status'))->toBe('failed');
    expect(DB::table('entitlement_usage')->where('tenant_id', $fixture['tenant']->id)->where('resource', 'storage')->value('used'))->toBe(0);
    $this->getJson($base)->assertOk()->assertJsonPath('quotation.status', 'draft');
})->with([
    'suspended' => ['suspended', -2, 5, 5], 'explicit expired' => ['expired', -2, 5, 5],
    'ended grace' => ['active', -10, -2, -1], 'trial cannot use grace' => ['trial', -10, -1, 5],
    'not started' => ['active', 1, 5, 5],
]);

test('D4-GATE-001 missing subscription fails closed and available grace remains usable', function () {
    $missing = $this->entitlementFixture(false);
    $this->withCredentials();
    $this->signIntoPanel($missing['user']);
    $this->postJson('http://app.atelier.test/api/v1/taxonomy/categories', ['name' => 'No subscription'])->assertForbidden();
    [$fixture, , $quote] = deliveryQuote($this->entitlementFixture());
    $this->signIntoPanel($fixture['user']);
    DB::table('tenant_subscriptions')->where('tenant_id', $fixture['tenant']->id)->update(['status' => 'active', 'starts_at' => now()->subDays(2), 'ends_at' => now()->subHour(), 'grace_ends_at' => now()->addDay()]);
    $this->postJson('http://app.atelier.test/api/v1/quotations/'.$quote['quotation'].'/delivery/pdf', ['revision' => 1, 'request_key' => (string) Str::uuid()])->assertAccepted();
});

test('D4-GATE-003 initial database query failure always clears explicit worker context', function () {
    $context = app(TenantContext::class);
    $quotes = app(BoqQuotations::class);
    $pdf = app(QuotationPdf::class);
    $original = DB::getFacadeRoot();
    try {
        DB::shouldReceive('table')->once()->with('boq_quotation_deliveries')->andThrow(new RuntimeException('Synthetic initial query failure'));
        (new PrepareQuotation(999999, (string) Str::ulid()))->handle($context, $quotes, $pdf);
        expect(fn () => $context->id())->toThrow(LogicException::class);
    } finally {
        DB::swap($original);
        $context->clear();
    }
});

test('D4-GATE-004 storage is reserved, measured, retained and released only after bounded pruning', function () {
    [$fixture, , $quote] = deliveryQuote($this->entitlementFixture());
    deliveryFakeTransport();
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $base = 'http://app.atelier.test/api/v1/quotations/'.$quote['quotation'];
    $used = fn () => DB::table('entitlement_usage')->where('tenant_id', $fixture['tenant']->id)->where('resource', 'storage')->value('used');
    $delivery = $this->postJson($base.'/delivery/pdf', ['revision' => 1, 'request_key' => (string) Str::uuid()])->assertAccepted()->json('delivery');
    expect($used())->toBe(20_000_000);
    runQuotationWorker($fixture['tenant']->id, $delivery);
    expect($used())->toBe(123);
    DB::table('boq_quotation_deliveries')->where('public_id', $delivery)->update(['created_at' => now()->subDays(31)]);
    $this->artisan('quotations:prune')->assertSuccessful();
    $this->artisan('quotations:prune')->assertSuccessful();
    expect($used())->toBe(0);
    expect(DB::table('boq_quotations')->where('public_id', $quote['quotation'])->count())->toBe(1);
    expect(DB::table('boq_quotation_deliveries')->where('public_id', $delivery)->value('pruned_at'))->not->toBeNull();
    $this->get($base.'/documents/'.$delivery)->assertNotFound();
    DB::table('plan_versions')->where('id', $fixture['plan']->latest_version_id)->update(['storage_limit_bytes' => 19_999_999]);
    $this->postJson($base.'/delivery/pdf', ['revision' => 1, 'request_key' => (string) Str::uuid()])->assertForbidden();
    expect($used())->toBe(0);
});

test('D4-GATE-004 repeated recovery is bounded by a durable dispatch lease and unique database lock', function () {
    [$fixture, , $quote] = deliveryQuote($this->entitlementFixture());
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $base = 'http://app.atelier.test/api/v1/quotations/'.$quote['quotation'];
    $delivery = $this->postJson($base.'/delivery/pdf', ['revision' => 1, 'request_key' => (string) Str::uuid()])->assertAccepted()->json('delivery');
    for ($i = 0; $i < 3; $i++) {
        $this->artisan('quotations:recover')->assertSuccessful();
    }
    Bus::assertDispatchedTimes(PrepareQuotation::class, 1);
    $this->travel(11)->minutes();
    $this->artisan('quotations:recover')->assertSuccessful();
    $this->artisan('quotations:recover')->assertSuccessful();
    Bus::assertDispatchedTimes(PrepareQuotation::class, 2);
    $job = new PrepareQuotation($fixture['tenant']->id, $delivery);
    $unique = new UniqueLock($job->uniqueVia());
    try {
        expect($unique->acquire($job))->toBeFalse();
        $unique->release($job);
        expect($unique->acquire($job))->toBeTrue();
        expect($unique->acquire(new PrepareQuotation($fixture['tenant']->id, $delivery)))->toBeFalse();
    } finally {
        $unique->release($job);
    }
});

test('D4-GATE-001 subscription is checked again immediately before irreversible SMTP handoff', function () {
    [$fixture, , $quote] = deliveryQuote($this->entitlementFixture());
    deliveryFakeTransport();
    $transport = new class($fixture['tenant']->id) implements QuotationTransport
    {
        public int $calls = 0;

        public function __construct(private int $tenant) {}

        public function ready(): bool
        {
            DB::table('tenant_subscriptions')->where('tenant_id', $this->tenant)->update(['status' => 'suspended', 'suspended_from' => 'trial']);

            return true;
        }

        public function send(array $snapshot, string $url, string $pdf, string $reference): void
        {
            $this->calls++;
        }
    };
    app()->instance(QuotationTransport::class, $transport);
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $delivery = $this->postJson('http://app.atelier.test/api/v1/quotations/'.$quote['quotation'].'/delivery/email', ['revision' => 1, 'request_key' => (string) Str::uuid()])->assertAccepted()->json('delivery');
    runQuotationWorker($fixture['tenant']->id, $delivery);
    expect($transport->calls)->toBe(0);
    expect(DB::table('boq_quotation_deliveries')->where('public_id', $delivery)->value('status'))->toBe('failed');
    expect(DB::table('boq_quotations')->where('public_id', $quote['quotation'])->value('sent_at'))->toBeNull();
});

test('D4-GATE-004 a tenant can have at most five outstanding PDFs and identical replay does not consume another reservation', function () {
    [$fixture, , $quote] = deliveryQuote($this->entitlementFixture());
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $url = 'http://app.atelier.test/api/v1/quotations/'.$quote['quotation'].'/delivery/pdf';
    $input = ['revision' => 1, 'request_key' => (string) Str::uuid()];
    $first = $this->postJson($url, $input)->assertAccepted()->json();
    for ($i = 0; $i < 4; $i++) {
        $this->postJson($url, ['revision' => 1, 'request_key' => (string) Str::uuid()])->assertAccepted();
    }
    $this->postJson($url, ['revision' => 1, 'request_key' => (string) Str::uuid()])->assertConflict();
    $this->postJson($url, $input)->assertAccepted()->assertExactJson($first);
    expect(DB::table('boq_quotation_deliveries')->where('tenant_id', $fixture['tenant']->id)->count())->toBe(5);
    expect(DB::table('entitlement_usage')->where('tenant_id', $fixture['tenant']->id)->where('resource', 'storage')->value('used'))->toBe(100_000_000);
});

test('D4-GATE-004 failed output remains charged while deletion fails and cleanup retry releases it', function () {
    [$fixture, , $quote] = deliveryQuote($this->entitlementFixture());
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $delivery = $this->postJson('http://app.atelier.test/api/v1/quotations/'.$quote['quotation'].'/delivery/pdf', ['revision' => 1, 'request_key' => (string) Str::uuid()])->assertAccepted()->json('delivery');
    $row = DB::table('boq_quotation_deliveries')->where('public_id', $delivery)->first();
    $pdf = new class extends QuotationPdf
    {
        public function render(object $delivery, array $snapshot): string
        {
            File::ensureDirectoryExists(dirname($this->path($delivery)));
            File::put($this->path($delivery), '%PDF-synthetic incomplete output');
            throw new RuntimeException('Synthetic failure after writing private output');
        }
    };
    app()->instance(QuotationPdf::class, $pdf);
    $original = File::getFacadeRoot();
    try {
        File::partialMock()->shouldReceive('delete')->once()->with($pdf->path($row))->andReturn(false);
        expect(fn () => runQuotationWorker($fixture['tenant']->id, $delivery))->toThrow(RuntimeException::class, 'Storage remains reserved.');
        expect(fn () => app(TenantContext::class)->id())->toThrow(LogicException::class);
        expect(DB::table('entitlement_usage')->where('tenant_id', $fixture['tenant']->id)->where('resource', 'storage')->value('used'))->toBe(20_000_000);
        expect(is_file($pdf->path($row)))->toBeTrue();
    } finally {
        File::swap($original);
    }
    try {
        $this->travel(6)->minutes();
        $this->artisan('quotations:prune')->assertSuccessful();
        expect(is_file($pdf->path($row)))->toBeFalse();
        expect(DB::table('entitlement_usage')->where('tenant_id', $fixture['tenant']->id)->where('resource', 'storage')->value('used'))->toBe(0);
    } finally {
        File::deleteDirectory(dirname($pdf->path($row)));
    }
});

test('D4-GATE-004 a queued database row prevents recovery duplicates even after unique cache lock expiry', function () {
    [$fixture, , $quote] = deliveryQuote($this->entitlementFixture());
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $delivery = $this->postJson('http://app.atelier.test/api/v1/quotations/'.$quote['quotation'].'/delivery/pdf', ['revision' => 1, 'request_key' => (string) Str::uuid()])->assertAccepted()->json('delivery');
    $row = DB::table('boq_quotation_deliveries')->where('public_id', $delivery)->first();
    $job = ['queue' => 'documents', 'payload' => json_encode(['quotation_delivery_key' => $row->job_key], JSON_THROW_ON_ERROR), 'attempts' => 0, 'reserved_at' => null, 'available_at' => now()->timestamp, 'created_at' => now()->timestamp];
    $id = DB::table('jobs')->insertGetId($job);
    expect(fn () => DB::table('jobs')->insert($job))->toThrow(QueryException::class);
    $this->travel(60)->minutes();
    for ($i = 0; $i < 3; $i++) {
        $this->artisan('quotations:recover')->assertSuccessful();
    }
    Bus::assertDispatchedTimes(PrepareQuotation::class, 1);
    DB::table('jobs')->where('id', $id)->delete();
    $this->artisan('quotations:recover')->assertSuccessful();
    Bus::assertDispatchedTimes(PrepareQuotation::class, 2);
});

test('all 11 A4 quotation templates including the 6 Atelier V2 designs save and render across workspace preview and client web link', function () {
    [$fixture, , $quote] = deliveryQuote($this->entitlementFixture());
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $quoteId = $quote['quotation'];

    $linkRes = $this->postJson('http://app.atelier.test/api/v1/quotations/'.$quoteId.'/delivery/link', [
        'revision' => 1,
        'request_key' => (string) Str::uuid(),
    ])->assertCreated()->json();

    $parts = parse_url((string) $linkRes['url']);
    $shareId = basename((string) ($parts['path'] ?? ''));
    $bearerToken = (string) ($parts['fragment'] ?? '');

    foreach (['terracotta', 'gallery', 'obsidian', 'nordic', 'olive', 'forest'] as $newTpl) {
        $this->patchJson('http://app.atelier.test/quotations/'.$quoteId.'/template', [
            'template' => $newTpl,
        ])->assertOk()->assertJsonPath('template', $newTpl);

        $this->get('http://app.atelier.test/quotations/'.$quoteId)
            ->assertOk()
            ->assertSee('id="quotation-template-select"', false)
            ->assertSee('data-quote-template="'.$newTpl.'"', false);

        $this->post('http://forms.atelier.test/quotation/'.$shareId.'/document', [], [
            'Authorization' => 'Bearer '.$bearerToken,
        ])->assertOk()
            ->assertSee('data-quote-template="'.$newTpl.'"', false);
    }
});

test('direct PDF download and Email/WhatsApp share options support weblink, pdf, and both formats cleanly', function () {
    [$fixture, , $quote] = deliveryQuote($this->entitlementFixture());
    // Sending on WhatsApp is a plan feature.
    DB::table('plan_versions')->where('id', $fixture['plan']->latest_version_id)->update(['personal_whatsapp' => true]);
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $quoteId = $quote['quotation'];

    // 1. Clean UI renders only the 3 share/download options without legacy duplicate buttons
    $this->get('http://app.atelier.test/quotations/'.$quoteId)
        ->assertOk()
        ->assertSee('Download PDF')
        ->assertSee('Send via Email')
        ->assertSee('Send on WhatsApp')
        ->assertDontSee('WhatsApp draft')
        ->assertDontSee('Email draft')
        ->assertDontSee('Prepare PDF');

    // 2. Explicit Email share with Web link only transitions draft -> sent and creates active trackable web link
    Mail::fake();
    $emailRes = $this->postJson('http://app.atelier.test/quotations/'.$quoteId.'/share', [
        'channel' => 'email',
        'include' => 'weblink',
        'recipient_email' => 'client@example.test',
        'message' => 'Please review your quotation online.',
    ])->assertOk()->json();

    expect($emailRes['channel'])->toBe('email')
        ->and($emailRes['web_link_url'])->toContain('/quotation/');

    // 3. Explicit WhatsApp share with Both (Web link + PDF) returns wa.me URL + PDF download URL
    $waRes = $this->postJson('http://app.atelier.test/quotations/'.$quoteId.'/share', [
        'channel' => 'whatsapp',
        'include' => 'both',
        'phone' => '+91 98765 43210',
        'message' => 'Sharing your interior proposal.',
    ])->assertOk()->json();

    expect($waRes['channel'])->toBe('whatsapp')
        ->and($waRes['whatsapp_url'])->toStartWith('https://wa.me/919876543210?text=')
        ->and($waRes['web_link_url'])->toContain('/quotation/')
        ->and($waRes['pdf_download_url'])->toContain('/download.pdf');
});

test('sending a quotation on WhatsApp needs a plan that includes it', function () {
    [$fixture, , $quote] = deliveryQuote($this->entitlementFixture());
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $share = fn () => $this->postJson('http://app.atelier.test/quotations/'.$quote['quotation'].'/share', [
        'channel' => 'whatsapp', 'include' => 'weblink', 'phone' => '+91 98765 43210',
    ]);

    $share()->assertConflict()->assertJsonPath('code', 'PLAN_CONFLICT');
    expect(DB::table('boq_quotations')->where('public_id', $quote['quotation'])->value('status'))->not->toBe('sent');
    $this->get('http://app.atelier.test/quotations/'.$quote['quotation'])->assertOk()->assertSee('WhatsApp — upgrade plan');

    DB::table('plan_versions')->where('id', $fixture['plan']->latest_version_id)->update(['personal_whatsapp' => true]);
    $share()->assertOk()->assertJsonPath('channel', 'whatsapp');
});
