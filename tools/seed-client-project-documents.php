<?php

use App\Domain\Crm\ClientDocuments;
use App\Domain\Crm\ClientProjects;
use App\Domain\Crm\Jobs\ScanClientDocument;
use App\Domain\Platform\Actions\CompanyDocumentScanner;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../laravel/vendor/autoload.php';
$app = require __DIR__.'/../laravel/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$options = getopt('', ['tenant:', 'owner:']);
if (PHP_SAPI !== 'cli' || ! app()->environment('local') || DB::connection()->getDatabaseName() !== 'atelier_local'
    || config('queue.default') !== 'database' || empty($options['tenant']) || empty($options['owner'])) {
    throw new RuntimeException('Local MySQL and explicit tenant and owner public IDs are required.');
}
if (! app(CompanyDocumentScanner::class)->configured()) {
    throw new RuntimeException('The existing private scanner and fresh signed definitions are required.');
}

$tenant = DB::table('tenants')->where('public_id', $options['tenant'])->where('status', 'active')->firstOrFail(['id', 'public_id']);
$owner = User::where('public_id', $options['owner'])->where('status', 'active')->firstOrFail();
DB::table('memberships')->where('tenant_id', $tenant->id)->where('user_id', $owner->id)
    ->where('role', 'owner')->where('status', 'active')->firstOrFail(['id']);
$fixtureDetails = [
    'work-demo-1@example.test' => ['DEMO - Lakeview Kitchen', 'Mumbai', 'Modular Kitchen', 'Apartment', 'Cabinet layout, quartz worktop and task lighting.'],
    'work-demo-2@example.test' => ['DEMO - Cedar Residence', 'Pune', 'Full Home Interior', 'Villa', 'Living room finishes, wardrobes and layered lighting.'],
    'work-demo-3@example.test' => ['DEMO - Palm Studio', 'Bengaluru', 'Office Interior', 'Commercial Studio', 'Reception joinery, shared workstations and wall finishes.'],
];
$records = DB::table('projects as p')->join('leads as l', fn ($join) => $join->on('l.tenant_id', '=', 'p.tenant_id')->on('l.id', '=', 'p.lead_id'))
    ->join('clients as c', fn ($join) => $join->on('c.tenant_id', '=', 'p.tenant_id')->on('c.id', '=', 'p.client_id'))
    ->join('boq_quotations as q', fn ($join) => $join->on('q.tenant_id', '=', 'p.tenant_id')->on('q.id', '=', 'p.quotation_id'))
    ->where('p.tenant_id', $tenant->id)->whereIn('l.email', array_keys($fixtureDetails))->where('p.status', 'confirmed')
    ->where('q.status', 'accepted')->where('q.is_final', true)->orderBy('l.email')->get([
        'p.id as project_id', 'p.public_id as project_public', 'p.name as project_name', 'p.address as project_address',
        'p.city as project_city', 'p.project_type', 'p.property_type', 'p.revision as project_revision', 'q.number as quote_number',
        'c.id as client_id', 'c.public_id as client_public', 'c.name as client_name', 'c.email as client_email',
        'c.phone', 'c.address as client_address', 'c.city as client_city', 'c.revision as client_revision', 'l.email as fixture_email',
    ]);
if ($records->count() !== count($fixtureDetails) || $records->contains(fn ($record) => $record->project_name !== $fixtureDetails[$record->fixture_email][0]
    || $record->client_name !== $fixtureDetails[$record->fixture_email][0])) {
    throw new RuntimeException('The expected converted synthetic projects were not found.');
}

