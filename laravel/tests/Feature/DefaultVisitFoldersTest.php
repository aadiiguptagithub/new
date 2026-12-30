<?php

use App\Domain\Crm\SiteVisitAttachments;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

test('visits get interior folders once and preserve renamed, deleted and existing folders', function () {
    $fixture = $this->entitlementFixture();
    $tenant = (int) $fixture['tenant']->id;
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $base = 'http://app.atelier.test';
    $lead = $this->postJson($base.'/api/v1/leads', [
        'name' => 'Interior folder visit', 'phone' => '+919876503812', 'source' => 'manual', 'request_key' => (string) Str::uuid(),
    ])->assertCreated()->json('data.id');
    $task = $this->postJson($base.'/api/v1/leads/'.$lead.'/tasks', [
        'kind' => 'site_visit', 'starts_at' => now()->addDay()->format('Y-m-d\TH:i'),
        'assignee' => DB::table('memberships')->where('tenant_id', $tenant)->value('public_id'),
        'location' => 'Interior site', 'request_key' => (string) Str::uuid(),
    ])->assertCreated()->json('data.id');
    $taskId = (int) DB::table('lead_tasks')->where('public_id', $task)->value('id');
    $folders = fn () => DB::table('visit_folders')->where('tenant_id', $tenant)->where('task_id', $taskId);
    expect($folders()->pluck('name')->all())->toEqualCanonicalizing(SiteVisitAttachments::DEFAULT_FOLDERS);
    $measurement = $folders()->where('name', 'Measurements')->value('public_id');
    $photos = $folders()->where('name', 'Site Photos')->value('public_id');
    $url = $base.'/site-visits/'.$lead.'/'.$task;
    $this->patchJson($url.'/folders/'.$measurement, ['name' => 'Site Measurements'])->assertOk();
    $this->deleteJson($url.'/folders/'.$photos)->assertOk();
    $this->get($url.'?section=files')->assertOk()->assertSee('Site Measurements');
    $this->get($url.'?section=files')->assertOk();
    expect($folders()->count())->toBe(5)
        ->and($folders()->whereIn('name', ['Measurements', 'Site Photos'])->exists())->toBeFalse();

    // Simulate a legacy visit with one existing default and one custom folder.
    $folders()->delete();
    DB::table('lead_tasks')->where('id', $taskId)->update(['default_folders_created_at' => null]);
    foreach (['Measurements', 'Kitchen'] as $name) {
        DB::table('visit_folders')->insert([
            'public_id' => (string) Str::ulid(), 'tenant_id' => $tenant, 'task_id' => $taskId,
            'name' => $name, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
    $existingId = $folders()->where('name', 'Measurements')->value('public_id');
    $other = $this->entitlementFixture();
    app(TenantContext::class)->set((int) $other['tenant']->id);
    app(SiteVisitAttachments::class)->ensureDefaultFolders([$taskId]);
    expect($folders()->count())->toBe(2);
    app(TenantContext::class)->set($tenant);
    app(SiteVisitAttachments::class)->folders([$taskId]);
    app(SiteVisitAttachments::class)->folders([$taskId]);
    expect($folders()->count())->toBe(7)
        ->and($folders()->where('name', 'Measurements')->value('public_id'))->toBe($existingId)
        ->and($folders()->where('name', 'Kitchen')->exists())->toBeTrue();
});
