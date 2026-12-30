<?php

// Importing a rate sheet (CSV) into the rate library.
//  1. For an item the studio already has, a rate the file leaves out (no such column, or an empty cell) stays as it is.
//     Only a rate typed in the file changes it, and only a typed 0 makes it zero.
//  2. The same holds for the item's wastage, unit, specification and subcategory.
//  3. A new item has no rate to keep: both of its rates must be typed (0 is allowed), or the file is refused.
//  4. A value that is not a valid amount is refused. A refused file saves nothing at all.
//  5. Only members who may edit the rate library can import, and a file never touches another company's rates.
// Every rule is checked with several cases; the expected result of each case is written out in its dataset.

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;
use Tests\TestCase;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

const AUDIT_CATALOGUE_APP = 'http://app.atelier.test';

// The item the studio already has, as a complete file row, and what the rate library holds for it after that import.
const AUDIT_CATALOGUE_ITEM = [
    'code' => 'WRD-900', 'name' => 'Hinged Wardrobe', 'category' => 'Wardrobes', 'subcategory' => 'Hinged', 'unit' => 'rft',
    'material_rate' => '1150.50', 'labour_rate' => '240.25', 'wastage_percent' => '7.5', 'specification' => 'Laminate finish',
];
const AUDIT_CATALOGUE_STORED = [
    'name' => 'Hinged Wardrobe', 'category' => 'Wardrobes', 'subcategory' => 'Hinged', 'unit' => 'rft',
    'material' => '1150.50', 'labour' => '240.25', 'waste' => '7.50', 'specification' => 'Laminate finish', 'versions' => 1,
];

// An item the studio does not have yet, without its rates.
const AUDIT_CATALOGUE_NEW = ['code' => 'NEW-001', 'name' => 'Loft Shutter', 'category' => 'Storage'];

const AUDIT_CATALOGUE_BAD_MATERIAL = 'Material rate must be a valid non-negative amount up to 99,99,999.99.';
const AUDIT_CATALOGUE_BAD_LABOUR = 'Labour rate must be a valid non-negative amount up to 99,99,999.99.';
const AUDIT_CATALOGUE_BAD_WASTAGE = 'Wastage percent must be between 0 and 50.';

beforeEach(function () {
    $this->withCredentials();
    $this->withoutMiddleware(ThrottleRequests::class);
});

/** A studio on an active plan, with its Owner signed in. */
function auditCatalogueStudio(TestCase $test): array
{
    $fixture = (fn () => $this->entitlementFixture())->call($test);
    auditCatalogueSignIn($test, $fixture['user']);

    return ['tenant' => (int) $fixture['tenant']->id, 'owner' => $fixture['user']];
}

function auditCatalogueSignIn(TestCase $test, User $user): void
{
    app('auth')->forgetGuards();
    (fn () => $this->signIntoPanel($user))->call($test);
}

function auditCatalogueMember(array $studio, string $role): User
{
    $user = User::factory()->create(['password' => 'acceptance-test-passphrase']);
    DB::table('memberships')->insert([
        'public_id' => (string) Str::ulid(), 'tenant_id' => $studio['tenant'], 'user_id' => $user->id, 'role' => $role,
        'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
    ]);

    return $user;
}

/**
 * The studio's item as a file row with the given cells changed. A null cell leaves that column out of the row.
 *
 * @param  array<string, ?string>  $cells
 * @return array<string, string>
 */
function auditCatalogueRow(array $cells = []): array
{
    return array_filter($cells + AUDIT_CATALOGUE_ITEM, fn (?string $cell): bool => $cell !== null);
}

/**
 * Uploads a rate sheet made of the given rows. The file has only the columns its rows name: a column that no row
 * names is not in the file at all, and a row that does not name a column of the file has an empty cell there.
 *
 * @param  array<string, string>  ...$rows
 */
function auditCatalogueUpload(TestCase $test, array ...$rows): TestResponse
{
    $columns = array_keys(array_merge(...$rows));
    $sheet = fopen('php://temp', 'w+');
    fputcsv($sheet, $columns, ',', '"', '');
    foreach ($rows as $row) {
        fputcsv($sheet, array_map(fn (string $column): string => $row[$column] ?? '', $columns), ',', '"', '');
    }
    rewind($sheet);
    $csv = (string) stream_get_contents($sheet);
    fclose($sheet);

    return $test->postJson(AUDIT_CATALOGUE_APP.'/rate-catalogue/import', ['csv_file' => UploadedFile::fake()->createWithContent('rates.csv', $csv)]);
}

