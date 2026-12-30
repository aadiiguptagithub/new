<?php

use App\Domain\Crm\ClientDocuments;
use App\Domain\Crm\LeadDirectory;
use App\Domain\Entitlements\PlanConflict;
use App\Domain\Identity\Panel;
use App\Domain\Support\SupportTickets;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$filename = $argv[1] ?? '';
$mode = $argv[2] ?? '';
if (! app()->environment('testing') || ! str_ends_with(DB::connection()->getDatabaseName(), '_test')
    || ! preg_match('/\Ad6b-race-[a-z0-9]+\.json\z/', $filename)
    || ! in_array($mode, ['lead', 'ticket', 'reply', 'scan'], true)) {
    throw new RuntimeException('Isolated audit fixture required.');
}
$path = base_path('../.tools/'.$filename);
$fixture = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
DB::table('tenants')->where('id', $fixture['tenant'])->where('slug', $fixture['slug'])->firstOrFail();
if (! str_starts_with($fixture['slug'], 'd6b-race-')) {
    throw new RuntimeException('Unexpected audit tenant.');
}
$deadline = microtime(true) + 60;
while (! is_file($path.'.ready')) {
    if (microtime(true) > $deadline) {
        throw new RuntimeException('Audit barrier timed out.');
    }
    usleep(10000);
}
app(TenantContext::class)->set($fixture['tenant']);
try {
    $result = match ($mode) {
        'lead' => app(LeadDirectory::class)->record(['name' => 'Parallel audit enquiry', 'phone' => '+910000000031', 'source' => 'manual'], $fixture['key'], $fixture['user'])->public_id,
        'ticket' => app(SupportTickets::class)->create($fixture['user'], $fixture['key'], 'Parallel audit ticket', 'Synthetic audit message'),
        'reply' => app(SupportTickets::class)->reply(Panel::Workspace, $fixture['ticket'], $fixture['user'], $fixture['reply_key'], 'Synthetic parallel reply'),
        'scan' => app(ClientDocuments::class)->queueScan($fixture['document']),
    };
    echo json_encode(['result' => $result], JSON_THROW_ON_ERROR);
} catch (PlanConflict) {
    echo json_encode(['conflict' => true], JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    // Report only the error category, never SQL, request payloads or credentials.
    echo json_encode(['error' => $error::class, 'code' => (string) $error->getCode()], JSON_THROW_ON_ERROR);
} finally {
    app(TenantContext::class)->clear();
}
