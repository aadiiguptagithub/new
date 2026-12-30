<?php

use App\Domain\Crm\LeadDirectory;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

test('worked lead counts, outcome filters and export stay within the allowed workspace scope', function () {
    $studio = $this->entitlementFixture();
    $foreign = $this->entitlementFixture();
    $sales = User::factory()->create(['password' => 'acceptance-test-passphrase']);
    $salesMember = DB::table('memberships')->insertGetId([
        'public_id' => (string) Str::ulid(), 'tenant_id' => $studio['tenant']->id, 'user_id' => $sales->id, 'role' => 'sales', 'status' => 'active',
    ]);
    $context = app(TenantContext::class);
    $leads = app(LeadDirectory::class);
    $record = fn ($name, $assignee, $actor) => $leads->record(['name' => $name, 'source' => 'manual', 'assignee_id' => $assignee], (string) Str::uuid(), $actor);
    $owner = DB::table('memberships')->where('tenant_id', $studio['tenant']->id)->where('user_id', $studio['user']->id)->firstOrFail();
    $context->set($studio['tenant']->id);
    $own = $record('Sales worked record', $salesMember, $sales->id);
    $leads->note($own->public_id, $sales->id, 'lead.call', null, ['outcome' => 'no_answer'], (string) Str::uuid());
    $leads->note($own->public_id, $sales->id, 'lead.call', 'Agreed to discuss estimate', ['connection' => 'Connected', 'disposition' => 'Interested'], (string) Str::uuid());
    $pastCallAt = Carbon::now('Asia/Kolkata')->subDays(2)->setTime(12, 0);
    $pastDate = $pastCallAt->toDateString();
    DB::table('lead_activity')->where('tenant_id', $studio['tenant']->id)->where('lead_id', $own->id)
        ->where('kind', 'lead.call')->whereNull('body')->update(['created_at' => $pastCallAt->utc()]);
    $ownerLead = $record('Owner worked record', $owner->id, $studio['user']->id);
    $leads->note($ownerLead->public_id, $studio['user']->id, 'lead.conversation', 'Private owner remark', ['channel' => 'whatsapp'], (string) Str::uuid());
    $record('Untouched record', $owner->id, $studio['user']->id);
    $context->set($foreign['tenant']->id);
    $foreignMember = DB::table('memberships')->where('tenant_id', $foreign['tenant']->id)->value('id');
    $outside = $record('Other workspace record', $foreignMember, $foreign['user']->id);
    $leads->note($outside->public_id, $foreign['user']->id, 'lead.call', null, ['outcome' => 'connected'], (string) Str::uuid());
    $context->clear();

    $this->withCredentials();
    $this->signIntoPanel($studio['user']);
    $url = 'http://app.atelier.test/worked-leads';
    $this->get($url)->assertOk()->assertSee('Sales worked record')->assertSee('Owner worked record')
        ->assertDontSee('Other workspace record')->assertDontSee('Untouched record')
        ->assertViewHas('summary', fn ($summary) => (int) $summary->worked === 2 && (int) $summary->recovered === 1);
    $this->get(route('workspace.leads.call.drawer', ['lead' => $own->public_id, 'from' => 'worked']))
        ->assertOk()->assertSee('name="from_page" value="worked"', false)->assertSee('data-panel-mutation', false);
    $this->get($url.'?outcome=interested')->assertOk()->assertSee('Sales worked record')->assertDontSee('Owner worked record');
    $past = $url.'?window=custom&from='.$pastDate.'&to='.$pastDate;
    $this->get($past.'&outcome=missed')->assertOk()->assertSee('Sales worked record')
        ->assertViewHas('rows', fn ($rows) => $rows->first()->last_remark === null)->assertViewHas('summary', fn ($summary) => (int) $summary->dials === 1 && (int) $summary->connected === 0);
    $this->get($past.'&outcome=interested')->assertOk()->assertDontSee('Sales worked record');
    $this->get($url.'?rep='.$owner->public_id)->assertOk()->assertSee('Owner worked record')->assertDontSee('Sales worked record');
    $csv = $this->get($url.'?export=csv&outcome=interested')->assertDownload('worked-leads-audit.csv')->streamedContent();
    expect($csv)->toContain('Sales worked record')->not->toContain('Owner worked record');
    $full = $this->get($url.'?export=csv&export_scope=complete&outcome=interested')
        ->assertDownload('worked-leads-complete.csv')->streamedContent();
    expect($full)->toContain('Owner worked record')->not->toContain('Other workspace record');

    $this->signIntoPanel($sales);
    $this->get($url.'?rep='.$owner->public_id)->assertOk()->assertSee('Sales worked record')
        ->assertDontSee('Owner worked record')->assertDontSee('Private owner remark');
    $this->get($url.'?export=csv&export_scope=complete')->assertForbidden();
});
