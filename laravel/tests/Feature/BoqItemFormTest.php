<?php

// BOQ item form · the drawer opened over the BOQ page, and its live price.

use App\Support\QueuePump;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\BoqDeskFixture as Desk;
use Tests\Support\BoqItemFixture;
use Tests\Support\BoqWorkspaceFixture;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;
use Tests\TestCase;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

function drawer(TestCase $test, BoqItemFixture $boq, array $query = []): TestResponse
{
    return $test->get($boq->url('/item-drawer?'.http_build_query($query)), ['Accept' => 'text/html', 'X-Panel-Errors' => 'json']);
}

/** The value of a named box, or null when the form has no such box. */
function drawerValue(TestResponse $response, string $name): ?string
{
    $page = new DOMDocument;
    @$page->loadHTML('<?xml encoding="utf-8"?>'.$response->getContent());
    $box = (new DOMXPath($page))->query('//form[@id="boq-item-form"]//*[@name="'.$name.'"]')->item(0);
    if ($box?->nodeName === 'select') {
        $chosen = (new DOMXPath($page))->query('.//option[@selected]', $box)->item(0) ?? (new DOMXPath($page))->query('.//option', $box)->item(0);

        return $chosen?->getAttribute('value');
    }

    return $box?->nodeName === 'textarea' ? $box->textContent : $box?->getAttribute('value');
}

// ---------------------------------------------------------------- opening the form

it('opens the form of a line on its own, filled with the saved item', function (): void {
    $boq = BoqItemFixture::make($this);
    $line = $boq->add(['name' => 'TV panel', 'measurement.rows.0.Q' => '24', 'material_rate' => '1200.50', 'measurement.markup_percent' => '20', 'brand' => 'CenturyPly']);
    $form = drawer($this, $boq, ['line' => $line])->assertOk()->assertSee('Edit BOQ item')->assertSee('Editing an item in the')
        ->assertDontSee('<html', false)->assertDontSee('data-panel-body', false);
    expect(drawerValue($form, 'name'))->toBe('TV panel')->and(drawerValue($form, 'line'))->toBe($line)
        ->and(drawerValue($form, 'measurement[rows][0][Q]'))->toBe('24')->and(drawerValue($form, 'material_rate'))->toBe('1200.50')->and(drawerValue($form, 'labour_rate'))->toBe('0')
        ->and(drawerValue($form, 'measurement[markup_percent]'))->toBe('20')->and(drawerValue($form, 'brand'))->toBe('CenturyPly')
        ->and(drawerValue($form, 'revision'))->toBe((string) $boq->revision())->and(drawerValue($form, 'line_stamp'))->toBe($boq->stamp($line))
        ->and(drawerValue($form, 'catalogue_version'))->toBeNull()->and(drawerValue($form, 'save_to_catalogue'))->toBeNull();
    expect($form->headers->get('Cache-Control'))->toContain('no-store');
});

it('opens a copy of a line as a new item', function (): void {
    $boq = BoqItemFixture::make($this);
    $line = $boq->add(['name' => 'TV panel', 'code' => 'TV-9']);
    $form = drawer($this, $boq, ['line' => $line, 'copy' => 1])->assertOk()->assertSee('Duplicate BOQ item')->assertSee('Duplicating an item in the')->assertSee('Save &amp; add another', false);
    expect(drawerValue($form, 'name'))->toBe('TV panel')->and(drawerValue($form, 'line'))->toBeNull()->and(drawerValue($form, 'copy_source'))->toBe($line)
        ->and(drawerValue($form, 'line_stamp'))->toBe('new')->and(drawerValue($form, 'catalogue_version'))->toBe('');
});

it('opens an empty form in the chosen room', function (): void {
    $boq = BoqItemFixture::make($this);
    $form = drawer($this, $boq, ['group' => $boq->kitchen])->assertOk()->assertSee('Add new BOQ item')->assertSee('Adding an item to the');
    expect(drawerValue($form, 'room_display'))->toBe($boq->kitchen)->and(drawerValue($form, 'group'))->toBe($boq->kitchen)
        ->and(drawerValue($form, 'name'))->toBe('')->and(drawerValue($form, 'measurement[rows][0][Q]'))->toBe('1');
    // A room that is gone, or belongs to another BOQ, falls back to the first room.
    expect(drawerValue(drawer($this, $boq, ['group' => (string) Str::ulid()])->assertOk(), 'room_display'))->toBe($boq->room);
});

