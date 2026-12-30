<?php

require __DIR__.'/../laravel/vendor/autoload.php';
$app = require __DIR__.'/../laravel/bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Domain\Tenancy\Actions\WorkspaceDeviceToken;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

try {
    $connection = DB::connection()->getConfig();
    if (! in_array($connection['host'], ['127.0.0.1', 'localhost'], true) || (int) $connection['port'] !== 3307) {
        throw new RuntimeException('Local database required.');
    }
    $tenant = DB::table('tenants')->where('public_id', '01M8TZT12WQ4DAD1SQPQXFKN9X')->firstOrFail();
    $payload = ['pin' => app(WorkspaceDeviceToken::class)->ensureTenantToken((int) $tenant->id)['token']];
    foreach (['head' => 'sitevisitor-lead-demo@atelier.test', 'visitor' => 'sitevisitor-demo@atelier.test'] as $key => $email) {
        $member = DB::table('memberships as m')->join('users as u', 'u.id', '=', 'm.user_id')
            ->where('m.tenant_id', $tenant->id)->where('m.status', 'active')->where('u.email', $email)
            ->firstOrFail(['m.public_id', 'm.onboarding_password_encrypted', 'u.email']);
        $payload[$key] = ['email' => $member->email, 'password' => Crypt::decryptString($member->onboarding_password_encrypted), 'member' => $member->public_id];
    }
    $command = ['node', __DIR__.'/live-site-visit-browser.cjs'];
    if (in_array('--show-controls', $argv, true)) {
        $command[] = '--show-controls';
    }
    if (in_array('--verify-controls', $argv, true)) {
        $command[] = '--verify-controls';
    }
    if (in_array('--audit-smoke', $argv, true)) {
        $command[] = '--audit-smoke';
    }
    $process = proc_open($command, [['pipe', 'r'], STDOUT, STDERR], $pipes, __DIR__.'/..');
    if (! is_resource($process)) {
        throw new RuntimeException('Browser process unavailable.');
    }
    fwrite($pipes[0], json_encode($payload, JSON_THROW_ON_ERROR));
    fclose($pipes[0]);
    unset($payload);
    exit(proc_close($process));
} catch (Throwable) {
    fwrite(STDERR, "Local browser test could not initialize. No credentials were logged.\n");
    exit(1);
}
