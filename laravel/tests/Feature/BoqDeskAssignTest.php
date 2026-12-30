<?php

// Phase 5 · the BOQ desk.
//  1. A new role, BOQ Lead, and a new right, "Assign BOQ Makers & approve quotations". Owner and Manager hold it too.
//  2. Whoever runs the desk gives a handed-over lead to a BOQ Maker: an active member who can build BOQs.
//  3. A BOQ Maker opens only the leads given to them, and loses a lead the moment it is given to someone else.
//     The template library stays open to them. Everyone else sees what they saw before.
//  4. The BOQ Builder list is the desk: client, call button, who asked, the maker and the stage of each lead.
// Every rule is checked with several cases; the expected result of each case is written out in its dataset.

use App\Domain\Boq\BoqDesk;
use App\Domain\Identity\Permission;
use App\Domain\Tenancy\WorkspaceRoles;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BoqDeskFixture as Desk;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;
use Tests\TestCase;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

/** A membership as the permission check reads it. */
function deskMembership(string $role, ?array $custom = null): object
{
    return (object) ['role' => $role, 'custom_role_permissions' => $custom === null ? null : json_encode($custom)];
}

// ---------------------------------------------------------------- 1. the role and the right

it('gives each role the right BOQ permissions', function (string $role, ?array $custom, bool $runsDesk, bool $builds, bool $views): void {
    $member = deskMembership($role, $custom);

    expect(Permission::LeadBoq->allowedForMembership($member))->toBe($runsDesk)
        ->and(BoqDesk::runs($member))->toBe($runsDesk)
        ->and(Permission::EditBoq->allowedForMembership($member))->toBe($builds)
        ->and(Permission::ViewBoq->allowedForMembership($member))->toBe($views);
})->with([
    'Owner runs the desk' => ['owner', null, true, true, true],
    'Manager runs the desk' => ['manager', null, true, true, true],
    'BOQ Lead runs the desk' => ['boq_lead', null, true, true, true],
    'Estimator builds only' => ['estimator', null, false, true, true],
    'Viewer reads only' => ['viewer', null, false, false, true],
    'Sales has no BOQ right' => ['sales', null, false, false, false],
    'Site Visitor has no BOQ right' => ['site_visitor', null, false, false, false],
    'Site Visitor Lead has no BOQ right' => ['site_visitor_lead', null, false, false, false],
    'custom role: desk right only still reads BOQs' => ['sales', ['boq.lead'], true, false, true],
    'custom role: build right only' => ['sales', ['boq.edit'], false, true, true],
    'custom role: build + desk' => ['sales', ['boq.edit', 'boq.lead'], true, true, true],
    'custom role: leads only' => ['estimator', ['leads.edit'], false, false, false],
    'an unknown role has nothing' => ['intern', null, false, false, false],
]);

it('does not let a BOQ Lead touch what is not BOQ work', function (string $permission): void {
    expect(Permission::from($permission)->allowedForMembership(deskMembership('boq_lead')))->toBeFalse();
})->with(['leads.edit', 'leads.view_all', 'leads.delete', 'quotation.finalize', 'team.manage', 'company.manage', 'site_visits.assign', 'site_visits.review']);

it('offers the BOQ Lead role and the new right on the team page', function (): void {
    $studio = Desk::studio($this);
    Desk::as($this, $studio, 'owner');

    expect(WorkspaceRoles::BUILTIN_ROLES)->toHaveKey('boq_lead')
        ->and(Permission::workspaceCatalog())->toHaveKey('boq.lead');
    $this->get(Desk::APP.'/settings/team-and-roles')->assertOk()
        ->assertSee('BOQ Lead')->assertSee('Assign BOQ Makers &amp; approve quotations', false);
});

it('shows the role name in the sidebar', function (string $who, string $label): void {
    $studio = Desk::studio($this);
    Desk::as($this, $studio, $who);

    $this->get(Desk::APP.'/boqs')->assertOk()->assertSee($label);
})->with([
    'BOQ Lead' => ['bela', 'BOQ Lead'],
    'Estimator' => ['esha', 'Estimator'],
]);

// ---------------------------------------------------------------- 2. giving a lead to a maker

it('lets only the desk give a BOQ to a maker', function (string $who, int $status): void {
    $studio = Desk::studio($this);
    $studio['dina'] = Desk::member($studio['tenant'], 'sales', 'Dina DeskOnly', ['boq.lead']);
    $studio['bina'] = Desk::member($studio['tenant'], 'sales', 'Bina BuildOnly', ['boq.edit']);
    $lead = Desk::lead($studio, 'Assign Matrix');
    Desk::as($this, $studio, $who);

    $this->post($lead->boqUrl.'/maker', ['maker' => $studio['esha']->public_id])->assertStatus($status);

    expect(DB::table('lead_boq_assignments')->where('lead_id', $lead->id)->where('maker_id', $studio['esha']->id)->exists())->toBe($status === 302);
})->with([
    'Owner' => ['owner', 302],
    'Manager' => ['mona', 302],
    'BOQ Lead' => ['bela', 302],
    'custom role with the desk right' => ['dina', 302],
    'Estimator cannot' => ['esha', 403],
    'custom role that only builds cannot' => ['bina', 403],
    'Sales cannot' => ['sara', 403],
    'Viewer cannot' => ['vera', 403],
    'Site Visitor cannot' => ['vik', 403],
    'Site Visitor Lead cannot' => ['lila', 403],
]);

