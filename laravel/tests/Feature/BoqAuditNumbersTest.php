<?php

// BOQ audit · numbers as people type and read them.
//   19 "1,200" and "5,00,000" are accepted on every BOQ form; a wrongly grouped number is refused, never guessed.
//   18 The CSV export is in rupees and has a rate column.
//   12 The client's paper carries the quotation's own version, not the BOQ's inner edit counter.

use App\Domain\Boq\BoqTemplateService;
use App\Domain\Boq\QuotationDelivery;
use App\Support\GroupedNumber;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\BoqDeskFixture as Desk;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;
use Tests\TestCase;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

/** A lead on the desk, given to Esha, with her BOQ of one line: 10 sqft at ₹100 + 18% GST. [studio, lead, boq] */
function numBoq(TestCase $test): array
{
    $studio = Desk::studio($test);
    Desk::plan($studio, ['boq_pdf_only' => false, 'personal_whatsapp' => true, 'storage_limit_bytes' => 1_073_741_824]);
    $lead = Desk::lead($studio, 'Alpha Client');
    Desk::give($studio, $lead, 'esha');

    return [$studio, $lead, Desk::boq($studio, $lead, 'esha')];
}

function numRevision(array $boq): int
{
    return (int) DB::table('boq_templates')->where('public_id', $boq['scope'])->value('revision');
}

function numPost(TestCase $test, array $studio, array $boq, string $step, array $fields, string $by = 'esha'): TestResponse
{
    Desk::as($test, $studio, $by);

    return $test->postJson(Desk::APP.'/boqs/'.$boq['scope'].'/'.$step, $fields + ['request_key' => (string) Str::uuid(), 'revision' => numRevision($boq)]);
}

/** The line as it is priced now: its own rates and the result of its current calculation. */
function numLine(array $boq): array
{
    $line = DB::table('boq_template_lines')->where('public_id', $boq['line'])->firstOrFail();
    $calculation = DB::table('boq_line_calculations')->where('id', $line->current_calculation_id)->first();

    return ['details' => json_decode($line->details ?? '{}', true), 'quantity' => $line->quantity,
        'inputs' => $calculation === null ? null : json_decode($calculation->inputs, true),
        'result' => $calculation === null ? null : json_decode($calculation->result, true)];
}

/** @return list<list<string>> the export as rows of cells */
function numCsv(TestCase $test, array $studio, array $boq, string $by = 'esha'): array
{
    Desk::as($test, $studio, $by);
    $text = $test->get(Desk::APP.'/boqs/'.$boq['scope'].'/export.csv')->assertOk()->streamedContent();

    return array_map(fn (string $row): array => str_getcsv($row, escape: ''), array_values(array_filter(explode("\n", $text), fn (string $row): bool => $row !== '')));
}

// ---------------------------------------------------------------- 19. reading a typed number

it('reads a correctly grouped number as the plain number', function (string $typed, string $read): void {
    expect(GroupedNumber::plain($typed))->toBe($read);
})->with([
    'no grouping' => ['1200', '1200'],
    'thousands' => ['1,200', '1200'],
    'ten thousands' => ['12,000', '12000'],
    'hundred thousands, western' => ['120,000', '120000'],
    'one lakh, Indian' => ['1,20,000', '120000'],
    'five lakh' => ['5,00,000', '500000'],
    'ten lakh' => ['10,00,000', '1000000'],
    'one crore' => ['1,00,00,000', '10000000'],
    'a million, western' => ['1,234,567', '1234567'],
    'with paise, Indian' => ['12,34,567.50', '1234567.50'],
    'with paise, western' => ['1,234,567.89', '1234567.89'],
    'a decimal alone' => ['1450.50', '1450.50'],
    'a quantity with four decimals' => ['1,200.1250', '1200.1250'],
    'zero' => ['0', '0'],
    'less than one' => ['0.5', '0.5'],
    'rupee sign' => ['₹1,200', '1200'],
    'rupee sign and a space' => ['₹ 1,200.50', '1200.50'],
    'Rs.' => ['Rs. 1,200', '1200'],
    'Rs without a dot' => ['Rs 500', '500'],
    'lower-case rs' => ['rs.2,500', '2500'],
    'INR' => ['INR 2,50,000', '250000'],
    'spaces around' => ['  1,200  ', '1200'],
]);

