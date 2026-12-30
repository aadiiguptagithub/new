<?php

// BOQ item form · what a save does: the room, the code, the unit, items for one BOQ only, pictures, two people
// at once, and the answer the form gets when it is refused.

use App\Domain\Boq\BoqCatalogueService;
use App\Domain\Boq\BoqTemplateService;
use App\Domain\Boq\Models\BoqCatalogueItem;
use App\Domain\Boq\Models\BoqCategory;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\Support\BoqDeskFixture as Desk;
use Tests\Support\BoqItemFixture;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

// ---------------------------------------------------------------- numbers and amounts

it('saves what was typed as plain numbers and prices it', function (): void {
    $boq = BoqItemFixture::make($this);
    $line = $boq->line($boq->add(['material_rate' => '₹1,000', 'labour_rate' => '390.07', 'measurement.markup_percent' => '20%', 'measurement.rows' => [['Q' => '12.5', 'N' => '1']]]));
    expect($line['details']['material_rate_minor'])->toBe(100000)->and($line['details']['labour_rate_minor'])->toBe(39007)->and($line['inputs']['markup_percent'])->toBe('20')
        ->and($line['result']['unit_selling_rate_minor'])->toBe(166808)->and($line['result']['subtotal_minor'])->toBe(2085100);
});

it('shows one rate, one quantity and their exact product in the BOQ, the export and the quotation', function (): void {
    $boq = BoqItemFixture::make($this);
    Desk::plan($boq->studio, ['boq_pdf_only' => false, 'personal_whatsapp' => true, 'storage_limit_bytes' => 1_073_741_824]);
    $line = $boq->add(['name' => 'Paise shelf', 'material_rate' => '1000', 'labour_rate' => '390.07', 'measurement.markup_percent' => '20', 'measurement.rows.0.Q' => '12.5']);
    $page = $this->get($boq->url())->assertOk()->getContent();
    preg_match('/data-boq-line="'.$line.'".*?<\/tr>/s', $page, $row);
    expect($row[0])->toContain('data-boq-money="166808"')->toContain('data-boq-line-total="2085100"');
    $csv = collect(explode("\n", $this->get($boq->url('/export.csv'))->assertOk()->streamedContent()))->first(fn (string $text): bool => str_contains($text, 'Paise shelf'));
    expect($csv)->toContain('1668.08')->toContain('20851.00');
    $quote = Desk::quote($boq->studio, ['scope' => $boq->scope], 'esha');
    $this->get(Desk::APP.'/quotations/'.$quote->public_id)->assertOk()->assertSee('1,668.08')->assertSee('20,851.00')->assertDontSee('20,850.94');
});

it('answers a price typed in the table with the rate the client sees', function (): void {
    $boq = BoqItemFixture::make($this);
    $line = $boq->add(['material_rate' => '1000', 'labour_rate' => '390.07', 'measurement.markup_percent' => '20']);
    $this->postJson($boq->url('/price-line'), ['line' => $line, 'revision' => $boq->revision(), 'request_key' => (string) Str::uuid(), 'quantity' => '12.5'])
        ->assertOk()->assertJsonPath('result.unit_selling_rate_minor', 166808)->assertJsonPath('result.subtotal_minor', 2085100);
});

// ---------------------------------------------------------------- the room

it('puts the item in the room the member sees in the form', function (string $group, string $room, string $expected): void {
    $boq = BoqItemFixture::make($this);
    $cabinets = Desk::inStudio($boq->studio, fn (): string => app(BoqTemplateService::class)->mutate('group',
        ['name' => 'Cabinets', 'type' => 'work', 'parent' => $boq->kitchen, 'revision' => $boq->revision(), 'request_key' => (string) Str::uuid()], $boq->scope)['group']);
    Desk::as($this, $boq->studio, 'esha');
    $ids = ['room' => $boq->room, 'kitchen' => $boq->kitchen, 'cabinets' => $cabinets];
    $line = $boq->add(['group' => $ids[$group], 'room_display' => $ids[$room]]);
    expect($boq->line($line)['room'])->toBe($ids[$expected]);
})->with([
    'both the same' => ['kitchen', 'kitchen', 'kitchen'],
    'the group inside the room stays' => ['cabinets', 'kitchen', 'cabinets'],
    'group left over from the first room' => ['room', 'kitchen', 'kitchen'],
    'group inside another room' => ['cabinets', 'room', 'room'],
]);

