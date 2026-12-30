<?php

// What every page of the workspace has in common.
//  1. A page with number cards shows them four in a row, never three.
//  2. The outline shown while a page loads is empty in the page itself: the browser draws the one that fits.
//  3. "Leads this month" and "Answers this month" on the form pages count only that kind, this studio and this month.
//  4. The lead table prints the owner and stage choices once, not once per lead.
//  5. The date fields know the studio's office hours.
//  6. Taking the indentation out of the templates leaves text from the database alone.
//  7. The notifications page does not ask the database for the same settings again for every member.

use App\Domain\Identity\Permission;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BoqDeskFixture as Desk;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

/** How many number cards each row of a page holds. */
function cardRows(string $html): array
{
    $page = new DOMDocument;
    @$page->loadHTML('<?xml encoding="utf-8"?>'.$html);
    $xpath = new DOMXPath($page);
    $rows = [];
    foreach ($xpath->query('//main//*[contains(concat(" ", @class, " "), " kpi-cards ")]') as $row) {
        $rows[] = $xpath->query('./*[contains(concat(" ", @class, " "), " kpi-card ")]', $row)->length;
    }

    return $rows;
}

function formAnswers(array $studio, object $lead, string $kind, array $receivedAt): void
{
    $form = DB::table('lead_forms')->insertGetId(['public_id' => (string) Str::ulid(), 'tenant_id' => $studio['tenant'], 'kind' => $kind, 'revision' => 1, 'created_at' => now(), 'updated_at' => now()]);
    $version = DB::table('lead_form_versions')->insertGetId(['tenant_id' => $studio['tenant'], 'form_id' => $form, 'revision' => 1, 'title' => 'Form '.$form, 'fields' => '[]', 'origins' => '[]', 'theme' => 'light']);
    foreach ($receivedAt as $at) {
        DB::table('lead_form_responses')->insert(['tenant_id' => $studio['tenant'], 'lead_id' => $lead->id, 'version_id' => $version, 'created_at' => $at,
            'submission_key' => hash('sha256', (string) Str::uuid()), 'fingerprint' => hash('sha256', (string) Str::uuid()), 'answers' => '{}']);
    }
}

test('number cards stand four in a row', function (string $path) {
    $studio = Desk::studio($this);
    Desk::lead($studio, 'Alpha Client');
    Desk::as($this, $studio, 'owner');

    $rows = cardRows($this->get(Desk::APP.$path)->assertOk()->getContent());

    expect($rows)->not->toBeEmpty();
    foreach ($rows as $cards) {
        expect($cards % 4)->toBe(0);
    }
})->with([
    '/', '/leads', '/worked-leads', '/archive', '/clients', '/boq-templates', '/catalogue/categories', '/todays-work', '/site-visits', '/site-visits/active',
    '/site-visits/completed', '/site-visits/reviews', '/lead-forms', '/lead-forms/archived', '/call-questionnaires', '/call-questionnaires/archived', '/lead-distribution',
    '/integrations', '/reports', '/reports/cost-margins', '/crm-overview', '/account/billing', '/account/workspaces', '/settings/team-and-roles', '/settings/ai-connect', '/notifications',
]);

test('the loading outline brings no cards of its own', function (string $path) {
    $studio = Desk::studio($this);
    Desk::as($this, $studio, 'owner');

    $html = $this->get(Desk::APP.$path)->assertOk()->getContent();

    expect(substr_count($html, 'data-panel-skeleton'))->toBe(1)
        ->and($html)->toMatch('~<div class="panel-skeleton" data-panel-skeleton aria-hidden="true"></div>~')
        ->and($html)->not->toContain('panel-skeleton-kpi');
})->with(['/leads', '/settings/workspace', '/support/help']);