it('leaves anything else exactly as typed, for the form to refuse', function (string $typed): void {
    expect(GroupedNumber::plain($typed))->toBe($typed);
})->with([
    'a comma used as a decimal point' => ['1,5'],
    'two digits after the only comma' => ['12,34'],
    'four digits after the comma' => ['1,2345'],
    'a doubled comma' => ['1,,200'],
    'a leading comma' => [',200'],
    'a trailing comma' => ['1,200,'],
    'European style' => ['1.200,50'],
    'Indian groups that end short' => ['12,34,56'],
    'three digits before a lakh group' => ['100,00,000'],
    'a negative number' => ['-1,200'],
    'a number followed by letters' => ['1,200abc'],
    'a unit typed with it' => ['1,200 sqft'],
    'words' => ['twelve'],
    'nothing' => [''],
    'a space as separator' => ['1 200'],
    'two decimal points' => ['1,200.5.5'],
    'a formula' => ['=1,200+1'],
    'a percent sign' => ['18%'],
    'a dollar sign' => ['$1,200'],
]);

it('touches only strings', function (mixed $value): void {
    expect(GroupedNumber::plain($value))->toBe($value);
})->with(['null' => [null], 'an integer' => [1200], 'a float' => [12.5], 'true' => [true], 'a list' => [['1,200']]]);

it('reads the named fields of a form and nothing else', function (): void {
    $form = ['quantity' => '1,200', 'name' => 'Sofa, 3 seater', 'note' => '1,200', 'measurement' => ['rows' => [['L' => '1,200', 'W' => '2,400'], ['Q' => '3,5']], 'multiplier' => '1,000', 'formula' => 'L*W,2'],
        'installments' => [['label' => '1,000 advance', 'percent' => '33.33'], ['label' => 'Rest', 'percent' => '1,0']]];

    expect(GroupedNumber::in($form, ['quantity', 'missing', 'measurement.rows.*.*', 'measurement.multiplier', 'installments.*.percent', 'name.first']))->toBe(
        ['quantity' => '1200', 'name' => 'Sofa, 3 seater', 'note' => '1,200', 'measurement' => ['rows' => [['L' => '1200', 'W' => '2400'], ['Q' => '3,5']], 'multiplier' => '1000', 'formula' => 'L*W,2'],
            'installments' => [['label' => '1,000 advance', 'percent' => '33.33'], ['label' => 'Rest', 'percent' => '1,0']]]);
});

// ---------------------------------------------------------------- 19. every BOQ form takes a grouped number

it('saves the budget and the additional charge typed with commas', function (string $field, string $typed, string $column, int $saved): void {
    [$studio, , $boq] = numBoq($this);

    numPost($this, $studio, $boq, 'settings', [$field => $typed] + ['budget' => '0', 'additional_charge' => '0', 'charge_tax_percent' => '0', 'charge_label' => 'Transport'])->assertOk();

    expect((int) DB::table('boq_templates')->where('public_id', $boq['scope'])->value($column))->toBe($saved);
})->with([
    'budget, five lakh' => ['budget', '5,00,000', 'budget_minor', 50000000],
    'budget, plain' => ['budget', '500000', 'budget_minor', 50000000],
    'budget, with rupee sign and paise' => ['budget', '₹ 5,00,000.50', 'budget_minor', 50000050],
    'budget, western grouping' => ['budget', '1,234,567', 'budget_minor', 123456700],
    'budget, one crore' => ['budget', '1,00,00,000', 'budget_minor', 1000000000],
    'additional charge, thousands' => ['additional_charge', '2,500', 'additional_charge_minor', 250000],
    'additional charge, with paise' => ['additional_charge', '12,345.75', 'additional_charge_minor', 1234575],
    'tax on it, plain percent' => ['charge_tax_percent', '18', 'charge_tax_bps', 1800],
    'tax on it, with its percent sign' => ['charge_tax_percent', '18%', 'charge_tax_bps', 1800],
]);

