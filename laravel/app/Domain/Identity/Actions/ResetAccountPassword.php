<?php

namespace App\Domain\Identity\Actions;

use App\Domain\Identity\Models\Account;
use App\Domain\Identity\Panel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;

class ResetAccountPassword
{
    public function __construct(private RevokeSessions $revoke) {}

    public function handle(Panel $panel, array $data): string
    {
        $broker = $panel->broker();

        return DB::transaction(function () use ($data, $broker) {
            DB::table(config('auth.passwords.'.$broker.'.table'))->where('email', $data['email'])->lockForUpdate()->first();

            return Password::broker($broker)->reset($data, function (Account $account, string $password) {
                $account->forceFill(['password' => Hash::make($password)])->save();
                $this->revoke->handle($account);
            });
        }, 3);
    }
}