/** What the rate library holds for an item: its details, its current rates and how many rate versions it has. */
function auditCatalogueStored(int $tenant, string $code = 'WRD-900'): ?array
{
    $item = DB::table('boq_catalogue_items as item')
        ->join('boq_catalogue_item_versions as rate', 'rate.id', '=', 'item.current_version_id')
        ->join('boq_categories as category', 'category.id', '=', 'item.category_id')
        ->join('boq_units as unit', 'unit.id', '=', 'rate.unit_id')
        ->leftJoin('boq_subcategories as subcategory', 'subcategory.id', '=', 'item.subcategory_id')
        ->where('item.tenant_id', $tenant)->where('item.code', $code)
        ->first(['item.id', 'rate.name', 'category.name as category', 'subcategory.name as subcategory', 'unit.code as unit',
            'rate.material_rate_minor', 'rate.labour_rate_minor', 'rate.default_waste_bps', 'rate.specification']);
    if ($item === null) {
        return null;
    }
    $decimal = fn (int $hundredths): string => number_format($hundredths / 100, 2, '.', '');

    return [
        'name' => $item->name, 'category' => $item->category, 'subcategory' => $item->subcategory, 'unit' => $item->unit,
        'material' => $decimal((int) $item->material_rate_minor), 'labour' => $decimal((int) $item->labour_rate_minor),
        'waste' => $decimal((int) $item->default_waste_bps), 'specification' => $item->specification,
        'versions' => DB::table('boq_catalogue_item_versions')->where('catalogue_item_id', $item->id)->count(),
    ];
}

// ── Rule 1: a rate the file leaves out stays as it is ───────────────────────────────────────────────────────────────

it('keeps a rate the file leaves out and changes only a rate typed in the file', function (?string $materialCell, ?string $labourCell, string $material, string $labour, int $versions) {
    $studio = auditCatalogueStudio($this);
    auditCatalogueUpload($this, AUDIT_CATALOGUE_ITEM)->assertCreated()->assertJson(['created' => 1, 'updated' => 0]);

    auditCatalogueUpload($this, auditCatalogueRow(['material_rate' => $materialCell, 'labour_rate' => $labourCell]))
        ->assertCreated()->assertJson(['created' => 0, 'updated' => $versions - 1]);

    expect(auditCatalogueStored($studio['tenant']))->toEqual(['material' => $material, 'labour' => $labour, 'versions' => $versions] + AUDIT_CATALOGUE_STORED);
})->with([
    // material rate in the file, labour rate in the file (null: the file has no such column),
    // material rate afterwards, labour rate afterwards, rate versions afterwards (1: nothing was changed)
    'no rate columns' => [null, null, '1150.50', '240.25', 1],
    'both cells empty' => ['', '', '1150.50', '240.25', 1],
    'both cells only spaces' => ['  ', ' ', '1150.50', '240.25', 1],
    'a rupee sign with no amount' => ['₹', 'Rs.', '1150.50', '240.25', 1],
    'the same rates typed again' => ['1150.50', '240.25', '1150.50', '240.25', 1],
    'no material column, labour typed' => [null, '300', '1150.50', '300.00', 2],
    'material typed, no labour column' => ['1200', null, '1200.00', '240.25', 2],
    'material empty, labour typed' => ['', '310.5', '1150.50', '310.50', 2],
    'material typed, labour empty' => ['999.99', '', '999.99', '240.25', 2],
    'material typed 0, labour empty' => ['0', '', '0.00', '240.25', 2],
    'material empty, labour typed 0' => ['', '0', '1150.50', '0.00', 2],
    'material typed 0, no labour column' => ['0', null, '0.00', '240.25', 2],
    'both typed 0' => ['0', '0', '0.00', '0.00', 2],
    'both typed 0.00' => ['0.00', '0.00', '0.00', '0.00', 2],
    'zero with a currency sign' => ['₹0', 'Rs. 0', '0.00', '0.00', 2],
    'amounts with currency signs and commas' => ['₹1,250.00', 'INR 275', '1250.00', '275.00', 2],
    'amounts written short' => ['.5', '10.', '0.50', '10.00', 2],
    'amounts with more than two decimals' => ['1.005', '2.004', '1.01', '2.00', 2],
    'the highest and the lowest amount' => ['9999999.99', '0.01', '9999999.99', '0.01', 2],
]);

it('keeps the rates when the file changes something else about the item', function (array $cells, array $changed) {
    $studio = auditCatalogueStudio($this);
    auditCatalogueUpload($this, AUDIT_CATALOGUE_ITEM)->assertCreated();

    auditCatalogueUpload($this, auditCatalogueRow($cells))->assertCreated()->assertJson(['created' => 0, 'updated' => 1]);

    expect(auditCatalogueStored($studio['tenant']))->toEqual($changed + ['versions' => 2] + AUDIT_CATALOGUE_STORED);
})->with([
    // the cells of the row (null: the file has no such column), what is different about the item afterwards
    'new name, no rate columns' => [['name' => 'Hinged Wardrobe 2 Door', 'material_rate' => null, 'labour_rate' => null], ['name' => 'Hinged Wardrobe 2 Door']],
    'new name, rate cells empty' => [['name' => 'Hinged Wardrobe 2 Door', 'material_rate' => '', 'labour_rate' => ''], ['name' => 'Hinged Wardrobe 2 Door']],
    'new specification, no rate columns' => [['specification' => 'Acrylic finish', 'material_rate' => null, 'labour_rate' => null], ['specification' => 'Acrylic finish']],
    'new unit, rate cells empty' => [['unit' => 'sqm', 'material_rate' => '', 'labour_rate' => ''], ['unit' => 'sqm']],
    'new wastage, no rate columns' => [['wastage_percent' => '10', 'material_rate' => null, 'labour_rate' => null], ['waste' => '10.00']],
    'new subcategory, rate cells empty' => [['subcategory' => 'Sliding', 'material_rate' => '', 'labour_rate' => ''], ['subcategory' => 'Sliding']],
    'new category, no rate columns' => [['category' => 'Storage', 'subcategory' => 'Lofts', 'material_rate' => null, 'labour_rate' => null], ['category' => 'Storage', 'subcategory' => 'Lofts']],
]);