it('refuses a wrongly grouped amount in the settings and saves nothing', function (string $field, string $typed): void {
    [$studio, , $boq] = numBoq($this);
    $before = DB::table('boq_templates')->where('public_id', $boq['scope'])->first(['budget_minor', 'additional_charge_minor', 'charge_tax_bps', 'revision']);

    $response = numPost($this, $studio, $boq, 'settings', [$field => $typed] + ['budget' => '0', 'additional_charge' => '0', 'charge_tax_percent' => '0', 'charge_label' => 'Transport']);

    expect($response->status())->toBeIn([409, 422])
        ->and(DB::table('boq_templates')->where('public_id', $boq['scope'])->first(['budget_minor', 'additional_charge_minor', 'charge_tax_bps', 'revision']))->toEqual($before);
})->with([
    'budget with a decimal comma' => ['budget', '1,5'],
    'budget in words' => ['budget', 'five lakh'],
    'budget below zero' => ['budget', '-5,00,000'],
    'charge with a doubled comma' => ['additional_charge', '2,,500'],
    'charge, European style' => ['additional_charge', '2.500,00'],
    'tax with a doubled percent sign' => ['charge_tax_percent', '18%%'],
]);

it('prices a line from numbers typed with commas', function (array $typed, string $reads, mixed $expected): void {
    [$studio, , $boq] = numBoq($this);

    numPost($this, $studio, $boq, 'price-line', ['line' => $boq['line']] + $typed)->assertOk();

    expect(data_get(numLine($boq), $reads))->toBe($expected);
})->with([
    'quantity 1,200' => [['quantity' => '1,200'], 'result.measured_quantity', '1200.0000'],
    'quantity 12,500.5' => [['quantity' => '12,500.5'], 'result.measured_quantity', '12500.5000'],
    'quantity plain' => [['quantity' => '25'], 'result.measured_quantity', '25.0000'],
    'material rate 1,450.50' => [['material_rate' => '1,450.50'], 'details.material_rate_minor', 145050],
    'material rate with rupee sign' => [['material_rate' => '₹ 2,000'], 'details.material_rate_minor', 200000],
    'labour rate two lakh' => [['labour_rate' => '2,00,000'], 'details.labour_rate_minor', 20000000],
    'markup of 1,000 percent' => [['markup_percent' => '1,000'], 'inputs.markup_percent', '1000'],
]);

it('works the line total out from the typed numbers', function (): void {
    [$studio, , $boq] = numBoq($this);

    numPost($this, $studio, $boq, 'price-line', ['line' => $boq['line'], 'quantity' => '1,200', 'material_rate' => '1,450.50', 'labour_rate' => '2,49.50'])->assertStatus(422);
    numPost($this, $studio, $boq, 'price-line', ['line' => $boq['line'], 'quantity' => '1,200', 'material_rate' => '1,450.50', 'labour_rate' => '249.50'])->assertOk();

    // 1,200 × (1,450.50 + 249.50) = 20,40,000 + 18% GST = 24,07,200
    expect(numLine($boq)['result'])->subtotal_minor->toBe(204000000)->tax_minor->toBe(36720000)->total_minor->toBe(240720000);
});

it('refuses a wrongly typed number on a line with a plain reason and changes nothing', function (array $typed, string $field, ?string $says): void {
    [$studio, , $boq] = numBoq($this);
    $before = numLine($boq);

    $response = numPost($this, $studio, $boq, 'price-line', ['line' => $boq['line']] + $typed);

    expect($response->status())->toBeIn([409, 422])->and(numLine($boq))->toEqual($before);
    if ($says !== null) {
        expect($response->json('errors')[$field][0] ?? null)->toBe($says);
    }
})->with([
    'rate with a decimal comma' => [['material_rate' => '1,5'], 'material_rate', 'Enter the material rate in rupees as a number, for example 1450 or 1,450.50.'],
    'rate in words' => [['labour_rate' => 'free'], 'labour_rate', 'Enter the labour rate in rupees as a number, for example 1450 or 1,450.50.'],
    'rate with three decimals' => [['material_rate' => '10.125'], 'material_rate', 'Enter the material rate in rupees as a number, for example 1450 or 1,450.50.'],
    'rate below zero' => [['material_rate' => '-100'], 'material_rate', 'Enter the material rate in rupees as a number, for example 1450 or 1,450.50.'],
    'quantity with a decimal comma' => [['quantity' => '2,5'], 'quantity', null],
    'quantity in words' => [['quantity' => 'ten'], 'quantity', null],
    'quantity of zero' => [['quantity' => '0'], 'quantity', null],
]);

