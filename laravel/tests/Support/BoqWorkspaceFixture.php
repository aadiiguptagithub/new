<?php

namespace Tests\Support;

use App\Domain\Boq\BoqCalculations;
use App\Domain\Boq\BoqCatalogueService;
use App\Domain\Boq\BoqTemplateService;
use App\Domain\Crm\LeadDirectory;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class BoqWorkspaceFixture
{
    /** Turns BOQ on for a lead straight in the table: a BOQ is made only for a lead whose BOQ is on. */
    public static function boqOn(string $leadPublicId): void
    {
        DB::table('leads')->where('public_id', $leadPublicId)->update(['boq_transferred_at' => now()]);
    }

    public static function make(array $fixture): array
    {
        app(TenantContext::class)->set($fixture['tenant']->id);
        $lead = app(LeadDirectory::class)->record(['name' => 'BOQ enquiry', 'source' => 'manual', 'phone' => '+910000000005'], 'manual:'.Str::uuid(), $fixture['user']->id);
        self::boqOn($lead->public_id);
        $catalogue = app(BoqCatalogueService::class);
        $category = $catalogue->createCategory(['name' => 'Interior work']);
        $unit = $catalogue->createUnit(['code' => 'sqft', 'name' => 'Square feet', 'measurement_type' => 'area']);
        $rate = $catalogue->createItem($fixture['user'], ['name' => '=HYPERLINK("test")', 'code' => 'WORK', 'category' => $category->public_id, 'unit' => $unit->public_id, 'material_rate' => '100', 'labour_rate' => '20']);
        $service = app(BoqTemplateService::class);
        $scope = $service->mutate('create', ['name' => 'Lead BOQ', 'kind' => 'scope', 'type' => 'project', 'lead' => $lead->public_id, 'request_key' => (string) Str::uuid()]);
        $room = $service->mutate('group', ['name' => 'Living room', 'type' => 'room', 'revision' => 1, 'request_key' => (string) Str::uuid()], $scope['document']);
        $line = $service->mutate('line', ['group' => $room['group'], 'catalogue_version' => $rate->currentVersion->public_id, 'quantity' => '10', 'revision' => 2, 'request_key' => (string) Str::uuid()], $scope['document']);
        $calculation = app(BoqCalculations::class)->save($fixture['user'], $scope['document'], $line['line'], ['request_key' => (string) Str::uuid(), 'revision' => 3,
            'method' => 'manual', 'rows' => [['Q' => '10']], 'waste_percent' => '10', 'markup_percent' => '25', 'discount_percent' => '10', 'tax_percent' => '18']);
        app(TenantContext::class)->clear();

        return compact('scope', 'room', 'line', 'lead', 'calculation');
    }
}
