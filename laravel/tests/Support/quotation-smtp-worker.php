<?php

use App\Domain\Platform\Actions\PlatformSettings;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\URL;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! app()->environment('testing') || ! str_ends_with(DB::connection()->getDatabaseName(), '_test')) {
    throw new RuntimeException('Isolated existing test MySQL is required.');
}
$filename = getenv('BOQ_CALCULATION_FIXTURE') ?: '';
if (! preg_match('/\Ad4d-browser-client-reference-[a-z0-9]+\.json\z/', $filename)) {
    throw new RuntimeException('Exact synthetic fixture required.');
}
$fixture = json_decode(file_get_contents(base_path('../.tools/'.$filename)), true, flags: JSON_THROW_ON_ERROR);
DB::table('tenants')->where('id', $fixture['tenant_id'])->where('slug', $fixture['slug'])->firstOrFail();
$delivery = DB::table('boq_quotation_deliveries')->where('tenant_id', $fixture['tenant_id'])->where('public_id', $argv[1] ?? '')->firstOrFail();
if (app(PlatformSettings::class)->read('smtp')['smtp_enabled'] ?? false) {
    throw new RuntimeException('Refusing to use configured remote SMTP in this loopback test.');
}
config(['mail.platform_fallback' => 'smtp', 'mail.mailers.smtp.host' => '127.0.0.1', 'mail.mailers.smtp.port' => 11025,
    'mail.mailers.smtp.url' => null, 'mail.mailers.smtp.username' => null, 'mail.mailers.smtp.password' => null,
    'mail.mailers.smtp.scheme' => 'smtp', 'mail.mailers.smtp.timeout' => 8, 'mail.from.address' => 'quotes@example.test']);
Mail::purge('smtp');
URL::forceRootUrl('http://app.atelier.test:18087');
$queue = 'quotation-fixture-'.$delivery->public_id;
DB::table('jobs')->where('queue', 'documents')->where('payload', 'like', '%'.$delivery->public_id.'%')->update(['queue' => $queue]);
$job = Queue::connection('database')->pop($queue);
if ($job === null) {
    throw new RuntimeException('The committed quotation database job is missing.');
}
try {
    $job->fire();
} finally {
    $job->delete();
}
$status = DB::table('boq_quotation_deliveries')->where('id', $delivery->id)->value('status');
if ($status !== 'accepted' && $status !== 'ready') {
    throw new RuntimeException('The loopback delivery did not finish: '.$status);
}
echo 'Real private PDF / loopback SMTP worker passed';
