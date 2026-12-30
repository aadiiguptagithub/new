<?php

// Who may change a website lead form or a call questionnaire.
//  1. Only whoever may open the forms pages (company.manage: the Owner) may publish, copy, archive, restore or open the
//     edit drawer of a form. A Manager cannot open those pages, so a direct request is refused as well.
//  2. A refused request changes nothing: no new form, no new version, nothing archived.
//  3. The Owner still can do all of it.
// Every rule is checked for every role, every action and both kinds of form.

use App\Domain\Crm\LeadForms;
use App\Domain\Crm\LeadFormSchema;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;
use Tests\TestCase;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

const LFR_APP = 'http://app.atelier.test';

/**
 * A studio with one published form of the given kind; its only member is signed in with the given role.
 *
 * @return array{tenant: int, form: string}
 */
function formStudioAs(TestCase $test, string $role, string $kind): array
{
    $studio = (function () use ($role, $kind): array {
        $this->withCredentials();
        $fixture = $this->entitlementFixture();
        $tenant = (int) $fixture['tenant']->id;
        app(TenantContext::class)->set($tenant);
        $form = app(LeadForms::class)->publish(['kind' => $kind, 'title' => 'Role '.$kind, 'fields' => app(LeadFormSchema::class)->fields("City | text | required\nBudget | select | | Economy, Premium")]);
        DB::table('memberships')->where('tenant_id', $tenant)->where('user_id', $fixture['user']->id)->update(['role' => $role]);
        $this->signIntoPanel($fixture['user']);

        return ['tenant' => $tenant, 'form' => $form->public_id];
    })->call($test);

    return $studio;
}

/** One of the actions on a form, as the forms pages send it. */
function formAction(TestCase $test, string $action, string $form, string $kind): TestResponse
{
    $definition = ['kind' => $kind, 'title' => 'Changed by request', 'definition' => 'City | text | required', 'theme' => 'orange', 'questionnaire_for_leads' => '1'];

    return match ($action) {
        'publish a new form' => $test->postJson(LFR_APP.'/lead-forms', $definition + ['revision' => 0]),
        'publish a new version' => $test->postJson(LFR_APP.'/lead-forms/'.$form, $definition + ['revision' => 1]),
        'copy' => $test->postJson(LFR_APP.'/lead-forms/'.$form.'/duplicate'),
        'archive' => $test->patchJson(LFR_APP.'/lead-forms/'.$form.'/archive'),
        'restore' => $test->patchJson(LFR_APP.'/lead-forms/'.$form.'/restore'),
        'archive several' => $test->post(LFR_APP.'/lead-forms/bulk', ['kind' => $kind, 'action' => 'archive', 'forms' => [$form]]),
        'restore several' => $test->post(LFR_APP.'/lead-forms/bulk', ['kind' => $kind, 'action' => 'restore', 'forms' => [$form]]),
        'open the edit drawer' => $test->get(LFR_APP.'/lead-forms/'.$form.'/drawer'),
    };
}

/** Everything a request could have changed: forms, versions, archived forms, titles. */
function formState(int $tenant): string
{
    return implode('|', [
        DB::table('lead_forms')->where('tenant_id', $tenant)->count(),
        DB::table('lead_form_versions')->where('tenant_id', $tenant)->count(),
        DB::table('lead_forms')->where('tenant_id', $tenant)->whereNotNull('archived_at')->count(),
        DB::table('lead_form_versions')->where('tenant_id', $tenant)->orderBy('id')->pluck('title')->implode(','),
    ]);
}

dataset('form actions', ['publish a new form', 'publish a new version', 'copy', 'archive', 'restore', 'archive several', 'restore several', 'open the edit drawer']);
dataset('roles without the forms pages', ['manager', 'sales', 'site_visitor_lead', 'site_visitor', 'boq_lead', 'estimator', 'viewer']);
dataset('form kinds', ['lead', 'questionnaire']);

it('refuses a direct request from a role that cannot open the forms pages', function (string $role, string $action, string $kind) {
    $studio = formStudioAs($this, $role, $kind);
    $before = formState($studio['tenant']);

    formAction($this, $action, $studio['form'], $kind)->assertForbidden();

    expect(formState($studio['tenant']))->toBe($before);
})->with('roles without the forms pages')->with('form actions')->with('form kinds');

it('refuses the same roles on the forms pages themselves', function (string $role, string $page) {
    $studio = formStudioAs($this, $role, 'lead');

    $this->get(LFR_APP.str_replace('{form}', $studio['form'], $page))->assertForbidden();
})->with('roles without the forms pages')->with(['/lead-forms', '/lead-forms/archived', '/lead-forms/{form}/edit', '/call-questionnaires', '/call-questionnaires/archived']);

it('still lets the owner do it', function (string $action, string $kind) {
    $studio = formStudioAs($this, 'owner', $kind);
    $before = formState($studio['tenant']);

    $answer = formAction($this, $action, $studio['form'], $kind);

    expect($answer->status())->toBeIn([200, 201, 302]);
    if (! in_array($action, ['restore', 'restore several', 'open the edit drawer'], true)) {
        expect(formState($studio['tenant']))->not->toBe($before);
    }
})->with('form actions')->with('form kinds');
