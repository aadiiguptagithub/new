<?php

use App\Domain\Boq\BoqAccess;
use App\Domain\Boq\BoqCalculations;
use App\Domain\Boq\BoqQuotations;
use App\Domain\Boq\BoqTemplateService;
use App\Domain\Boq\BoqWorkspace;
use App\Domain\Boq\Models\BoqCatalogueItem;
use App\Domain\Boq\QuotationDelivery;
use App\Domain\Boq\QuotationTransport;
use App\Domain\Crm\ConvertLead;
use App\Domain\Crm\LeadDirectory;
use App\Domain\Crm\LeadWork;
use App\Domain\Entitlements\Actions\ManageQuota;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mime\Email;

require __DIR__.'/../laravel/vendor/autoload.php';
$app = require __DIR__.'/../laravel/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$args = getopt('', ['tenant:', 'owner:']);
if (PHP_SAPI !== 'cli' || ! app()->environment('local') || DB::connection()->getDatabaseName() !== 'atelier_local'
    || config('queue.default') !== 'database' || empty($args['tenant']) || empty($args['owner'])) {
    throw new RuntimeException('Local MySQL with an explicit tenant and owner is required.');
}
$tenant = DB::table('tenants')->where('public_id', $args['tenant'])->where('status', 'active')->firstOrFail(['id', 'public_id']);
$owner = User::query()->where('public_id', $args['owner'])->where('status', 'active')->firstOrFail();
$member = DB::table('memberships')->where('tenant_id', $tenant->id)->where('user_id', $owner->id)->where('role', 'owner')->where('status', 'active')->firstOrFail();
$key = fn (string $label): string => (string) Uuid::uuid5(Uuid::NAMESPACE_URL, 'atelier-work-demo-v1:'.$tenant->public_id.':'.$label);
$queue = 'work-demo-'.strtolower($tenant->public_id);
$app->instance(QuotationTransport::class, new class implements QuotationTransport
{
    public function ready(): bool
    {
        $socket = @stream_socket_client('tcp://127.0.0.1:11035', timeout: 2);
        if ($socket === false) {
            return false;
        }
        fclose($socket);

        return true;
    }

    public function send(array $snapshot, string $url, string $pdf, string $reference): void
    {
        $recipient = $snapshot['recipient']['email'];
        if (! preg_match('/\Awork-demo-[1-5]@example\.test\z/D', $recipient)) {
            throw new RuntimeException('Only work-demo fixtures can use this local transport.');
        }
        $smtp = new EsmtpTransport('127.0.0.1', 11035, false);
        $smtp->send((new Email)->from('atelier-demo@example.test')->to($recipient)
            ->subject('Local demo quotation '.$snapshot['number'])->text('Synthetic quotation '.$reference)
            ->attachFromPath($pdf, 'demo-quotation.pdf', 'application/pdf'));
    }
});
if (! app(QuotationTransport::class)->ready()) {
    throw new RuntimeException('The isolated demo SMTP receiver is not listening.');
}

$context = app(TenantContext::class);
$context->set($tenant->id);
$directory = app(LeadDirectory::class);
$workspace = app(BoqWorkspace::class);
$templates = app(BoqTemplateService::class);
$quotes = app(BoqQuotations::class);
$work = app(LeadWork::class);
$titles = ['Lakeview Kitchen', 'Cedar Residence', 'Palm Studio', 'Maple Apartment', 'Riverfront Home',
    'Lotus Apartment', 'Sandstone Villa', 'Terrace Office', 'Courtyard Home', 'Orchard Renovation'];