it('takes grouped numbers in the measurement sheet', function (string $method, string $unit, array $row, array $stored): void {
    [$studio, , $boq] = numBoq($this);
    Desk::as($this, $studio, 'esha');

    $this->postJson(Desk::APP.'/boqs/'.$boq['scope'].'/items/'.$boq['line'].'/calculation', ['request_key' => (string) Str::uuid(), 'revision' => numRevision($boq),
        'method' => $method, 'dimension_unit' => $unit, 'rows' => [$row], 'multiplier' => '1', 'waste_percent' => '0', 'billable_waste' => false,
        // The fixture's unit is the studio's own square foot: one is 0.092903 m².
        'custom_unit_to_si' => '0.092903', 'markup_percent' => '0', 'discount_percent' => '0', 'tax_percent' => '18'])->assertCreated();

    expect(numLine($boq)['inputs']['rows'][0])->toEqual($stored);
})->with([
    'a typed quantity' => ['manual', 'ft', ['Q' => '1,200'], ['Q' => '1200']],
    'length and width in mm' => ['area_lw', 'mm', ['L' => '1,200', 'W' => '2,400'], ['L' => '1200', 'W' => '2400']],
    'a long wall in mm, twice' => ['area_lw', 'mm', ['L' => '12,500', 'W' => '1,000', 'N' => '2'], ['L' => '12500', 'W' => '1000', 'N' => '2']],
    'wall height in cm' => ['area_lh', 'cm', ['L' => '1,250', 'H' => '300'], ['L' => '1250', 'H' => '300']],
    'plain numbers stay plain' => ['area_lw', 'ft', ['L' => '12.5', 'W' => '10'], ['L' => '12.5', 'W' => '10']],
    'feet and inches typed together' => ['area_lw', 'ft', ['L' => "12'6", 'W' => '10'], ['L' => "12'6", 'W' => '10']],
]);

it('refuses a wrongly grouped measurement', function (array $row): void {
    [$studio, , $boq] = numBoq($this);
    $before = numLine($boq);
    Desk::as($this, $studio, 'esha');

    $response = $this->postJson(Desk::APP.'/boqs/'.$boq['scope'].'/items/'.$boq['line'].'/calculation', ['request_key' => (string) Str::uuid(), 'revision' => numRevision($boq),
        'method' => 'area_lw', 'dimension_unit' => 'ft', 'rows' => [$row], 'multiplier' => '1', 'waste_percent' => '0', 'billable_waste' => false,
        'custom_unit_to_si' => '0.092903', 'markup_percent' => '0', 'discount_percent' => '0', 'tax_percent' => '18']);

    expect($response->status())->toBeIn([409, 422])->and(numLine($boq))->toEqual($before);
})->with([
    'a decimal comma' => [['L' => '12,5', 'W' => '10']],
    'more than 11 inches after the feet' => [['L' => "12'15", 'W' => '10']],
    'words' => [['L' => 'full wall', 'W' => '10']],
]);

it('takes grouped rates in the item editor', function (): void {
    [$studio, , $boq] = numBoq($this);
    $line = DB::table('boq_template_lines')->where('public_id', $boq['line'])->first();
    $details = json_decode($line->details ?? '{}', true);
    $rate = DB::table('boq_catalogue_item_versions')->where('id', $line->catalogue_version_id)->first();

    numPost($this, $studio, $boq, 'item', ['line' => $boq['line'], 'group' => $boq['room'], 'included' => '1',
        'name' => $details['name'] ?? $rate->name, 'code' => $details['code'] ?? 'W-EDIT', 'material_rate' => '1,450.50', 'labour_rate' => '₹ 250',
        'measurement' => ['method' => 'manual', 'dimension_unit' => 'ft', 'rows' => [['Q' => '1,200']], 'multiplier' => '1', 'waste_percent' => '0',
            'billable_waste' => '0', 'markup_percent' => '0', 'discount_percent' => '0', 'tax_percent' => '18']])->assertOk();

    expect(numLine($boq))->details->material_rate_minor->toBe(145050)->details->labour_rate_minor->toBe(25000)
        ->result->measured_quantity->toBe('1200.0000');
});