it('shows sizes empty when they were never typed, not as 0', function (): void {
    $boq = BoqItemFixture::make($this);
    $line = $boq->add(['measurement.method' => 'area_lw', 'measurement.rows' => [['L' => '7\'6"', 'W' => '2.50', 'N' => '1']]]);
    $form = drawer($this, $boq, ['line' => $line])->assertOk();
    expect(drawerValue($form, 'measurement[rows][0][L]'))->toBe('7\'6"')->and(drawerValue($form, 'measurement[rows][0][W]'))->toBe('2.5')
        ->and(drawerValue($form, 'measurement[rows][0][H]'))->toBe('')->and(drawerValue($form, 'measurement[method]'))->toBe('area_lw');
});

it('opens for the members who may change the BOQ and for nobody else', function (string $who, int $status): void {
    $boq = BoqItemFixture::make($this);
    Desk::as($this, $boq->studio, $who);
    foreach ([['line' => $boq->line], ['line' => $boq->line, 'copy' => 1], []] as $query) {
        drawer($this, $boq, $query)->assertStatus($status);
    }
    $this->get($boq->url('/item-catalogue?search=War'), ['Accept' => 'text/html'])->assertStatus($status);
})->with([
    'Owner' => ['owner', 200], 'Manager' => ['mona', 200], 'BOQ Lead' => ['bela', 200], 'its BOQ Maker' => ['esha', 200], 'another BOQ Maker' => ['ekta', 404],
    'Sales' => ['sara', 403], 'Viewer' => ['vera', 403], 'Site Visitor' => ['vik', 403], 'Site Visitor Lead' => ['lila', 403],
]);

it('never opens the BOQ of another studio', function (): void {
    $boq = BoqItemFixture::make($this);
    $other = BoqItemFixture::make($this);
    // Signed in as the other studio's maker now.
    drawer($this, $boq, ['line' => $boq->line])->assertNotFound();
    drawer($this, $boq)->assertNotFound();
    drawer($this, $other, ['line' => $boq->line])->assertNotFound()->assertJsonPath('message', 'This item is no longer in the BOQ.');
    $this->postJson($boq->url('/item-preview'), $other->fields())->assertNotFound();
    $this->postJson($boq->url('/item'), $other->fields())->assertNotFound();
});

it('says so when the item or the BOQ cannot be changed any more', function (): void {
    $boq = BoqItemFixture::make($this);
    $line = $boq->add();
    $this->postJson($boq->url('/remove-item'), ['line' => $line, 'revision' => $boq->revision(), 'request_key' => (string) Str::uuid()])->assertOk();
    drawer($this, $boq, ['line' => $line])->assertNotFound()->assertJsonPath('message', 'This item is no longer in the BOQ.');
    DB::table('boq_templates')->where('public_id', $boq->scope)->update(['status' => 'archived']);
    drawer($this, $boq, ['line' => $boq->line])->assertConflict()->assertJsonPath('message', 'This BOQ was archived, so items cannot be changed in it.');
});

it('links Edit and Duplicate of every line to the drawer and still to a page of their own', function (): void {
    $boq = BoqItemFixture::make($this);
    $page = $this->get($boq->url())->assertOk()->assertSee('data-boq-item-drawer="'.$boq->url('/item-drawer').'"', false)->getContent();
    expect(preg_match('/href="([^"]+\/edit)"[^>]*data-boq-item-open="'.$boq->line.'">/', $page, $link))->toBe(1)
        ->and(preg_match('/href="([^"]+\/duplicate)"[^>]*data-boq-item-open="'.$boq->line.'" data-boq-item-copy>/', $page, $copy))->toBe(1);
    $this->get($copy[1])->assertOk()->assertSee('Duplicate BOQ item')->assertSee('data-initial-dialog', false);
    $this->get($link[1])->assertOk()->assertSee('Edit BOQ item')->assertSee('data-initial-dialog', false);
});

it('stays light on a large BOQ: the form costs the same with 1 line and with 60', function (): void {
    $boq = BoqItemFixture::make($this);
    $measure = function () use ($boq): array {
        DB::enableQueryLog();
        DB::flushQueryLog();
        $size = strlen(drawer($this, $boq, ['line' => $boq->line])->assertOk()->getContent());
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return [$size, $queries];
    };
    $measure();
    [$size, $queries] = $measure();
    $row = (array) DB::table('boq_template_lines')->where('public_id', $boq->line)->first();
    unset($row['id'], $row['short_id'], $row['current_calculation_id']);
    foreach (range(1, 59) as $number) {
        DB::table('boq_template_lines')->insert(['public_id' => (string) Str::ulid(), 'position' => 10 + $number] + $row);
    }
    [$bigSize, $bigQueries] = $measure();
    expect($bigQueries)->toBe($queries)->and($queries)->toBeLessThanOrEqual(24)->and($bigSize)->toBe($size)->and($size)->toBeLessThan(60_000);
});

