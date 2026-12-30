<?php

use App\Domain\Entitlements\StorageAllowance;
use App\Domain\Platform\Actions\RecordPlatformAudit;
use App\Support\AuditLabel;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

const PHASE_E_ADMIN = 'http://admin.atelier.test';

test('activity is shown in plain words instead of audit codes', function () {
    expect(AuditLabel::for('settings.updated'))->toBe('Settings changed')
        ->and(AuditLabel::for('company.access.revealed'))->toBe('Login IDs viewed by SaaS Admin')
        ->and(AuditLabel::for('some.new_action-code'))->toBe('Some new action code');

    $fixture = $this->entitlementFixture();
    $audit = app(RecordPlatformAudit::class);
    $audit->handle($fixture['actor']->id, 'company.status', $fixture['tenant']->public_id, (int) $fixture['tenant']->id);
    $audit->handle($fixture['actor']->id, 'settings.updated', 'general');

    $this->signIntoPanel($fixture['actor']);
    $this->get(PHASE_E_ADMIN.'/')->assertOk()->assertSee('Settings changed')->assertDontSee('settings.updated')->assertDontSee(' UTC</time>', false);
    $this->get(PHASE_E_ADMIN.'/companies/'.$fixture['tenant']->public_id)->assertOk()
        ->assertSee('Company access changed')->assertDontSee('<code>company.status</code>', false);
});

test('storage is shown in plain decimal units and old binary plan values are converted', function () {
    expect(StorageAllowance::label(150000000))->toBe('150 MB')
        ->and(StorageAllowance::label(5000000000))->toBe('5 GB')
        ->and(StorageAllowance::label(261548))->toBe('262 KB');

    $fixture = $this->entitlementFixture();
    $version = (int) $fixture['plan']->latest_version_id;
    $bytes = fn (): int => (int) DB::table('plan_versions')->where('id', $version)->value('storage_limit_bytes');
    $migration = require database_path('migrations/2026_12_22_000013_store_plan_storage_in_decimal_units.php');
    foreach ([5368709120 => 5000000000, 157286400 => 150000000, 250000000 => 250000000, 5000000000 => 5000000000] as $saved => $expected) {
        DB::table('plan_versions')->where('id', $version)->update(['storage_limit_bytes' => $saved]);
        $migration->up();
        expect($bytes())->toBe($expected);
    }

    DB::table('entitlement_usage')->updateOrInsert(['tenant_id' => $fixture['tenant']->id, 'resource' => 'storage'], ['used' => 261548]);
    $this->signIntoPanel($fixture['actor']);
    $this->get(PHASE_E_ADMIN.'/companies/'.$fixture['tenant']->public_id)->assertOk()->assertSee('262 KB / 5 GB');
    $this->get(PHASE_E_ADMIN.'/plans/'.$fixture['plan']->public_id)->assertOk()->assertSee('5 GB')->assertDontSee('5.37 GB');
    $this->get(PHASE_E_ADMIN.'/subscriptions?company='.$fixture['tenant']->public_id)->assertOk()->assertSee('3 projects · 5 GB');
});

test('plan screens show quarterly and half-yearly prices and give every field its own label', function () {
    $fixture = $this->entitlementFixture();
    $plan = $fixture['plan'];
    DB::table('plan_versions')->where('id', $plan->latest_version_id)->update(['quarterly_amount_minor' => 27000, 'half_yearly_amount_minor' => 0]);
    $this->signIntoPanel($fixture['actor']);

    $this->get(PHASE_E_ADMIN.'/plans?search='.$plan->code)->assertOk()
        ->assertSee('₹270.00 / 3 months')->assertSee('₹600.00 / 6 months');
    $this->get(PHASE_E_ADMIN.'/plans/'.$plan->public_id)->assertOk()
        ->assertSee('3 mo ₹270.00 · 6 mo ₹600.00')
        ->assertSee('<label for="version-monthly_price">', false)->assertSee('id="version-monthly_price"', false)
        ->assertSee('<label for="edit-storage_limit_gb">', false)->assertSee('id="edit-storage_limit_gb"', false)
        ->assertDontSee('id="monthly_price"', false);
    $this->get(PHASE_E_ADMIN.'/subscriptions')->assertOk()
        ->assertSee('id="trial-grace-days"', false)->assertSee('id="renew-grace-days"', false)->assertDontSee('id="grace_days"', false);
});

test('the refunds page has its own sidebar item and a missing page shows the app error page', function () {
    $fixture = $this->entitlementFixture(false);
    $this->signIntoPanel($fixture['actor']);

    $html = $this->get(PHASE_E_ADMIN.'/refunds')->assertOk()->getContent();
    expect(preg_match_all('/<a class="nav-link" href="[^"]*"\s+aria-current="page"/', $html))->toBe(1)
        ->and(preg_match('/<a class="nav-link" href="[^"]*\/refunds"\s+aria-current="page"/', $html))->toBe(1);
    $html = $this->get(PHASE_E_ADMIN.'/invoices')->assertOk()->getContent();
    expect(preg_match('/<a class="nav-link" href="[^"]*\/refunds"\s+aria-current="page"/', $html))->toBe(0)
        ->and(preg_match_all('/<a class="nav-link" href="[^"]*"\s+aria-current="page"/', $html))->toBe(1);

    $this->get(PHASE_E_ADMIN.'/no-such-page-here')->assertNotFound()->assertSee('Page not found')->assertDontSee('<style', false);
});