it('accepts as maker only an active member who can build BOQs', function (string $target, bool $accepted): void {
    $studio = Desk::studio($this);
    $studio['bina'] = Desk::member($studio['tenant'], 'sales', 'Bina BuildOnly', ['boq.edit']);
    $studio['dina'] = Desk::member($studio['tenant'], 'sales', 'Dina DeskOnly', ['boq.lead']);
    $studio['gone'] = Desk::member($studio['tenant'], 'estimator', 'Gone Estimator');
    DB::table('memberships')->where('id', $studio['gone']->id)->update(['status' => 'suspended']);
    $studio['blocked'] = Desk::member($studio['tenant'], 'estimator', 'Blocked Estimator');
    DB::table('users')->where('id', $studio['blocked']->user->id)->update(['status' => 'suspended']);
    $other = Desk::studio($this);
    $studio['outsider'] = $other['esha'];
    $lead = Desk::lead($studio, 'Maker Matrix');
    Desk::as($this, $studio, 'bela');

    $response = $this->postJson($lead->boqUrl.'/maker', ['maker' => $studio[$target]->public_id]);

    $accepted ? $response->assertOk()->assertJsonPath('maker', $studio[$target]->user->name)
        : $response->assertStatus(422)->assertJsonPath('errors.maker.0', 'Choose an active team member who can build BOQs.');
    expect(DB::table('lead_boq_assignments')->where('lead_id', $lead->id)->whereNotNull('maker_id')->exists())->toBe($accepted);
})->with([
    'an Estimator' => ['esha', true],
    'another Estimator' => ['ekta', true],
    'the BOQ Lead' => ['bela', true],
    'a Manager' => ['mona', true],
    'the Owner' => ['owner', true],
    'a custom role that builds BOQs' => ['bina', true],
    'a custom role that only runs the desk' => ['dina', false],
    'Sales' => ['sara', false],
    'a Viewer' => ['vera', false],
    'a Site Visitor' => ['vik', false],
    'a suspended membership' => ['gone', false],
    'a suspended account' => ['blocked', false],
    'an Estimator of another studio' => ['outsider', false],
]);

it('refuses a maker reference that is not an id', function (mixed $maker): void {
    $studio = Desk::studio($this);
    $lead = Desk::lead($studio, 'Bad Maker');
    Desk::as($this, $studio, 'bela');

    $this->postJson($lead->boqUrl.'/maker', ['maker' => $maker])->assertStatus(422)->assertJsonValidationErrors('maker');
    expect(DB::table('lead_boq_assignments')->where('lead_id', $lead->id)->exists())->toBeFalse();
})->with(['a name' => ['Esha Estimator'], 'a number' => [42], 'a list' => [['x']], 'a short id' => ['01ARZ3NDEK']]);

it('refuses another studio id in the form', function (): void {
    $studio = Desk::studio($this);
    $lead = Desk::lead($studio, 'Tenant Field');
    Desk::as($this, $studio, 'bela');

    $this->postJson($lead->boqUrl.'/maker', ['maker' => $studio['esha']->public_id, 'tenant_id' => 1])->assertStatus(422)->assertJsonValidationErrors('tenant_id');
    expect(DB::table('lead_boq_assignments')->where('lead_id', $lead->id)->exists())->toBeFalse();
});

it('gives a BOQ only for a lead that is on the desk', function (string $case, bool $accepted, ?string $message): void {
    $studio = Desk::studio($this);
    $lead = Desk::lead($studio, 'State Matrix', 'sara', match ($case) {
        'switch' => 'switch', 'not handed over' => 'none', default => 'request',
    });
    if ($case === 'archived') {
        DB::table('leads')->where('id', $lead->id)->update(['archived_at' => now()]);
    }
    if ($case === 'has a BOQ') {
        Desk::boq($studio, $lead);
    }
    Desk::as($this, $studio, 'bela');

    $response = $this->postJson($lead->boqUrl.'/maker', ['maker' => $studio['esha']->public_id]);

    $accepted ? $response->assertOk() : $response->assertStatus(422)->assertJsonPath('errors.maker.0', $message);
    expect(DB::table('lead_boq_assignments')->where('lead_id', $lead->id)->exists())->toBe($accepted);
})->with([
    'sent with a BOQ request' => ['request', true, null],
    'listed with the switch' => ['switch', true, null],
    'already has a BOQ' => ['has a BOQ', true, null],
    'never handed over' => ['not handed over', false, 'This lead is not in the BOQ Builder list. BOQ has to be turned on for it first.'],
    'archived' => ['archived', false, 'Restore this archived lead before giving its BOQ to someone.'],
]);

it('answers 404 for a lead of another studio', function (): void {
    $studio = Desk::studio($this);
    $other = Desk::studio($this);
    $foreign = Desk::lead($other, 'Foreign Lead', 'sara');
    Desk::as($this, $studio, 'bela');

    $this->post(Desk::APP.'/leads/'.$foreign->url_reference.'/boqs/maker', ['maker' => $studio['esha']->public_id])->assertNotFound();
    expect(DB::table('lead_boq_assignments')->where('lead_id', $foreign->id)->exists())->toBeFalse();
});