it('refuses a room that is not in this BOQ', function (): void {
    $boq = BoqItemFixture::make($this);
    $boq->save($boq->fields(['room_display' => (string) Str::ulid()]))->assertUnprocessable()->assertJsonPath('errors.group.0', 'This room is no longer in the BOQ. Choose another room.');
    $boq->save($boq->fields(['group' => (string) Str::ulid(), 'room_display' => null]))->assertUnprocessable()->assertJsonValidationErrors('group');
});

it('moves an edited item to another room', function (): void {
    $boq = BoqItemFixture::make($this);
    $line = $boq->add();
    $boq->save($boq->editFields($line, ['room_display' => $boq->kitchen]))->assertOk();
    expect($boq->line($line)['room'])->toBe($boq->kitchen);
});

// ---------------------------------------------------------------- items for this BOQ only

it('keeps a typed item out of the Rate Catalogue unless the member asks for it', function (bool $asked): void {
    $boq = BoqItemFixture::make($this);
    $line = $boq->add(['name' => 'Odd niche', 'code' => 'ODD-1', 'save_to_catalogue' => $asked ? '1' : '0']);
    Desk::as($this, $boq->studio, 'owner');
    $catalogue = $this->get(Desk::APP.'/rate-catalogue')->assertOk();
    $picker = $this->get($boq->url('/item-catalogue?search=Odd+niche'), ['Accept' => 'text/html'])->assertOk();
    foreach ([$catalogue, $picker] as $page) {
        $asked ? $page->assertSee('Odd niche') : $page->assertDontSee('Odd niche');
    }
    expect($boq->line($line)['details']['name'])->toBe('Odd niche');
    $this->get($boq->url())->assertOk()->assertSee('Odd niche')->assertSee('ODD-1');
})->with(['only this BOQ' => [false], 'also in the catalogue' => [true]]);

it('can duplicate, edit and quote an item that is not in the catalogue', function (): void {
    $boq = BoqItemFixture::make($this);
    $line = $boq->add(['name' => 'Odd niche', 'brand' => 'Demo']);
    $copy = $boq->add(['name' => 'Odd niche', 'copy_source' => $line]);
    $boq->save($boq->editFields($copy, ['name' => 'Odd niche two', 'material_rate' => '200']))->assertOk();
    expect($boq->line($copy)['details']['name'])->toBe('Odd niche two')->and($boq->line($line)['details']['name'])->toBe('Odd niche');
    $quote = Desk::quote($boq->studio, ['scope' => $boq->scope], 'esha');
    expect(DB::table('boq_quotations')->where('id', $quote->id)->value('snapshot'))->toContain('Odd niche two');
});

it('carries an item that is not in the catalogue along when its room is copied', function (string $how): void {
    $boq = BoqItemFixture::make($this);
    $boq->add(['name' => 'Odd niche', 'group' => $boq->kitchen, 'room_display' => $boq->kitchen, 'material_rate' => '250', 'measurement.rows.0.Q' => '4']);
    $send = fn (string $document, string $operation, array $data) => $this->postJson(Desk::APP.'/api/v1/boq-templates/'.$document.'/'.$operation,
        ['revision' => (int) DB::table('boq_templates')->where('public_id', $document)->value('revision'), 'request_key' => (string) Str::uuid()] + $data)->assertSuccessful()->json();
    if ($how === 'room') {
        $send($boq->scope, 'clone-group', ['group' => $boq->kitchen]);
    } else {
        $template = $send($boq->scope, 'clone', ['name' => 'Saved kitchen', 'root' => $boq->kitchen])['document'];
        $this->get(Desk::APP.'/boq-templates/'.$template)->assertOk()->assertSee('Odd niche');
        DB::table('boq_templates')->where('public_id', $template)->update(['publication_status' => 'published']);
        $send($template, 'apply', ['target' => $boq->scope, 'target_revision' => $boq->revision()]);
    }
    $document = DB::table('boq_templates')->where('public_id', $boq->scope)->value('id');
    $copies = DB::table('boq_template_lines as line')->join('boq_template_groups as room', 'room.id', '=', 'line.group_id')->where('line.template_id', $document)
        ->where('line.details->name', 'Odd niche')->orderBy('line.id')->get(['line.public_id as line', 'room.public_id as room']);
    expect($copies)->toHaveCount(2)->and($copies[1]->room)->not->toBe($copies[0]->room);
    $boq->save($boq->editFields($copies[1]->line, ['name' => 'Odd niche', 'group' => $copies[1]->room, 'room_display' => $copies[1]->room, 'material_rate' => '250', 'measurement.rows.0.Q' => '4']))->assertOk();
    expect($boq->line($copies[1]->line)['result']['subtotal_minor'])->toBe($boq->line($copies[0]->line)['result']['subtotal_minor']);
    $this->get($boq->url())->assertOk()->assertSee('Odd niche');
})->with(['the room copied inside the BOQ' => ['room'], 'the room saved as a template and used again' => ['template']]);