$lock = Cache::store('database')->lock('local-demo-client-docs:'.$tenant->public_id, 1800);
if (! $lock->get()) {
    throw new RuntimeException('This demo document run is already active.');
}
$tenantContext = app(TenantContext::class);
$tenantContext->set($tenant->id);
$directory = app(ClientProjects::class);
$documents = app(ClientDocuments::class);
$queue = 'local-client-demo-'.strtolower($tenant->public_id);
$counts = ['clients_updated' => 0, 'projects_updated' => 0, 'documents_uploaded' => 0];
$documentIds = [];
try {
    foreach ($records as $index => $record) {
        [$project, $city, $type, $property, $scope] = $fixtureDetails[$record->fixture_email];
        $number = $index + 1;
        $address = 'Suite '.(100 + $number).', Demo Sample Residency, Fictional Studio Lane';
        $site = 'Plot '.(20 + $number).', Sample Layout, Demo Project Site';
        $phone = '+1202555010'.$number;
        $clientData = array_filter(['email' => $record->client_email ? null : $record->fixture_email, 'phone' => $record->phone ? null : $phone,
            'address' => $record->client_address ? null : $address, 'city' => $record->client_city ? null : $city]);
        $projectData = array_filter(['address' => $record->project_address ? null : $site, 'city' => $record->project_city ? null : $city,
            'project_type' => $record->project_type ? null : $type, 'property_type' => $record->property_type ? null : $property]);
        if ($clientData !== []) {
            $directory->update($owner, 'clients', $record->client_public, $clientData + ['revision' => $record->client_revision]);
            $counts['clients_updated']++;
        }
        if ($projectData !== []) {
            $directory->update($owner, 'projects', $record->project_public, $projectData + ['revision' => $record->project_revision]);
            $counts['projects_updated']++;
        }

        $files = [
            ['Contact brief', 'other', false, 'pdf', ['Synthetic client contact card.', 'Email: '.$record->fixture_email, 'Phone: '.$phone, 'Mailing address: '.$address.', '.$city]],
            ['Project requirements', 'requirements', true, 'pdf', ['Project type: '.$type, 'Property type: '.$property, 'Site: '.$site.', '.$city, 'Scope: '.$scope, 'Next action: confirm samples at the site review.']],
            ['Layout drawing', 'drawings', true, 'pdf', ['Illustrative zoning plan. Not for construction.', 'Scope: '.$scope, 'Confirm all measurements before procurement.']],
            ['Quotation approval summary', 'approval', true, 'pdf', ['Accepted synthetic quotation: '.$record->quote_number, 'This sample reflects the recorded demo workflow.', 'No client signature or legal approval is represented.']],
            ['Site image placeholder', 'site-photos', true, 'png', []],
        ];
        foreach ($files as [$title, $category, $forProject, $extension, $lines]) {
            $label = $project.' - '.$title;
            $existing = $documents->query()->where('client_id', $record->client_id)->where('label', $label)
                ->when($forProject, fn ($query) => $query->where('project_id', $record->project_id), fn ($query) => $query->whereNull('project_id'))->first();
            if ($existing === null) {
                $temp = tempnam(sys_get_temp_dir(), 'atelier-doc-');
                if ($temp === false) {
                    throw new RuntimeException('Could not create a temporary synthetic file.');
                }
                try {
                    file_put_contents($temp, $extension === 'pdf' ? demoPdf($project, $title, $lines) : demoSiteImage($number));
                    $upload = new UploadedFile($temp, 'demo.'.$extension, null, UPLOAD_ERR_OK, true);
                    $public = $documents->upload($owner, ['client' => $record->client_public, 'project' => $forProject ? $record->project_public : null,
                        'label' => $label, 'category' => $category, 'remarks' => 'Synthetic sample for the local Tester workspace.'], $upload);
                    $counts['documents_uploaded']++;
                } finally {
                    unlink($temp);
                }
            } else {
                $public = $existing->public_id;
                if ($existing->state === 'quarantine') {
                    $documents->queueScan($public);
                }
            }
            $documentIds[] = $public;
            $jobKey = (new ScanClientDocument($tenant->id, $public))->durableKey();
            DB::table('jobs')->where('client_document_scan_key', $jobKey)->whereNull('reserved_at')->update(['queue' => $queue]);
        }
    }
    Artisan::call('queue:work', ['connection' => 'database', '--queue' => $queue, '--stop-when-empty' => true, '--sleep' => 0]);
    $stats = DB::table('client_documents')->where('tenant_id', $tenant->id)->whereIn('public_id', $documentIds)
        ->groupBy('state')->selectRaw('state, COUNT(*) AS total')->pluck('total', 'state');
    echo json_encode($counts + ['documents_by_state' => $stats, 'linked_clients' => $records->count(), 'linked_projects' => $records->count()], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR).PHP_EOL;
    if ((int) ($stats['clean'] ?? 0) !== count($documentIds)) {
        throw new RuntimeException('Some demo files are unavailable. Review the recorded scan states.');
    }
} finally {
    $tenantContext->clear();
    app(TenantContext::class)->clear();
    $lock->release();
}