it('records each change of maker on the lead', function (array $steps, array $lines, ?string $finalMaker): void {
    $studio = Desk::studio($this);
    $lead = Desk::lead($studio, 'History Lead');
    foreach ($steps as $maker) {
        Desk::give($studio, $lead, $maker);
    }

    $history = DB::table('lead_activity')->where('lead_id', $lead->id)->where('kind', 'lead.boq_assigned')->orderBy('id')->pluck('body')->all();
    expect($history)->toBe($lines)
        ->and(DB::table('lead_boq_assignments')->where('lead_id', $lead->id)->value('maker_id'))->toBe($finalMaker === null ? null : $studio[$finalMaker]->id)
        ->and(DB::table('lead_boq_assignments')->where('lead_id', $lead->id)->count())->toBeLessThanOrEqual(1);
})->with([
    'first maker' => [['esha'], ['BOQ given to Esha Estimator.'], 'esha'],
    'the same maker twice is one entry' => [['esha', 'esha'], ['BOQ given to Esha Estimator.'], 'esha'],
    'moved to another maker' => [['esha', 'ekta'], ['BOQ given to Esha Estimator.', 'BOQ moved from Esha Estimator to Ekta Estimator.'], 'ekta'],
    'taken back' => [['esha', null], ['BOQ given to Esha Estimator.', 'BOQ taken back from Esha Estimator.'], null],
    'taken back then given again' => [['esha', null, 'ekta'], ['BOQ given to Esha Estimator.', 'BOQ taken back from Esha Estimator.', 'BOQ given to Ekta Estimator.'], 'ekta'],
    'nothing to take back' => [[null], [], null],
]);

it('remembers who gave the BOQ and when', function (): void {
    $studio = Desk::studio($this);
    $lead = Desk::lead($studio, 'Giver Lead');
    $this->travelTo(now()->addMinute()->startOfMinute());
    Desk::as($this, $studio, 'mona');

    $this->post($lead->boqUrl.'/maker', ['maker' => $studio['ekta']->public_id, 'back' => 'lead'])
        ->assertRedirect($lead->boqUrl);

    $row = DB::table('lead_boq_assignments')->where('lead_id', $lead->id)->first();
    expect((int) $row->assigned_by)->toBe($studio['mona']->user->id)
        ->and((string) $row->assigned_at)->toBe(now()->toDateTimeString());
    $this->get($lead->boqUrl)->assertOk()->assertSee('BOQ for Giver Lead given to Ekta Estimator.')->assertSee('by Mona Manager');
});

it('needs a running subscription to give a BOQ', function (array $subscription, bool $allowed): void {
    $studio = Desk::studio($this);
    $lead = Desk::lead($studio, 'Lapsed Lead');
    DB::table('tenant_subscriptions')->where('tenant_id', $studio['tenant'])->update($subscription);
    Desk::as($this, $studio, 'owner');

    $this->postJson($lead->boqUrl.'/maker', ['maker' => $studio['esha']->public_id])->assertStatus($allowed ? 200 : 403);
    expect(DB::table('lead_boq_assignments')->where('lead_id', $lead->id)->exists())->toBe($allowed);
})->with([
    'running' => [['status' => 'active'], true],
    'expired, grace over' => [['status' => 'expired', 'starts_at' => '2026-01-01 00:00:00', 'ends_at' => '2026-02-01 00:00:00', 'grace_ends_at' => '2026-02-05 00:00:00'], false],
    'suspended by the admin' => [['status' => 'suspended', 'suspended_from' => 'active'], false],
]);

// ---------------------------------------------------------------- 3. what a maker can open

/**
 * Three leads on the desk, each with a BOQ and a quotation draft: Alpha is Esha's, Beta is Ekta's, Gamma waits for a maker.
 *
 * @return array<string, mixed>
 */
function deskThreeLeads(TestCase $test): array
{
    $studio = Desk::studio($test);
    foreach (['alpha' => 'esha', 'beta' => 'ekta', 'gamma' => null] as $key => $maker) {
        $lead = Desk::lead($studio, 'Lead '.ucfirst($key));
        if ($maker !== null) {
            Desk::give($studio, $lead, $maker);
        }
        $lead->boq = Desk::boq($studio, $lead);
        $lead->quote = Desk::quote($studio, $lead->boq);
        $studio[$key] = $lead;
    }

    return $studio;
}

it('shows a member only the BOQ leads they may open', function (string $who, array $sees): void {
    $studio = deskThreeLeads($this);
    Desk::as($this, $studio, $who);

    $page = $this->get(Desk::APP.'/boqs')->assertOk();
    foreach (['alpha', 'beta', 'gamma'] as $key) {
        in_array($key, $sees, true) ? $page->assertSee('Lead '.ucfirst($key)) : $page->assertDontSee('Lead '.ucfirst($key));
    }
    $listed = collect($this->getJson(Desk::APP.'/api/v1/boqs')->assertOk()->json('scopes.data'))->pluck('public_id')->all();
    expect($listed)->toEqualCanonicalizing(array_map(fn (string $key): string => $studio[$key]->boq['scope'], $sees));
})->with([
    'Esha sees her lead' => ['esha', ['alpha']],
    'Ekta sees her lead' => ['ekta', ['beta']],
    'the BOQ Lead sees all' => ['bela', ['alpha', 'beta', 'gamma']],
    'the Manager sees all' => ['mona', ['alpha', 'beta', 'gamma']],
    'the Owner sees all' => ['owner', ['alpha', 'beta', 'gamma']],
    'the Viewer sees all' => ['vera', ['alpha', 'beta', 'gamma']],
]);

