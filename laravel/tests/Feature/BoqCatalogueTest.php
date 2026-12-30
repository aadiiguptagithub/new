<?php

use App\Domain\Boq\Models\BoqCatalogueItem;
use App\Domain\Boq\Models\BoqCategory;
use App\Domain\Boq\Models\BoqSubcategory;
use App\Domain\Boq\Models\BoqUnit;
use App\Domain\Tenancy\Actions\WorkspaceDeviceToken;
use App\Domain\Tenancy\Models\Tenant;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BoqSubscriptionFixture;
use Tests\TestCase;

uses(DatabaseTransactions::class);

function boqWorkspaceSetup(string $role = 'owner'): array
{
    $password = Str::random(24);
    $user = User::factory()->create(['password' => $password]);
    $tenant = Tenant::create(['name' => 'BOQ Studio '.Str::random(6), 'slug' => 'boq-'.Str::lower((string) Str::ulid())]);
    BoqSubscriptionFixture::start($tenant);
    DB::table('memberships')->insert([
        'public_id' => (string) Str::ulid(),
        'tenant_id' => $tenant->id,
        'user_id' => $user->id,
        'role' => $role,
        'status' => 'active',
    ]);

    return [$user, $tenant, $password];
}

function boqLogin(TestCase $test, User $user, string $password): string
{
    $test->withCredentials();
    $response = $test->post('http://app.atelier.test/login', ['email' => $user->email, 'password' => $password]);
    // A new device has to give the studio's workspace token once before it is signed in.
    $response->assertRedirect('/login/workspace-token');
    $tenantId = (int) DB::table('memberships')->where('user_id', $user->id)->where('status', 'active')->orderBy('id')->value('tenant_id');
    $response = $test->withCookie('atelier_workspace_session', $response->getCookie('atelier_workspace_session')->getValue())
        ->post('http://app.atelier.test/login/workspace-token', ['workspace_token' => app(WorkspaceDeviceToken::class)->ensureTenantToken($tenantId)['token']]);
    $response->assertRedirect();

    return $response->getCookie('atelier_workspace_session')->getValue();
}