// ── Rule 2: wastage, unit, specification and subcategory the file leaves out stay as they are ───────────────────────

it('keeps the wastage the file leaves out and changes only a wastage typed in the file', function (?string $cell, string $waste, int $versions) {
    $studio = auditCatalogueStudio($this);
    auditCatalogueUpload($this, AUDIT_CATALOGUE_ITEM)->assertCreated();

    auditCatalogueUpload($this, auditCatalogueRow(['wastage_percent' => $cell]))->assertCreated()->assertJson(['created' => 0, 'updated' => $versions - 1]);

    expect(auditCatalogueStored($studio['tenant']))->toEqual(['waste' => $waste, 'versions' => $versions] + AUDIT_CATALOGUE_STORED);
})->with([
    // wastage in the file (null: no such column), wastage afterwards, rate versions afterwards
    'no wastage column' => [null, '7.50', 1],
    'cell empty' => ['', '7.50', 1],
    'cell only spaces' => ['   ', '7.50', 1],
    'a percent sign with no number' => ['%', '7.50', 1],
    'the same wastage typed again' => ['7.5', '7.50', 1],
    'typed 0' => ['0', '0.00', 2],
    'typed 0%' => ['0%', '0.00', 2],
    'typed 12.5' => ['12.5', '12.50', 2],
    'typed 12.5 %' => ['12.5 %', '12.50', 2],
    'the highest wastage' => ['50', '50.00', 2],
]);

it('keeps the unit, specification and subcategory the file leaves out', function (array $cells, array $changed) {
    $studio = auditCatalogueStudio($this);
    auditCatalogueUpload($this, AUDIT_CATALOGUE_ITEM)->assertCreated();

    auditCatalogueUpload($this, auditCatalogueRow($cells))->assertCreated()->assertJson(['created' => 0, 'updated' => $changed === [] ? 0 : 1]);

    expect(auditCatalogueStored($studio['tenant']))->toEqual($changed + AUDIT_CATALOGUE_STORED);
})->with([
    // the cells of the row (null: the file has no such column), what is different about the item afterwards
    'no unit column' => [['unit' => null], []],
    'unit cell empty' => [['unit' => ''], []],
    'unit typed' => [['unit' => 'sqm'], ['unit' => 'sqm', 'versions' => 2]],
    'no specification column' => [['specification' => null], []],
    'specification cell empty' => [['specification' => ''], []],
    'specification typed' => [['specification' => 'Acrylic finish'], ['specification' => 'Acrylic finish', 'versions' => 2]],
    'no subcategory column' => [['subcategory' => null], []],
    'subcategory cell empty' => [['subcategory' => ''], []],
    'subcategory typed' => [['subcategory' => 'Sliding'], ['subcategory' => 'Sliding', 'versions' => 2]],
    'only the code, name and category columns' => [[
        'subcategory' => null, 'unit' => null, 'material_rate' => null, 'labour_rate' => null, 'wastage_percent' => null, 'specification' => null,
    ], []],
    'only the name and category columns' => [[
        'code' => null, 'subcategory' => null, 'unit' => null, 'material_rate' => null, 'labour_rate' => null, 'wastage_percent' => null, 'specification' => null,
    ], []],
    'every cell empty except the code, name and category' => [[
        'subcategory' => '', 'unit' => '', 'material_rate' => '', 'labour_rate' => '', 'wastage_percent' => '', 'specification' => '',
    ], []],
]);

