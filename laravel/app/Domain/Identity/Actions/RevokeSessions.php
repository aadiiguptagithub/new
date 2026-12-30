<?php

namespace App\Domain\Identity\Actions;

use App\Domain\Identity\Models\Account;
use App\Domain\Identity\Models\PlatformUser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class RevokeSessions
{
    public function handle(Account $account): void
    {
        $account->increment('security_version');
        if ($account instanceof PlatformUser) {
            DB::table('platform_login_slots')->where('platform_user_id', $account->id)->delete();
        }
        $account->forceFill(['remember_token' => Str::random(60)])->save();
        DB::table('sessions')->where('panel', $account->panel()->value)->where('user_id', $account->id)->delete();
        SecurityEvent::record($account, 'sessions.revoked');
    }
}