it('lets a category go although an item of one BOQ was in it', function (): void {
    $boq = BoqItemFixture::make($this);
    $line = $boq->add();
    Desk::inStudio($boq->studio, function () use ($boq): void {
        app(BoqCatalogueService::class)->createCategory(['name' => 'Other work']);
        app(BoqCatalogueService::class)->deleteCategory(BoqCategory::where('public_id', $boq->category)->firstOrFail());
    });
    Desk::as($this, $boq->studio, 'esha');
    $this->get($boq->url())->assertOk()->assertSee('Wall shelf')->assertSee('Woodwork');
    $boq->save($boq->editFields($line, ['category' => null]))->assertOk();
    $boq->save($boq->fields())->assertUnprocessable()->assertJsonPath('errors.category.0', 'This category was removed. Choose another one.');
});

// ---------------------------------------------------------------- the code

it('gives a code by itself when the box is empty', function (string $name, array $codes): void {
    $boq = BoqItemFixture::make($this);
    $boq->catalogueItem('Wall niche', 'WAL-002');
    Desk::as($this, $boq->studio, 'esha');
    foreach ($codes as $code) {
        expect($boq->line($boq->add(['name' => $name]))['details']['code'])->toBe($code);
    }
})->with([
    'counts on and skips codes in use' => ['Wall shelf', ['WAL-001', 'WAL-003', 'WAL-004']],
    'accents' => ['Étagère', ['ETA-001']],
    'two letters' => ['TV', ['TV-001']],
    'no letters' => ['24 x 7', ['ITM-001']],
    'another script' => ['अलमारी', ['ALM-001']],
]);

it('keeps the code of an item from the catalogue and of an edited item', function (): void {
    $boq = BoqItemFixture::make($this);
    $rate = $boq->catalogueItem('Laminate', 'LAM-7');
    Desk::as($this, $boq->studio, 'esha');
    $line = $boq->add(['catalogue_version' => $rate, 'code' => 'LAM-7']);
    $empty = $boq->add(['catalogue_version' => $rate]);
    expect($boq->line($line)['details']['code'])->toBe('LAM-7')->and($boq->line($empty)['details']['code'])->toBe('LAM-7');
    $boq->save($boq->editFields($line, ['code' => 'lam-7']))->assertOk();
    $boq->save($boq->editFields($line, ['code' => '']))->assertOk();
    expect($boq->line($line)['details']['code'])->toBe('lam-7');
});

it('refuses the code of another catalogue item, on a new item and on an edited one', function (string $code): void {
    $boq = BoqItemFixture::make($this);
    $boq->catalogueItem('Laminate', 'LAM-7');
    Desk::as($this, $boq->studio, 'esha');
    $line = $boq->add();
    foreach ([$boq->fields(['code' => $code]), $boq->editFields($line, ['code' => $code])] as $fields) {
        expect($boq->save($fields)->assertUnprocessable()->json('errors.code.0'))->toContain('belongs to "Laminate" in the Rate Catalogue');
    }
    expect($boq->line($line)['details']['code'])->toBe('WAL-001');
})->with(['LAM-7', 'lam-7']);

it('may repeat a code that is used only in this BOQ', function (): void {
    $boq = BoqItemFixture::make($this);
    $boq->add(['code' => 'X-1']);
    $boq->save($boq->fields(['code' => 'X-1']))->assertOk();
});

// ---------------------------------------------------------------- units

