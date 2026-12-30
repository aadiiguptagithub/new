<?php

use App\Domain\Crm\ClientDocuments;
use App\Domain\Crm\Jobs\ScanClientDocument;
use App\Domain\Entitlements\Actions\ManageQuota;
use App\Domain\Entitlements\QuotaResource;
use App\Domain\Platform\Actions\CompanyDocumentScanner;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\EntitlementFixture;

uses(DatabaseTransactions::class, EntitlementFixture::class);

function recoveryDocument(int $tenant, int $user, bool $file = false, bool $archive = false): string
{
    $client = DB::table('clients')->insertGetId(['tenant_id' => $tenant, 'public_id' => (string) Str::ulid(), 'name' => 'Recovery fixture', 'created_by' => $user, 'created_at' => now(), 'updated_at' => now()]);
    $public = (string) Str::ulid();
    $contents = "%PDF-1.4\n%%EOF";
    DB::table('client_documents')->insert(['public_id' => $public, 'tenant_id' => $tenant, 'client_id' => $client, 'label' => 'Recovery document', 'category' => 'other',
        'extension' => 'pdf', 'mime' => 'application/pdf', 'size_bytes' => strlen($contents), 'digest' => hash('sha256', $contents), 'uploaded_by' => $user,
        'state' => $archive ? 'archived' : 'quarantine', 'archived_at' => $archive ? now() : null, 'created_at' => now(), 'updated_at' => now()]);
    if ($file) {
        app(ClientDocuments::class)->disk()->put($tenant.'/'.$public, $contents);
    }

    return $public;
}

test('recovery releases missing upload storage and expired invitation seats once', function () {
    $studio = $this->entitlementFixture();
    $tenant = $studio['tenant']->id;
    $public = recoveryDocument($tenant, $studio['user']->id);
    $document = DB::table('client_documents')->where('public_id', $public)->firstOrFail();
    DB::table('client_documents')->where('id', $document->id)->update(['updated_at' => now()->subMinutes(16)]);

    $invitee = User::factory()->create();
    $membership = (string) Str::ulid();
    $seatReference = 'membership:'.$membership;
    DB::table('memberships')->insert([
        'public_id' => $membership, 'tenant_id' => $tenant, 'user_id' => $invitee->id, 'role' => 'sales',
        'status' => 'invited', 'invitation_expires_at' => now()->subMinute(), 'quota_reference' => $seatReference,
    ]);

    $context = app(TenantContext::class);
    $context->set($tenant);
    try {
        $quota = app(ManageQuota::class);
        $storage = $quota->reserve(QuotaResource::Storage, 'client-document:'.$public, (int) $document->size_bytes);
        $seat = $quota->reserve(QuotaResource::Seats, $seatReference);
    } finally {
        $context->clear();
    }

    $this->artisan('workspace:recover', ['--tenant' => $tenant])->assertSuccessful();
    $this->artisan('workspace:recover', ['--tenant' => $tenant])->assertSuccessful();

    expect(DB::table('client_documents')->where('id', $document->id)->value('state'))->toBe('rejected')
        ->and(DB::table('client_document_events')->where('document_id', $document->id)->where('kind', 'upload_failed')->count())->toBe(1)
        ->and(DB::table('memberships')->where('public_id', $membership)->value('status'))->toBe('revoked')
        ->and(DB::table('quota_claims')->whereIn('public_id', [$storage['claim'], $seat['claim']])->whereNotNull('released_at')->count())->toBe(2);
});

test('D5 approved recovery fix skips one hundred recent archives before a later pending scan', function () {
    $studio = $this->entitlementFixture();
    $first = null;
    for ($i = 0; $i < 101; $i++) {
        $tenant = Tenant::create(['name' => 'Recovery archive fixture', 'slug' => 'recovery-'.Str::ulid()]);
        $first ??= $tenant->id;
        recoveryDocument($tenant->id, $studio['user']->id, archive: true);
    }
    $tenant = Tenant::create(['name' => 'Later pending scan', 'slug' => 'recovery-'.Str::ulid()]);
    $public = recoveryDocument($tenant->id, $studio['user']->id, file: true);
    try {
        Cache::put('atelier:testing:workspace-recovery:cursor', $first - 1, 60);
        $this->artisan('workspace:recover')->assertSuccessful();
        expect(DB::table('jobs')->where('client_document_scan_key', (new ScanClientDocument($tenant->id, $public))->durableKey())->count())->toBe(1);
    } finally {
        app(ClientDocuments::class)->disk()->delete($tenant->id.'/'.$public);
    }
});