it('takes grouped rates in the rate library, and refuses a wrong grouping', function (string $material, string $labour, int $status, ?array $saved): void {
    [$studio] = numBoq($this);
    Desk::as($this, $studio, 'owner');
    $code = 'NUM-'.Str::upper(Str::random(5));

    $this->postJson(Desk::APP.'/rate-catalogue/items', ['code' => $code, 'name' => 'Granite counter', 'category' => DB::table('boq_categories')->where('tenant_id', $studio['tenant'])->value('public_id'),
        'unit' => DB::table('boq_units')->where('tenant_id', $studio['tenant'])->value('public_id'), 'material_rate' => $material, 'labour_rate' => $labour])->assertStatus($status);

    $version = DB::table('boq_catalogue_item_versions as version')->join('boq_catalogue_items as item', 'item.current_version_id', '=', 'version.id')
        ->where('item.tenant_id', $studio['tenant'])->where('item.code', $code)->first(['version.material_rate_minor', 'version.labour_rate_minor']);
    $saved === null
        ? expect($version)->toBeNull()
        : expect([(int) $version->material_rate_minor, (int) $version->labour_rate_minor])->toBe($saved);
})->with([
    'both grouped' => ['1,450.00', '2,50,000', 201, [145000, 25000000]],
    'plain numbers' => ['1450', '450.5', 201, [145000, 45050]],
    'with a rupee sign' => ['₹ 12,500', '0', 201, [1250000, 0]],
    'labour grouped wrongly' => ['1,450', '4,50', 422, null],
    'material with a decimal comma' => ['1450,50', '450', 422, null],
]);

it('takes a grouped rate when a library item is edited', function (): void {
    [$studio] = numBoq($this);
    $item = DB::table('boq_catalogue_items')->where('tenant_id', $studio['tenant'])->first();
    $version = DB::table('boq_catalogue_item_versions')->where('id', $item->current_version_id)->first();
    $subcategory = $item->subcategory_id === null ? null : DB::table('boq_subcategories')->where('id', $item->subcategory_id)->value('public_id');
    Desk::as($this, $studio, 'owner');

    $this->patchJson(Desk::APP.'/rate-catalogue/items/'.$item->public_id, ['code' => $item->code, 'name' => $version->name,
        'category' => DB::table('boq_categories')->where('id', $item->category_id)->value('public_id'), 'subcategory' => $subcategory,
        'unit' => DB::table('boq_units')->where('id', $version->unit_id)->value('public_id'),
        'material_rate' => '12,500.75', 'labour_rate' => '1,00,000', 'revision' => (int) $item->revision])->assertOk();

    $current = DB::table('boq_catalogue_item_versions')->where('id', DB::table('boq_catalogue_items')->where('id', $item->id)->value('current_version_id'))->first();
    expect([(int) $current->material_rate_minor, (int) $current->labour_rate_minor])->toBe([1250075, 10000000]);
});

it('takes a grouped default quantity when an item is added to a BOQ', function (string $typed, int $status, ?string $quantity): void {
    [$studio, , $boq] = numBoq($this);
    $item = DB::table('boq_catalogue_item_versions as version')->join('boq_catalogue_items as item', 'item.current_version_id', '=', 'version.id')
        ->where('item.tenant_id', $studio['tenant'])->value('version.public_id');
    Desk::as($this, $studio, 'esha');

    $response = $this->postJson(Desk::APP.'/api/v1/boq-templates/'.$boq['scope'].'/line', ['request_key' => (string) Str::uuid(), 'revision' => numRevision($boq),
        'group' => $boq['room'], 'catalogue_version' => $item, 'quantity' => $typed])->assertStatus($status);

    if ($quantity !== null) {
        expect(rtrim(rtrim((string) DB::table('boq_template_lines')->where('public_id', $response->json('line'))->value('quantity'), '0'), '.'))->toBe($quantity);
    }
})->with([
    'thousands' => ['1,200', 200, '1200'],
    'a lakh' => ['1,00,000', 200, '100000'],
    'plain' => ['12.5', 200, '12.5'],
    'a decimal comma' => ['12,5', 422, null],
    'zero' => ['0', 422, null],
]);

// ---------------------------------------------------------------- 18. the CSV export

it('exports the BOQ in rupees with a rate column', function (): void {
    [$studio, , $boq] = numBoq($this);
    $unit = DB::table('boq_units')->where('tenant_id', $studio['tenant'])->value('code');

    $rows = numCsv($this, $studio, $boq);

    expect($rows[0])->toBe(['Room / work', 'Item', 'Included', 'Measured quantity', 'Billed quantity', 'Unit', 'Rate (INR)', 'Amount (INR)', 'Discount (INR)', 'Tax (INR)', 'Line total (INR)'])
        ->and(array_slice($rows[1], 2))->toBe(['Yes', '10.0000', '10.0000', $unit, '100.00', '1000.00', '0.00', '180.00', '1180.00'])
        ->and($rows[1][0])->toBe('Living room')
        ->and($rows[2])->toBe(['Items total (INR)', '1180.00'])
        ->and($rows[3])->toBe(['Grand total (INR)', '1180.00', 'Complete'])
        ->and($rows)->toHaveCount(4);
    // No amount is left in paise.
    expect(json_encode($rows))->not->toContain('paise')->not->toContain('118000')->not->toContain('100000');
});

