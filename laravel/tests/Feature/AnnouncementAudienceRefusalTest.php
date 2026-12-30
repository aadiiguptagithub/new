<?php

// An announcement can only be addressed to a company that is active.
//  1. A company that is suspended, deleted or unknown is refused on the form with its reason (never the bare
//     "Error 404" page); nothing is saved and what was typed is kept.
//  2. An active company, or all companies, is accepted.
//  3. The company a draft was already for stays selectable after it was suspended; moving a draft to another
//     company follows rule 1.
//  4. The same holds for the plan filter: a plan that is gone is refused on the form.
//  5. Only the SaaS owner manages announcements.
// Every rule is checked with several cases.

use App\Domain\Entitlements\Models\Plan;
use App\Domain\Tenancy\Models\Tenant;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\PlanCatalogue;

uses(DatabaseTransactions::class, PlanCatalogue::class);

const ANNOUNCEMENT_PAGE = 'http://admin.atelier.test/announcements';
const ANNOUNCEMENT_COMPANY_GONE = 'This company no longer exists. Choose another company, or all active companies.';
const ANNOUNCEMENT_COMPANY_SUSPENDED = 'This company is suspended, so it cannot receive an announcement. Choose an active company.';
const ANNOUNCEMENT_PLAN_GONE = 'This plan no longer exists. Choose another plan, or all plans.';

/** A company in the given state; returns [public id sent by the form, tenant id or null when the company is gone]. */
function announcementAudience(string $state): array
{
    if ($state === 'all companies') {
        return ['', null];
    }
    if ($state === 'unknown') {
        return [(string) Str::ulid(), null];
    }
    $tenant = Tenant::create(['name' => 'Audience '.$state, 'slug' => 'audience-'.Str::lower((string) Str::ulid())]);
    if ($state === 'suspended') {
        DB::table('tenants')->where('id', $tenant->id)->update(['status' => 'suspended']);
    }
    if ($state === 'deleted') {
        DB::table('tenants')->where('id', $tenant->id)->delete();

        return [$tenant->public_id, null];
    }

    return [$tenant->public_id, (int) $tenant->id];
}

function announcementForm(array $overrides = []): array
{
    return array_replace(['request_key' => (string) Str::uuid(), 'form' => 'announcement-new', 'title' => 'Notice '.Str::lower((string) Str::ulid()),
        'message' => 'Planned maintenance on Sunday.', 'tenant' => '', 'starts_on' => today()->toDateString(), 'ends_on' => today()->addDays(2)->toDateString()], $overrides);
}

/** A saved draft for the given tenant id (or all companies); returns its row. */
function announcementDraft(?int $tenantId, int $actorId): object
{
    $id = (string) Str::ulid();
    DB::table('platform_announcements')->insert(['public_id' => $id, 'tenant_id' => $tenantId, 'created_by' => $actorId, 'title' => 'Draft '.$id, 'message' => 'Original text',
        'starts_at' => today()->toDateString().' 00:00:00', 'ends_at' => today()->addDays(3)->toDateString().' 00:00:00', 'created_at' => now(), 'updated_at' => now()]);

    return DB::table('platform_announcements')->where('public_id', $id)->first();
}

it('refuses a new announcement for a company that cannot receive it, on the form', function (string $state, string $reason): void {
    $this->planActor();
    [$company] = announcementAudience($state);
    $form = announcementForm(['tenant' => $company]);

    $this->from(ANNOUNCEMENT_PAGE)->followingRedirects()->post(ANNOUNCEMENT_PAGE, $form)
        ->assertOk()
        ->assertSee($reason)
        ->assertSee('value="'.$form['title'].'"', false)
        ->assertSee('Planned maintenance on Sunday.')
        ->assertDontSee('Announcement draft created.')
        ->assertDontSee('Error 404');

    expect(DB::table('platform_announcements')->where('title', $form['title'])->exists())->toBeFalse();
})->with([
    'an unknown company id' => ['unknown', ANNOUNCEMENT_COMPANY_GONE],
    'a suspended company' => ['suspended', ANNOUNCEMENT_COMPANY_SUSPENDED],
    'a deleted company' => ['deleted', ANNOUNCEMENT_COMPANY_GONE],
]);

it('answers a script with the same reason on the company field', function (string $state, string $reason): void {
    $this->planActor();
    [$company] = announcementAudience($state);
    $form = announcementForm(['tenant' => $company]);

    $this->withCredentials()->postJson(ANNOUNCEMENT_PAGE, $form)->assertUnprocessable()->assertJsonValidationErrors(['tenant' => $reason]);

    expect(DB::table('platform_announcements')->where('title', $form['title'])->exists())->toBeFalse();
})->with([
    'an unknown company id' => ['unknown', ANNOUNCEMENT_COMPANY_GONE],
    'a suspended company' => ['suspended', ANNOUNCEMENT_COMPANY_SUSPENDED],
    'a deleted company' => ['deleted', ANNOUNCEMENT_COMPANY_GONE],
]);

it('saves a new announcement for an audience that can receive it', function (string $state): void {
    $this->planActor();
    [$company, $tenantId] = announcementAudience($state);
    $form = announcementForm(['tenant' => $company]);

    $this->from(ANNOUNCEMENT_PAGE)->followingRedirects()->post(ANNOUNCEMENT_PAGE, $form)
        ->assertOk()->assertSee('Announcement draft created.')->assertSee($form['title']);

    $saved = DB::table('platform_announcements')->where('title', $form['title'])->get();
    expect($saved)->toHaveCount(1)
        ->and($saved[0]->tenant_id === null ? null : (int) $saved[0]->tenant_id)->toBe($tenantId)
        ->and($saved[0]->published_at)->toBeNull();
})->with([
    'another valid company' => ['active'],
    'all active companies' => ['all companies'],
]);

