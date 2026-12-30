<?php

use App\Domain\Boq\BoqQuotations;
use App\Domain\Crm\WorkspaceSettings;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ConversionFixture;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

test('D5-D settings save export defaults brand snapshots and stale revision protection are tenant scoped', function () {
    $fixture = $this->entitlementFixture();
    $state = ConversionFixture::make($fixture);
    $original = DB::table('boq_quotations')->where('public_id', $state['quote'])->first();
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $url = 'http://app.atelier.test/settings/workspace';
    $this->get($url)->assertOk()->assertSee('Save workspace defaults');
    $data = ['revision' => 0, 'project_types' => ['Custom interiors'], 'property_types' => ['Studio'], 'markup_percent' => '12.5000', 'discount_percent' => '2', 'tax_percent' => '18', 'brand_name' => 'Studio <safe>', 'brand_tagline' => 'Design carefully'];
    $this->patchJson($url, $data)->assertOk();
    $this->patchJson($url, $data)->assertConflict();
    $this->getJson($url)->assertOk()->assertJsonPath('values.tax_percent', '18')->assertJsonPath('values.assistant_enabled', false);
    $this->get($url.'/export')->assertOk()->assertHeader('Content-Disposition', 'attachment; filename="workspace-settings.json"')->assertJsonPath('workspace_settings.values.tour_enabled', false);
    app(TenantContext::class)->set($fixture['tenant']->id);
    $newQuote = app(BoqQuotations::class)->create($fixture['user'], $state['version'], ['request_key' => (string) Str::uuid()]);
    $snapshot = app(BoqQuotations::class)->present(app(BoqQuotations::class)->find($newQuote['quotation']));
    expect($snapshot['snapshot']['company']['name'])->toBe('Studio <safe>');
    expect(DB::table('boq_quotations')->where('id', $original->id)->first()->snapshot)->toBe($original->snapshot);
    app(TenantContext::class)->clear();
    $other = $this->entitlementFixture();
    $this->signIntoPanel($other['user']);
    $this->getJson($url)->assertOk()->assertJsonPath('revision', 0)->assertJsonPath('values.brand_name', '');
});

test('D5-D unknown security terms and assistance settings cannot bypass the approved surface', function () {
    $fixture = $this->entitlementFixture();
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    app(TenantContext::class)->set($fixture['tenant']->id);
    $data = app(WorkspaceSettings::class)->read()['values'];
    unset($data['tour_enabled'], $data['assistant_enabled']);
    app(TenantContext::class)->clear();
    $data['revision'] = 0;
    foreach (['tenant_id' => $fixture['tenant']->id, 'smtp_password' => 'forbidden', 'assistant_enabled' => true, 'payment_terms' => 'forbidden'] as $field => $value) {
        $this->patchJson('http://app.atelier.test/settings/workspace', $data + [$field => $value])->assertUnprocessable()->assertJsonValidationErrors($field);
    }
    $this->patchJson('http://app.atelier.test/settings/workspace', array_replace($data, ['tax_percent' => '101']))->assertUnprocessable();
    DB::table('memberships')->where('tenant_id', $fixture['tenant']->id)->update(['role' => 'manager']);
    $this->patchJson('http://app.atelier.test/settings/workspace', $data)->assertForbidden();
    $this->get('http://app.atelier.test/settings/workspace/export')->assertForbidden();
});

// ---------------------------------------------------------------------------------------------
// Office working hours
// ---------------------------------------------------------------------------------------------

/** What the Workspace settings form always sends, plus the fields a test changes. */
function officeSettingsInput(array $changes = []): array
{
    return $changes + ['revision' => 0, 'project_types' => ['Full home interior'], 'property_types' => ['Apartment'], 'markup_percent' => '10', 'discount_percent' => '0', 'tax_percent' => '18'];
}

test('office time starts as 10:00 am to 7:00 pm, the Owner changes it, and every studio keeps its own', function () {
    $fixture = $this->entitlementFixture();
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $url = 'http://app.atelier.test/settings/workspace';

    $this->get($url)->assertOk()->assertSee('Office working hours')
        ->assertSee('name="office_opens" value="10:00"', false)->assertSee('name="office_closes" value="19:00"', false);

    $this->patchJson($url, officeSettingsInput(['office_opens' => '09:30', 'office_closes' => '18:15']))->assertOk();
    $this->getJson($url)->assertOk()->assertJsonPath('values.office_opens', '09:30')->assertJsonPath('values.office_closes', '18:15');
    $this->get($url)->assertOk()->assertSee('name="office_opens" value="09:30"', false)->assertSee('name="office_closes" value="18:15"', false);

    // Other settings saved without the office time leave it as it is.
    $this->patchJson($url, officeSettingsInput(['revision' => 1, 'brand_name' => 'Studio One']))->assertOk();
    $this->getJson($url)->assertJsonPath('values.office_opens', '09:30')->assertJsonPath('values.office_closes', '18:15')->assertJsonPath('values.brand_name', 'Studio One');

    $other = $this->entitlementFixture();
    $this->signIntoPanel($other['user']);
    $this->getJson($url)->assertOk()->assertJsonPath('values.office_opens', '10:00')->assertJsonPath('values.office_closes', '19:00');
});

