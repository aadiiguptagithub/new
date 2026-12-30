<?php

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

test('SaaS Admin endpoints enforce pagination bounds and stay fast under 500-row MySQL load', function () {
    $fixture = $this->entitlementFixture(false);
    $owner = $fixture['actor'];
    $this->withCredentials();
    $this->signIntoPanel($owner);

    $plan = DB::table('plans')->whereNotNull('published_version_id')->firstOrFail();
    $versionId = (int) $plan->published_version_id;
    $now = now();

    $tenantRows = [];
    for ($i = 1; $i <= 500; $i++) {
        $tenantRows[] = [
            'public_id' => (string) Str::ulid(),
            'name' => sprintf('Load Studio %03d', $i),
            'slug' => 'load-studio-'.$i.'-'.Str::lower(Str::random(6)),
            'status' => $i % 10 === 0 ? 'suspended' : 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }
    DB::table('tenants')->insert($tenantRows);
    $tenantIds = DB::table('tenants')->where('name', 'like', 'Load Studio %')->pluck('id')->all();

    $subRows = [];
    $invoiceRows = [];
    $auditRows = [];
    $ticketRows = [];
    foreach ($tenantIds as $idx => $tid) {
        $subRows[] = [
            'public_id' => (string) Str::ulid(),
            'tenant_id' => $tid,
            'plan_id' => $plan->id,
            'plan_version_id' => $versionId,
            'status' => $idx % 3 === 0 ? 'trial' : 'active',
            'cycle' => 'monthly',
            'starts_at' => $now->copy()->subDays(5),
            'ends_at' => $now->copy()->addDays(25),
            'grace_ends_at' => $now->copy()->addDays(32),
            'created_by' => $owner->id,
            'created_at' => $now,
            'updated_at' => $now,
        ];
        $invoiceRows[] = [
            'number' => 'ABQ-MN-LOAD'.str_pad((string) ($idx + 1), 6, '0', STR_PAD_LEFT),
            'tenant_id' => $tid,
            'plan_version_id' => $versionId,
            'company_name' => 'Load Studio '.($idx + 1),
            'plan_name' => 'Load Plan',
            'source' => 'manual',
            'source_id' => $idx + 900001,
            'channel' => 'cash',
            'cycle' => 'monthly',
            'amount_minor' => 99900,
            'currency' => 'INR',
            'issued_at' => $now,
        ];
        $auditRows[] = [
            'public_id' => (string) Str::ulid(),
            'actor_id' => $owner->id,
            'action' => 'load.probe',
            'subject' => 'tenant:'.$tid,
            'created_at' => $now,
        ];
        if ($idx < 250) {
            $ticketRows[] = [
                'public_id' => (string) Str::ulid(),
                'tenant_id' => $tid,
                'created_by' => $fixture['user']->id,
                'request_key' => (string) Str::uuid(),
                'request_hash' => hash('sha256', 'load-ticket-'.$idx),
                'subject' => 'Load ticket '.$idx,
                'state' => 'open',
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
    }
    DB::table('tenant_subscriptions')->insert($subRows);
    DB::table('saas_invoices')->insert($invoiceRows);
    DB::table('platform_audit_events')->insert($auditRows);
    DB::table('support_tickets')->insert($ticketRows);

    $routes = [
        'dashboard' => 'http://admin.atelier.test/',
        'companies' => 'http://admin.atelier.test/companies?per_page=100',
        'subscriptions' => 'http://admin.atelier.test/subscriptions?per_page=100',
        'invoices' => 'http://admin.atelier.test/invoices',
        'reports' => 'http://admin.atelier.test/reports',
        'audit' => 'http://admin.atelier.test/audit',
        'tickets' => 'http://admin.atelier.test/tickets',
        'renewals' => 'http://admin.atelier.test/renewals?per_page=100',
    ];

    $metrics = [];
    foreach ($routes as $name => $url) {
        DB::enableQueryLog();
        DB::flushQueryLog();
        $start = microtime(true);
        $this->get($url)->assertOk();
        $ms = round((microtime(true) - $start) * 1000, 2);
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $metrics[$name] = ['ms' => $ms, 'queries' => $queries];
        expect($queries)->toBeLessThanOrEqual(15);
    }

    // Verify per_page > 100 is rejected on bounded endpoints
    $this->getJson('http://admin.atelier.test/companies?per_page=101')->assertUnprocessable();
    $this->getJson('http://admin.atelier.test/subscriptions?per_page=101')->assertUnprocessable();
    $this->getJson('http://admin.atelier.test/renewals?per_page=101')->assertUnprocessable();

    fwrite(STDERR, "\nSAAS_ADMIN_LOAD_METRICS=".json_encode($metrics, JSON_THROW_ON_ERROR)."\n");
});