it('opens every BOQ page of a lead for the right members only', function (string $who, string $lead, int $status): void {
    $studio = deskThreeLeads($this);
    $target = $studio[$lead];
    Desk::as($this, $studio, $who);

    $this->get($target->boqUrl)->assertStatus($status);
    foreach (['/hand-over', '/requirements', '/remarks', '/site-report'] as $section) {
        $this->get($target->boqUrl.$section)->assertStatus($status);
    }
    $this->get(Desk::APP.'/boqs/'.$target->boq['scope'])->assertStatus($status);
    $this->get(Desk::APP.'/boqs/'.$target->boq['scope'].'/trades')->assertStatus($status);
    $this->get(Desk::APP.'/boqs/'.$target->boq['scope'].'/export.csv')->assertStatus($status);
    $this->get(Desk::APP.'/quotations?lead='.$target->url_reference)->assertStatus($status);
    $this->get(Desk::APP.'/quotations/'.$target->quote->public_id)->assertStatus($status);
    $this->getJson(Desk::APP.'/api/v1/quotations/'.$target->quote->public_id)->assertStatus($status);
})->with([
    'Esha, her own lead' => ['esha', 'alpha', 200],
    'Esha, Ekta\'s lead' => ['esha', 'beta', 404],
    'Esha, a lead nobody has' => ['esha', 'gamma', 404],
    'Ekta, her own lead' => ['ekta', 'beta', 200],
    'Ekta, Esha\'s lead' => ['ekta', 'alpha', 404],
    'BOQ Lead, any lead' => ['bela', 'gamma', 200],
    'Manager, any lead' => ['mona', 'alpha', 200],
    'Owner, any lead' => ['owner', 'beta', 200],
    'Viewer, any lead' => ['vera', 'alpha', 200],
]);

it('keeps people without BOQ access out of the desk', function (string $who): void {
    $studio = deskThreeLeads($this);
    Desk::as($this, $studio, $who);

    $this->get(Desk::APP.'/boqs')->assertForbidden();
    $this->get($studio['alpha']->boqUrl)->assertForbidden();
    $this->get(Desk::APP.'/quotations/'.$studio['alpha']->quote->public_id)->assertForbidden();
})->with(['Sales' => ['sara'], 'Site Visitor' => ['vik'], 'Site Visitor Lead' => ['lila']]);

it('lets a maker change only the BOQ of a lead given to them', function (string $who, string $lead, bool $allowed): void {
    $studio = deskThreeLeads($this);
    $target = $studio[$lead];
    Desk::as($this, $studio, $who);

    $versions = fn (): int => DB::table('boq_workspace_versions')->where('template_id', DB::table('boq_templates')->where('public_id', $target->boq['scope'])->value('id'))->count();
    $before = $versions();
    DB::table('boq_templates')->where('public_id', $target->boq['scope'])->increment('revision');

    $response = $this->postJson(Desk::APP.'/api/v1/boqs/'.$target->boq['scope'].'/snapshot', ['revision' => 5, 'request_key' => (string) Str::uuid()]);

    $allowed ? $response->assertOk() : $response->assertNotFound();
    expect($versions() - $before)->toBe($allowed ? 1 : 0);
})->with([
    'Esha on her lead' => ['esha', 'alpha', true],
    'Esha on Ekta\'s lead' => ['esha', 'beta', false],
    'Esha on an unassigned lead' => ['esha', 'gamma', false],
    'Ekta on her lead' => ['ekta', 'beta', true],
    'the BOQ Lead on any lead' => ['bela', 'alpha', true],
    'the Owner on an unassigned lead' => ['owner', 'gamma', true],
]);

it('lets a maker start a BOQ only on a lead given to them', function (string $who, string $given, bool $created): void {
    $studio = Desk::studio($this);
    $lead = Desk::lead($studio, 'Fresh Lead');
    if ($given !== 'nobody') {
        Desk::give($studio, $lead, $given);
    }
    Desk::as($this, $studio, $who);

    $this->post(Desk::APP.'/boqs/open-lead', ['lead' => $lead->public_id])->assertStatus($created ? 302 : 404);
    $this->post($lead->boqUrl, ['name' => 'Second try', 'request_key' => (string) Str::uuid()])->assertStatus($created ? 409 : 404);

    expect(DB::table('boq_templates')->where('lead_id', $lead->id)->where('kind', 'scope')->count())->toBe($created ? 1 : 0);
})->with([
    'the maker of the lead' => ['esha', 'esha', true],
    'another maker' => ['ekta', 'esha', false],
    'a maker, nobody assigned yet' => ['esha', 'nobody', false],
    'the BOQ Lead, nobody assigned yet' => ['bela', 'nobody', true],
    'the Owner on a maker\'s lead' => ['owner', 'esha', true],
]);

it('moves a lead out of the old maker\'s sight when it is given to someone else', function (?string $next, int $eshaStatus, int $ektaStatus): void {
    $studio = deskThreeLeads($this);
    $alpha = $studio['alpha'];
    Desk::give($studio, $alpha, $next);

    Desk::as($this, $studio, 'esha');
    $this->get($alpha->boqUrl)->assertStatus($eshaStatus);
    $this->get(Desk::APP.'/boqs/'.$alpha->boq['scope'])->assertStatus($eshaStatus);
    $this->get(Desk::APP.'/quotations/'.$alpha->quote->public_id)->assertStatus($eshaStatus);
    Desk::as($this, $studio, 'ekta');
    $this->get($alpha->boqUrl)->assertStatus($ektaStatus);
    $this->get(Desk::APP.'/boqs/'.$alpha->boq['scope'])->assertStatus($ektaStatus);
})->with([
    'given to Ekta' => ['ekta', 404, 200],
    'taken back' => [null, 404, 404],
    'given to the BOQ Lead herself' => ['bela', 404, 404],
    'left with Esha' => ['esha', 200, 404],
]);

it('keeps the template and rate libraries open to a maker', function (string $path): void {
    $studio = deskThreeLeads($this);
    Desk::as($this, $studio, 'esha');

    $this->get(Desk::APP.$path)->assertOk();
})->with(['templates' => ['/boq-templates'], 'template list API' => ['/api/v1/boq-templates']]);