it('keeps the subcategory only while the item stays in its category', function (array $cells, array $changed) {
    $studio = auditCatalogueStudio($this);
    auditCatalogueUpload($this, AUDIT_CATALOGUE_ITEM)->assertCreated();

    auditCatalogueUpload($this, auditCatalogueRow($cells))->assertCreated();

    expect(auditCatalogueStored($studio['tenant']))->toEqual($changed + AUDIT_CATALOGUE_STORED);
})->with([
    // the cells of the row (null: the file has no such column), what is different about the item afterwards
    'same category in capitals, no subcategory column' => [['category' => 'WARDROBES', 'subcategory' => null], []],
    'same category in capitals, subcategory empty' => [['category' => 'WARDROBES', 'subcategory' => ''], []],
    'another category, no subcategory column' => [['category' => 'Storage', 'subcategory' => null], ['category' => 'Storage', 'subcategory' => null, 'versions' => 2]],
    'another category, subcategory empty' => [['category' => 'Storage', 'subcategory' => ''], ['category' => 'Storage', 'subcategory' => null, 'versions' => 2]],
    'another category with its own subcategory' => [['category' => 'Storage', 'subcategory' => 'Lofts'], ['category' => 'Storage', 'subcategory' => 'Lofts', 'versions' => 2]],
    'another category, rates left out too' => [
        ['category' => 'Storage', 'subcategory' => '', 'material_rate' => '', 'labour_rate' => null],
        ['category' => 'Storage', 'subcategory' => null, 'versions' => 2],
    ],
]);

// ── Rule 3: a new item needs both of its rates ──────────────────────────────────────────────────────────────────────

it('refuses a new item whose rate is left out, and saves nothing from that file', function (?string $materialCell, ?string $labourCell, string $missing) {
    $studio = auditCatalogueStudio($this);
    auditCatalogueUpload($this, AUDIT_CATALOGUE_ITEM)->assertCreated();

    // Row 2 renames the item the studio has and leaves its rates out, which is allowed. Row 3 is the new item.
    auditCatalogueUpload($this,
        auditCatalogueRow(['name' => 'Hinged Wardrobe 2 Door', 'material_rate' => null, 'labour_rate' => null]),
        AUDIT_CATALOGUE_NEW + array_filter(['material_rate' => $materialCell, 'labour_rate' => $labourCell], fn (?string $cell): bool => $cell !== null),
    )->assertStatus(422)->assertJsonPath('errors.csv_file.0', "Row 3: {$missing} is missing. A new item needs both rates; enter 0 if there is none.");

    expect(auditCatalogueStored($studio['tenant']))->toEqual(AUDIT_CATALOGUE_STORED)
        ->and(auditCatalogueStored($studio['tenant'], 'NEW-001'))->toBeNull()
        ->and(DB::table('boq_catalogue_items')->where('tenant_id', $studio['tenant'])->count())->toBe(1);
})->with([
    // material rate of the new item, its labour rate (null: the file has no such column), the rate named in the message
    'no rate columns' => [null, null, 'Material rate'],
    'both cells empty' => ['', '', 'Material rate'],
    'both cells only spaces' => ['  ', ' ', 'Material rate'],
    'a rupee sign with no amount' => ['₹', '₹', 'Material rate'],
    'no material column, labour typed' => [null, '250', 'Material rate'],
    'material empty, labour typed' => ['', '250', 'Material rate'],
    'material empty, labour typed 0' => ['', '0', 'Material rate'],
    'material typed, no labour column' => ['1200', null, 'Labour rate'],
    'material typed, labour empty' => ['1200', '', 'Labour rate'],
    'material typed 0, labour empty' => ['0', '', 'Labour rate'],
]);

it('saves a new item with the rates typed for it, 0 included', function (array $cells, array $stored) {
    $studio = auditCatalogueStudio($this);

    auditCatalogueUpload($this, AUDIT_CATALOGUE_NEW + $cells)->assertCreated()->assertJson(['created' => 1, 'updated' => 0]);

    expect(auditCatalogueStored($studio['tenant'], 'NEW-001'))->toEqual($stored + [
        'name' => 'Loft Shutter', 'category' => 'Storage', 'subcategory' => null, 'unit' => 'sqft', 'waste' => '0.00', 'specification' => null, 'versions' => 1,
    ]);
})->with([
    // the other cells of the new item's row, what the rate library holds for it (unit sqft and wastage 0 when left out)
    'both rates typed 0' => [['material_rate' => '0', 'labour_rate' => '0'], ['material' => '0.00', 'labour' => '0.00']],
    'material typed, labour 0' => [['material_rate' => '1200', 'labour_rate' => '0'], ['material' => '1200.00', 'labour' => '0.00']],
    'material 0.00, labour typed' => [['material_rate' => '0.00', 'labour_rate' => '250.75'], ['material' => '0.00', 'labour' => '250.75']],
    'amounts with currency signs and commas' => [['material_rate' => '₹1,280.00', 'labour_rate' => 'Rs. 270'], ['material' => '1280.00', 'labour' => '270.00']],
    'every other cell empty' => [
        ['material_rate' => '80', 'labour_rate' => '40', 'subcategory' => '', 'unit' => '', 'wastage_percent' => '', 'specification' => ''],
        ['material' => '80.00', 'labour' => '40.00'],
    ],
    'every column typed' => [
        ['material_rate' => '80', 'labour_rate' => '40', 'subcategory' => 'Lofts', 'unit' => 'rft', 'wastage_percent' => '5%', 'specification' => 'Pine frame'],
        ['material' => '80.00', 'labour' => '40.00', 'subcategory' => 'Lofts', 'unit' => 'rft', 'waste' => '5.00', 'specification' => 'Pine frame'],
    ],
]);

