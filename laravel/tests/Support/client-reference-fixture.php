<?php

use App\Domain\Boq\BoqCalculations;
use App\Domain\Boq\BoqWorkspace;
use App\Domain\Crm\LeadDirectory;
use App\Domain\Crm\LeadForms;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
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
    throw new RuntimeException('A unique frontend fixture filename is required.');
}
$path = base_path('../.tools/'.$filename);
$environment = ['APP_ENV' => 'testing', 'BOQ_CALCULATION_FIXTURE' => $filename];
$mode = $argv[1] ?? 'setup';
if ($mode === 'cleanup') {
    $fixture = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    DB::table('tenants')->where('id', $fixture['tenant_id'])->where('slug', $fixture['slug'])->firstOrFail();
    if (! str_starts_with($fixture['slug'], 'd4d-browser-')) {
        throw new RuntimeException('Unexpected fixture tenant.');
    }
    foreach (DB::table('boq_quotation_deliveries')->where('tenant_id', $fixture['tenant_id'])->pluck('public_id') as $deliveryId) {
        DB::table('jobs')->where('payload', 'like', '%'.$deliveryId.'%')->delete();
        DB::table('failed_jobs')->where('payload', 'like', '%'.$deliveryId.'%')->delete();
    }
    File::deleteDirectory(storage_path('app/private/quotations/'.(int) $fixture['tenant_id']));
    DB::transaction(function () use ($fixture): void {
        DB::table('boq_quotation_deliveries')->where('tenant_id', $fixture['tenant_id'])->delete();
        DB::table('boq_quotation_events')->where('tenant_id', $fixture['tenant_id'])->delete();
        foreach (DB::table('boq_quotations')->where('tenant_id', $fixture['tenant_id'])->orderByDesc('id')->pluck('id') as $quoteId) {
            DB::table('boq_quotations')->where('tenant_id', $fixture['tenant_id'])->where('id', $quoteId)->delete();
        }
        DB::table('boq_quotation_sequences')->where('tenant_id', $fixture['tenant_id'])->delete();
        DB::table('boq_template_lines')->where('tenant_id', $fixture['tenant_id'])->update(['current_calculation_id' => null]);
        DB::table('boq_template_groups')->where('tenant_id', $fixture['tenant_id'])->update(['parent_id' => null]);
        foreach (['boq_workspace_versions', 'boq_line_calculations', 'boq_template_requests', 'boq_template_lines', 'boq_template_groups', 'boq_templates'] as $table) {
            DB::table($table)->where('tenant_id', $fixture['tenant_id'])->delete();
        }
        foreach (['lead_form_responses', 'lead_questionnaire_shares', 'lead_tasks', 'lead_activity', 'lead_form_versions', 'lead_forms', 'leads', 'lead_statuses'] as $table) {
            DB::table($table)->where('tenant_id', $fixture['tenant_id'])->delete();
        }
    });
    $cleanup = new Process([PHP_BINARY, 'tests/Support/boq-calculation-browser-fixture.php', 'cleanup'], base_path(), $environment);
    $cleanup->mustRun();
    if ($cleanup->getOutput() !== 'Fixture cleanup passed') {
        throw new RuntimeException('Base fixture cleanup failed.');
    }
    echo 'Client fixture cleanup passed';
    exit;
}
$setup = new Process([PHP_BINARY, 'tests/Support/boq-calculation-browser-fixture.php', 'setup'], base_path(), $environment);
$setup->mustRun();
if ($setup->getOutput() !== 'Isolated fixture ready') {
    throw new RuntimeException('Base fixture setup failed.');
}
$fixture = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
DB::table('tenants')->where('id', $fixture['tenant_id'])->update(['name' => 'Atelier Reference Studio']);
DB::table('users')->where('id', $fixture['user_id'])->update(['name' => 'UI Review Owner']);
app(TenantContext::class)->set($fixture['tenant_id']);
try {
    DB::transaction(function () use (&$fixture): void {
        $lead = app(LeadDirectory::class)->record(['name' => 'Reference UI enquiry', 'phone' => '+910000000001', 'email' => 'ui-enquiry@example.test', 'source' => 'manual', 'requirements' => 'Interior design requirements'], 'manual:'.Str::uuid(), $fixture['user_id']);
        $form = app(LeadForms::class)->publish(['kind' => 'lead', 'title' => 'Interior enquiry', 'fields' => [['key' => 'field_1', 'label' => 'Project scope', 'type' => 'textarea', 'required' => true, 'options' => []]], 'origins' => ['http://app.atelier.test:18084'], 'theme' => 'orange']);
        $fixture['lead'] = $lead->public_id;
        $fixture['form'] = $form->public_id;
        if (getenv('QUOTATION_FIXTURE') === '1') {
            DB::table('boq_templates')->where('tenant_id', $fixture['tenant_id'])->where('public_id', $fixture['scope'])->update(['kind' => 'scope', 'lead_id' => $lead->id]);
            $actor = User::findOrFail($fixture['user_id']);
            app(BoqCalculations::class)->save($actor, $fixture['scope'], $fixture['line'], ['request_key' => (string) Str::uuid(), 'revision' => 3, 'method' => 'manual', 'rows' => [['Q' => '10']], 'waste_percent' => '10', 'markup_percent' => '25', 'discount_percent' => '10', 'tax_percent' => '18']);
            $snapshot = app(BoqWorkspace::class)->mutate($actor, $fixture['scope'], 'snapshot', ['request_key' => (string) Str::uuid(), 'revision' => 4]);
            $fixture['version'] = $snapshot['version'];
        }
    });
    file_put_contents($path, json_encode($fixture, JSON_THROW_ON_ERROR));
    echo 'Client fixture ready';
} finally {
    app(TenantContext::class)->clear();
}
