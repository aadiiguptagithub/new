<?php

use App\Domain\Crm\ClientDocuments;
use App\Domain\Crm\Jobs\ScanClientDocument;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Bus\UniqueLock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

test('D6-B independent MySQL producers converge for leads tickets replies and durable scans', function () {
    expect(DB::connection()->getDatabaseName())->toEndWith('_test');
    $slug = 'd6b-race-'.Str::lower((string) Str::ulid());
    $tenant = Tenant::create(['name' => 'Isolated producer audit', 'slug' => $slug]);
    $user = User::factory()->create();
    $filename = $slug.'.json';
    $path = base_path('../.tools/'.$filename);
    $workers = [];
    $document = (string) Str::ulid();
    $job = new ScanClientDocument($tenant->id, $document);
    try {
        DB::table('memberships')->insert(['public_id' => (string) Str::ulid(), 'tenant_id' => $tenant->id, 'user_id' => $user->id, 'role' => 'owner', 'status' => 'active']);
        $fixture = ['tenant' => $tenant->id, 'slug' => $slug, 'user' => $user->id, 'key' => (string) Str::uuid(), 'reply_key' => (string) Str::uuid(), 'document' => $document];
        $run = function (string $mode) use (&$workers, &$fixture, $path, $filename): array {
            @unlink($path.'.ready');
            file_put_contents($path, json_encode($fixture, JSON_THROW_ON_ERROR));
            $workers = [];
            for ($i = 0; $i < 8; $i++) {
                $workers[] = $worker = new Process([PHP_BINARY, 'tests/Support/idempotency-audit-worker.php', $filename, $mode], base_path(), ['APP_ENV' => 'testing']);
                $worker->setTimeout(120)->start();
            }
            touch($path.'.ready');
            $responses = [];
            foreach ($workers as $worker) {
                $worker->wait();
                expect($worker->isSuccessful())->toBeTrue('Synthetic producer process must succeed.');
                try {
                    $response = json_decode($worker->getOutput(), true, flags: JSON_THROW_ON_ERROR);
                } catch (JsonException $error) {
                    file_put_contents(base_path('../artifacts/private/day-06/part-b/producer-worker-error.log'), $worker->getOutput().$worker->getErrorOutput());
                    throw $error;
                }
                expect($response)->not->toHaveKey('conflict');
                expect($response)->not->toHaveKey('error');
                $responses[] = $response['result'];
            }

            return $responses;
        };
        expect(array_unique($run('lead')))->toHaveCount(1);
        expect(DB::table('leads')->where('tenant_id', $tenant->id)->count())->toBe(1);
        expect(DB::table('lead_activity')->where('tenant_id', $tenant->id)->where('kind', 'lead.created')->count())->toBe(1);
        $tickets = $run('ticket');
        expect(array_unique($tickets))->toHaveCount(1);
        $fixture['ticket'] = $tickets[0];
        expect(DB::table('support_tickets')->where('tenant_id', $tenant->id)->count())->toBe(1);
        expect(DB::table('support_messages')->where('tenant_id', $tenant->id)->count())->toBe(1);
        expect(DB::table('support_ticket_events')->where('tenant_id', $tenant->id)->count())->toBe(1);
        $run('reply');
        expect(DB::table('support_messages')->where('tenant_id', $tenant->id)->count())->toBe(2);
        expect(DB::table('support_ticket_events')->where('tenant_id', $tenant->id)->count())->toBe(2);
        $client = DB::table('clients')->insertGetId(['tenant_id' => $tenant->id, 'public_id' => (string) Str::ulid(), 'name' => 'Audit client', 'created_by' => $user->id, 'created_at' => now(), 'updated_at' => now()]);
        $contents = "%PDF-1.4\n%%EOF";
        DB::table('client_documents')->insert(['tenant_id' => $tenant->id, 'public_id' => $document, 'client_id' => $client, 'label' => 'Audit document', 'category' => 'other', 'extension' => 'pdf', 'mime' => 'application/pdf', 'size_bytes' => strlen($contents), 'digest' => hash('sha256', $contents), 'uploaded_by' => $user->id, 'state' => 'quarantine', 'created_at' => now(), 'updated_at' => now()]);
        app(ClientDocuments::class)->disk()->put($tenant->id.'/'.$document, $contents);
        expect(count(array_filter($run('scan'))))->toBe(1);
        expect(DB::table('jobs')->where('client_document_scan_key', $job->durableKey())->count())->toBe(1);
        // Model the expiring cache lock while workers are stopped: the durable
        // database claim must still prevent another set of producers adding jobs.
        (new UniqueLock(Cache::store()))->release($job);
        expect(count(array_filter($run('scan'))))->toBe(0);
        expect(DB::table('jobs')->where('client_document_scan_key', $job->durableKey())->count())->toBe(1);
    } finally {
        foreach ($workers as $worker) {
            if ($worker->isRunning()) {
                $worker->stop();
            }
        }
        foreach (DB::table('support_notification_outbox')->where('tenant_id', $tenant->id)->pluck('public_id') as $notification) {
            DB::table('jobs')->where('payload', 'like', '%'.$notification.'%')->delete();
        }
        DB::table('jobs')->where('client_document_scan_key', $job->durableKey())->delete();
        (new UniqueLock(Cache::store()))->release($job);
        app(ClientDocuments::class)->disk()->delete($tenant->id.'/'.$document);
        foreach (['support_notification_outbox', 'support_ticket_events', 'support_reads', 'support_messages', 'support_tickets', 'client_documents', 'clients', 'lead_activity', 'leads', 'lead_statuses', 'memberships'] as $table) {
            DB::table($table)->where('tenant_id', $tenant->id)->delete();
        }
        DB::table('tenants')->where('id', $tenant->id)->where('slug', $slug)->delete();
        DB::table('users')->where('id', $user->id)->where('email', $user->email)->delete();
        @unlink($path.'.ready');
        @unlink($path);
        app(TenantContext::class)->clear();
    }
});