// ---------------------------------------------------------------- the Rate Catalogue picker

it('lists the first 100 catalogue items and finds the others by name or code', function (): void {
    $boq = BoqItemFixture::make($this);
    $versions = [];
    foreach (range(1, 104) as $number) {
        $versions[$number] = $boq->catalogueItem(sprintf('Item %03d', $number), sprintf('IT-%03d', $number));
    }
    Desk::as($this, $boq->studio, 'esha');
    $form = drawer($this, $boq)->assertOk()->assertSee('data-boq-catalogue-search', false)->assertSee('Only the first 100 items are listed');
    expect(substr_count($form->getContent(), 'data-unit-id='))->toBe(100)->and($form->getContent())->not->toContain($versions[104]);
    $find = fn (string $search): string => $this->get($boq->url('/item-catalogue?search='.urlencode($search)), ['Accept' => 'text/html'])->assertOk()->getContent();
    expect($find('item 104'))->toContain($versions[104])->not->toContain($versions[103])
        ->and($find('it-10'))->toContain($versions[100])->toContain($versions[104])
        ->and($find('100%'))->not->toContain('<option')->and($find('_'))->not->toContain('<option')
        ->and(substr_count($find(''), '<option'))->toBe(50);
    $this->getJson($boq->url('/item-catalogue?search='.str_repeat('a', 81)))->assertUnprocessable();
});

it('has no search box while the whole catalogue fits in the list', function (): void {
    $boq = BoqItemFixture::make($this);
    drawer($this, $boq)->assertOk()->assertDontSee('data-boq-catalogue-search', false);
});

// ---------------------------------------------------------------- the live price

it('works out the price before the item has a name, a code or a category', function (): void {
    $boq = BoqItemFixture::make($this);
    $before = [$boq->revision(), $boq->count('boq_template_lines'), $boq->count('boq_catalogue_items'), $boq->count('boq_units'), $boq->count('boq_line_calculations')];
    $boq->preview(['name' => '', 'code' => '', 'category' => '', 'material_rate' => '1000', 'labour_rate' => '390.07', 'measurement.rows.0.Q' => '12.5', 'measurement.markup_percent' => '20', 'measurement.discount_percent' => '10'])
        ->assertOk()->assertJsonPath('unit_selling_rate_minor', 166808)->assertJsonPath('subtotal_minor', 2085100)->assertJsonPath('discount_minor', 208510)
        ->assertJsonPath('tax_minor', 337786)->assertJsonPath('total_minor', 2214376)->assertJsonPath('warnings', []);
    $boq->preview(['unit' => 'preset:sqm'])->assertOk()->assertJsonPath('unit_snapshot.code', 'sqm');
    $boq->preview(['unit' => '__custom__', 'custom_unit_code' => 'slab', 'custom_unit_type' => 'count'])->assertOk()->assertJsonPath('unit_snapshot.code', 'slab');
    expect([$boq->revision(), $boq->count('boq_template_lines'), $boq->count('boq_catalogue_items'), $boq->count('boq_units'), $boq->count('boq_line_calculations')])->toBe($before);
});

it('keeps working out the price after someone else changed the BOQ', function (): void {
    $boq = BoqItemFixture::make($this);
    $boq->preview(['revision' => 1])->assertOk();
});

it('reads the numbers of the live price the way they are typed', function (array $typed, string $path, mixed $read): void {
    BoqItemFixture::make($this)->preview($typed)->assertOk()->assertJsonPath($path, $read);
})->with([
    'no leading zero' => [['measurement.rows.0.Q' => '.5'], 'measured_quantity', '0.5000'],
    'leading zero' => [['measurement.rows.0.Q' => '05'], 'measured_quantity', '5.0000'],
    'percent sign' => [['measurement.markup_percent' => '20%'], 'markup_percent', '20'],
    'rupees' => [['material_rate' => '₹ 1,450/-'], 'rates.material_rate_minor', 145000],
    'grouped' => [['measurement.rows.0.Q' => '1,200'], 'measured_quantity', '1200.0000'],
    'feet and inches' => [['measurement.method' => 'area_lw', 'measurement.rows' => [['L' => '7\'6"', 'W' => '2']]], 'measured_quantity', '15.0000'],
    'formula' => [['measurement.method' => 'formula', 'measurement.formula' => 'L x W - Q', 'measurement.rows' => [['L' => '10', 'W' => '9', 'Q' => '21']]], 'measured_quantity', '69.0000'],
]);

