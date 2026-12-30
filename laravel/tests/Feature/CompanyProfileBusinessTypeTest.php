<?php

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

// SaaS Admin stores a company's business type from its own list (interior-design, architect, ...), the studio's Company
// profile page offers another list. The page used to show such a company "Select business type" and the next save of any
// other field erased the type. The stored type now stays in the list, selected, and is kept.

const PROFILE_URL = 'http://app.atelier.test/settings/company-profile';

/** @return array<string, mixed> the fixture, with its owner signed in and the business type stored as given */
function profileStudio(): Closure
{
    return function (?string $businessType): array {
        $fixture = $this->entitlementFixture();
        DB::table('tenants')->where('id', $fixture['tenant']->id)->update(['business_type' => $businessType]);
        $this->withCredentials();
        $this->signIntoPanel($fixture['user']);

        return $fixture;
    };
}

it('shows a business type given in SaaS Admin as the selected choice and keeps it when another field is saved', function (string $stored, string $label): void {
    $fixture = profileStudio()->call($this, $stored);

    $this->get(PROFILE_URL)->assertOk()
        ->assertSee('<option value="'.e($stored).'" selected>'.e($label).'</option>', false)
        ->assertSee('Interior Design Studio')
        ->assertSee('Commercial Fit-out');

    $this->from(PROFILE_URL)->followingRedirects()
        ->patch(PROFILE_URL, ['name' => 'Kept Type Studio', 'contact_name' => 'Asha Owner', 'city' => 'Jaipur', 'business_type' => $stored])
        ->assertOk()->assertSee('Company profile saved.')
        ->assertSee('<option value="'.e($stored).'" selected>'.e($label).'</option>', false);

    $tenant = DB::table('tenants')->where('id', $fixture['tenant']->id)->first();
    expect($tenant->business_type)->toBe($stored)->and($tenant->city)->toBe('Jaipur')->and($tenant->name)->toBe('Kept Type Studio');
})->with([
    'interior design studio' => ['interior-design', 'Interior design studio'],
    'architect' => ['architect', 'Architect'],
    'contractor' => ['contractor', 'Contractor'],
    'construction company' => ['construction', 'Construction company'],
    'other' => ['other', 'Other'],
    'a type from neither list' => ['Landscape & Lighting', 'Landscape & Lighting'],
]);

it('lists each business type of the studio page once and selects the stored one', function (string $stored): void {
    profileStudio()->call($this, $stored);

    $html = (string) $this->get(PROFILE_URL)->assertOk()
        ->assertSee('<option value="'.e($stored).'" selected>'.e($stored).'</option>', false)
        ->getContent();

    expect(substr_count($html, '<option value="'.e($stored).'"'))->toBe(1)
        ->and(substr_count($html, '<option value="interior-design"'))->toBe(0)
        ->and(preg_match_all('/<select name="business_type">(.*?)<\/select>/s', $html, $select))->toBe(1)
        ->and(substr_count($select[1][0], '<option '))->toBe(6);
})->with(['Interior Design Studio', 'Turnkey Interior Contractor', 'Architecture & Interiors', 'Modular Kitchen & Furniture', 'Commercial Fit-out']);

it('adds no extra choice when no business type is stored, and a save leaves it empty', function (?string $stored): void {
    $fixture = profileStudio()->call($this, $stored);

    $html = (string) $this->get(PROFILE_URL)->assertOk()->assertSee('Select business type')->getContent();
    preg_match('/<select name="business_type">(.*?)<\/select>/s', $html, $select);
    expect(substr_count($select[1], '<option '))->toBe(6)->and($select[1])->not->toContain(' selected');

    $this->patch(PROFILE_URL, ['name' => 'No Type Studio', 'contact_name' => 'Asha Owner', 'business_type' => ''])->assertRedirect();

    expect(DB::table('tenants')->where('id', $fixture['tenant']->id)->value('business_type'))->toBeNull();
})->with(['nothing stored' => [null], 'an empty text stored' => [''], 'only spaces stored' => ['  ']]);

it('still lets the owner change or clear a business type that came from SaaS Admin', function (string $choice, ?string $expected): void {
    $fixture = profileStudio()->call($this, 'interior-design');

    $this->from(PROFILE_URL)->followingRedirects()
        ->patch(PROFILE_URL, ['name' => 'Changed Type Studio', 'contact_name' => 'Asha Owner', 'business_type' => $choice])
        ->assertOk()->assertSee('Company profile saved.')
        ->assertDontSee('value="interior-design"', false);

    expect(DB::table('tenants')->where('id', $fixture['tenant']->id)->value('business_type'))->toBe($expected);
})->with([
    'to a studio type' => ['Commercial Fit-out', 'Commercial Fit-out'],
    'to another studio type' => ['Architecture & Interiors', 'Architecture & Interiors'],
    'cleared on purpose' => ['', null],
]);

it('keeps the company profile, with its business type, away from members who cannot manage the company', function (string $role): void {
    $fixture = profileStudio()->call($this, 'architect');
    DB::table('memberships')->where('tenant_id', $fixture['tenant']->id)->update(['role' => $role]);

    $this->get(PROFILE_URL)->assertForbidden();
    $this->patch(PROFILE_URL, ['name' => 'Taken Over', 'contact_name' => 'Someone', 'business_type' => ''])->assertForbidden();

    expect(DB::table('tenants')->where('id', $fixture['tenant']->id)->value('business_type'))->toBe('architect');
})->with(['manager', 'sales', 'site_visitor_lead', 'site_visitor', 'boq_lead', 'estimator', 'viewer']);