it('exports the rate the client reads, for any price', function (array $price, array $cells): void {
    [$studio, , $boq] = numBoq($this);
    numPost($this, $studio, $boq, 'price-line', ['line' => $boq['line']] + $price)->assertOk();

    // Billed quantity, rate, amount, discount, tax, line total
    expect(array_slice(numCsv($this, $studio, $boq)[1], 4))->toBe([$cells[0], DB::table('boq_units')->where('tenant_id', $studio['tenant'])->value('code'), ...array_slice($cells, 1)]);
})->with([
    'a rate with paise' => [['quantity' => '3', 'material_rate' => '1450.50'], ['3.0000', '1450.50', '4351.50', '0.00', '783.27', '5134.77']],
    'material and labour together' => [['quantity' => '56', 'material_rate' => '1200', 'labour_rate' => '300'], ['56.0000', '1500.00', '84000.00', '0.00', '15120.00', '99120.00']],
    'with 20% markup' => [['quantity' => '56', 'material_rate' => '1200', 'labour_rate' => '300', 'markup_percent' => '20'], ['56.0000', '1800.00', '100800.00', '0.00', '18144.00', '118944.00']],
    'a large amount' => [['quantity' => '1,200', 'material_rate' => '2,500'], ['1200.0000', '2500.00', '3000000.00', '0.00', '540000.00', '3540000.00']],
    'a fractional quantity' => [['quantity' => '2.5', 'material_rate' => '99.99'], ['2.5000', '99.99', '249.98', '0.00', '45.00', '294.98']],
]);

it('lists the additional charge and its tax before the grand total', function (): void {
    [$studio, , $boq] = numBoq($this);
    numPost($this, $studio, $boq, 'settings', ['budget' => '0', 'additional_charge' => '2,500', 'charge_tax_percent' => '18', 'charge_label' => 'Transport'])->assertOk();

    expect(array_slice(numCsv($this, $studio, $boq), 2))->toBe([
        ['Items total (INR)', '1180.00'], ['Transport (INR)', '2500.00'], ['Tax on additional work (INR)', '450.00'], ['Grand total (INR)', '4130.00', 'Complete'],
    ]);
});

it('marks what is not measured yet instead of printing a wrong number', function (): void {
    [$studio, , $boq] = numBoq($this);
    $item = DB::table('boq_catalogue_item_versions as version')->join('boq_catalogue_items as item', 'item.current_version_id', '=', 'version.id')
        ->where('item.tenant_id', $studio['tenant'])->value('version.public_id');
    Desk::inStudio($studio, fn () => app(BoqTemplateService::class)->mutate('line', ['group' => $boq['room'], 'catalogue_version' => $item, 'quantity' => '5',
        'revision' => numRevision($boq), 'request_key' => (string) Str::uuid()], $boq['scope']));

    $rows = numCsv($this, $studio, $boq);

    expect(array_slice($rows[2], 2))->toBe(['Yes', 'Pending', 'Pending', '', 'Pending', 'Pending', 'Pending', 'Pending', 'Pending'])
        ->and(array_slice($rows[1], 6))->toBe(['100.00', '1000.00', '0.00', '180.00', '1180.00'])
        ->and(end($rows))->toBe(['Grand total (INR)', '1180.00', 'Partial: calculations pending']);
});

it('shows an excluded line with its price and leaves it out of the totals', function (): void {
    [$studio, , $boq] = numBoq($this);
    numPost($this, $studio, $boq, 'line', ['line' => $boq['line'], 'group' => $boq['room'], 'included' => false])->assertOk();

    $rows = numCsv($this, $studio, $boq);

    expect($rows[1][2])->toBe('No')->and(array_slice($rows[1], 6))->toBe(['100.00', '1000.00', '0.00', '180.00', '1180.00'])
        ->and($rows[2])->toBe(['Items total (INR)', '0.00']);
});

