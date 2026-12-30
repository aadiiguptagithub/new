<?php

namespace App\Domain\Identity\Actions;

use App\Domain\Identity\Models\Account;
use App\Domain\Identity\Models\PlatformUser;
use App\Domain\Identity\Panel;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;

/**
 * Remembers a browser that has signed in to an account before.
 *
 * Sign-in attempts are capped per account so a password cannot be guessed from many addresses.
 * That cap alone lets anyone who knows an email keep its owner locked out. A browser carrying
 * this cookie is exempt from the account-wide cap (never from the per-address ones), so the
 * real owner can still sign in while strangers stay capped.
 */
final class KnownDevice
{
    private const DAYS = 180;

    public static function cookieName(Panel $panel): string
    {
        return 'atelier_'.$panel->value.'_device';
    }

    public function remember(Panel $panel, Account $account): void
    {
        Cookie::queue(Cookie::make(self::cookieName($panel), $this->token($panel, $account), self::DAYS * 1440, '/',
            config('session.domain'), (bool) config('session.secure'), true, false, 'lax'));
    }

    public function recognises(Request $request, Panel $panel, string $email): bool
    {
        $cookie = $request->cookie(self::cookieName($panel));
        if (! is_string($cookie) || strlen($cookie) !== 64) {
            return false;
        }
        $model = $panel === Panel::Platform ? PlatformUser::class : User::class;
        $account = $model::query()->where('normalized_email', mb_strtolower(trim($email)))->first();

        return $account instanceof Account && hash_equals($this->token($panel, $account), $cookie);
    }

    /** Changing the password or revoking sessions moves security_version, which forgets every device. */
    private function token(Panel $panel, Account $account): string
    {
        return hash_hmac('sha256', implode('|', ['known-device', $panel->value, $account->getKey(), (int) $account->security_version]), (string) config('app.key'));
    }
}
