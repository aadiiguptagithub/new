<?php

use App\Domain\Boq\BoqQuotations;
use App\Domain\Crm\ClientDocuments;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! app()->environment('testing') || ! str_ends_with(DB::connection()->getDatabaseName(), '_test')) {
    throw new RuntimeException('Existing isolated MySQL test schema required.');
}
$filename = getenv('BOQ_CALCULATION_FIXTURE') ?: '';
if (! preg_match('/\Ad4d-browser-client-reference-[a-z0-9]+\.json\z/', $filename)) {
    throw new RuntimeException('Unexpected fixture path.');
}
$path = base_path('../.tools/'.$filename);
$environment = ['APP_ENV' => 'testing', 'BOQ_CALCULATION_FIXTURE' => $filename, 'QUOTATION_FIXTURE' => '1'];
$mode = $argv[1] ?? '';
if ($mode === 'verify') {
    $fixture = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    $tenant = DB::table('tenants')->where('id', $fixture['tenant_id'])->where('slug', $fixture['slug'])->firstOrFail();
    $counts = [];
    foreach (['clients', 'projects', 'lead_conversions'] as $table) {
        $counts[$table] = DB::table($table)->where('tenant_id', $tenant->id)->count();
    }
    $counts['lead_history'] = DB::table('lead_activity')->where('tenant_id', $tenant->id)->where('kind', 'lead.converted')->count();
    $counts['project_usage'] = DB::table('entitlement_usage')->where('tenant_id', $tenant->id)->where('resource', 'projects')->value('used');
    echo json_encode($counts, JSON_THROW_ON_ERROR);
    exit;
}
if ($mode === 'cleanup') {
    $fixture = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    $tenant = DB::table('tenants')->where('id', $fixture['tenant_id'])->where('slug', $fixture['slug'])->firstOrFail();
    if (! str_starts_with($tenant->slug, 'd4d-browser-')) {
        throw new RuntimeException('Unexpected fixture tenant.');
    }
    DB::transaction(function () use ($tenant): void {
        foreach (DB::table('client_documents')->where('tenant_id', $tenant->id)->get(['public_id']) as $document) {
            app(ClientDocuments::class)->disk()->delete($tenant->id.'/'.$document->public_id);
            DB::table('jobs')->where('payload', 'like', '%'.$document->public_id.'%')->delete();
            DB::table('failed_jobs')->where('payload', 'like', '%'.$document->public_id.'%')->delete();
        }
        foreach (DB::table('support_notification_outbox')->where('tenant_id', $tenant->id)->get(['public_id']) as $notification) {
            DB::table('jobs')->where('payload', 'like', '%'.$notification->public_id.'%')->delete();
            DB::table('failed_jobs')->where('payload', 'like', '%'.$notification->public_id.'%')->delete();
        }
        foreach (['support_notification_outbox', 'support_ticket_events', 'support_reads', 'support_messages', 'support_tickets', 'client_document_events', 'client_documents', 'workspace_settings', 'lead_conversions', 'projects', 'clients'] as $table) {
            DB::table($table)->where('tenant_id', $tenant->id)->delete();
        }
    });
    @unlink($path.'.ready');
    $cleanup = new Process([PHP_BINARY, 'tests/Support/client-reference-fixture.php', 'cleanup'], base_path(), $environment);
    $cleanup->setTimeout(120)->mustRun();
    if ($cleanup->getOutput() !== 'Client fixture cleanup passed') {
        throw new RuntimeException('Parent fixture cleanup failed.');
    }
    echo 'Conversion fixture cleanup passed';
    exit;
}
if ($mode !== 'setup' || is_file($path)) {
    throw new RuntimeException('Unexpected or existing fixture.');
}
$setup = new Process([PHP_BINARY, 'tests/Support/client-reference-fixture.php', 'setup'], base_path(), $environment);
$setup->setTimeout(120)->mustRun();
if ($setup->getOutput() !== 'Client fixture ready') {
    throw new RuntimeException('Parent fixture setup failed.');
}
$fixture = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
app(TenantContext::class)->set($fixture['tenant_id']);
try {
    $actor = User::findOrFail($fixture['user_id']);
    $quote = app(BoqQuotations::class)->create($actor, $fixture['version'], ['request_key' => (string) Str::uuid()]);
    DB::table('boq_quotations')->where('public_id', $quote['quotation'])->update(['status' => 'sent', 'sent_at' => now(), 'revision' => 2]);
    app(BoqQuotations::class)->transition($actor, $quote['quotation'], 'accept', ['revision' => 2, 'request_key' => (string) Str::uuid()]);
    $fixture['quotation'] = $quote['quotation'];
    $fixture['conversion_input'] = ['project_name' => 'Conversion acceptance project', 'revision' => 3,
        'lead_revision' => DB::table('leads')->where('tenant_id', $fixture['tenant_id'])->where('public_id', $fixture['lead'])->value('revision')];
    file_put_contents($path, json_encode($fixture, JSON_THROW_ON_ERROR));
    echo 'Conversion fixture ready';
} finally {
    app(TenantContext::class)->clear();
}