test('office time that is not a real time, or closes before it opens, is refused and nothing is saved', function (array $officeTime, string $field) {
    $fixture = $this->entitlementFixture();
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $url = 'http://app.atelier.test/settings/workspace';

    $this->patchJson($url, officeSettingsInput($officeTime))->assertUnprocessable()->assertJsonValidationErrors($field);

    $this->getJson($url)->assertJsonPath('revision', 0)->assertJsonPath('values.office_opens', '10:00')->assertJsonPath('values.office_closes', '19:00');
})->with([
    'closes before it opens' => [['office_opens' => '10:00', 'office_closes' => '09:00'], 'office_closes'],
    'closes when it opens' => [['office_opens' => '10:00', 'office_closes' => '10:00'], 'office_closes'],
    'only closing sent, before the saved opening' => [['office_closes' => '08:30'], 'office_closes'],
    'only opening sent, after the saved closing' => [['office_opens' => '19:30'], 'office_closes'],
    'hour that does not exist' => [['office_opens' => '25:00', 'office_closes' => '19:00'], 'office_opens'],
    'time without a leading zero' => [['office_opens' => '9:00', 'office_closes' => '19:00'], 'office_opens'],
    'words in place of a time' => [['office_opens' => '10:00', 'office_closes' => 'evening'], 'office_closes'],
    'empty opening time' => [['office_opens' => '', 'office_closes' => '19:00'], 'office_opens'],
    'a list in place of a time' => [['office_opens' => ['10:00'], 'office_closes' => '19:00'], 'office_opens'],
]);

test('only a member who can manage the company can change the office time', function () {
    $fixture = $this->entitlementFixture();
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $url = 'http://app.atelier.test/settings/workspace';

    foreach (['manager', 'sales', 'site_visitor_lead', 'site_visitor', 'estimator', 'viewer'] as $role) {
        DB::table('memberships')->where('tenant_id', $fixture['tenant']->id)->update(['role' => $role]);
        $this->patchJson($url, officeSettingsInput(['office_opens' => '08:00', 'office_closes' => '22:00']))->assertForbidden();
    }

    DB::table('memberships')->where('tenant_id', $fixture['tenant']->id)->update(['role' => 'owner']);
    $this->getJson($url)->assertJsonPath('revision', 0)->assertJsonPath('values.office_opens', '10:00');
});