it('answers a wrong value with the box it belongs to', function (array $typed, string $box, string $message): void {
    $boq = BoqItemFixture::make($this);
    $answer = $boq->preview($typed)->assertUnprocessable()->json('errors');
    expect(array_keys($answer))->toBe([$box])->and($answer[$box][0])->toContain($message);
    $saved = $boq->save($boq->fields($typed))->assertUnprocessable()->json('errors');
    expect(array_keys($saved))->toBe([$box])->and($saved[$box][0])->toContain($message);
})->with([
    'no quantity' => [['measurement.rows.0.Q' => ''], 'measurement.rows.0.Q', 'Quantity: enter a number'],
    'quantity 0' => [['measurement.rows.0.Q' => '0'], 'measurement.rows.0.Q', 'above 0'],
    'word as quantity' => [['measurement.rows.0.Q' => 'two'], 'measurement.rows.0.Q', 'Quantity: enter a number'],
    'no width' => [['measurement.method' => 'area_lw', 'measurement.rows' => [['L' => '4', 'W' => '']]], 'measurement.rows.0.W', 'Width: enter a number'],
    'second row' => [['measurement.method' => 'area_lw', 'measurement.rows' => [['L' => '4', 'W' => '1'], ['L' => 'x', 'W' => '1']]], 'measurement.rows.1.L', 'Measurement 2, Length'],
    'no formula' => [['measurement.method' => 'formula', 'measurement.formula' => ''], 'measurement.formula', 'type a formula'],
    'formula of another kind' => [['measurement.method' => 'formula', 'measurement.formula' => 'L', 'measurement.rows' => [['L' => '4']]], 'measurement.formula', 'gives a length'],
    'length for an area' => [['measurement.method' => 'length', 'measurement.rows' => [['L' => '4']]], 'measurement.method', 'sqft'],
    'material rate' => [['material_rate' => '10,00'], 'material_rate', 'in rupees as a number'],
    'no labour rate' => [['labour_rate' => ''], 'labour_rate', 'or 0 if there is none'],
    'markup' => [['measurement.markup_percent' => '1001'], 'measurement.markup_percent', 'largest allowed is 1000'],
    'discount' => [['measurement.discount_percent' => '101'], 'measurement.discount_percent', 'largest allowed is 100'],
    'wastage' => [['measurement.waste_percent' => '60'], 'measurement.waste_percent', 'largest allowed is 50'],
    'multiplier' => [['measurement.multiplier' => '0'], 'measurement.multiplier', 'above 0'],
    'no unit' => [['unit' => ''], 'unit', 'Choose a measurement unit'],
]);

it('warns about a price that is probably a slip, and still lets it be saved', function (array $typed, ?string $warning): void {
    $boq = BoqItemFixture::make($this);
    $warnings = $boq->preview($typed)->assertOk()->json('warnings');
    expect(count($warnings))->toBe($warning === null ? 0 : 1);
    if ($warning !== null) {
        expect($warnings[0])->toContain($warning);
    }
    $boq->save($boq->fields($typed))->assertOk();
})->with([
    'usual item' => [[], null],
    'no rate' => [['material_rate' => '0'], 'client sees this item as free'],
    'full discount' => [['measurement.discount_percent' => '100'], 'client pays nothing'],
    'nearly full discount' => [['measurement.discount_percent' => '99'], null],
    'markup 1000%' => [['measurement.markup_percent' => '1000'], 'markup is 1000%'],
    'markup 200%' => [['measurement.markup_percent' => '200'], null],
]);

it('warns when the rate belongs to another unit', function (): void {
    $boq = BoqItemFixture::make($this);
    $rate = $boq->catalogueItem('Laminate', 'LAM-1', 'sqft', '250');
    Desk::as($this, $boq->studio, 'esha');
    $picked = ['catalogue_version' => $rate, 'material_rate' => '250'];
    expect($boq->preview($picked)->assertOk()->json('warnings'))->toBe([])
        ->and($boq->preview(['unit' => $boq->units['nos']] + $picked)->json('warnings.0'))->toBe('The rate is still the one for 1 sqft, but the unit is now nos. Check the rate.')
        ->and($boq->preview(['unit' => $boq->units['nos'], 'material_rate' => '900'] + $picked)->json('warnings'))->toBe([]);
    $line = $boq->add($picked);
    expect($boq->preview(['line' => $line, 'unit' => $boq->units['nos'], 'material_rate' => '250'])->json('warnings.0'))->toContain('unit is now nos')
        ->and($boq->preview(['line' => $line, 'unit' => $boq->units['sqft'], 'material_rate' => '250'])->json('warnings'))->toBe([]);
});