it('keeps, changes and adds rates from one file', function (array $columns) {
    $studio = auditCatalogueStudio($this);
    $second = ['code' => 'WRD-901', 'name' => 'Sliding Wardrobe'] + AUDIT_CATALOGUE_ITEM;
    auditCatalogueUpload($this, AUDIT_CATALOGUE_ITEM, $second)->assertCreated()->assertJson(['created' => 2, 'updated' => 0]);
    $row = fn (array $cells): array => array_intersect_key($cells + AUDIT_CATALOGUE_ITEM, array_flip($columns));

    auditCatalogueUpload($this,
        $row(['material_rate' => '', 'labour_rate' => '']),
        $row(['code' => 'WRD-901', 'name' => 'Sliding Wardrobe', 'material_rate' => '0', 'labour_rate' => '']),
        $row(AUDIT_CATALOGUE_NEW + ['material_rate' => '80', 'labour_rate' => '0']),
    )->assertCreated()->assertJson(['created' => 1, 'updated' => 1]);

    // Without a code column the new item gets a code of its own, so it is found by its name.
    $newCode = (string) DB::table('boq_catalogue_items')->where('tenant_id', $studio['tenant'])->where('name', 'Loft Shutter')->value('code');
    expect(auditCatalogueStored($studio['tenant']))->toEqual(AUDIT_CATALOGUE_STORED)
        ->and(auditCatalogueStored($studio['tenant'], 'WRD-901'))->toEqual(['name' => 'Sliding Wardrobe', 'material' => '0.00', 'versions' => 2] + AUDIT_CATALOGUE_STORED)
        ->and(auditCatalogueStored($studio['tenant'], $newCode))->toMatchArray(['material' => '80.00', 'labour' => '0.00', 'versions' => 1])
        ->and(DB::table('boq_catalogue_items')->where('tenant_id', $studio['tenant'])->count())->toBe(3);
})->with([
    'a file with every column' => [array_keys(AUDIT_CATALOGUE_ITEM)],
    'a file with only the code, name, category and rate columns' => [['code', 'name', 'category', 'material_rate', 'labour_rate']],
    'a file without the code column' => [['name', 'category', 'material_rate', 'labour_rate']],
]);

// ── Rule 4: a value that is not a valid amount is refused ───────────────────────────────────────────────────────────

it('refuses a value that is not a valid amount, and saves nothing from that file', function (string $column, string $cell, string $message) {
    $studio = auditCatalogueStudio($this);
    auditCatalogueUpload($this, AUDIT_CATALOGUE_ITEM)->assertCreated();

    // Row 2 is a complete new item. Row 3 gives the bad value for the item the studio has.
    auditCatalogueUpload($this,
        AUDIT_CATALOGUE_NEW + ['material_rate' => '80', 'labour_rate' => '40'],
        auditCatalogueRow([$column => $cell]),
    )->assertStatus(422)->assertJsonPath('errors.csv_file.0', 'Row 3: '.$message);

    expect(auditCatalogueStored($studio['tenant']))->toEqual(AUDIT_CATALOGUE_STORED)
        ->and(auditCatalogueStored($studio['tenant'], 'NEW-001'))->toBeNull();
})->with([
    // column, what is typed in it, the message
    'negative material rate' => ['material_rate', '-5', AUDIT_CATALOGUE_BAD_MATERIAL],
    'material rate in words' => ['material_rate', 'on request', AUDIT_CATALOGUE_BAD_MATERIAL],
    'material rate with letters' => ['material_rate', '12abc', AUDIT_CATALOGUE_BAD_MATERIAL],
    'material rate with two decimal points' => ['material_rate', '1.2.3', AUDIT_CATALOGUE_BAD_MATERIAL],
    'material rate above the highest amount' => ['material_rate', '10000000', AUDIT_CATALOGUE_BAD_MATERIAL],
    'negative labour rate' => ['labour_rate', '-0.01', AUDIT_CATALOGUE_BAD_LABOUR],
    'labour rate in words' => ['labour_rate', 'free', AUDIT_CATALOGUE_BAD_LABOUR],
    'labour rate as a formula' => ['labour_rate', '=100+50', AUDIT_CATALOGUE_BAD_LABOUR],
    'labour rate above the highest amount' => ['labour_rate', '99999999.99', AUDIT_CATALOGUE_BAD_LABOUR],
    'negative wastage' => ['wastage_percent', '-1', AUDIT_CATALOGUE_BAD_WASTAGE],
    'wastage just above 50' => ['wastage_percent', '50.01', AUDIT_CATALOGUE_BAD_WASTAGE],
    'wastage of 100%' => ['wastage_percent', '100%', AUDIT_CATALOGUE_BAD_WASTAGE],
    'wastage in words' => ['wastage_percent', 'five', AUDIT_CATALOGUE_BAD_WASTAGE],
]);