test('D4-A categories, subcategories, units, and immutable versioned rates work with classification integrity', function () {
    [$owner, $tenant, $password] = boqWorkspaceSetup('owner');
    $cookie = boqLogin($this, $owner, $password);

    $catRes = $this->withCookie('atelier_workspace_session', $cookie)
        ->postJson('http://app.atelier.test/api/v1/taxonomy/categories', [
            'name' => 'Carpentry & Joinery',
            'trade' => 'Woodwork',
        ])->assertCreated();
    $catId = $catRes->json('category.public_id');

    $otherCat = $this->withCookie('atelier_workspace_session', $cookie)
        ->postJson('http://app.atelier.test/api/v1/taxonomy/categories', [
            'name' => 'Electrical',
        ])->assertCreated();
    $otherCatId = $otherCat->json('category.public_id');

    $subRes = $this->withCookie('atelier_workspace_session', $cookie)
        ->postJson('http://app.atelier.test/api/v1/taxonomy/subcategories', [
            'category' => $catId,
            'name' => 'Wardrobes',
        ])->assertCreated();
    $subId = $subRes->json('subcategory.public_id');

    $this->withCookie('atelier_workspace_session', $cookie)
        ->post('http://app.atelier.test/catalogue/units/defaults')
        ->assertRedirect(route('workspace.catalogue.index'));

    $unitRes = $this->withCookie('atelier_workspace_session', $cookie)
        ->postJson('http://app.atelier.test/api/v1/catalogue/units', [
            'code' => 'lot',
            'name' => 'Lump sum lot',
            'measurement_type' => 'manual',
        ])->assertCreated();
    $unitId = $unitRes->json('unit.public_id');

    $this->withCookie('atelier_workspace_session', $cookie)
        ->postJson('http://app.atelier.test/api/v1/catalogue/items', [
            'code' => 'WRD-01',
            'name' => 'Sliding Wardrobe',
            'category' => $otherCatId,
            'subcategory' => $subId,
            'unit' => $unitId,
            'material_rate' => '1500.00',
            'labour_rate' => '450.25',
            'default_waste_pct' => 5,
        ])->assertUnprocessable()->assertJsonValidationErrors('subcategory');

    $itemRes = $this->withCookie('atelier_workspace_session', $cookie)
        ->postJson('http://app.atelier.test/api/v1/catalogue/items', [
            'code' => 'WRD-01',
            'name' => 'Sliding Wardrobe',
            'category' => $catId,
            'subcategory' => $subId,
            'unit' => $unitId,
            'material_rate' => '1500.00',
            'labour_rate' => '450.25',
            'default_waste_pct' => 5,
        ])->assertCreated();

    $itemPublicId = $itemRes->json('item.public_id');
    expect($itemRes->json('item.current_version.version'))->toBe(1);
    expect($itemRes->json('item.current_version.material_rate_minor'))->toBe(150000);
    expect($itemRes->json('item.current_version.labour_rate_minor'))->toBe(45025);

    $updated = $this->withCookie('atelier_workspace_session', $cookie)
        ->patchJson("http://app.atelier.test/api/v1/catalogue/items/{$itemPublicId}", [
            'code' => 'WRD-01',
            'name' => 'Sliding Wardrobe Pro',
            'category' => $catId,
            'subcategory' => $subId,
            'unit' => $unitId,
            'material_rate' => '1750.00',
            'labour_rate' => '500.00',
            'default_waste_pct' => 7.5,
            'revision' => 1,
        ])->assertOk();

    expect($updated->json('item.revision'))->toBe(2);
    expect($updated->json('item.current_version.version'))->toBe(2);
    expect($updated->json('item.versions'))->toHaveCount(2);

    $this->withCookie('atelier_workspace_session', $cookie)
        ->patchJson("http://app.atelier.test/api/v1/catalogue/items/{$itemPublicId}", [
            'code' => 'WRD-01',
            'name' => 'Stale Edit',
            'category' => $catId,
            'subcategory' => $subId,
            'unit' => $unitId,
            'material_rate' => '1800.00',
            'labour_rate' => '500.00',
            'default_waste_pct' => 5,
            'revision' => 1,
        ])->assertConflict();

    $this->withCookie('atelier_workspace_session', $cookie)
        ->getJson("http://app.atelier.test/api/v1/catalogue?category={$catId}&search=WRD")
        ->assertOk()
        ->assertJsonCount(1, 'items');
});

test('D4-A enforces workspace role matrix, tenant isolation, and MySQL composite FK integrity', function () {
    [$ownerA, $tenantA, $passA] = boqWorkspaceSetup('owner');
    [$salesA, , $passSales] = boqWorkspaceSetup('owner');
    DB::table('memberships')->where('user_id', $salesA->id)->delete();
    DB::table('memberships')->insert([
        'public_id' => (string) Str::ulid(),
        'tenant_id' => $tenantA->id,
        'user_id' => $salesA->id,
        'role' => 'sales',
        'status' => 'active',
    ]);
    [$ownerB, $tenantB, $passB] = boqWorkspaceSetup('owner');

    $cookieA = boqLogin($this, $ownerA, $passA);
    $cookieB = boqLogin($this, $ownerB, $passB);
    $cookieSales = boqLogin($this, $salesA, $passSales);

    $catA = $this->withCookie('atelier_workspace_session', $cookieA)
        ->postJson('http://app.atelier.test/api/v1/taxonomy/categories', ['name' => 'Lighting'])
        ->assertCreated()
        ->json('category.public_id');

    $this->withCookie('atelier_workspace_session', $cookieSales)
        ->postJson('http://app.atelier.test/api/v1/taxonomy/categories', ['name' => 'Unauthorized'])
        ->assertForbidden();

    $this->withCookie('atelier_workspace_session', $cookieB)
        ->postJson('http://app.atelier.test/api/v1/taxonomy/subcategories', [
            'category' => $catA,
            'name' => 'Cross Tenant Sub',
        ])->assertNotFound();

    $categoryRow = DB::table('boq_categories')->where('public_id', $catA)->first();
    expect(fn () => DB::table('boq_subcategories')->insert([
        'public_id' => (string) Str::ulid(),
        'tenant_id' => $tenantB->id,
        'category_id' => $categoryRow->id,
        'name' => 'Composite FK Violation',
        'status' => 'active',
        'revision' => 1,
    ]))->toThrow(QueryException::class);

    expect(BoqCategory::class)->not->toBeEmpty();
    expect(BoqSubcategory::class)->not->toBeEmpty();
    expect(BoqUnit::class)->not->toBeEmpty();
    expect(BoqCatalogueItem::class)->not->toBeEmpty();
});