it('warns when the same catalogue item is already in the BOQ', function (): void {
    $boq = BoqItemFixture::make($this);
    $rate = $boq->catalogueItem('Laminate', 'LAM-1');
    Desk::as($this, $boq->studio, 'esha');
    $picked = ['catalogue_version' => $rate];
    expect($boq->preview($picked)->json('warnings'))->toBe([]);
    $line = $boq->add($picked + ['measurement.rows.0.Q' => '12.50']);
    expect($boq->preview($picked + ['room_display' => $boq->kitchen, 'group' => $boq->kitchen])->json('warnings.0'))->toBe('This item is already in this BOQ: Living room, quantity 12.5. Add it again only if you need it twice.')
        ->and($boq->preview($picked + ['copy_source' => $line])->json('warnings'))->toBe([])
        ->and($boq->preview(['line' => $line])->json('warnings'))->toBe([]);
    $this->postJson($boq->url('/remove-item'), ['line' => $line, 'revision' => $boq->revision(), 'request_key' => (string) Str::uuid()])->assertOk();
    expect($boq->preview($picked)->json('warnings'))->toBe([]);
});

// ---------------------------------------------------------------- the measurement page of a line

it('offers on the measurement page only the calculations that suit the unit', function (string $unit, array $methods, bool $asksSize): void {
    $boq = BoqItemFixture::make($this);
    $line = $boq->add($unit === 'slab' ? ['unit' => '__custom__', 'custom_unit_code' => 'slab', 'custom_unit_name' => 'Slab', 'custom_unit_type' => 'area'] : ['unit' => $boq->units[$unit]]);
    $page = $this->get($boq->url('/items/'.$line.'/calculation'))->assertOk()->getContent();
    preg_match('/<select[^>]*name="method".*?<\/select>/s', $page, $select);
    preg_match_all('/<option value="([^"]+)"/', $select[0], $offered);
    expect($offered[1])->toBe($methods)->and(str_contains($page, 'name="custom_unit_to_si"'))->toBe($asksSize);
})->with([
    'area' => ['sqft', ['manual', 'area_lw', 'area_lh', 'formula'], false],
    'length' => ['rft', ['manual', 'length', 'formula'], false],
    'count' => ['nos', ['manual'], false],
    "the studio's own area unit" => ['slab', ['manual', 'area_lw', 'area_lh', 'formula'], true],
]);

// ---------------------------------------------------------------- limits and speed

it('counts live prices and saves separately, so typing never blocks a save', function (): void {
    $fixture = $this->entitlementFixture();
    $state = BoqWorkspaceFixture::make($fixture);
    $this->withCredentials();
    $this->signIntoPanel($fixture['user']);
    $url = 'http://app.atelier.test/boqs/'.$state['scope']['document'];
    $fields = ['request_key' => (string) Str::uuid(), 'revision' => 4, 'line' => $state['line']['line'], 'group' => $state['room']['group'], 'included' => '1', 'name' => 'Shelf', 'material_rate' => '10', 'labour_rate' => '0',
        'measurement' => ['method' => 'manual', 'dimension_unit' => 'ft', 'rows' => [['Q' => '2']], 'multiplier' => '1', 'waste_percent' => '0', 'billable_waste' => '0', 'markup_percent' => '0', 'discount_percent' => '0', 'tax_percent' => '0']];
    foreach (range(1, 45) as $typed) {
        $answer = $this->postJson($url.'/item-preview', $fields)->assertOk();
    }
    expect($answer->headers->get('X-RateLimit-Limit'))->toBe('240')->and($answer->headers->get('X-RateLimit-Remaining'))->toBe('195');
    $saved = $this->postJson($url.'/item', $fields)->assertOk();
    expect($saved->headers->get('X-RateLimit-Limit'))->toBe('90')->and($saved->headers->get('X-RateLimit-Remaining'))->toBe('89');
});

it('gives waiting background jobs only a moment when the page has to wait for them', function (): void {
    // The console has no way to send a response first, like the built-in web server.
    expect(function_exists('fastcgi_finish_request') || function_exists('litespeed_finish_request'))->toBeFalse()->and(QueuePump::budget())->toBe(1);
});