// ── Rule 5: who may import, and whose rates a file can reach ────────────────────────────────────────────────────────

it('lets only members who may edit the rate library import a file', function (string $role, int $status, array $changed) {
    $studio = auditCatalogueStudio($this);
    auditCatalogueUpload($this, AUDIT_CATALOGUE_ITEM)->assertCreated();
    match ($role) {
        'owner' => null,
        'signed out' => (function () {
            $this->defaultCookies = [];
            app('auth')->forgetGuards();
        })->call($this),
        default => auditCatalogueSignIn($this, auditCatalogueMember($studio, $role)),
    };

    auditCatalogueUpload($this, auditCatalogueRow(['material_rate' => '', 'labour_rate' => '300']))->assertStatus($status);

    expect(auditCatalogueStored($studio['tenant']))->toEqual($changed + AUDIT_CATALOGUE_STORED);
})->with([
    // who uploads, response, what is different about the item afterwards
    'Owner' => ['owner', 201, ['labour' => '300.00', 'versions' => 2]],
    'Manager' => ['manager', 201, ['labour' => '300.00', 'versions' => 2]],
    'Estimator' => ['estimator', 201, ['labour' => '300.00', 'versions' => 2]],
    'Sales: refused' => ['sales', 403, []],
    'Viewer: refused' => ['viewer', 403, []],
    'Site visitor: refused' => ['site_visitor', 403, []],
    'nobody signed in: refused' => ['signed out', 401, []],
]);

it('never reaches the rates of another company that has the same item', function (?string $materialCell, ?string $labourCell, array $changed) {
    $other = auditCatalogueStudio($this);
    auditCatalogueUpload($this, AUDIT_CATALOGUE_ITEM)->assertCreated();
    $studio = auditCatalogueStudio($this);
    auditCatalogueUpload($this, AUDIT_CATALOGUE_ITEM)->assertCreated()->assertJson(['created' => 1, 'updated' => 0]);

    auditCatalogueUpload($this, auditCatalogueRow(['material_rate' => $materialCell, 'labour_rate' => $labourCell]))->assertCreated();

    expect(auditCatalogueStored($studio['tenant']))->toEqual($changed + AUDIT_CATALOGUE_STORED)
        ->and(auditCatalogueStored($other['tenant']))->toEqual(AUDIT_CATALOGUE_STORED);
})->with([
    // material rate in the file, labour rate in the file, what is different about the uploading company's item afterwards
    'rates left out' => [null, null, []],
    'rate cells empty' => ['', '', []],
    'rates typed 0' => ['0', '0', ['material' => '0.00', 'labour' => '0.00', 'versions' => 2]],
    'new rates typed' => ['1300', '260', ['material' => '1300.00', 'labour' => '260.00', 'versions' => 2]],
]);

it('does not borrow the rates another company has for the same item', function (?string $materialCell, ?string $labourCell) {
    $other = auditCatalogueStudio($this);
    auditCatalogueUpload($this, AUDIT_CATALOGUE_ITEM)->assertCreated();
    $studio = auditCatalogueStudio($this);

    // For the uploading company the item is new, so its rates must be typed.
    auditCatalogueUpload($this, auditCatalogueRow(['material_rate' => $materialCell, 'labour_rate' => $labourCell]))
        ->assertStatus(422)->assertJsonPath('errors.csv_file.0', 'Row 2: Material rate is missing. A new item needs both rates; enter 0 if there is none.');

    expect(auditCatalogueStored($studio['tenant']))->toBeNull()
        ->and(auditCatalogueStored($other['tenant']))->toEqual(AUDIT_CATALOGUE_STORED);
})->with([
    // material rate in the file, labour rate in the file (null: the file has no such column)
    'no rate columns' => [null, null],
    'rate cells empty' => ['', ''],
    'rate cells only spaces' => [' ', '  '],
]);

// ── Rule 6: after an import the page says what the file changed, also when it changed nothing ─────────────────────

/**
 * Uploads a rate sheet the way the "Import CSV" dialog does (a form post that goes back to the rate library).
 *
 * @param  array<string, string>  ...$rows
 */
function auditCatalogueUploadForm(TestCase $test, array ...$rows): TestResponse
{
    $columns = array_keys(array_merge(...$rows));
    $sheet = fopen('php://temp', 'w+');
    fputcsv($sheet, $columns, ',', '"', '');
    foreach ($rows as $row) {
        fputcsv($sheet, array_map(fn (string $column): string => $row[$column] ?? '', $columns), ',', '"', '');
    }
    rewind($sheet);
    $csv = (string) stream_get_contents($sheet);
    fclose($sheet);

    return $test->followingRedirects()->post(AUDIT_CATALOGUE_APP.'/rate-catalogue/import', ['csv_file' => UploadedFile::fake()->createWithContent('rates.csv', $csv)]);
}

