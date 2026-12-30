<?php

namespace App\Console\Commands;

use App\Domain\Identity\Models\PlatformUser;
use App\Domain\Tenancy\Models\Tenant;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ProvisionFoundationFixtures extends Command
{
    protected $signature = 'foundation:fixtures';

    protected $description = 'Create isolated local/test accounts with random passwords saved to an ignored private file';

    public function handle(): int
    {
        if (! app()->environment(['local', 'testing'])) {
            $this->error('Fixtures are restricted to local/testing.');

            return self::FAILURE;
        }
        $path = base_path('../.tools/day01-credentials-'.app()->environment().'.json');
        if (file_exists($path)) {
            $this->info('Fixture credentials already exist in the private tools directory.');

            return self::SUCCESS;
        }
        $credentials = DB::transaction(function () {
            $records = [];
            $password = bin2hex(random_bytes(20));
            $owner = PlatformUser::create(['name' => 'Local Platform Owner', 'email' => 'platform.fixture@example.test', 'password' => $password]);
            $owner->markEmailAsVerified();
            $records['platform'] = ['email' => $owner->email, 'password' => $password];
            foreach (['a', 'b'] as $suffix) {
                $tenant = Tenant::create(['name' => 'Fixture Studio '.strtoupper($suffix), 'slug' => 'fixture-studio-'.$suffix]);
                $password = bin2hex(random_bytes(20));
                $user = User::create(['name' => 'Fixture Owner '.strtoupper($suffix), 'email' => 'owner-'.$suffix.'.fixture@example.test', 'password' => $password]);
                $user->markEmailAsVerified();
                DB::table('memberships')->insert(['public_id' => (string) Str::ulid(), 'tenant_id' => $tenant->id, 'user_id' => $user->id, 'role' => 'owner', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
                $records['tenant_'.$suffix] = ['email' => $user->email, 'password' => $password, 'tenant' => $tenant->public_id];
            }

            return $records;
        });
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0700, true);
        }
        file_put_contents($path, json_encode($credentials, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        $this->info('Three local/test accounts provisioned. Random credentials are in the ignored .tools directory.');

        return self::SUCCESS;
    }
}
