<?php

use App\Domain\Boq\BoqCatalogueService;
use App\Domain\Boq\BoqTemplateService;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\BoqSubscriptionFixture;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! app()->environment('testing') || ! str_ends_with(DB::connection()->getDatabaseName(), '_test')) {
    throw new RuntimeException('Isolated test MySQL required.');
}
$filename = getenv('BOQ_CALCULATION_FIXTURE') ?: 'd4d-browser-local.json';
if (! preg_match('/\Ad4d-(?:browser|race)-[a-z0-9-]+\.json\z/', $filename)) {
    throw new RuntimeException('Unexpected fixture filename');
}
$path = base_path('../.tools/'.$filename);
if (($argv[1] ?? '') === 'cleanup-orphans') {
    $orphans = DB::table('tenants')->where('slug', 'like', 'd4d-browser-%')->get(['id', 'slug']);
    foreach ($orphans as $tenant) {
        DB::transaction(function () use ($tenant): void {
            $userIds = DB::table('memberships')->where('tenant_id', $tenant->id)->pluck('user_id')->all();
            if ($userIds !== []) {
                DB::table('sessions')->where('panel', 'workspace')->whereIn('user_id', $userIds)->delete();
            }
            DB::table('boq_template_lines')->where('tenant_id', $tenant->id)->update(['current_calculation_id' => null]);
            foreach (['boq_quotation_deliveries', 'boq_quotation_events', 'boq_quotations', 'boq_quotation_sequences', 'boq_workspace_versions', 'boq_line_calculations', 'boq_template_requests', 'boq_template_lines', 'boq_template_groups', 'boq_templates'] as $table) {
                if (Schema::hasTable($table)) {
                    DB::table($table)->where('tenant_id', $tenant->id)->delete();
                }
            }
            DB::table('boq_catalogue_items')->where('tenant_id', $tenant->id)->update(['current_version_id' => null]);
            foreach (['boq_catalogue_item_versions', 'boq_catalogue_items', 'boq_subcategories', 'boq_units', 'boq_categories', 'saas_email_outbox', 'renewal_work', 'platform_work_tasks', 'subscription_period_grants', 'quota_claims', 'subscription_events', 'entitlement_usage', 'tenant_subscriptions', 'memberships'] as $table) {
                if (Schema::hasTable($table)) {
                    DB::table($table)->where('tenant_id', $tenant->id)->delete();
                }
            }
            DB::table('tenants')->where('id', $tenant->id)->delete();
            if ($userIds !== []) {
                DB::table('users')->whereIn('id', $userIds)->where('email', 'like', 'd4d-browser-%@example.test')->delete();
            }
        });
    }
    echo 'Orphan fixture cleanup passed: '.$orphans->count();
    exit;
}
if (($argv[1] ?? '') === 'cleanup') {
    $fixture = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    $tenant = DB::table('tenants')->where('id', $fixture['tenant_id'])->where('slug', $fixture['slug'])->firstOrFail();
    if (! str_starts_with($tenant->slug, 'd4d-browser-')) {
        throw new RuntimeException('Unexpected fixture scope');
    }
    DB::transaction(function () use ($tenant, $fixture): void {
        DB::table('sessions')->where('panel', 'workspace')->where('user_id', $fixture['user_id'])->delete();
        DB::table('boq_template_lines')->where('tenant_id', $tenant->id)->update(['current_calculation_id' => null]);
        foreach (['boq_workspace_versions', 'boq_line_calculations', 'boq_template_requests', 'boq_template_lines', 'boq_template_groups', 'boq_templates'] as $table) {
            DB::table($table)->where('tenant_id', $tenant->id)->delete();
        }
        DB::table('boq_catalogue_items')->where('tenant_id', $tenant->id)->update(['current_version_id' => null]);
        foreach (['boq_catalogue_item_versions', 'boq_catalogue_items', 'boq_units', 'boq_categories', 'memberships'] as $table) {
            DB::table($table)->where('tenant_id', $tenant->id)->delete();
        }
        BoqSubscriptionFixture::cleanup($tenant->id, $fixture);
        DB::table('tenants')->where('id', $tenant->id)->delete();
        DB::table('users')->where('id', $fixture['user_id'])->where('email', $fixture['email'])->delete();
    });
    unlink($path);
    echo 'Fixture cleanup passed';
    exit;
}
if (is_file($path)) {
    throw new RuntimeException('Existing fixture file requires cleanup first.');
}
$fixture = DB::transaction(function (): array {
    $slug = 'd4d-browser-'.Str::lower((string) Str::ulid());
    $password = bin2hex(random_bytes(24));
    $tenant = Tenant::create(['name' => 'D4-D isolated browser', 'slug' => $slug]);
    $subscription = BoqSubscriptionFixture::start($tenant);
    $user = User::factory()->create(['email' => $slug.'@example.test', 'password' => $password, 'email_verified_at' => now()]);
    DB::table('memberships')->insert(['tenant_id' => $tenant->id, 'user_id' => $user->id, 'public_id' => (string) Str::ulid(), 'role' => 'owner', 'status' => 'active']);
    app(TenantContext::class)->set($tenant->id);
    $catalogue = app(BoqCatalogueService::class);
    $category = $catalogue->createCategory(['name' => 'Measurement']);
    $unit = $catalogue->createUnit(['code' => 'sqft', 'name' => 'Square feet', 'measurement_type' => 'area']);
    $item = $catalogue->createItem($user, ['name' => 'Browser measured item', 'code' => 'BROWSER', 'category' => $category->public_id, 'unit' => $unit->public_id, 'material_rate' => '100', 'labour_rate' => '20']);
    $templates = app(BoqTemplateService::class);
    $scope = $templates->mutate('create', ['name' => 'Browser room', 'kind' => 'template', 'type' => 'room', 'request_key' => (string) Str::uuid()]);
    $group = $templates->mutate('group', ['name' => 'Room', 'type' => 'room', 'revision' => 1, 'request_key' => (string) Str::uuid()], $scope['document']);
    $line = $templates->mutate('line', ['group' => $group['group'], 'catalogue_version' => $item->currentVersion->public_id, 'quantity' => '1', 'revision' => 2, 'request_key' => (string) Str::uuid()], $scope['document']);
    app(TenantContext::class)->clear();

    return ['tenant_id' => $tenant->id, 'user_id' => $user->id, 'slug' => $slug, 'email' => $user->email, 'password' => $password,
        'scope' => $scope['document'], 'line' => $line['line']] + $subscription;
});
file_put_contents($path, json_encode($fixture, JSON_THROW_ON_ERROR));
echo 'Isolated fixture ready';