it('lets a custom role work like the right it holds', function (array $permissions, bool $seesAll): void {
    $studio = deskThreeLeads($this);
    $studio['cora'] = Desk::member($studio['tenant'], 'sales', 'Cora Custom', $permissions);
    Desk::give($studio, $studio['gamma'], 'cora', 'owner');
    Desk::as($this, $studio, 'cora');

    $page = $this->get(Desk::APP.'/boqs')->assertOk()->assertSee('Lead Gamma');
    $seesAll ? $page->assertSee('Lead Alpha') : $page->assertDontSee('Lead Alpha');
    $this->get($studio['alpha']->boqUrl)->assertStatus($seesAll ? 200 : 404);
})->with([
    'builds only: a maker' => [['boq.edit'], false],
    'builds and runs the desk' => [['boq.edit', 'boq.lead'], true],
]);

// ---------------------------------------------------------------- 4. the desk list

it('reads the stage of a lead from what has happened', function (array $facts, string $stage): void {
    $row = (object) ($facts + ['project_count' => 0, 'final_count' => 0, 'quote_status' => null, 'quote_review_state' => null, 'boq_count' => 0, 'maker_id' => null]);

    expect(BoqDesk::stage($row)['key'])->toBe($stage)
        ->and(BoqDesk::stage($row)['label'])->toBe(BoqDesk::STAGES[$stage]['label']);
})->with([
    'nothing yet' => [[], 'requested'],
    'a maker, no BOQ' => [['maker_id' => 7], 'assigned'],
    'a BOQ without a maker' => [['boq_count' => 1], 'building'],
    'a BOQ with a maker' => [['maker_id' => 7, 'boq_count' => 1], 'building'],
    'a draft not yet sent for review' => [['maker_id' => 7, 'boq_count' => 1, 'quote_status' => 'draft'], 'building'],
    'a draft in review' => [['boq_count' => 1, 'quote_status' => 'draft', 'quote_review_state' => 'pending'], 'review'],
    'a draft sent back' => [['boq_count' => 1, 'quote_status' => 'draft', 'quote_review_state' => 'returned'], 'returned'],
    'a draft approved' => [['boq_count' => 1, 'quote_status' => 'draft', 'quote_review_state' => 'approved'], 'approved'],
    'an email on its way' => [['boq_count' => 1, 'quote_status' => 'send_queued', 'quote_review_state' => 'approved'], 'sent'],
    'sent to the client' => [['boq_count' => 1, 'quote_status' => 'sent', 'quote_review_state' => 'approved'], 'sent'],
    'rejected by the client' => [['boq_count' => 1, 'quote_status' => 'rejected'], 'rejected'],
    'final wins over a newer draft' => [['boq_count' => 1, 'quote_status' => 'draft', 'final_count' => 1], 'final'],
    'a project wins over everything' => [['boq_count' => 1, 'quote_status' => 'sent', 'final_count' => 1, 'project_count' => 1], 'project'],
]);

it('names on the desk list the quotation that speaks for the lead', function (string $story, string $stage): void {
    [$studio, $lead, $current] = Desk::story($this, $story);
    $others = DB::table('boq_quotations')->where('lead_id', $lead->id)->where('id', '<>', $current->id)->pluck('number')->all();
    Desk::as($this, $studio, 'bela');

    $page = $this->get(Desk::APP.'/boqs')->assertOk();

    $page->assertSee('data-boq-stage="'.$stage.'"', false)->assertSee($current->number);
    foreach ($others as $number) {
        $page->assertDontSee($number);
    }
})->with([
    'V1 with the client' => ['V1 with the client', 'sent'],
    'V1 final' => ['V1 final', 'final'],
    'V1 refused' => ['V1 refused', 'rejected'],
    'V1 final, BOQ changed afterwards' => ['V1 final, BOQ changed afterwards', 'final'],
    'V2 waiting for review' => ['V2 waiting for review', 'review'],
    'V2 sent back' => ['V2 sent back', 'returned'],
    'V2 approved, not sent' => ['V2 approved, not sent', 'approved'],
    'V2 with the client' => ['V2 with the client', 'sent'],
    'V2 refused' => ['V2 refused', 'rejected'],
    'V2 final' => ['V2 final', 'final'],
    'V2 refused, V1 open again' => ['V2 refused, V1 open again', 'sent'],
    'V2 refused, V1 taken after all' => ['V2 refused, V1 taken after all', 'final'],
    'V1 refused, V2 being reviewed' => ['V1 refused, V2 being reviewed', 'review'],
]);

