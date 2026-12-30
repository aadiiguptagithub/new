<?php

require __DIR__.'/../laravel/vendor/autoload.php';
$app = require __DIR__.'/../laravel/bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Domain\Tenancy\TenantContext;
use App\Domain\Tenancy\WorkspaceRoles;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

try {
    $connection = DB::connection()->getConfig();
    if (! in_array($connection['host'], ['127.0.0.1', 'localhost'], true) || (int) $connection['port'] !== 3307) {
        throw new RuntimeException('Demo provisioning requires the local project MySQL connection.');
    }
    $tenant = DB::table('tenants')->where('public_id', '01M8TZT12WQ4DAD1SQPQXFKN9X')->where('status', 'active')->firstOrFail();
    $membership = DB::table('memberships')->where('tenant_id', $tenant->id)->where('role', 'owner')->where('status', 'active')
        ->whereIn('user_id', DB::table('users')->where('status', 'active')->select('id'))->orderBy('id')->firstOrFail();
    $owner = User::findOrFail($membership->user_id);
    $request = Request::create('http://app.atelier.test');
    $request->setUserResolver(fn () => $owner);
    $app->instance('request', $request);
    auth()->guard('web')->setUser($owner);
    app(TenantContext::class)->set((int) $tenant->id);
    $accounts = DB::transaction(function () use ($tenant): array {
        $accounts = [];
        foreach ([['Site Visitor Lead Demo', 'sitevisitor-lead-demo', 'site_visitor_lead'], ['Site Visitor Demo', 'sitevisitor-demo', 'site_visitor']] as [$name, $base, $role]) {
            for ($suffix = 0; $suffix < 100; $suffix++) {
                $email = $base.($suffix ? '-'.$suffix : '').'@atelier.test';
                $existing = User::where('normalized_email', $email)->first();
                if ($existing !== null) {
                    $member = DB::table('memberships')->where('tenant_id', $tenant->id)->where('user_id', $existing->id)->where('role', $role)->where('status', 'active')->whereNotNull('onboarding_password_encrypted')->first();
                    if ($member !== null) {
                        $accounts[] = ['name' => $existing->name, 'email' => $email, 'role' => $role, 'membership_public_id' => $member->public_id];
                        continue 2;
                    }
                    continue;
                }
                $result = app(WorkspaceRoles::class)->addMember([
                    'name' => $name, 'email' => $email, 'role_choice' => $role,
                    'initial_password' => Str::password(24),
                ]);
                $accounts[] = ['name' => $name, 'email' => $email, 'role' => $role, 'membership_public_id' => $result['membership_public_id']];
                continue 2;
            }
            throw new RuntimeException('Could not allocate a unique local demo email.');
        }

        return $accounts;
    });
    echo json_encode(['workspace' => $tenant->name, 'accounts' => $accounts, 'passwords' => 'Stored encrypted in Team & Roles'], JSON_PRETTY_PRINT).PHP_EOL;
} catch (Throwable $error) {
    $safe = $error instanceof \App\Domain\Entitlements\EntitlementDenied || $error instanceof \App\Domain\Entitlements\PlanConflict || $error instanceof RuntimeException && ! $error instanceof \Illuminate\Database\QueryException;
    fwrite(STDERR, json_encode(['error' => class_basename($error), 'reason' => $safe ? $error->getMessage() : 'Provisioning failed. No credentials were logged.']).PHP_EOL);
    exit(1);
}