it('says what the import changed, and says so when it changed nothing', function (array $before, array $file, string $message, int $items) {
    $studio = auditCatalogueStudio($this);
    if ($before !== []) {
        auditCatalogueUpload($this, ...$before)->assertCreated();
    }

    // The dialog's form goes back to the rate library, which shows the message.
    auditCatalogueUploadForm($this, ...$file)->assertOk()->assertSee($message)->assertDontSee('CSV import complete: .');

    expect(DB::table('boq_catalogue_items')->where('tenant_id', $studio['tenant'])->count())->toBe($items);
})->with(function (): array {
    $second = ['code' => 'NEW-001', 'name' => 'Loft Shutter', 'category' => 'Storage', 'material_rate' => '500', 'labour_rate' => '80'];
    $nothing = 'CSV import complete: nothing changed, every row already matches the rate catalogue.';

    return [
        // the rate library before the import, the rows of the file, the message afterwards, the items in the library afterwards
        'the same sheet a second time' => [[AUDIT_CATALOGUE_ITEM], [AUDIT_CATALOGUE_ITEM], $nothing, 1],
        'the same two rows a second time' => [[AUDIT_CATALOGUE_ITEM, $second], [AUDIT_CATALOGUE_ITEM, $second], $nothing, 2],
        'the same item with its rate cells left empty' => [[AUDIT_CATALOGUE_ITEM], [auditCatalogueRow(['material_rate' => '', 'labour_rate' => ''])], $nothing, 1],
        'the same item with no rate columns' => [[AUDIT_CATALOGUE_ITEM], [auditCatalogueRow(['material_rate' => null, 'labour_rate' => null])], $nothing, 1],
        'the same item written with a rupee sign and commas' => [[AUDIT_CATALOGUE_ITEM], [auditCatalogueRow(['material_rate' => '₹1,150.50'])], $nothing, 1],
        'one new item' => [[], [AUDIT_CATALOGUE_ITEM], 'CSV import complete: 1 new item created.', 1],
        'two new items' => [[], [AUDIT_CATALOGUE_ITEM, $second], 'CSV import complete: 2 new items created.', 2],
        'one changed rate' => [[AUDIT_CATALOGUE_ITEM], [auditCatalogueRow(['material_rate' => '1200'])], 'CSV import complete: 1 existing item updated.', 1],
        'two changed rates' => [[AUDIT_CATALOGUE_ITEM, $second], [auditCatalogueRow(['labour_rate' => '0']), ['material_rate' => '510'] + $second], 'CSV import complete: 2 existing items updated.', 2],
        'one new item and one changed rate' => [[AUDIT_CATALOGUE_ITEM], [auditCatalogueRow(['material_rate' => '1200']), $second], 'CSV import complete: 1 new item created, 1 existing item updated.', 2],
        'one row as it was and one new item' => [[AUDIT_CATALOGUE_ITEM], [AUDIT_CATALOGUE_ITEM, $second], 'CSV import complete: 1 new item created.', 2],
        'one row as it was and one changed rate' => [[AUDIT_CATALOGUE_ITEM, $second], [AUDIT_CATALOGUE_ITEM, ['labour_rate' => '95'] + $second], 'CSV import complete: 1 existing item updated.', 2],
    ];
});

// ── A file that cannot be imported says why ────────────────────────────────────────────────────────────────────────
// An empty file used to be answered by the file-type rule ("must be a file of type: csv, txt"), which says nothing
// about what is wrong with it. It now gets the importer's own message, like a file that has only blank lines.

const AUDIT_CATALOGUE_HEADER = "code,name,category,unit,material_rate,labour_rate\n";
const AUDIT_CATALOGUE_EMPTY = 'The CSV file is empty or missing a header row.';
const AUDIT_CATALOGUE_NO_ROWS = 'No rate rows were found below the CSV header.';
const AUDIT_CATALOGUE_WRONG_TYPE = 'The csv file field must be a file of type: csv, txt.';
const AUDIT_CATALOGUE_TOO_BIG = 'The csv file field must not be greater than 2048 kilobytes.';