it('keeps spreadsheet formulas in names harmless', function (): void {
    [$studio, , $boq] = numBoq($this);
    DB::table('boq_template_groups')->where('public_id', $boq['room'])->update(['name' => '=HYPERLINK("http://evil.test")']);
    numPost($this, $studio, $boq, 'settings', ['budget' => '0', 'additional_charge' => '100', 'charge_tax_percent' => '0', 'charge_label' => '+SUM(A1:A9)'])->assertOk();

    $rows = numCsv($this, $studio, $boq);

    expect($rows[1][0])->toBe('Text: =HYPERLINK("http://evil.test")')->and($rows[3][0])->toBe('Text: +SUM(A1:A9) (INR)');
});

it('gives the export to whoever may read the BOQ', function (string $who, int $status): void {
    [$studio, , $boq] = numBoq($this);
    Desk::as($this, $studio, $who);

    $this->get(Desk::APP.'/boqs/'.$boq['scope'].'/export.csv')->assertStatus($status);
})->with([
    'Owner' => ['owner', 200], 'Manager' => ['mona', 200], 'BOQ Lead' => ['bela', 200], 'the Maker of the lead' => ['esha', 200], 'Viewer' => ['vera', 200],
    'another Maker' => ['ekta', 404], 'Sales' => ['sara', 403], 'Site Visitor' => ['vik', 403], 'Site Visitor Lead' => ['lila', 403],
]);

it('keeps another studio out of the export', function (): void {
    [$studio, , $boq] = numBoq($this);
    $other = Desk::studio($this);
    Desk::as($this, $other, 'owner');

    $this->get(Desk::APP.'/boqs/'.$boq['scope'].'/export.csv')->assertNotFound();
});

// ---------------------------------------------------------------- 12. the version on the client's paper

it('prints the quotation version on the paper and never the BOQ edit counter', function (int $edits, string $state): void {
    $studio = Desk::studio($this);
    Desk::plan($studio, ['boq_pdf_only' => false, 'personal_whatsapp' => true, 'storage_limit_bytes' => 1_073_741_824]);
    $lead = Desk::lead($studio, 'Alpha Client');
    Desk::give($studio, $lead, 'esha');
    $boq = Desk::boq($studio, $lead, 'esha');
    for ($i = 0; $i < $edits; $i++) {
        Desk::editBoq($studio, $boq);
    }
    $quote = Desk::setQuote($studio, Desk::quote($studio, $boq, 'esha'), 'approved');
    $quote = $state === 'sent' ? Desk::send($studio, $quote, 'bela') : $quote;
    $counter = (int) $quote->source_revision;
    expect($counter)->toBe(4 + $edits);

    // The studio's page: the paper says V1; the BOQ counter stays in the studio's own facts.
    Desk::as($this, $studio, 'bela');
    $this->get($quote->url)->assertOk()->assertSee('<span>V1</span>', false)->assertDontSee('· BOQ V', false)->assertSee('Source BOQ: V'.$counter);

    // The paper as it is printed, by both PDF writers.
    foreach (['workspace.quotations.print', 'workspace.quotations.print-portable'] as $view) {
        $paper = view($view, ['snapshot' => json_decode($quote->snapshot, true), 'fontData' => '', 'templateKey' => 'editorial',
            'sourceRevision' => $counter, 'statusLabel' => 'Sent', 'companyLogo' => null])->render();
        expect($paper)->toContain('V1')->not->toContain('BOQ V')->not->toContain('V'.$counter.'<');
    }

    if ($state === 'sent') {
        // The client's web page and whoever handles the lead read the same.
        $url = Desk::inStudio($studio, fn () => app(QuotationDelivery::class)->request($studio['bela']->user, $quote->public_id, 'link',
            ['request_key' => (string) Str::uuid(), 'revision' => (int) Desk::quoteRow($quote->public_id)->revision])['url']);
        $this->flushSession();
        auth()->forgetGuards();
        $this->post('http://forms.atelier.test/quotation/'.basename(parse_url($url, PHP_URL_PATH)).'/document', [], ['Authorization' => 'Bearer '.parse_url($url, PHP_URL_FRAGMENT)])
            ->assertOk()->assertSee('<span>V1</span>', false)->assertDontSee('BOQ V');
        Desk::as($this, $studio, 'sara');
        $this->get(Desk::leadQuoteUrl($lead, $quote))->assertOk()->assertDontSee('· BOQ V', false);
    }
})->with([
    'a draft straight after the BOQ' => [0, 'draft'],
    'a draft after seven edits' => [7, 'draft'],
    'sent after seven edits' => [7, 'sent'],
    'sent after twenty edits' => [20, 'sent'],
]);