// A refused save used to answer only "Check the highlighted fields and try again" with nothing highlighted for every field
// except the office time. Each refusal now names its field, on the page (under the field) and in the JSON answer.
test('a refused workspace setting says which field and why, and nothing is saved', function (array $change, string $message) {
    $fixture = $this->entitlementFixture();
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $url = 'http://app.atelier.test/settings/workspace';
    // What the page's form sends: the two lists as text, one option per line.
    $form = $change + ['revision' => 0, 'project_types' => "Full home interior\nModular kitchen", 'property_types' => 'Apartment', 'markup_percent' => '10', 'discount_percent' => '0', 'tax_percent' => '18',
        'office_opens' => '10:00', 'office_closes' => '19:00', 'brand_name' => 'Kept Brand', 'brand_tagline' => '', 'quote_footer' => '', 'quote_terms' => ''];

    $this->from($url)->followingRedirects()->patch($url, $form)->assertOk()
        ->assertSee($message)
        ->assertSee('role="alert">'.e($message), false)
        ->assertSee('value="'.e($form['brand_name']).'"', false) // what was typed is kept
        ->assertDontSee('Workspace defaults saved');
    $json = $this->patchJson($url, $form)->assertUnprocessable();
    expect(collect($json->json('errors'))->flatten()->all())->toContain($message);

    $this->getJson($url)->assertJsonPath('revision', 0)->assertJsonPath('values.brand_name', '');
})->with([
    'no project type' => [['project_types' => ''], 'Add at least one project type.'],
    'only blank lines as property types' => [['property_types' => " \n  \n"], 'Add at least one property type.'],
    'the same project type twice' => [['project_types' => "Kitchen\nkitchen"], 'Each project type can be listed only once.'],
    'the same property type twice' => [['property_types' => "Villa\nVilla"], 'Each property type can be listed only once.'],
    '31 project types' => [['project_types' => implode("\n", array_map(fn (int $i): string => 'Type '.$i, range(1, 31)))], 'Keep at most 30 project types.'],
    '31 property types' => [['property_types' => implode("\n", array_map(fn (int $i): string => 'Type '.$i, range(1, 31)))], 'Keep at most 30 property types.'],
    'a project type of 81 characters' => [['project_types' => str_repeat('a', 81)], 'A project type can have at most 80 characters.'],
    'a property type of 81 characters' => [['property_types' => str_repeat('a', 81)], 'A property type can have at most 80 characters.'],
    'markup left empty' => [['markup_percent' => ''], 'Enter the default markup % (0 for none).'],
    'discount left empty' => [['discount_percent' => ''], 'Enter the default discount % (0 for none).'],
    'tax left empty' => [['tax_percent' => ''], 'Enter the default tax / GST % (0 for none).'],
    'markup above 1000' => [['markup_percent' => '1000.0001'], 'Default markup must be a number from 0 to 1000, with at most 4 decimals.'],
    'negative markup' => [['markup_percent' => '-1'], 'Default markup must be a number from 0 to 1000, with at most 4 decimals.'],
    'markup with five decimals' => [['markup_percent' => '1.12345'], 'Default markup must be a number from 0 to 1000, with at most 4 decimals.'],
    'markup in words' => [['markup_percent' => 'twenty'], 'Default markup must be a number from 0 to 1000, with at most 4 decimals.'],
    'discount above 100' => [['discount_percent' => '100.5'], 'Default discount must be a number from 0 to 100, with at most 4 decimals.'],
    'negative discount' => [['discount_percent' => '-0.5'], 'Default discount must be a number from 0 to 100, with at most 4 decimals.'],
    'tax above 100' => [['tax_percent' => '101'], 'Default tax / GST must be a number from 0 to 100, with at most 4 decimals.'],
    'tax with a percent sign' => [['tax_percent' => '18%'], 'Default tax / GST must be a number from 0 to 100, with at most 4 decimals.'],
    'brand name of 121 characters' => [['brand_name' => str_repeat('b', 121)], 'The quotation brand name field must not be greater than 120 characters.'],
    'tagline of 161 characters' => [['brand_tagline' => str_repeat('t', 161)], 'The company tagline field must not be greater than 160 characters.'],
    'footer note of 241 characters' => [['quote_footer' => str_repeat('f', 241)], 'The quotation footer note field must not be greater than 240 characters.'],
    'terms of 1001 characters' => [['quote_terms' => str_repeat('q', 1001)], 'The default quotation terms field must not be greater than 1000 characters.'],
    'no opening time' => [['office_opens' => ''], 'Choose the office opening time.'],
    'no closing time' => [['office_closes' => ''], 'Choose the office closing time.'],
    'an opening time that does not exist' => [['office_opens' => '25:00'], 'Choose a valid office opening time.'],
    'closing before opening' => [['office_opens' => '18:00', 'office_closes' => '09:00'], 'Office closing time must be after the opening time.'],
]);

test('the boundary values of the workspace settings are accepted and stored', function (array $change, string $key, mixed $stored) {
    $fixture = $this->entitlementFixture();
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $url = 'http://app.atelier.test/settings/workspace';
    $form = $change + ['revision' => 0, 'project_types' => 'Full home interior', 'property_types' => 'Apartment', 'markup_percent' => '10', 'discount_percent' => '0', 'tax_percent' => '18',
        'office_opens' => '10:00', 'office_closes' => '19:00'];

    $this->from($url)->followingRedirects()->patch($url, $form)->assertOk()->assertSee('Workspace defaults saved')->assertDontSee('role="alert"', false);

    $this->getJson($url)->assertJsonPath('revision', 1)->assertJsonPath('values.'.$key, $stored);
})->with([
    'markup 1000' => [['markup_percent' => '1000'], 'markup_percent', '1000'],
    'markup 0' => [['markup_percent' => '0'], 'markup_percent', '0'],
    'markup with a leading zero' => [['markup_percent' => '05'], 'markup_percent', '5'],
    'discount 100' => [['discount_percent' => '100'], 'discount_percent', '100'],
    'tax with four decimals' => [['tax_percent' => '0.0001'], 'tax_percent', '0.0001'],
    '30 project types' => [['project_types' => implode("\r\n", array_map(fn (int $i): string => 'Type '.$i, range(1, 30)))], 'project_types.29', 'Type 30'],
    'a property type of 80 characters' => [['property_types' => str_repeat('a', 80)], 'property_types.0', str_repeat('a', 80)],
    'Hindi, emoji and markup in the brand name' => [['brand_name' => 'स्टूडियो 😀 <b>x</b>'], 'brand_name', 'स्टूडियो 😀 <b>x</b>'],
    'office open the whole day' => [['office_opens' => '00:00', 'office_closes' => '23:59'], 'office_closes', '23:59'],
]);
