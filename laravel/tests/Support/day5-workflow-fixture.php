<?php

use App\Domain\Identity\Models\PlatformUser;
use App\Domain\Platform\Actions\PlatformSettings;
use App\Domain\Support\SupportNotifications;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
if (! app()->environment('testing') || ! str_ends_with(DB::connection()->getDatabaseName(), '_test')) {
    throw new RuntimeException('Existing isolated MySQL required.');
}
$filename = getenv('BOQ_CALCULATION_FIXTURE') ?: '';
if (! preg_match('/\Ad4d-browser-client-reference-[a-z0-9]+\.json\z/', $filename)) {
    throw new RuntimeException('Exact private fixture required.');
}
$path = base_path('../.tools/'.$filename);
$fixture = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
DB::table('tenants')->where('id', $fixture['tenant_id'])->where('slug', $fixture['slug'])->where('slug', 'like', 'd4d-browser-%')->firstOrFail();
$mode = $argv[1] ?? '';
if ($mode === 'platform') {
    $actor = PlatformUser::findOrFail($fixture['subscription_actor']);
    $password = bin2hex(random_bytes(24));
    $actor->forceFill(['email' => 'day5-'.bin2hex(random_bytes(8)).'@example.test', 'email_verified_at' => now(), 'password' => Hash::make($password), 'status' => 'active', 'role' => 'owner'])->save();
    $fixture['platform_email'] = $actor->email;
    $fixture['platform_password'] = $password;
    file_put_contents($path, json_encode($fixture, JSON_THROW_ON_ERROR));
    echo 'Synthetic platform fixture ready';
    exit;
}
if (! in_array($mode, ['scan', 'notify'], true)) {
    throw new RuntimeException('Unexpected fixture mode.');
}
$table = $mode === 'scan' ? 'client_documents' : 'support_notification_outbox';
$query = DB::table($table)->where('tenant_id', $fixture['tenant_id']);
if ($mode === 'notify') {
    $query->where('panel', 'platform')->where('actor_id', $fixture['subscription_actor']);
}
$row = $query->latest('id')->firstOrFail();
if ($mode === 'notify') {
    if (app(PlatformSettings::class)->read('smtp')['smtp_enabled'] ?? false) {
        throw new RuntimeException('Remote SMTP is forbidden in loopback verification.');
    }
    config(['mail.platform_fallback' => 'smtp', 'mail.mailers.smtp.host' => '127.0.0.1', 'mail.mailers.smtp.port' => 11027,
        'mail.mailers.smtp.url' => null, 'mail.mailers.smtp.username' => null, 'mail.mailers.smtp.password' => null,
        'mail.mailers.smtp.scheme' => 'smtp', 'mail.mailers.smtp.timeout' => 8, 'mail.from.address' => 'support@example.test']);
    Mail::purge('smtp');
    app(TenantContext::class)->set($fixture['tenant_id']);
    app(SupportNotifications::class)->recover();
    app(TenantContext::class)->clear();
}
$queue = 'day5-native-'.$row->public_id;
DB::table('jobs')->where('queue', $mode === 'scan' ? 'documents' : 'notifications')->where('payload', 'like', '%'.$row->public_id.'%')->update(['queue' => $queue]);
$job = Queue::connection('database')->pop($queue);
if ($job === null) {
    throw new RuntimeException('Committed serialized database job missing.');
}
try {
    $job->fire();
} finally {
    $job->delete();
}
$state = DB::table($table)->where('id', $row->id)->value('state');
if ($state !== ($mode === 'scan' ? 'clean' : 'sent')) {
    throw new RuntimeException('Native worker did not complete: '.$state);
}
$cleared = false;
try {
    app(TenantContext::class)->id();
} catch (LogicException) {
    $cleared = true;
    // Jobs must clear the context in the same worker process.
}
if (! $cleared) {
    throw new RuntimeException('Tenant context leaked.');
}
echo 'Native '.$mode.' worker passed';