function demoPdf(string $project, string $title, array $lines): string
{
    $escape = fn (string $line): string => strtr($line, ['\\' => '\\\\', '(' => '\\(', ')' => '\\)']);
    $stream = "0.08 0.18 0.26 rg 46 709 520 50 re f\n1 1 1 rg BT /F1 19 Tf 60 729 Td (ATELIER BOQ - DEMO SAMPLE) Tj ET\n";
    $stream .= '0.08 0.18 0.26 rg BT /F1 18 Tf 60 677 Td ('.$escape($title).") Tj\n/F1 12 Tf 0 -27 Td (".$escape($project).") Tj\n";
    foreach ($lines as $line) {
        $stream .= '0 -23 Td ('.$escape($line).") Tj\n";
    }
    $stream .= "0 -45 Td (Illustrative data for local software verification only.) Tj ET\n";
    if ($title === 'Layout drawing') {
        $stream .= "0.25 0.52 0.56 RG 2 w 62 240 340 180 re S 200 240 m 200 420 l S 200 330 m 402 330 l S\n";
        $stream .= "BT /F1 12 Tf 91 325 Td (Work area) Tj 130 45 Td (Storage) Tj 0 -90 Td (Entry) Tj ET\n";
    }
    $objects = ['<< /Type /Catalog /Pages 2 0 R >>', '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
        '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>',
        '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>', '<< /Length '.strlen($stream).">>\nstream\n".$stream.'endstream'];
    $pdf = "%PDF-1.4\n";
    $offsets = "0000000000 65535 f \n";
    foreach ($objects as $index => $object) {
        $offsets .= sprintf("%010d 00000 n \n", strlen($pdf));
        $pdf .= ($index + 1)." 0 obj\n".$object."\nendobj\n";
    }
    $xref = strlen($pdf);

    return $pdf."xref\n0 6\n".$offsets."trailer\n<< /Size 6 /Root 1 0 R >>\nstartxref\n".$xref."\n%%EOF\n";
}

function demoSiteImage(int $variant): string
{
    $width = 480;
    $height = 300;
    $rows = '';
    foreach (range(0, $height - 1) as $y) {
        $rows .= "\0";
        foreach (range(0, $width - 1) as $x) {
            $color = match (true) {
                $y < 34 => [28, 63, 75],
                $y > 200 => [184, 156, 126],
                $x > 60 && $x < 210 && $y > 57 && $y < 178 => [145, 193, 213],
                $x > 270 && $x < 410 && $y > 136 && $y < 242 => [82 + 10 * $variant, 116, 108],
                $x % 60 < 2 => [216, 215, 202],
                default => [237, 231, 214],
            };
            $rows .= pack('C3', ...$color);
        }
    }
    $chunk = fn (string $type, string $data) => pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));

    return "\x89PNG\r\n\x1a\n".$chunk('IHDR', pack('N2C5', $width, $height, 8, 2, 0, 0, 0))
        .$chunk('tEXt', "Title\0Synthetic site illustration - DEMO ONLY").$chunk('IDAT', gzcompress($rows)).$chunk('IEND', '');
}