it('names the same quotation on the dashboard', function (string $story, string $line): void {
    [$studio] = Desk::story($this, $story);
    Desk::as($this, $studio, 'owner');

    $page = $this->get(Desk::APP.'/')->assertOk();

    $page->assertSee($line);
    foreach (array_diff(['Quotation V1 · Sent', 'Quotation V1 · Accepted', 'Quotation V1 · Rejected', 'Quotation V2 · Draft', 'Quotation V2 · Sent', 'Quotation V2 · Rejected', 'Quotation V2 · Accepted'], [$line]) as $other) {
        $page->assertDontSee($other);
    }
})->with([
    'V1 with the client' => ['V1 with the client', 'Quotation V1 · Sent'],
    'V1 final' => ['V1 final', 'Quotation V1 · Accepted'],
    'V1 final, BOQ changed afterwards' => ['V1 final, BOQ changed afterwards', 'Quotation V1 · Accepted'],
    'V2 waiting for review' => ['V2 waiting for review', 'Quotation V2 · Draft'],
    'V2 with the client' => ['V2 with the client', 'Quotation V2 · Sent'],
    'V2 refused' => ['V2 refused', 'Quotation V2 · Rejected'],
    'V2 refused, V1 open again' => ['V2 refused, V1 open again', 'Quotation V1 · Sent'],
    'V2 refused, V1 taken after all' => ['V2 refused, V1 taken after all', 'Quotation V1 · Accepted'],
]);
it('shows the stage of each lead on the desk list', function (?string $quoteState, string $stage): void {
    $studio = Desk::studio($this);
    $lead = Desk::lead($studio, 'Stage Lead');
    Desk::give($studio, $lead, 'esha');
    if ($quoteState !== 'no boq') {
        $boq = Desk::boq($studio, $lead);
        if ($quoteState !== null) {
            $quote = Desk::quote($studio, $boq);
            $quoteState === 'draft' ?: Desk::setQuote($studio, $quote, $quoteState);
        }
    }
    Desk::as($this, $studio, 'bela');

    $this->get(Desk::APP.'/boqs')->assertOk()
        ->assertSee('data-boq-stage="'.$stage.'"', false)->assertSee(BoqDesk::STAGES[$stage]['label']);
})->with([
    'a maker, no BOQ yet' => ['no boq', 'assigned'],
    'a BOQ being built' => [null, 'building'],
    'a quotation draft' => ['draft', 'building'],
    'waiting for review' => ['pending', 'review'],
    'sent back' => ['returned', 'returned'],
    'approved' => ['approved', 'approved'],
    'sent' => ['sent', 'sent'],
    'rejected' => ['rejected', 'rejected'],
    'final' => ['accepted', 'final'],
]);

it('shows the desk who asked, how the client confirmed, and a call button', function (string $handOver, string $text): void {
    $studio = Desk::studio($this);
    $lead = Desk::lead($studio, 'Call Lead', 'sara', $handOver);
    $phone = DB::table('leads')->where('id', $lead->id)->value('phone');
    Desk::as($this, $studio, 'bela');

    $this->get(Desk::APP.'/boqs')->assertOk()->assertSee($text)
        ->assertSee('href="tel:'.$phone.'"', false)->assertSee('Call Call Lead');
    $this->get($lead->boqUrl)->assertOk()->assertSee('href="tel:'.$phone.'"', false)->assertSee('Call client');
})->with([
    'a BOQ request' => ['request', 'By Sara Sales · client confirmed: call'],
    'listed directly' => ['switch', 'Added to the list directly'],
]);

it('shows no call button for a lead without a phone number', function (): void {
    $studio = Desk::studio($this);
    $lead = Desk::lead($studio, 'Silent Lead');
    DB::table('leads')->where('id', $lead->id)->update(['phone' => null]);
    Desk::as($this, $studio, 'bela');

    $this->get(Desk::APP.'/boqs')->assertOk()->assertSee('Silent Lead')->assertDontSee('href="tel:', false);
    $this->get($lead->boqUrl)->assertOk()->assertDontSee('Call client');
});

it('lets only the desk choose a maker on the list', function (string $who, bool $chooses): void {
    $studio = deskThreeLeads($this);
    Desk::as($this, $studio, $who);

    $page = $this->get(Desk::APP.'/boqs')->assertOk();
    $chooses ? $page->assertSee('class="boq-desk-assign"', false)->assertSee('Waiting for a BOQ Maker (1)')
        : $page->assertDontSee('class="boq-desk-assign"', false)->assertDontSee('Waiting for a BOQ Maker (');
    $lead = $this->get($studio[$who === 'ekta' ? 'beta' : 'alpha']->boqUrl)->assertOk()->assertSee('BOQ Maker');
    $chooses ? $lead->assertSee('class="boq-desk-assign"', false) : $lead->assertDontSee('class="boq-desk-assign"', false);
})->with([
    'the BOQ Lead' => ['bela', true],
    'the Manager' => ['mona', true],
    'the Owner' => ['owner', true],
    'a maker' => ['esha', false],
    'another maker' => ['ekta', false],
    'the Viewer' => ['vera', false],
]);

it('counts and filters the leads that wait for a maker', function (array $given, int $waiting): void {
    $studio = Desk::studio($this);
    $leads = [];
    foreach (['One', 'Two', 'Three'] as $index => $name) {
        $leads[$index] = Desk::lead($studio, 'Waiting '.$name);
        if (isset($given[$index])) {
            Desk::give($studio, $leads[$index], $given[$index]);
        }
    }
    Desk::as($this, $studio, 'bela');

    $this->get(Desk::APP.'/boqs')->assertOk()->assertSee('Waiting for a BOQ Maker ('.$waiting.')');
    $filtered = $this->get(Desk::APP.'/boqs?show=waiting')->assertOk();
    foreach (['One', 'Two', 'Three'] as $index => $name) {
        isset($given[$index]) ? $filtered->assertDontSee('Waiting '.$name) : $filtered->assertSee('Waiting '.$name);
    }
    if ($waiting === 0) {
        $filtered->assertSee('Every BOQ request has a BOQ Maker.');
    }
})->with([
    'none given' => [[], 3],
    'one given' => [[1 => 'esha'], 2],
    'all given' => [[0 => 'esha', 1 => 'ekta', 2 => 'bela'], 0],
]);