test('categories and subcategories support standard interior taxonomy seeding, reassignment delete, and role/tenant guards', function () {
    [$owner, $tenant, $password] = boqWorkspaceSetup('owner');
    [$otherOwner, , $otherPassword] = boqWorkspaceSetup('owner');
    $cookie = boqLogin($this, $owner, $password);
    $otherCookie = boqLogin($this, $otherOwner, $otherPassword);

    $this->withCookie('atelier_workspace_session', $cookie)
        ->post('http://app.atelier.test/catalogue/categories/defaults')
        ->assertRedirect(route('workspace.taxonomy.index'));

    $categories = DB::table('boq_categories')->where('tenant_id', $tenant->id)->get();
    $subcategories = DB::table('boq_subcategories')->where('tenant_id', $tenant->id)->get();
    expect($categories->count())->toBe(8)
        ->and($subcategories->count())->toBe(18)
        ->and($categories->pluck('name')->contains(fn ($n) => str_contains($n, 'DEMO')))->toBeFalse();

    $kitchenCat = $categories->firstWhere('name', 'Modular Cabinets & Countertops');
    $wardrobeCat = $categories->firstWhere('name', 'Wardrobes & Custom Storage');
    $cabinetsSub = $subcategories->firstWhere('name', 'Base & Overhead Cabinets');

    $unitId = $this->withCookie('atelier_workspace_session', $cookie)
        ->postJson('http://app.atelier.test/api/v1/catalogue/units', [
            'code' => 'sqft', 'name' => 'Square feet', 'measurement_type' => 'area',
        ])->assertCreated()->json('unit.public_id');

    $itemId = $this->withCookie('atelier_workspace_session', $cookie)
        ->postJson('http://app.atelier.test/api/v1/catalogue/items', [
            'code' => 'MOD-101',
            'name' => 'BWP Marine Ply Base Cabinets',
            'category' => $kitchenCat->public_id,
            'subcategory' => $cabinetsSub->public_id,
            'unit' => $unitId,
            'material_rate' => '1650.00',
            'labour_rate' => '450.00',
        ])->assertCreated()->json('item.public_id');

    // Cross-tenant delete fails closed with 404
    $this->withCookie('atelier_workspace_session', $otherCookie)
        ->deleteJson("http://app.atelier.test/catalogue/categories/subcategories/{$cabinetsSub->public_id}")
        ->assertNotFound();

    // Deleting a subcategory unlinks assigned catalogue items safely and removes the subcategory
    $this->withCookie('atelier_workspace_session', $cookie)
        ->deleteJson("http://app.atelier.test/catalogue/categories/subcategories/{$cabinetsSub->public_id}")
        ->assertOk()
        ->assertJsonPath('deleted', true);

    expect(DB::table('boq_subcategories')->where('id', $cabinetsSub->id)->exists())->toBeFalse()
        ->and(DB::table('boq_catalogue_items')->where('public_id', $itemId)->value('subcategory_id'))->toBeNull();

    // Deleting a category that still holds catalogue items without reassign_category returns 422
    $this->withCookie('atelier_workspace_session', $cookie)
        ->deleteJson("http://app.atelier.test/catalogue/categories/categories/{$kitchenCat->public_id}")
        ->assertUnprocessable();

    // Deleting with reassign_category moves items to destination category and deletes the category + its subcategories
    $this->withCookie('atelier_workspace_session', $cookie)
        ->deleteJson("http://app.atelier.test/catalogue/categories/categories/{$kitchenCat->public_id}", [
            'reassign_category' => $wardrobeCat->public_id,
        ])->assertOk()->assertJsonPath('deleted', true);

    expect(DB::table('boq_categories')->where('id', $kitchenCat->id)->exists())->toBeFalse()
        ->and(DB::table('boq_catalogue_items')->where('public_id', $itemId)->value('category_id'))->toBe($wardrobeCat->id);

    // UI page renders Delete triggers and delete confirmation popup
    $this->withCookie('atelier_workspace_session', $cookie)
        ->get('http://app.atelier.test/catalogue/categories')
        ->assertOk()
        ->assertSee('delete-taxonomy-confirm', false)
        ->assertSee('Delete permanently');
});