it('adds a standard unit the first time it is picked and uses it again after that', function (): void {
    $boq = BoqItemFixture::make($this);
    $units = $boq->count('boq_units');
    $first = $boq->line($boq->add(['unit' => 'preset:sqm', 'measurement.method' => 'area_lw', 'measurement.dimension_unit' => 'm', 'measurement.rows' => [['L' => '2', 'W' => '3']]]));
    $second = $boq->line($boq->add(['unit' => 'preset:sqm']));
    expect($first['result']['unit_snapshot']['code'])->toBe('sqm')->and($first['result']['measured_quantity'])->toBe('6.0000')
        ->and($second['details']['unit']['id'])->toBe($first['details']['unit']['id'])->and($boq->count('boq_units'))->toBe($units + 1);
    $boq->save($boq->fields(['unit' => 'preset:furlong']))->assertUnprocessable()->assertJsonPath('errors.unit.0', 'Choose a measurement unit from the list.');
});

it('recognises a unit typed as a new one although the studio has it', function (string $code, string $type, ?string $used, ?string $message = null): void {
    $boq = BoqItemFixture::make($this);
    $units = $boq->count('boq_units');
    $answer = $boq->save($boq->fields(['unit' => '__custom__', 'custom_unit_code' => $code, 'custom_unit_name' => 'My unit', 'custom_unit_type' => $type]));
    if ($message !== null) {
        expect($answer->assertUnprocessable()->json('errors.custom_unit_code.0'))->toContain($message);
        expect($boq->count('boq_units'))->toBe($units);

        return;
    }
    $line = $boq->line($answer->assertOk()->json('line'));
    expect($line['details']['unit']['code'])->toBe($used)->and($boq->count('boq_units'))->toBe($units + (in_array($used, ['sqft', 'nos', 'rft'], true) ? 0 : 1));
})->with([
    'sq.ft' => ['sq.ft', 'area', 'sqft'], 'Sq Ft' => ['Sq Ft', 'area', 'sqft'], 'SQFT' => ['SQFT', 'area', 'sqft'], 'R.Ft' => ['R.Ft', 'length', 'rft'],
    'nos as lump sum' => ['Nos', 'manual', 'nos'],
    'a new unit' => ['slab', 'count', 'slab'], 'a new unit of two words' => ['Marble Slab', 'count', 'marble-slab'],
    'sqft as a count' => ['sqft', 'count', null, 'already exists as Sqft (area)'], 'nos as a length' => ['nos', 'length', null, 'already exists as Nos (count)'],
    'no code' => ['', 'count', null, 'Enter a short code'], 'signs' => ['m²', 'area', null, 'letters, numbers, dots or dashes'],
]);

it('takes an archived unit back into use instead of making a second one', function (): void {
    $boq = BoqItemFixture::make($this);
    DB::table('boq_units')->where('public_id', $boq->units['rft'])->update(['status' => 'archived']);
    $boq->save($boq->fields(['unit' => 'preset:rft']))->assertOk();
    expect(DB::table('boq_units')->where('tenant_id', $boq->studio['tenant'])->where('code', 'rft')->pluck('status')->all())->toBe(['active']);
});

it('creates nothing when the save is refused', function (): void {
    $boq = BoqItemFixture::make($this);
    $before = [$boq->revision(), $boq->count('boq_units'), $boq->count('boq_catalogue_items'), $boq->count('boq_template_lines')];
    $boq->save($boq->fields(['unit' => 'preset:sqm', 'measurement.method' => 'length', 'measurement.rows' => [['L' => '2']]]))->assertUnprocessable()->assertJsonValidationErrors('measurement.method');
    expect([$boq->revision(), $boq->count('boq_units'), $boq->count('boq_catalogue_items'), $boq->count('boq_template_lines')])->toBe($before);
});

it('says in plain words what was removed meanwhile', function (): void {
    $boq = BoqItemFixture::make($this);
    $gone = (string) Str::ulid();
    foreach (['category' => 'This category was removed', 'unit' => 'This unit was removed', 'subcategory' => 'not part of the chosen category', 'catalogue_version' => 'no longer in the Rate Catalogue'] as $box => $message) {
        expect($boq->save($boq->fields([$box => $gone]))->assertUnprocessable()->json('errors.'.$box.'.0'))->toContain($message);
    }
});

// ---------------------------------------------------------------- pictures

