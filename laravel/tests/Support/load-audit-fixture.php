<?php

use App\Domain\Tenancy\Jobs\RefreshMembershipCache;
use App\Domain\Tenancy\Models\Tenant;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$file = getenv('ATELIER_LOAD_FIXTURE') ?: '';
if (! app()->environment('testing') || ! str_ends_with(DB::connection()->getDatabaseName(), '_test') || ! preg_match('/\Ad7a-load-[a-z0-9]+\.json\z/', $file)) {
    throw new RuntimeException('Unique isolated load fixture required.');
}
$path = base_path('../.tools/'.$file);
$mode = $argv[1] ?? '';
if ($mode === 'setup') {
    if (is_file($path)) {
        throw new RuntimeException('Existing fixture must be cleaned first.');
    }
    $fixture = DB::transaction(function () use ($file): array {
        $fixture = ['scope' => $file, 'queue' => 'load-audit-'.Str::lower((string) Str::ulid()), 'tenants' => [], 'actors' => []];
        $password = password_hash(bin2hex(random_bytes(32)), PASSWORD_BCRYPT, ['cost' => 4]);
        for ($company = 0; $company < 10; $company++) {
            $tenant = Tenant::create(['name' => 'Synthetic load studio '.$company, 'slug' => substr($file, 0, -5).'-'.$company]);
            $fixture['tenants'][] = ['id' => $tenant->id, 'slug' => $tenant->slug, 'public' => $tenant->public_id];
            $statuses = [];
            foreach (['New', 'Contacted', 'Qualified', 'Lost'] as $i => $label) {
                $statuses[] = DB::table('lead_statuses')->insertGetId(['tenant_id' => $tenant->id, 'public_id' => (string) Str::ulid(), 'code' => ['new', 'contacted', 'qualified', 'lost'][$i], 'name' => $label, 'stage' => ['new', 'active', 'qualified', 'closed'][$i], 'position' => ($i + 1) * 10]);
            }
            $leads = [];
            $publics = [];
            for ($i = 0; $i < 500; $i++) {
                $publics[] = $public = (string) Str::ulid();
                $leads[] = ['tenant_id' => $tenant->id, 'public_id' => $public, 'name' => sprintf('Synthetic enquiry %02d %04d', $company, $i), 'email' => 'load-'.$company.'-'.$i.'@example.test', 'source' => 'manual', 'status_id' => $statuses[$i % 4], 'request_key' => hash('sha256', $file.':'.$company.':'.$i), 'request_fingerprint' => hash('sha256', 'fixture:'.$i), 'created_at' => now()->subDays($i % 90), 'updated_at' => now()];
            }
            foreach (array_chunk($leads, 100) as $chunk) {
                DB::table('leads')->insert($chunk);
            }
            for ($i = 0; $i < 20; $i++) {
                $user = User::factory()->create(['name' => 'Synthetic load actor', 'email' => substr($file, 0, -5).'-'.$company.'-'.$i.'@example.test', 'password' => $password, 'email_verified_at' => now()]);
                $user->refresh();
                Auth::guard('web')->setUser($user);
                $membership = DB::table('memberships')->insertGetId(['public_id' => (string) Str::ulid(), 'tenant_id' => $tenant->id, 'user_id' => $user->id, 'role' => 'owner', 'status' => 'active']);
                $request = Request::create('http://app.atelier.test:18087/api/v1/context');
                $request->setUserResolver(fn () => $user);
                $request->attributes->set('membership', (object) ['membership_id' => $membership, 'tenant_id' => $tenant->id]);
                app()->instance('request', $request);
                config(['session.cookie' => 'atelier_workspace_session', 'session.encrypt' => true, 'session.domain' => null]);
                app('session')->forgetDrivers();
                $session = app('session')->driver();
                $session->setId(Str::random(40));
                $session->start();
                $session->put([Auth::guard('web')->getName() => $user->id, 'panel' => 'workspace', 'security_version' => $user->security_version, 'tenant_id' => $tenant->id,
                    'authenticated_at' => now()->timestamp, 'last_seen_at' => now()->timestamp, 'password_confirmed_at' => now()->timestamp]);
                $session->save();
                $encrypter = app('encrypter');
                $cookie = $encrypter->encrypt(CookieValuePrefix::create('atelier_workspace_session', $encrypter->getKey()).$session->getId(), false);
                $fixture['actors'][] = ['id' => $user->id, 'tenant' => $tenant->id, 'tenantPublic' => $tenant->public_id, 'session' => $session->getId(), 'cookie' => $cookie, 'csrf' => $session->token(), 'lead' => $publics[$i], 'foreign' => null];
                if ($i === 0) {
                    RefreshMembershipCache::dispatch($tenant->id, $user->id)->onQueue($fixture['queue']);
                }
            }
        }
        foreach ($fixture['actors'] as $i => &$actor) {
            $actor['foreign'] = $fixture['actors'][($i + 20) % 200]['lead'];
        }

        return $fixture;
    });
    file_put_contents($path, json_encode($fixture, JSON_THROW_ON_ERROR));
    echo json_encode(['tenants' => 10, 'actors' => 200, 'leads' => 5000], JSON_THROW_ON_ERROR);
    exit;
}
$fixture = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
foreach ($fixture['tenants'] as $tenant) {
    DB::table('tenants')->where('id', $tenant['id'])->where('slug', $tenant['slug'])->firstOrFail();
    if (! str_starts_with($tenant['slug'], substr($file, 0, -5).'-')) {
        throw new RuntimeException('Unexpected load fixture tenant.');
    }
}
$tenants = array_column($fixture['tenants'], 'id');
$users = array_column($fixture['actors'], 'id');
if ($mode === 'stats' || $mode === 'verify') {
    $status = [];
    foreach (DB::select("SHOW GLOBAL STATUS WHERE Variable_name IN ('Threads_connected','Threads_running','Slow_queries','Questions','Innodb_row_lock_waits','Innodb_row_lock_time','Innodb_row_lock_current_waits')") as $row) {
        $status[$row->Variable_name] = (int) $row->Value;
    }
    $jobs = DB::table('jobs')->where('queue', $fixture['queue']);
    $activity = DB::table('lead_activity')->whereIn('tenant_id', $tenants);
    $foreign = DB::table('lead_activity as activity')->leftJoin('memberships as member', function ($join): void {
        $join->on('member.tenant_id', '=', 'activity.tenant_id')->on('member.user_id', '=', 'activity.user_id');
    })->whereIn('activity.tenant_id', $tenants)->whereNull('member.id')->count();
    echo json_encode(['db' => $status, 'queue' => ['pending' => (clone $jobs)->count(), 'oldestSeconds' => ($oldest = (clone $jobs)->min('created_at')) === null ? 0 : time() - $oldest], 'synthetic' => ['leads' => DB::table('leads')->whereIn('tenant_id', $tenants)->count(), 'notes' => (clone $activity)->count(), 'distinctKeys' => (clone $activity)->distinct()->count('request_key'), 'foreignUserNotes' => $foreign + (clone $activity)->whereNotIn('user_id', $users)->count()]], JSON_THROW_ON_ERROR);
    exit;
}
if ($mode !== 'cleanup') {
    throw new RuntimeException('Unsupported fixture operation.');
}
DB::transaction(function () use ($fixture, $tenants, $users): void {
    DB::table('jobs')->where('queue', $fixture['queue'])->delete();
    DB::table('sessions')->where('panel', 'workspace')->whereIn('user_id', $users)->delete();
    foreach ($fixture['actors'] as $actor) {
        app('cache')->forget('atelier:testing:tenant:'.$actor['tenant'].':membership-summary:'.$actor['id']);
    }
    foreach (['lead_activity', 'leads', 'lead_statuses', 'memberships'] as $table) {
        DB::table($table)->whereIn('tenant_id', $tenants)->delete();
    }
    DB::table('tenants')->whereIn('id', $tenants)->delete();
    DB::table('users')->whereIn('id', $users)->delete();
});
unlink($path);
echo 'Exact synthetic load fixture cleaned';