it('counts a lead as waiting again once its maker is taken back', function (): void {
    $studio = Desk::studio($this);
    $lead = Desk::lead($studio, 'Back Again');
    Desk::give($studio, $lead, 'esha');
    Desk::give($studio, $lead, null);
    Desk::as($this, $studio, 'bela');

    $this->get(Desk::APP.'/boqs?show=waiting')->assertOk()->assertSee('Back Again')->assertSee('Waiting for a BOQ Maker (1)');
});

it('ignores the waiting filter for a maker', function (): void {
    $studio = deskThreeLeads($this);
    Desk::as($this, $studio, 'esha');

    $this->get(Desk::APP.'/boqs?show=waiting')->assertOk()->assertSee('Lead Alpha')->assertDontSee('Lead Gamma');
});

it('warns the desk when the maker is no longer active', function (string $how): void {
    $studio = Desk::studio($this);
    $lead = Desk::lead($studio, 'Orphan Lead');
    Desk::give($studio, $lead, 'esha');
    $how === 'membership'
        ? DB::table('memberships')->where('id', $studio['esha']->id)->update(['status' => 'suspended'])
        : DB::table('users')->where('id', $studio['esha']->user->id)->update(['status' => 'suspended']);
    Desk::as($this, $studio, 'bela');

    $this->get(Desk::APP.'/boqs')->assertOk()->assertSee('Esha Estimator is no longer active. Give this BOQ to someone else.');
    $this->get($lead->boqUrl)->assertOk()->assertSee('Esha Estimator is no longer active. Give this BOQ to someone else.');
})->with(['membership suspended' => ['membership'], 'account suspended' => ['account']]);

it('tells each member why the list is empty', function (string $who, string $text): void {
    $studio = Desk::studio($this);
    Desk::as($this, $studio, $who);

    $this->get(Desk::APP.'/boqs')->assertOk()->assertSee($text);
})->with([
    'the desk' => ['bela', 'A lead appears here when its handler turns BOQ on from the lead page.'],
    'a maker' => ['esha', 'A lead appears here when the BOQ Lead gives its BOQ to you.'],
]);

it('finds a lead by name or phone on the desk list', function (string $search, bool $found): void {
    $studio = Desk::studio($this);
    $lead = Desk::lead($studio, 'Findable Kapoor');
    DB::table('leads')->where('id', $lead->id)->update(['phone' => '+919812345678']);
    Desk::as($this, $studio, 'bela');

    $page = $this->get(Desk::APP.'/boqs?search='.urlencode($search))->assertOk();
    $found ? $page->assertSee('Findable Kapoor') : $page->assertSee('No matching enquiries');
})->with([
    'part of the name' => ['Kapoor', true],
    'lower case' => ['findable', true],
    'part of the phone' => ['9812345', true],
    'something else' => ['Nobody Here', false],
    'a wildcard is not a wildcard' => ['%', false],
]);

// ---------------------------------------------------------------- clean-up

it('removes the assignment with the lead and frees it when the maker leaves', function (string $case): void {
    $studio = Desk::studio($this);
    $lead = Desk::lead($studio, 'Cleanup Lead', 'sara', 'switch');
    Desk::give($studio, $lead, 'esha');

    if ($case === 'lead deleted') {
        DB::table('lead_activity')->where('lead_id', $lead->id)->delete();
        DB::table('leads')->where('id', $lead->id)->delete();
        expect(DB::table('lead_boq_assignments')->where('lead_id', $lead->id)->exists())->toBeFalse();
    } else {
        DB::table('memberships')->where('id', $studio['esha']->id)->delete();
        expect(DB::table('lead_boq_assignments')->where('lead_id', $lead->id)->value('maker_id'))->toBeNull();
    }
})->with(['lead deleted', 'maker membership deleted']);

// ---------------------------------------------------------------- 5. a maker whose role changed, and a refused assignment

const DESK_UNABLE_WARNING = 'Esha Estimator has this BOQ but can no longer build BOQs. Give it to someone else.';