it('says why a picture cannot be used', function (callable $file, ?string $message): void {
    $boq = BoqItemFixture::make($this);
    $answer = $this->post($boq->url('/item'), $boq->fields() + ['reference_image' => $file()], ['Accept' => 'application/json']);
    $message === null ? $answer->assertOk() : expect($answer->assertUnprocessable()->json('errors.reference_image.0'))->toBe($message);
})->with([
    'png' => [fn () => UploadedFile::fake()->image('finish.png', 60, 40), null],
    'jpg' => [fn () => UploadedFile::fake()->image('finish.jpg', 60, 40), null],
    'gif' => [fn () => UploadedFile::fake()->image('finish.gif', 60, 40), 'Choose a JPG, PNG or WebP picture.'],
    'pdf' => [fn () => UploadedFile::fake()->create('plan.pdf', 20, 'application/pdf'), 'Choose a JPG, PNG or WebP picture.'],
    'over 5 MB' => [fn () => UploadedFile::fake()->image('finish.jpg', 60, 40)->size(5200), 'This picture is larger than 5 MB. Choose a smaller one.'],
]);

// ---------------------------------------------------------------- two people, two tabs, one connection

it('saves over an older page when nobody touched this item', function (string $change): void {
    $boq = BoqItemFixture::make($this);
    $line = $boq->add();
    $new = $boq->fields(['name' => 'From an older page']);
    $edit = $boq->editFields($line, ['material_rate' => '175']);
    match ($change) {
        'another item was edited' => $boq->save($boq->editFields($boq->line, ['name' => 'Changed elsewhere']))->assertOk(),
        'another item was added' => $boq->add(['name' => 'Added elsewhere']),
        'a room was added' => Desk::editBoq($boq->studio, ['scope' => $boq->scope]),
    };
    Desk::as($this, $boq->studio, 'esha');
    $boq->save($new)->assertOk();
    $boq->save($edit)->assertOk();
    expect($boq->line($line)['details']['material_rate_minor'])->toBe(17500);
})->with(['another item was edited', 'another item was added', 'a room was added']);

it('asks before it overwrites what someone else changed in the same item', function (string $change): void {
    $boq = BoqItemFixture::make($this);
    $line = $boq->add();
    $mine = $boq->editFields($line, ['material_rate' => '175']);
    if ($change === 'form') {
        $boq->save($boq->editFields($line, ['name' => 'Renamed elsewhere']))->assertOk();
    } else {
        $this->postJson($boq->url('/price-line'), ['line' => $line, 'revision' => $boq->revision(), 'request_key' => (string) Str::uuid(), 'quantity' => '9'])->assertOk();
    }
    $conflict = $boq->save($mine)->assertConflict()->assertJsonPath('conflict.reason', 'item_changed')->json('conflict');
    expect($conflict['revision'])->toBe($boq->revision())->and($conflict['line_stamp'])->toBe($boq->stamp($line))->and($boq->line($line)['details']['material_rate_minor'])->toBe(10000);
    // "Save mine instead" sends the same form with what the conflict told it.
    Desk::as($this, $boq->studio, 'esha');
    $boq->save(['revision' => $conflict['revision'], 'line_stamp' => $conflict['line_stamp'], 'request_key' => (string) Str::uuid()] + $mine)->assertOk();
    expect($boq->line($line)['details']['material_rate_minor'])->toBe(17500);
})->with(['form', 'table']);

it('offers to add the item again when someone removed it', function (): void {
    $boq = BoqItemFixture::make($this);
    $line = $boq->add();
    $mine = $boq->editFields($line, ['name' => 'Still wanted']);
    $this->postJson($boq->url('/remove-item'), ['line' => $line, 'revision' => $boq->revision(), 'request_key' => (string) Str::uuid()])->assertOk();
    $boq->save($mine)->assertConflict()->assertJsonPath('conflict.reason', 'item_removed');
    unset($mine['line']);
    $boq->save(['revision' => $boq->revision(), 'line_stamp' => 'new', 'request_key' => (string) Str::uuid()] + $mine)->assertOk();
});

it('refuses an archived BOQ, and an older page without a stamp as before', function (): void {
    $boq = BoqItemFixture::make($this);
    $line = $boq->add();
    $old = $boq->editFields($line, ['revision' => 1]);
    unset($old['line_stamp']);
    $boq->save($old)->assertConflict()->assertJsonMissingPath('conflict')->assertJsonPath('message', 'This BOQ changed or was archived. Reload it before saving.');
    $fields = $boq->fields();
    DB::table('boq_templates')->where('public_id', $boq->scope)->update(['status' => 'archived']);
    $boq->save($fields)->assertConflict()->assertJsonPath('conflict.reason', 'archived');
});