test('D5 approved recovery cursor reaches later work even with over one hundred continuously eligible tenants', function () {
    $studio = $this->entitlementFixture();
    $first = null;
    for ($i = 0; $i < 105; $i++) {
        $tenant = Tenant::create(['name' => 'Blocked scan fixture', 'slug' => 'recovery-'.Str::ulid()]);
        $first ??= $tenant->id;
        recoveryDocument($tenant->id, $studio['user']->id);
    }
    $tenant = Tenant::create(['name' => 'Later recoverable scan', 'slug' => 'recovery-'.Str::ulid()]);
    $public = recoveryDocument($tenant->id, $studio['user']->id, file: true);
    $key = (new ScanClientDocument($tenant->id, $public))->durableKey();
    try {
        Cache::put('atelier:testing:workspace-recovery:cursor', $first - 1, 60);
        $this->artisan('workspace:recover')->assertSuccessful();
        expect(DB::table('jobs')->where('client_document_scan_key', $key)->count())->toBe(0);
        $this->artisan('workspace:recover')->assertSuccessful();
        expect(DB::table('jobs')->where('client_document_scan_key', $key)->count())->toBe(1);
    } finally {
        app(ClientDocuments::class)->disk()->delete($tenant->id.'/'.$public);
    }
});

test('D5 durable scan survives expired cache locks worker outage failure and restart without duplicate jobs', function () {
    $studio = $this->entitlementFixture();
    $tenant = $studio['tenant']->id;
    $public = recoveryDocument($tenant, $studio['user']->id, file: true);
    $context = app(TenantContext::class);
    $job = new ScanClientDocument($tenant, $public);
    $queue = 'recovery-fixture-'.Str::ulid();
    try {
        $context->set($tenant);
        expect(app(ClientDocuments::class)->queueScan($public))->toBeTrue();
        $this->travel(11)->minutes();
        $lock = Cache::lock('laravel_unique_job:'.ScanClientDocument::class.':'.$job->uniqueId());
        expect($lock->get())->toBeTrue();
        $lock->release();
        $this->artisan('workspace:recover', ['--tenant' => $tenant])->assertSuccessful();
        $this->artisan('workspace:recover', ['--tenant' => $tenant])->assertSuccessful();
        expect(DB::table('jobs')->where('client_document_scan_key', $job->durableKey())->count())->toBe(1);
        $stored = DB::table('jobs')->where('client_document_scan_key', $job->durableKey())->firstOrFail();
        $duplicate = (array) $stored;
        unset($duplicate['id'], $duplicate['client_document_scan_key'], $duplicate['support_notification_key'], $duplicate['quotation_delivery_key']);
        expect(fn () => DB::table('jobs')->insert($duplicate))->toThrow(QueryException::class);
        DB::table('jobs')->where('id', $stored->id)->update(['queue' => $queue]);
        $attempt = 0;
        $scanner = Mockery::mock(CompanyDocumentScanner::class)->makePartial();
        $scanner->shouldReceive('clean')->twice()->andReturnUsing(function () use (&$attempt) {
            if (++$attempt === 1) {
                throw new RuntimeException('Synthetic scanner restart');
            }

            return true;
        });
        app()->instance(CompanyDocumentScanner::class, $scanner);
        $first = Queue::connection('database')->pop($queue);
        expect(fn () => $first->fire())->toThrow(RuntimeException::class, 'Synthetic scanner restart');
        expect(fn () => $context->id())->toThrow(LogicException::class);
        $first->release(0);
        expect(DB::table('jobs')->where('client_document_scan_key', $job->durableKey())->count())->toBe(1);
        $restart = Queue::connection('database')->pop($queue);
        $restart->fire();
        $restart->delete();
        expect(DB::table('client_documents')->where('public_id', $public)->value('state'))->toBe('clean');
        expect(DB::table('client_document_events')->where('tenant_id', $tenant)->where('kind', 'clean')->count())->toBe(1);
        expect(DB::table('jobs')->where('client_document_scan_key', $job->durableKey())->count())->toBe(0);
        expect(fn () => $context->id())->toThrow(LogicException::class);
    } finally {
        $context->clear();
        app(ClientDocuments::class)->disk()->delete($tenant.'/'.$public);
    }
});
