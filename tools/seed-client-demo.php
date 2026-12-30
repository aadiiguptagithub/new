<?php

// Explicitly targeted, additive local demo. Never use the application-wide seeder.
use App\Domain\Boq\BoqCalculations;
use App\Domain\Boq\BoqCatalogueService;
use App\Domain\Boq\BoqQuotations;
use App\Domain\Boq\BoqTemplateService;
use App\Domain\Boq\BoqWorkspace;
use App\Domain\Boq\Models\BoqCatalogueItem;
use App\Domain\Boq\Models\BoqCategory;
use App\Domain\Boq\Models\BoqUnit;
use App\Domain\Crm\LeadDirectory;
use App\Domain\Crm\LeadForms;
use App\Domain\Crm\LeadFormSchema;
use App\Domain\Crm\LeadWork;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;

require __DIR__.'/../laravel/vendor/autoload.php';
$app = require __DIR__.'/../laravel/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$options = getopt('', ['tenant:', 'owner:']);
if (PHP_SAPI !== 'cli' || ! app()->environment('local') || DB::connection()->getDatabaseName() !== 'atelier_local'
    || empty($options['tenant']) || empty($options['owner'])) {
    throw new RuntimeException('Local atelier_local database and explicit --tenant / --owner public IDs required.');
}
$context = app(TenantContext::class);
$result = DB::transaction(function () use ($options, $context): array {
    $tenant = DB::table('tenants')->where('public_id', $options['tenant'])->where('status', 'active')->lockForUpdate()->firstOrFail();
    $actor = User::where('public_id', $options['owner'])->where('status', 'active')->firstOrFail();
    $membership = DB::table('memberships')->where('tenant_id', $tenant->id)->where('user_id', $actor->id)
        ->where('role', 'owner')->where('status', 'active')->firstOrFail();
    $context->set($tenant->id);
    try {
        $key = fn (string $label): string => (string) Uuid::uuid5(Uuid::NAMESPACE_URL, 'atelier-local-demo-v1:'.$tenant->public_id.':'.$label);
        $directory = app(LeadDirectory::class);
        $templates = app(BoqTemplateService::class);
        $workspace = app(BoqWorkspace::class);
        $catalogue = app(BoqCatalogueService::class);
        $counts = ['leads_added' => 0, 'catalogue_items_added' => 0, 'boqs_added' => 0, 'templates_added' => 0, 'forms_added' => 0];
        $leads = [];
        $people = ['Aarav Sharma', 'Meera Kapoor', 'Rohan Mehta', 'Ananya Iyer', 'Vikram Rao', 'Kavya Shah',
            'Arjun Verma', 'Nisha Joshi', 'Kabir Sethi', 'Diya Nair', 'Aditya Jain', 'Sana Khan'];
        foreach ($people as $index => $name) {
            $request = $key('lead-'.$index);
            $exists = DB::table('leads')->where('tenant_id', $tenant->id)->where('request_key', hash('sha256', $request))->exists();
            $lead = $directory->record(['name' => 'DEMO - '.$name, 'email' => 'demo.'.($index + 1).'@example.test',
                'phone' => null, 'source' => 'manual', 'interested' => $index < 6,
                'requirements' => 'Synthetic sample only. '.['3 BHK apartment interiors, modular kitchen and wardrobes.',
                    '2 BHK renovation with living room and kitchen.', 'Home office, bedroom storage and lighting.'][$index % 3]], $request, $actor->id);
            $leads[] = $lead;
            if (! $exists) {
                $counts['leads_added']++;
                if ($index % 4 !== 0) {
                    $status = $directory->statuses()->where('name', ['Contacted', 'Qualified', 'Lost'][$index % 3])->firstOrFail();
                    $directory->change($lead->public_id, ['revision' => $lead->revision, 'status' => $status->public_id, 'interested' => $index < 6], $actor->id);
                }
                $directory->note($lead->public_id, $actor->id, 'lead.conversation',
                    'DEMO: Discussed room requirements, finishes and an initial budget. Awaiting scope review.', ['channel' => 'phone'], $key('note-'.$index));
                if ($index < 6) {
                    app(LeadWork::class)->schedule($lead->public_id, ['request_key' => $key('task-'.$index),
                        'assignee' => $membership->public_id, 'kind' => $index < 3 ? 'site_visit' : 'follow_up',
                        'starts_at' => now()->addDays($index + 1)->setTime(5, 30)->format('Y-m-d H:i:s'),
                        'location' => $index < 3 ? 'DEMO apartment - sample site '.$index : null,
                        'notes' => 'Synthetic demo appointment; no customer contact required.'], $actor->id);
                }
            }
        }
        $category = BoqCategory::where('name', 'DEMO - Interior works')->first()
            ?? $catalogue->createCategory(['name' => 'DEMO - Interior works', 'description' => 'Illustrative local demo rates.']);
        $unit = BoqUnit::where('code', 'sqft')->first()
            ?? $catalogue->createUnit(['code' => 'sqft', 'name' => 'Square feet', 'measurement_type' => 'area']);
        $rates = [];
        foreach ([['Kitchen base cabinets', '1250', '250'], ['Wardrobe laminate finish', '1100', '225'],
            ['TV feature wall', '650', '150'], ['Gypsum false ceiling', '80', '45'], ['Premium wall paint', '24', '16'],
            ['Wooden flooring', '140', '40'], ['Kitchen countertop', '320', '90'], ['Study desk and storage', '900', '180']] as $index => [$name, $material, $labour]) {
            $item = BoqCatalogueItem::where('code', 'DEMO-'.str_pad((string) ($index + 1), 3, '0', STR_PAD_LEFT))->first();
            if ($item === null) {
                $item = $catalogue->createItem($actor, ['code' => 'DEMO-'.str_pad((string) ($index + 1), 3, '0', STR_PAD_LEFT),
                    'name' => 'DEMO - '.$name, 'category' => $category->public_id, 'unit' => $unit->public_id,
                    'material_rate' => $material, 'labour_rate' => $labour, 'default_waste_pct' => '5',
                    'specification' => 'Illustrative sample specification. Confirm actual materials and rates before use.']);
                $counts['catalogue_items_added']++;
            }
            $rates[] = $item->currentVersion->public_id;
        }
        // Each document is created in the enclosing transaction. Existing documents are left untouched on reruns.
        $build = function (string $name, ?object $lead) use ($actor, $templates, $workspace, $key, $rates): ?string {
            if ($templates->documents()->where('name', $name)->exists()) {
                return null;
            }
            $created = $lead === null
                ? $templates->mutateFor($actor, 'create', ['name' => $name, 'kind' => 'template', 'type' => 'project', 'request_key' => $key($name)])
                : $workspace->create($actor, $lead->public_id, ['name' => $name, 'request_key' => $key($name)]);
            $public = $created['document'];
            foreach (['Living room', 'Kitchen', 'Master bedroom'] as $roomIndex => $roomName) {
                $revision = $templates->document($public)->revision;
                $room = $templates->mutateFor($actor, 'group', ['name' => $roomName, 'type' => 'room',
                    'revision' => $revision, 'request_key' => $key($name.'-room-'.$roomIndex)], $public);
                $work = $templates->mutateFor($actor, 'group', ['name' => 'Finishes & joinery', 'type' => 'work', 'parent' => $room['group'],
                    'revision' => $room['revision'], 'request_key' => $key($name.'-work-'.$roomIndex)], $public);
                foreach ([[$roomIndex, (string) (40 + $roomIndex * 20)], [4 + $roomIndex, '120']] as $lineIndex => [$rateIndex, $quantity]) {
                    $line = $templates->mutateFor($actor, 'line', ['group' => $work['group'], 'catalogue_version' => $rates[$rateIndex],
                        'quantity' => $quantity, 'revision' => $templates->document($public)->revision,
                        'request_key' => $key($name.'-line-'.$roomIndex.'-'.$lineIndex)], $public);
                    if ($lead !== null) {
                        app(BoqCalculations::class)->save($actor, $public, $line['line'], ['revision' => $line['revision'],
                            'request_key' => $key($name.'-calc-'.$roomIndex.'-'.$lineIndex), 'method' => 'manual', 'rows' => [['Q' => $quantity]],
                            'waste_percent' => '5', 'markup_percent' => '20', 'discount_percent' => '0', 'tax_percent' => '18']);
                    }
                }
            }
            if ($lead !== null) {
                $workspace->mutate($actor, $public, 'settings', ['revision' => $templates->document($public)->revision,
                    'request_key' => $key($name.'-settings'), 'budget' => '600000', 'additional_charge' => '5000',
                    'charge_tax_percent' => '18', 'charge_label' => 'DEMO - Site coordination']);
                $snapshot = $workspace->mutate($actor, $public, 'snapshot', ['revision' => $templates->document($public)->revision,
                    'request_key' => $key($name.'-snapshot')]);
                app(BoqQuotations::class)->create($actor, $snapshot['version'], ['request_key' => $key($name.'-quote')]);
            }

            return $public;
        };
        if ($build('DEMO - Complete apartment template', null) !== null) {
            $counts['templates_added']++;
        }
        foreach (['Skyline apartment', 'Garden residence', 'Urban home renovation'] as $index => $name) {
            if ($build('DEMO - '.$name, $leads[$index]) !== null) {
                $counts['boqs_added']++;
            }
        }
        foreach (['lead' => 'DEMO - Interior enquiry', 'questionnaire' => 'DEMO - Design brief'] as $kind => $title) {
            if (! app(LeadForms::class)->owned()->where('version.title', $title)->exists()) {
                app(LeadForms::class)->publish(['title' => $title, 'kind' => $kind,
                    'fields' => app(LeadFormSchema::class)->fields(LeadFormSchema::BRIEF), 'origins' => [], 'theme' => 'orange']);
                $counts['forms_added']++;
            }
        }

        return ['tenant' => $tenant->public_id, 'added' => $counts, 'delivery' => 'Draft quotations only; no emails, payment, conversion or integrations triggered.'];
    } finally {
        $context->clear();
    }
}, 3);
echo json_encode($result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR).PHP_EOL;