/** The files of the cases below, by name: [file or null, what the import answers, the items in the rate library afterwards]. */
function auditCatalogueFile(string $case): array
{
    $csv = fn (string $content, string $name = 'rates.csv'): UploadedFile => UploadedFile::fake()->createWithContent($name, $content);
    // A fake upload takes its type from its name. A renamed file must be a real one, so that its content is looked at.
    $real = function (string $content, string $name): UploadedFile {
        $path = (string) tempnam(sys_get_temp_dir(), 'rates');
        file_put_contents($path, $content);

        return new UploadedFile($path, $name, null, null, true);
    };
    $png = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==', true);
    $good = AUDIT_CATALOGUE_HEADER."WRD-900,Hinged Wardrobe,Wardrobes,rft,1150.50,240.25\n";

    return match ($case) {
        'empty file' => [$csv(''), AUDIT_CATALOGUE_EMPTY, 0],
        'empty file named .txt' => [$csv('', 'rates.txt'), AUDIT_CATALOGUE_EMPTY, 0],
        'only blank lines' => [$csv("\n\n\n"), AUDIT_CATALOGUE_EMPTY, 0],
        'header only' => [$csv(AUDIT_CATALOGUE_HEADER), AUDIT_CATALOGUE_NO_ROWS, 0],
        'header and blank rows' => [$csv(AUDIT_CATALOGUE_HEADER.",,,,,\n\n"), AUDIT_CATALOGUE_NO_ROWS, 0],
        'header without the name column' => [$csv("code,unit\nWRD-900,rft\n"), 'CSV header must include at least "name" and "category" columns', 0],
        'a picture' => [UploadedFile::fake()->image('rates.png'), AUDIT_CATALOGUE_WRONG_TYPE, 0],
        'a picture renamed to .csv' => [$real($png, 'rates.csv'), AUDIT_CATALOGUE_WRONG_TYPE, 0],
        'a PDF renamed to .csv' => [$real("%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n", 'rates.csv'), AUDIT_CATALOGUE_WRONG_TYPE, 0],
        'a real empty file' => [$real('', 'rates.csv'), AUDIT_CATALOGUE_EMPTY, 0],
        'bigger than 2 MB' => [UploadedFile::fake()->create('rates.csv', 2049, 'text/csv'), AUDIT_CATALOGUE_TOO_BIG, 0],
        'no file chosen' => [null, 'The csv file field is required.', 0],
        'good file' => [$csv($good), 'CSV import complete: 1 new item created.', 1],
        'good file saved by Excel (with a byte-order mark)' => [$csv("\xEF\xBB\xBF".$good), 'CSV import complete: 1 new item created.', 1],
    };
}

dataset('rate sheets and what the import answers', [
    'empty file', 'empty file named .txt', 'only blank lines', 'header only', 'header and blank rows', 'header without the name column',
    'a picture', 'a picture renamed to .csv', 'a PDF renamed to .csv', 'a real empty file', 'bigger than 2 MB', 'no file chosen',
    'good file', 'good file saved by Excel (with a byte-order mark)',
]);

it('says in the import dialog what is wrong with the file', function (string $case) {
    $studio = auditCatalogueStudio($this);
    [$file, $message, $items] = auditCatalogueFile($case);

    // The dialog's form goes back to the rate library, which shows the answer.
    $page = $this->from(AUDIT_CATALOGUE_APP.'/rate-catalogue')->followingRedirects()
        ->post(AUDIT_CATALOGUE_APP.'/rate-catalogue/import', $file === null ? [] : ['csv_file' => $file])
        ->assertOk()->assertSee($message);
    if ($message !== AUDIT_CATALOGUE_WRONG_TYPE) {
        $page->assertDontSee('must be a file of type');
    }

    expect(DB::table('boq_catalogue_items')->where('tenant_id', $studio['tenant'])->count())->toBe($items);
})->with('rate sheets and what the import answers');

it('answers an app that uploads the file with the same reason', function (string $case) {
    $studio = auditCatalogueStudio($this);
    [$file, $message, $items] = auditCatalogueFile($case);

    $response = $this->postJson(AUDIT_CATALOGUE_APP.'/rate-catalogue/import', $file === null ? [] : ['csv_file' => $file]);
    if ($items > 0) {
        $response->assertCreated()->assertJsonPath('created', $items);
    } else {
        $response->assertStatus(422);
        expect((string) $response->json('errors.csv_file.0'))->toStartWith($message);
    }

    expect(DB::table('boq_catalogue_items')->where('tenant_id', $studio['tenant'])->count())->toBe($items);
})->with('rate sheets and what the import answers');

it('answers an empty file only for members who may import', function (string $role, int $status) {
    $studio = auditCatalogueStudio($this);
    if ($role !== 'owner') {
        auditCatalogueSignIn($this, auditCatalogueMember($studio, $role));
    }

    $response = $this->postJson(AUDIT_CATALOGUE_APP.'/rate-catalogue/import', ['csv_file' => UploadedFile::fake()->createWithContent('rates.csv', '')])
        ->assertStatus($status);
    if ($status === 422) {
        $response->assertJsonPath('errors.csv_file.0', AUDIT_CATALOGUE_EMPTY);
    }
})->with([
    'Owner: told the file is empty' => ['owner', 422],
    'Manager: told the file is empty' => ['manager', 422],
    'Estimator: told the file is empty' => ['estimator', 422],
    'Sales: refused' => ['sales', 403],
    'Viewer: refused' => ['viewer', 403],
    'Site visitor: refused' => ['site_visitor', 403],
]);

it('answers an empty file the same way on the old address of the rate library', function (string $path) {
    auditCatalogueStudio($this);

    $this->postJson(AUDIT_CATALOGUE_APP.$path, ['csv_file' => UploadedFile::fake()->createWithContent('rates.csv', '')])
        ->assertStatus(422)->assertJsonPath('errors.csv_file.0', AUDIT_CATALOGUE_EMPTY);
})->with(['/rate-catalogue/import', '/catalogue/import']);