it('warns the desk when the maker can no longer build BOQs', function (string $change, bool $warned): void {
    $studio = Desk::studio($this);
    $lead = Desk::lead($studio, 'Role Change Lead');
    Desk::give($studio, $lead, 'esha');
    $role = fn (array $permissions): int => (int) DB::table('workspace_roles')->insertGetId([
        'public_id' => (string) Str::ulid(), 'tenant_id' => $studio['tenant'], 'slug' => 'custom-'.Str::lower(Str::random(8)), 'name' => 'Changed role',
        'permissions' => json_encode($permissions), 'is_system' => false, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $member = DB::table('memberships')->where('id', $studio['esha']->id);
    match ($change) {
        'none' => null,
        'custom builds', 'custom desk and builds' => $member->update(['custom_role_id' => $role($change === 'custom builds' ? ['boq.edit'] : ['boq.edit', 'boq.lead'])]),
        'custom leads only' => $member->update(['custom_role_id' => $role(['leads.edit'])]),
        'custom desk only' => $member->update(['custom_role_id' => $role(['boq.lead'])]),
        'custom views only' => $member->update(['custom_role_id' => $role(['boq.view'])]),
        default => $member->update(['role' => $change]),
    };
    Desk::as($this, $studio, 'bela');

    $list = $this->get(Desk::APP.'/boqs')->assertOk();
    $page = $this->get($lead->boqUrl)->assertOk();

    foreach ([$list, $page] as $response) {
        $warned ? $response->assertSee(DESK_UNABLE_WARNING) : $response->assertDontSee('can no longer build BOQs');
        // Still an active member: the other warning is for a member who left.
        $response->assertDontSee('is no longer active');
    }
})->with([
    // what happened to the maker's role after the BOQ was given to them, whether the desk is warned
    'still an Estimator' => ['none', false],
    'made a Manager' => ['manager', false],
    'made the BOQ Lead' => ['boq_lead', false],
    'given a custom role that builds BOQs' => ['custom builds', false],
    'given a custom role that runs the desk and builds' => ['custom desk and builds', false],
    'moved to Sales' => ['sales', true],
    'made a Viewer' => ['viewer', true],
    'made a Site Visitor' => ['site_visitor', true],
    'made the Site Visitor Lead' => ['site_visitor_lead', true],
    'given a custom role for leads only' => ['custom leads only', true],
    'given a custom role that only runs the desk' => ['custom desk only', true],
    'given a custom role that only views BOQs' => ['custom views only', true],
]);

it('keeps the two maker warnings apart and shows none without a maker', function (string $case, ?string $text): void {
    $studio = Desk::studio($this);
    $lead = Desk::lead($studio, 'Warning Lead');
    if ($case !== 'never given') {
        Desk::give($studio, $lead, 'esha');
    }
    match ($case) {
        'taken back' => Desk::give($studio, $lead, null),
        'moved to Sales, then suspended' => DB::table('memberships')->where('id', $studio['esha']->id)->update(['role' => 'sales', 'status' => 'suspended']),
        'moved to Sales, then given to another maker' => [DB::table('memberships')->where('id', $studio['esha']->id)->update(['role' => 'sales']), Desk::give($studio, $lead, 'ekta')],
        default => null,
    };
    Desk::as($this, $studio, 'bela');

    foreach ([$this->get(Desk::APP.'/boqs')->assertOk(), $this->get($lead->boqUrl)->assertOk()] as $response) {
        $text === null ? $response->assertDontSee('can no longer build BOQs')->assertDontSee('is no longer active') : $response->assertSee($text)->assertDontSee('can no longer build BOQs');
    }
})->with([
    'never given' => ['never given', null],
    'taken back' => ['taken back', null],
    'moved to Sales, then suspended' => ['moved to Sales, then suspended', 'Esha Estimator is no longer active. Give this BOQ to someone else.'],
    'moved to Sales, then given to another maker' => ['moved to Sales, then given to another maker', null],
]);

it('shows the role warning only to whoever runs the desk', function (string $who, bool $warned): void {
    $studio = Desk::studio($this);
    $lead = Desk::lead($studio, 'Desk Only Lead');
    Desk::give($studio, $lead, 'esha');
    DB::table('memberships')->where('id', $studio['esha']->id)->update(['role' => 'sales']);
    Desk::as($this, $studio, $who);

    foreach ([$this->get(Desk::APP.'/boqs')->assertOk(), $this->get($lead->boqUrl)->assertOk()] as $response) {
        $warned ? $response->assertSee(DESK_UNABLE_WARNING) : $response->assertDontSee('can no longer build BOQs');
    }
})->with([
    'the BOQ Lead' => ['bela', true],
    'a Manager' => ['mona', true],
    'the Owner' => ['owner', true],
    'a Viewer' => ['vera', false],
]);

it('tells the desk list why an assignment was refused', function (string $case, string $message): void {
    $studio = Desk::studio($this);
    $lead = Desk::lead($studio, 'Refused Lead', 'sara', $case === 'not handed over' ? 'none' : 'request');
    $maker = match ($case) {
        'Sales' => 'sara', 'a Viewer' => 'vera', 'a Site Visitor' => 'vik', default => 'esha',
    };
    if ($case === 'a suspended maker') {
        DB::table('memberships')->where('id', $studio['esha']->id)->update(['status' => 'suspended']);
    }
    if ($case === 'archived') {
        DB::table('leads')->where('id', $lead->id)->update(['archived_at' => now()]);
    }
    Desk::as($this, $studio, 'bela');

    // The form on the list goes back to the list, which names the reason.
    $this->from(Desk::APP.'/boqs')->followingRedirects()->post($lead->boqUrl.'/maker', ['maker' => $studio[$maker]->public_id])
        ->assertOk()->assertSee($message);
    expect(DB::table('lead_boq_assignments')->where('lead_id', $lead->id)->whereNotNull('maker_id')->exists())->toBeFalse();
})->with([
    'Sales' => ['Sales', 'Choose an active team member who can build BOQs.'],
    'a Viewer' => ['a Viewer', 'Choose an active team member who can build BOQs.'],
    'a Site Visitor' => ['a Site Visitor', 'Choose an active team member who can build BOQs.'],
    'a suspended maker' => ['a suspended maker', 'Choose an active team member who can build BOQs.'],
    'a lead that is no longer on the desk' => ['not handed over', 'This lead is not in the BOQ Builder list. BOQ has to be turned on for it first.'],
    'an archived lead' => ['archived', 'Restore this archived lead before giving its BOQ to someone.'],
]);

it('shows no refusal on the desk list after a good assignment', function (string $maker): void {
    $studio = Desk::studio($this);
    $lead = Desk::lead($studio, 'Accepted Lead');
    Desk::as($this, $studio, 'bela');

    $this->from(Desk::APP.'/boqs')->followingRedirects()->post($lead->boqUrl.'/maker', ['maker' => $studio[$maker]->public_id])
        ->assertOk()->assertSee('BOQ for Accepted Lead given to '.$studio[$maker]->user->name.'.')->assertDontSee('data-boq-assign-error', false);
})->with(['an Estimator' => ['esha'], 'a Manager' => ['mona'], 'the BOQ Lead' => ['bela'], 'the Owner' => ['owner']]);