it('lets the owner correct the company and send the same form again', function (): void {
    $this->planActor();
    [$suspended] = announcementAudience('suspended');
    [$active, $tenantId] = announcementAudience('active');
    $form = announcementForm(['tenant' => $suspended]);

    $this->from(ANNOUNCEMENT_PAGE)->followingRedirects()->post(ANNOUNCEMENT_PAGE, $form)->assertOk()->assertSee(ANNOUNCEMENT_COMPANY_SUSPENDED);
    // The refused attempt did not use up the form's request key.
    $this->from(ANNOUNCEMENT_PAGE)->followingRedirects()->post(ANNOUNCEMENT_PAGE, ['tenant' => $active] + $form)->assertOk()->assertSee('Announcement draft created.');
    // The same form sent twice (double click) still makes one draft.
    $this->from(ANNOUNCEMENT_PAGE)->post(ANNOUNCEMENT_PAGE, ['tenant' => $active] + $form)->assertRedirect(ANNOUNCEMENT_PAGE);

    $saved = DB::table('platform_announcements')->where('title', $form['title'])->get();
    expect($saved)->toHaveCount(1)->and((int) $saved[0]->tenant_id)->toBe($tenantId);
});

it('applies the company rule when a draft is edited', function (string $from, string $to, ?string $reason): void {
    $actor = $this->planActor();
    [, $fromId] = announcementAudience($from === 'own suspended company' ? 'suspended' : $from);
    $draft = announcementDraft($fromId, (int) $actor->id);
    [$company, $toId] = $to === 'the same company' ? [DB::table('tenants')->where('id', $fromId)->value('public_id'), $fromId] : announcementAudience($to);
    $form = announcementForm(['tenant' => $company, 'form' => 'announcement-edit-form-'.$draft->public_id, 'title' => 'Edited '.$draft->public_id]);

    $page = $this->from(ANNOUNCEMENT_PAGE)->followingRedirects()->patch(ANNOUNCEMENT_PAGE.'/'.$draft->public_id, $form)->assertOk()->assertDontSee('Error 404');
    $after = DB::table('platform_announcements')->where('id', $draft->id)->first();

    if ($reason !== null) {
        $page->assertSee($reason)->assertDontSee('Announcement draft updated.');
        expect($after->title)->toBe($draft->title)->and($after->tenant_id)->toBe($draft->tenant_id);

        return;
    }
    $page->assertSee('Announcement draft updated.');
    expect($after->title)->toBe($form['title'])->and($after->tenant_id === null ? null : (int) $after->tenant_id)->toBe($toId);
})->with([
    'moved to a suspended company' => ['active', 'suspended', ANNOUNCEMENT_COMPANY_SUSPENDED],
    'moved to an unknown company' => ['active', 'unknown', ANNOUNCEMENT_COMPANY_GONE],
    'moved to a deleted company' => ['all companies', 'deleted', ANNOUNCEMENT_COMPANY_GONE],
    'kept on its own company after that was suspended' => ['own suspended company', 'the same company', null],
    'moved from a suspended company to another suspended one' => ['own suspended company', 'suspended', ANNOUNCEMENT_COMPANY_SUSPENDED],
    'moved to another active company' => ['active', 'active', null],
    'widened to all companies' => ['active', 'all companies', null],
]);

it('applies the same rule to the plan filter', function (string $action, string $plan, ?string $reason): void {
    $actor = $this->planActor();
    $planId = $plan === 'known' ? Plan::factory()->create()->public_id : (string) Str::ulid();
    $draft = announcementDraft(null, (int) $actor->id);
    $form = announcementForm(['plan' => $planId] + ($action === 'edit' ? ['form' => 'announcement-edit-form-'.$draft->public_id] : []));

    $page = $action === 'edit'
        ? $this->from(ANNOUNCEMENT_PAGE)->followingRedirects()->patch(ANNOUNCEMENT_PAGE.'/'.$draft->public_id, $form)
        : $this->from(ANNOUNCEMENT_PAGE)->followingRedirects()->post(ANNOUNCEMENT_PAGE, $form);
    $page->assertOk()->assertDontSee('Error 404');
    $saved = DB::table('platform_announcements')->where('title', $form['title'])->first();

    if ($reason !== null) {
        $page->assertSee($reason);
        expect($saved)->toBeNull();

        return;
    }
    expect($saved)->not->toBeNull()->and($saved->target_plan_id)->not->toBeNull();
})->with([
    'new, unknown plan' => ['new', 'unknown', ANNOUNCEMENT_PLAN_GONE],
    'edit, unknown plan' => ['edit', 'unknown', ANNOUNCEMENT_PLAN_GONE],
    'new, known plan' => ['new', 'known', null],
    'edit, known plan' => ['edit', 'known', null],
]);

it('keeps announcements with the SaaS owner', function (string $role): void {
    $this->planActor($role);
    [$company] = announcementAudience('active');
    $form = announcementForm(['tenant' => $company]);

    $this->from(ANNOUNCEMENT_PAGE)->post(ANNOUNCEMENT_PAGE, $form)->assertForbidden();
    $this->get(ANNOUNCEMENT_PAGE)->assertForbidden();

    expect(DB::table('platform_announcements')->where('title', $form['title'])->exists())->toBeFalse();
})->with(['finance', 'support', 'operations']);