test('Rate Catalogue CSV sample download and 1-click CSV bulk import create and version items safely per tenant', function () {
    [$owner, $tenant, $password] = boqWorkspaceSetup('owner');
    $cookie = boqLogin($this, $owner, $password);

    [$otherOwner, $otherTenant, $otherPassword] = boqWorkspaceSetup('owner');
    $otherCookie = boqLogin($this, $otherOwner, $otherPassword);

    // 1. Sample CSV downloads cleanly
    $sample = $this->withCookie('atelier_workspace_session', $cookie)
        ->get('http://app.atelier.test/rate-catalogue/sample.csv')
        ->assertOk()
        ->streamedContent();
    expect($sample)->toContain('code,name,category,subcategory,unit,material_rate,labour_rate,wastage_percent,specification');

    // 2. Bulk CSV upload auto-creates category, subcategory, unit, and catalogue items
    $csvContent = implode("\n", [
        'code,name,category,subcategory,unit,material_rate,labour_rate,wastage_percent,specification',
        'MOD-501,"Modular Base Cabinet 18mm BWP","Modular Cabinets & Countertops","Base & Overhead Cabinets",sqft,1300.00,260.00,5,"BWP marine ply carcass with laminate shutters"',
        'PNL-502,"Fluted Charcoal Wall Panel","Wall Panelling & Feature Joinery","TV Consoles & Media Panels",sqft,680.00,140.00,5,"Charcoal louver panels over 12mm ply backing"',
    ]);
    $csvFile = UploadedFile::fake()->createWithContent('studio-rates.csv', $csvContent);

    $this->withCookie('atelier_workspace_session', $cookie)
        ->postJson('http://app.atelier.test/rate-catalogue/import', ['csv_file' => $csvFile])
        ->assertCreated()
        ->assertJsonPath('created', 2)
        ->assertJsonPath('updated', 0);

    // Re-importing with updated rate for MOD-501 creates immutable version v2
    $csvUpdate = implode("\n", [
        'code,name,category,subcategory,unit,material_rate,labour_rate,wastage_percent,specification',
        'MOD-501,"Modular Base Cabinet 18mm BWP","Modular Cabinets & Countertops","Base & Overhead Cabinets",sqft,1400.00,280.00,5,"Updated supplier rate"',
    ]);
    $csvUpdateFile = UploadedFile::fake()->createWithContent('studio-rates-v2.csv', $csvUpdate);

    $this->withCookie('atelier_workspace_session', $cookie)
        ->postJson('http://app.atelier.test/rate-catalogue/import', ['csv_file' => $csvUpdateFile])
        ->assertCreated()
        ->assertJsonPath('created', 0)
        ->assertJsonPath('updated', 1);

    $itemRow = DB::table('boq_catalogue_items')->where('tenant_id', $tenant->id)->where('code', 'MOD-501')->first();
    expect($itemRow)->not->toBeNull();
    $versionCount = DB::table('boq_catalogue_item_versions')->where('tenant_id', $tenant->id)->where('catalogue_item_id', $itemRow->id)->count();
    expect($versionCount)->toBe(2);

    // Other tenant remains completely isolated
    $otherCount = DB::table('boq_catalogue_items')->where('tenant_id', $otherTenant->id)->where('code', 'MOD-501')->count();
    expect($otherCount)->toBe(0);

    $this->withCookie('atelier_workspace_session', $otherCookie)
        ->get('http://app.atelier.test/rate-catalogue')
        ->assertOk()
        ->assertDontSee('MOD-501');
});