test('the form pages count this month apart', function (string $path, string $label, array $expected) {
    // 00:30 on 1 June in India is still 31 May in UTC.
    $this->travelTo('2026-06-15 06:00:00');
    $studio = Desk::studio($this);
    $lead = Desk::lead($studio, 'Alpha Client');
    formAnswers($studio, $lead, 'lead', ['2026-05-20 10:00:00', '2026-05-31 18:29:59', '2026-05-31 18:30:00', '2026-06-14 10:00:00']);
    formAnswers($studio, $lead, 'questionnaire', ['2026-06-01 10:00:00', '2025-06-10 10:00:00']);
    $other = Desk::studio($this);
    formAnswers($other, Desk::lead($other, 'Somebody else'), 'lead', ['2026-06-10 10:00:00']);
    Desk::as($this, $studio, 'owner');

    $page = $this->get(Desk::APP.$path)->assertOk()->assertSee($label);

    expect([$page->viewData('formLeadsCount'), $page->viewData('formLeadsThisMonth')])->toBe($expected);
})->with([
    'lead forms' => ['/lead-forms', 'Leads this month', [4, 2]],
    'archived lead forms' => ['/lead-forms/archived', 'Leads this month', [4, 2]],
    'questionnaires' => ['/call-questionnaires', 'Answers this month', [2, 1]],
]);

test('the lead table prints its choices once', function (string $who, bool $mayAssign) {
    $studio = Desk::studio($this);
    foreach (['Alpha', 'Beta', 'Gamma'] as $name) {
        Desk::lead($studio, $name.' Client', 'sara', 'none');
    }
    Desk::as($this, $studio, $who);

    $html = $this->get(Desk::APP.'/leads')->assertOk()->assertSee('Alpha Client')->assertSee('Gamma Client')->getContent();

    expect(substr_count($html, 'data-owner-picks='))->toBe(1)
        ->and(substr_count($html, 'data-stage-picks='))->toBe(1)
        ->and($html)->not->toContain('ld-cselect-menu');
    preg_match('/data-owner-picks="([^"]*)"/', $html, $found);
    $names = implode(' | ', array_column(json_decode(html_entity_decode($found[1]), true, flags: JSON_THROW_ON_ERROR), 'label'));
    expect(str_contains($names, 'Sohan'))->toBe($mayAssign);
})->with([
    'the owner' => ['owner', true],
    'a manager' => ['mona', true],
]);

test('date fields get the office hours of the studio', function () {
    $studio = Desk::studio($this);
    DB::table('workspace_settings')->updateOrInsert(['tenant_id' => $studio['tenant']], [
        'revision' => 1, 'preferences' => json_encode(['office_opens' => '08:15', 'office_closes' => '21:45']), 'updated_by' => $studio['owner']->user->id, 'created_at' => now(), 'updated_at' => now(),
    ]);
    Desk::as($this, $studio, 'sara');

    $this->get(Desk::APP.'/leads')->assertOk()->assertSee('data-office-opens="08:15" data-office-closes="21:45"', false);
});

test('templates lose their indentation, written text does not', function () {
    $html = Blade::render("<div>\n        <p>\n            {{ \$text }}</p>\n\t<pre>{{ \$text }}</pre>\n</div>", ['text' => "First\n    second line"]);

    expect($html)->toBe("<div>\n<p>\nFirst\n    second line</p>\n<pre>First\n    second line</pre>\n</div>");
});

test('notifications ask for the reviewer settings once, however many roles there are', function (int $members) {
    $studio = Desk::studio($this);
    DB::table('memberships')->where('tenant_id', $studio['tenant'])->whereIn('role', ['site_visitor_lead', 'manager', 'boq_lead'])->update(['status' => 'disabled']);
    for ($i = 0; $i < $members; $i++) {
        Desk::member($studio['tenant'], 'viewer', 'Custom '.$i, [Permission::ReadWorkspace->value]);
    }
    Desk::as($this, $studio, 'owner');
    $this->get(Desk::APP.'/notifications')->assertOk();

    $seen = [];
    DB::listen(function ($query) use (&$seen): void {
        $seen[] = $query->sql;
    });
    $this->get(Desk::APP.'/notifications')->assertOk();

    // Once for the reviewer roles, once for the layout, and the office hours of the page.
    expect(count(array_filter($seen, fn (string $sql): bool => str_contains($sql, 'from `workspace_settings`'))))->toBeLessThanOrEqual(4)
        ->and(count(array_filter($seen, fn (string $sql): bool => str_contains($sql, 'members_count'))))->toBeLessThanOrEqual(1);
})->with([1, 6]);