it('adds an item once however often the same save arrives', function (): void {
    $boq = BoqItemFixture::make($this);
    $fields = $boq->fields();
    $lines = $boq->count('boq_template_lines');
    $first = $boq->save($fields)->assertOk()->json();
    $boq->save($fields)->assertOk()->assertExactJson($first);
    expect($boq->count('boq_template_lines'))->toBe($lines + 1);
    $boq->save(['name' => 'Changed after the lost answer'] + $fields)->assertConflict()->assertJsonPath('conflict.reason', 'already_saved');
});

// ---------------------------------------------------------------- the answer to the page's own form

it('leaves no error in the server log when a save meets another change', function (string $reason): void {
    $boq = BoqItemFixture::make($this);
    $line = $boq->add();
    $fields = $boq->editFields($line, ['name' => 'Mine']);
    match ($reason) {
        'item_changed' => $boq->save($boq->editFields($line, ['name' => 'Theirs']))->assertOk(),
        'item_removed' => $this->postJson($boq->url('/remove-item'), ['line' => $line, 'revision' => $boq->revision(), 'request_key' => (string) Str::uuid()])->assertOk(),
        'already_saved' => $boq->save(['name' => 'First'] + $fields)->assertOk(),
        'archived' => DB::table('boq_templates')->where('public_id', $boq->scope)->update(['status' => 'archived']),
    };
    $logged = [];
    Log::listen(function (MessageLogged $entry) use (&$logged): void {
        $logged[] = $entry->message;
    });
    $boq->save($fields)->assertConflict()->assertJsonPath('conflict.reason', $reason);
    expect($logged)->toBe([]);
})->with(['item_changed', 'item_removed', 'already_saved', 'archived']);

it('answers the page form with JSON when it is refused and with the page when it is saved', function (): void {
    $boq = BoqItemFixture::make($this);
    $headers = ['Accept' => 'text/html', 'X-Panel-Fragment' => '1', 'X-Panel-Errors' => 'json'];
    foreach (['name', 'measurement.rows.0.Q'] as $box) {
        $wrong = $this->post($boq->url('/item'), $boq->fields([$box => '']), $headers)->assertUnprocessable();
        expect($wrong->headers->get('Content-Type'))->toContain('json')->and(array_keys($wrong->json('errors')))->toBe([$box]);
    }
    $stale = $boq->editFields($boq->line);
    $boq->save($boq->editFields($boq->line, ['name' => 'Changed']))->assertOk();
    $this->post($boq->url('/item'), $stale, $headers)->assertConflict()->assertJsonPath('conflict.reason', 'item_changed');
    $saved = $this->post($boq->url('/item'), $boq->fields(['name' => 'Page shelf']), $headers)->assertOk()->assertSee('Page shelf')->assertSee('data-panel-body', false);
    expect($saved->headers->get('X-Panel-Location'))->toStartWith('/boqs/')->not->toContain('add_item_group');
    // Without that header the browser still gets a page to read.
    unset($headers['X-Panel-Errors']);
    $this->post($boq->url('/item'), $boq->fields(['name' => '']), $headers)->assertRedirect();
});

it('lets only the members who may change the BOQ save an item', function (string $who, int $status): void {
    $boq = BoqItemFixture::make($this);
    $fields = $boq->fields();
    Desk::as($this, $boq->studio, $who);
    $boq->save($fields)->assertStatus($status);
    $this->postJson($boq->url('/item-preview'), $fields)->assertStatus($status);
})->with(['Owner' => ['owner', 200], 'Manager' => ['mona', 200], 'BOQ Lead' => ['bela', 200], 'its BOQ Maker' => ['esha', 200], 'another BOQ Maker' => ['ekta', 404],
    'Sales' => ['sara', 403], 'Viewer' => ['vera', 403], 'Site Visitor' => ['vik', 403]]);

it('leaves an item of one BOQ out of every catalogue query by itself', function (): void {
    $boq = BoqItemFixture::make($this);
    $boq->add(['name' => 'Odd niche']);
    Desk::inStudio($boq->studio, function (): void {
        expect(BoqCatalogueItem::where('name', 'Odd niche')->exists())->toBeFalse()
            ->and(BoqCatalogueItem::withoutGlobalScope(BoqCatalogueItem::LISTED)->where('name', 'Odd niche')->value('status'))->toBe(BoqCatalogueItem::ONE_OFF);
    });
});
