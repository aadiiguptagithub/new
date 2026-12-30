<?php

namespace App\Domain\Identity\Actions;

use App\Domain\Identity\Models\Account;
use App\Domain\Identity\Panel;
use Illuminate\Support\Facades\DB;

class SecurityEvent
{
    /**
     * $panel names the sign-in page when there is no account to take it from, for example a
     * failed sign-in with an email nobody owns.
     */
    public static function record(?Account $account, string $action, ?Panel $panel = null): void
    {
        // A console command has no visitor: its events carry no address.
        $request = app()->runningInConsole() && ! app()->runningUnitTests() ? null : request();
        $agent = $request?->userAgent();

        DB::table('security_events')->insert([
            'actor_type' => $account?->panel()->value ?? $panel?->value, 'actor_id' => $account?->id, 'action' => $action,
            'ip' => $request?->ip(), 'user_agent' => is_string($agent) && $agent !== '' ? mb_substr($agent, 0, 255) : null,
            'created_at' => now(),
        ]);
    }
}
