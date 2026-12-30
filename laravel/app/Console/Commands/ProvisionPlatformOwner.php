<?php

namespace App\Console\Commands;

use App\Domain\Identity\Models\PlatformUser;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

class ProvisionPlatformOwner extends Command
{
    protected $signature = 'platform:owner';

    protected $description = 'Provision the first platform owner interactively without a default password';

    public function handle(): int
    {
        if (PlatformUser::query()->exists()) {
            $this->error('A platform account already exists. Use the authorized invitation workflow.');

            return self::FAILURE;
        }
        $data = ['name' => $this->ask('Owner name'), 'email' => mb_strtolower(trim((string) $this->ask('Owner email'))), 'password' => $this->secret('Password')];
        $validator = Validator::make($data, ['name' => ['required', 'string', 'max:255'], 'email' => ['required', 'email', 'max:254'], 'password' => ['required', Password::min(12)->max(128)->uncompromised()]]);
        if ($validator->fails()) {
            $this->error('Invalid account details or unsafe password. No account was created.');

            return self::FAILURE;
        }
        $account = PlatformUser::create($validator->validated());
        $account->sendEmailVerificationNotification();
        $this->info('Platform owner created. Email verification is required. Run the notifications queue worker to send the verification email.');

        return self::SUCCESS;
    }
}
