<?php

namespace App\Domain\Identity\Actions;

use App\Domain\Identity\Models\Account;
use App\Domain\Identity\Models\PlatformUser;
use App\Domain\Identity\Panel;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class AuthenticateAccount
{
    private static ?string $dummyHash = null;

    public function handle(Panel $panel, string $email, string $password): Account
    {
        $model = $panel === Panel::Platform ? PlatformUser::class : User::class;
        $account = $model::query()->where('normalized_email', $email)->first();
        $valid = Hash::check($password, $account->password ?? (self::$dummyHash ??= Hash::make('Unassigned dummy identity hash')));
        if (! $valid || ! $account || $account->status !== 'active') {
            // Name the account that was aimed at when there is one, so its owner can be warned.
            SecurityEvent::record($account, 'login.failed', $panel);
            throw ValidationException::withMessages(['email' => 'These credentials could not be verified.']);
        }
        if (Hash::needsRehash($account->password)) {
            $account->forceFill(['password' => Hash::make($password)])->save();
        }
        SecurityEvent::record($account, 'login.password.accepted');

        return $account;
    }
}
