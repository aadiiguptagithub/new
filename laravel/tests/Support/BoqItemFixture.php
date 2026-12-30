<?php

namespace Tests\Support;

use App\Domain\Boq\BoqCatalogueService;
use App\Domain\Boq\BoqTemplateService;
use App\Domain\Boq\BoqWorkspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\BoqDeskFixture as Desk;
use Tests\TestCase;

/**
 * One studio with a BOQ of one priced line, and the item form's requests as one-line calls.
 * Esha is its BOQ Maker. The studio has the units sqft (area), rft (length) and nos (count).
 */
final class BoqItemFixture
{
    public string $scope;

    public string $line;

    public string $room;

    public string $kitchen;

    public string $category;

    /** @var array<string, string> unit code => public id */
    public array $units = [];

    /** @param array<string, mixed> $studio */
    private function __construct(private TestCase $test, public array $studio, public object $lead) {}

    public static function make(TestCase $test): self
    {
        $studio = Desk::studio($test);
        $lead = Desk::lead($studio, 'Alpha Client');
        Desk::give($studio, $lead, 'esha');
        $fixture = new self($test, $studio, $lead);
        $boq = Desk::boq($studio, $lead, 'esha');
        [$fixture->scope, $fixture->line, $fixture->room] = [$boq['scope'], $boq['line'], $boq['room']];
        Desk::inStudio($studio, function () use ($fixture): void {
            $catalogue = app(BoqCatalogueService::class);
            foreach (['sqft' => 'area', 'rft' => 'length', 'nos' => 'count'] as $code => $type) {
                $fixture->units[$code] = $catalogue->createUnit(['code' => $code, 'name' => ucfirst($code), 'measurement_type' => $type])->public_id;
            }
            $fixture->category = $catalogue->createCategory(['name' => 'Woodwork'])->public_id;
            $fixture->kitchen = app(BoqTemplateService::class)->mutate('group', ['name' => 'Kitchen', 'type' => 'room', 'revision' => 4, 'request_key' => (string) Str::uuid()], $fixture->scope)['group'];
        });
        Desk::as($test, $studio, 'esha');

        return $fixture;
    }

    public function url(string $path = ''): string
    {
        return Desk::APP.'/boqs/'.$this->scope.$path;
    }

    public function revision(): int
    {
        return (int) DB::table('boq_templates')->where('public_id', $this->scope)->value('revision');
    }

    /** What the form sends for a new item typed by hand. Dots in $changes reach into the measurement. */
    public function fields(array $changes = []): array
    {
        $fields = ['request_key' => (string) Str::uuid(), 'revision' => $this->revision(), 'line_stamp' => 'new', 'group' => $this->room, 'room_display' => $this->room,
            'included' => '1', 'name' => 'Wall shelf', 'code' => '', 'category' => $this->category, 'unit' => $this->units['sqft'], 'material_rate' => '100', 'labour_rate' => '0',
            'measurement' => ['method' => 'manual', 'dimension_unit' => 'ft', 'rows' => [['Q' => '2', 'N' => '1']], 'multiplier' => '1', 'waste_percent' => '0',
                'billable_waste' => '0', 'markup_percent' => '0', 'discount_percent' => '0', 'tax_percent' => '18']];
        foreach ($changes as $key => $value) {
            data_set($fields, $key, $value);
        }

        return $fields;
    }

    /** The same for a line already in the BOQ, as its form was opened now. */
    public function editFields(string $line, array $changes = []): array
    {
        return $this->fields(['line' => $line, 'line_stamp' => $this->stamp($line)] + $changes);
    }

    public function stamp(string $line): string
    {
        return Desk::inStudio($this->studio, fn (): string => BoqWorkspace::lineStamp(app(BoqWorkspace::class)->editorLine(app(BoqWorkspace::class)->scope($this->scope), $line)));
    }

    public function save(array $fields): TestResponse
    {
        return $this->test->postJson($this->url('/item'), $fields);
    }

    public function preview(array $changes = []): TestResponse
    {
        return $this->test->postJson($this->url('/item-preview'), $this->fields($changes));
    }

    /** Saves a new item and returns its line. */
    public function add(array $changes = []): string
    {
        return $this->save($this->fields($changes))->assertOk()->json('line');
    }

    /** A Rate Catalogue item of the studio. Returns the id of its rate version, as the form's picker sends it. */
    public function catalogueItem(string $name, string $code, string $unit = 'sqft', string $rate = '100'): string
    {
        return Desk::inStudio($this->studio, fn (): string => app(BoqCatalogueService::class)->createItem($this->studio['esha']->user,
            ['name' => $name, 'code' => $code, 'category' => $this->category, 'unit' => $this->units[$unit], 'material_rate' => $rate, 'labour_rate' => '0'])->currentVersion->public_id);
    }

    /** A line as stored: its room, its details and the inputs and result of its price. */
    public function line(string $line): array
    {
        $row = DB::table('boq_template_lines')->where('public_id', $line)->firstOrFail();
        $cost = DB::table('boq_line_calculations')->where('id', $row->current_calculation_id)->first(['inputs', 'result']);

        return ['room' => DB::table('boq_template_groups')->where('id', $row->group_id)->value('public_id'), 'details' => json_decode($row->details ?? '{}', true),
            'inputs' => json_decode($cost->inputs, true), 'result' => json_decode($cost->result, true)];
    }

    public function count(string $table): int
    {
        return DB::table($table)->where('tenant_id', $this->studio['tenant'])->count();
    }
}