$quotationIds = [];
try {
    $counts = DB::transaction(function () use ($tenant, $owner, $member, $directory, $workspace, $templates, $quotes, $work, $key, $titles, &$quotationIds): array {
        app(BoqAccess::class)->lock();
        $catalogue = BoqCatalogueItem::whereIn('code', ['DEMO-001', 'DEMO-004', 'DEMO-005'])->with('currentVersion')->orderBy('code')->get();
        if ($catalogue->count() !== 3) {
            throw new RuntimeException('Seed the original demo catalogue before adding work fixtures.');
        }
        $created = ['leads' => 0, 'tasks' => 0, 'quotes' => 0];
        $today = now('UTC')->startOfDay();
        foreach ($titles as $offset => $title) {
            $number = $offset + 1;
            $leadKey = $key('lead-'.$number);
            $new = ! DB::table('leads')->where('tenant_id', $tenant->id)->where('request_key', hash('sha256', $leadKey))->exists();
            $lead = $directory->record(['name' => 'DEMO - '.$title, 'email' => 'work-demo-'.$number.'@example.test',
                'source' => 'manual', 'interested' => $number <= 7, 'requirements' => 'Synthetic interior enquiry for '.$title.'.'], $leadKey, $owner->id);
            if ($new) {
                $created['leads']++;
                $dayOffset = [0, 0, 0, 0, -1, -2, 1, 3, -2, -3][$offset];
                $kind = $number % 3 === 0 ? 'site_visit' : 'follow_up';
                $task = $work->schedule($lead->public_id, ['request_key' => $key('task-'.$number), 'kind' => $kind, 'assignee' => $member->public_id,
                    'starts_at' => $today->copy()->addDays($dayOffset)->setTime(5 + $offset, 30)->toDateTimeString(),
                    'location' => $kind === 'site_visit' ? 'DEMO site · '.$title : null, 'notes' => 'Review finish samples and room measurements.'], $owner->id);
                $created['tasks']++;
                if ($number >= 9) {
                    $work->finish($lead->public_id, $task->public_id, 'complete', $owner->id);
                }
            }
            if ($number > 5) {
                continue;
            }
            $existing = $quotes->query()->where('lead_id', $lead->id)->orderBy('id')->first();
            if ($existing !== null) {
                $quotationIds[$number] = $existing->public_id;

                continue;
            }
            $name = 'DEMO - '.$title.' BOQ';
            $scope = $workspace->create($owner, $lead->public_id, ['name' => $name, 'request_key' => $key('boq-'.$number)]);
            $id = $scope['document'];
            foreach ($catalogue as $index => $rate) {
                $room = $templates->mutateFor($owner, 'group', ['name' => ['Kitchen', 'Living room', 'Bedroom'][$index], 'type' => 'room',
                    'revision' => $workspace->scope($id)->revision, 'request_key' => $key("room-$number-$index")], $id);
                $quantity = (string) (30 + $number * 10 + $index * 35);
                $line = $templates->mutateFor($owner, 'line', ['group' => $room['group'], 'catalogue_version' => $rate->currentVersion->public_id,
                    'quantity' => $quantity, 'revision' => $room['revision'], 'request_key' => $key("line-$number-$index")], $id);
                app(BoqCalculations::class)->save($owner, $id, $line['line'], ['revision' => $line['revision'],
                    'request_key' => $key("measure-$number-$index"), 'method' => 'manual', 'rows' => [['Q' => $quantity]],
                    'markup_percent' => '20', 'waste_percent' => '5', 'tax_percent' => '18']);
            }
            $version = $workspace->mutate($owner, $id, 'snapshot', ['revision' => $workspace->scope($id)->revision,
                'request_key' => $key('snapshot-'.$number), 'reason' => 'First synthetic costing estimate']);
            $quotationIds[$number] = $quotes->create($owner, $version['version'], ['request_key' => $key('quote-'.$number)])['quotation'];
            $created['quotes']++;
        }

        return $created;
    });
    $delivered = 0;
    $projectsAdded = 0;
    foreach ($quotationIds as $number => $id) {
        $quote = $quotes->find($id);
        if (app(ConvertLead::class)->forLead($quote->lead_id) !== null) {
            continue;
        }
        if ((app(ManageQuota::class)->snapshot()['resources']['projects']['available'] ?? 0) === 0) {
            break;
        }
        $delivery = app(QuotationDelivery::class);
        if ($quote->status === 'draft') {
            $delivery->request($owner, $id, 'email', ['revision' => $quote->revision, 'request_key' => $key('delivery-'.$number.'-'.$quote->revision)]);
        }
        if ($quotes->find($id)->status === 'send_queued') {
            $pending = $delivery->query()->where('quotation_id', $quote->id)->where('status', 'pending')->where('mode', 'email')->latest('id')->firstOrFail();
            DB::table('jobs')->where('quotation_delivery_key', $pending->job_key)->whereNull('reserved_at')->update(['queue' => $queue]);
            Artisan::call('queue:work', ['connection' => 'database', '--queue' => $queue, '--stop-when-empty' => true, '--sleep' => 0, '--tries' => 1]);
            $context->set($tenant->id);
            app(TenantContext::class)->set($tenant->id);
            $settled = $delivery->query()->where('id', $pending->id)->firstOrFail(['status', 'failure_code']);
            if ($settled->status !== 'accepted') {
                throw new RuntimeException('Demo delivery failed: '.($settled->failure_code ?? $settled->status));
            }
            $delivered++;
        }
        $quote = $quotes->find($id);
        if ($quote->status === 'sent') {
            $quotes->transition($owner, $id, 'accept', ['revision' => $quote->revision, 'request_key' => $key('accept-'.$number)]);
        }
        $quote = $quotes->find($id);
        $leadRevision = DB::table('leads')->where('tenant_id', $tenant->id)->where('id', $quote->lead_id)->value('revision');
        app(ConvertLead::class)->convert($owner, $id, ['revision' => $quote->revision, 'lead_revision' => $leadRevision,
            'project_name' => 'DEMO - '.$titles[$number - 1], 'request_key' => $key('project-'.$number)]);
        $projectsAdded++;
    }
    $totals = [];
    foreach (['leads', 'lead_tasks', 'boq_quotations', 'clients', 'projects'] as $table) {
        $totals[$table] = DB::table($table)->where('tenant_id', $tenant->id)->count();
    }
    echo json_encode(['added' => $counts + ['loopback_deliveries' => $delivered, 'projects' => $projectsAdded], 'totals' => $totals,
        'projects_available' => app(ManageQuota::class)->snapshot()['resources']['projects']['available']], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR).PHP_EOL;
} finally {
    $context->clear();
    app(TenantContext::class)->clear();
}
