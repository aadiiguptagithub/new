<?php

namespace App\Domain\Tenancy\Actions;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

class WorkspaceDeviceToken
{
    public const COOKIE_NAME = 'atelier_ws_device';

    public const COOKIE_MINUTES = 525600; // 1 year

    public const MAX_ATTEMPTS = 5;

    public const CHALLENGE_TTL_SECONDS = 600;

    public const PIN_LENGTH = 4;

    /** A 4-digit PIN has only 10,000 values, so wrong guesses are counted per member across sign-ins. */
    public const MAX_DAILY_MISSES = 10;

    public const LOCK_SECONDS = 86400;

    /** How many PINs to try for one no other company has. Past this nearly all 10,000 are in use. */
    private const UNIQUE_PIN_TRIES = 500;

    /** The workspace token is a 4-digit PIN. */
    public function generatePlainToken(): string
    {
        return str_pad((string) random_int(0, (10 ** self::PIN_LENGTH) - 1), self::PIN_LENGTH, '0', STR_PAD_LEFT);
    }

    public function isPin(string $token): bool
    {
        return preg_match('/^\d{'.self::PIN_LENGTH.'}$/', $token) === 1;
    }

    /** True when this member has used up the day's wrong PIN guesses. */
    public function locked(User $user): bool
    {
        return RateLimiter::tooManyAttempts($this->missKey($user), self::MAX_DAILY_MISSES);
    }

    public function recordMiss(User $user): void
    {
        RateLimiter::hit($this->missKey($user), self::LOCK_SECONDS);
    }

    public function clearMisses(User $user): void
    {
        RateLimiter::clear($this->missKey($user));
    }

    private function missKey(User $user): string
    {
        return 'atelier:'.config('app.env').':workspace:pin-miss:'.$user->id;
    }

    public function normalizeToken(string $token): string
    {
        return strtoupper(preg_replace('/\s+/', '', trim($token)) ?? '');
    }

    public function hashToken(string $plain): string
    {
        return hash_hmac('sha256', $this->normalizeToken($plain), (string) config('app.key'));
    }

    /**
     * @return array{token: string, hint: string, rotated_at: ?string}
     */
    public function ensureTenantToken(int $tenantId): array
    {
        $row = DB::table('tenants')
            ->where('id', $tenantId)
            ->first(['workspace_token_encrypted', 'workspace_token_hint', 'workspace_token_rotated_at', 'workspace_token_hash']);

        if ($row !== null && is_string($row->workspace_token_encrypted) && $row->workspace_token_encrypted !== '' && is_string($row->workspace_token_hash) && $row->workspace_token_hash !== '') {
            try {
                $plain = Crypt::decryptString($row->workspace_token_encrypted);
                // A token in the old long format is replaced by a PIN; admitted devices stay admitted.
                if ($this->isPin($plain)) {
                    return [
                        'token' => $plain,
                        'hint' => (string) ($row->workspace_token_hint ?? ''),
                        'rotated_at' => $row->workspace_token_rotated_at ? (string) $row->workspace_token_rotated_at : null,
                    ];
                }
            } catch (Throwable) {
                // Re-generate cleanly if encrypted payload cannot be read.
            }
        }

        return $this->rotateTenantToken($tenantId);
    }

    /**
     * @return array{token: string, hint: string, rotated_at: string}
     */
    public function rotateTenantToken(int $tenantId, bool $signOutMembers = false): array
    {
        $now = now();
        $previousHash = DB::table('tenants')->where('id', $tenantId)->value('workspace_token_hash');
        // A member of two workspaces must never hold the same PIN for both, and a new PIN is never the old one.
        $taken = DB::table('memberships as mine')
            ->join('memberships as theirs', 'theirs.user_id', '=', 'mine.user_id')
            ->join('tenants as t', 't.id', '=', 'theirs.tenant_id')
            ->where('mine.tenant_id', $tenantId)->where('t.id', '!=', $tenantId)
            ->whereNotNull('t.workspace_token_hash')
            ->pluck('t.workspace_token_hash')->all();
        $taken[] = (string) $previousHash;
        $tries = 0;
        do {
            $plain = $this->generatePlainToken();
            $newHash = $this->hashToken($plain);
            // Every company has its own PIN.
            $usedElsewhere = ++$tries <= self::UNIQUE_PIN_TRIES
                && DB::table('tenants')->where('workspace_token_hash', $newHash)->exists();
        } while ($usedElsewhere || in_array($newHash, $taken, true));
        // The whole PIN is only four digits, so no part of it is kept as a readable hint.
        $hint = '';

        DB::table('tenants')
            ->where('id', $tenantId)
            ->update([
                'workspace_token_hash' => $newHash,
                'workspace_token_encrypted' => Crypt::encryptString($plain),
                'workspace_token_hint' => $hint,
                'workspace_token_rotated_at' => $now,
                'updated_at' => $now,
            ]);
        if ($signOutMembers) {
            // Used when the old token may have leaked: every co-worker must enter the new one.
            DB::table('workspace_device_grants')->where('tenant_id', $tenantId)->delete();
        } else {
            $this->carryGrantsForward($tenantId, is_string($previousHash) ? $previousHash : '', $newHash);
        }

        return [
            'token' => $plain,
            'hint' => $hint,
            'rotated_at' => $now->toDateTimeString(),
        ];
    }

    public function isDeviceRecognized(Request $request, User $user): bool
    {
        $storedHash = $user->active_device_token_hash;
        if (! is_string($storedHash) || $storedHash === '') {
            return false;
        }

        $cookie = $request->cookie(self::COOKIE_NAME);
        if (! is_string($cookie) || $cookie === '') {
            return false;
        }

        return hash_equals($storedHash, hash('sha256', $cookie));
    }

    public function requiresTokenChallenge(Request $request, User $user): bool
    {
        return ! $this->isDeviceRecognized($request, $user);
    }

    /**
     * Why no PIN can admit this person: null when an active workspace of theirs would accept one, otherwise
     * 'company_suspended' or 'access_suspended'. An invitation that is still open is not a refusal.
     */
    public function refusedBeforePin(User $user): ?string
    {
        $rows = DB::table('memberships as m')
            ->join('tenants as t', 't.id', '=', 'm.tenant_id')
            ->where('m.user_id', $user->id)
            ->whereIn('m.status', ['active', 'invited', 'suspended'])
            ->whereIn('t.status', ['active', 'suspended'])
            ->get(['m.status as member', 't.status as company']);
        if ($rows->contains(fn (object $row): bool => $row->company === 'active' && $row->member !== 'suspended')) {
            return null;
        }
        if ($rows->contains(fn (object $row): bool => $row->company === 'suspended' && $row->member === 'active')) {
            return 'company_suspended';
        }

        return $rows->contains(fn (object $row): bool => $row->member === 'suspended') ? 'access_suspended' : null;
    }

    public function verifyForUser(User $user, string $submittedToken): ?object
    {
        $normalized = $this->normalizeToken($submittedToken);
        if ($normalized === '') {
            return null;
        }

        $submittedHash = $this->hashToken($normalized);

        $memberships = DB::table('memberships as m')
            ->join('tenants as t', 't.id', '=', 'm.tenant_id')
            ->where('m.user_id', $user->id)
            ->where('m.status', 'active')
            ->where('t.status', 'active')
            ->get(['t.id as tenant_id', 't.name as tenant_name', 't.workspace_token_hash']);

        foreach ($memberships as $membership) {
            if (! is_string($membership->workspace_token_hash) || $membership->workspace_token_hash === '') {
                $this->ensureTenantToken((int) $membership->tenant_id);
                $freshHash = (string) DB::table('tenants')->where('id', $membership->tenant_id)->value('workspace_token_hash');
                $membership->workspace_token_hash = $freshHash;
            }
            if ($membership->workspace_token_hash !== '' && hash_equals((string) $membership->workspace_token_hash, $submittedHash)) {
                return $membership;
            }
        }

        return null;
    }

    public function verifyForTenant(int $tenantId, string $submittedToken): bool
    {
        $normalized = $this->normalizeToken($submittedToken);
        if ($normalized === '') {
            return false;
        }
        $this->ensureTenantToken($tenantId);
        $hash = (string) DB::table('tenants')->where('id', $tenantId)->value('workspace_token_hash');

        return $hash !== '' && hash_equals($hash, $this->hashToken($normalized));
    }

    /** Remember that the member's current device has proven this workspace's token. */
    public function grant(User $user, int $tenantId): void
    {
        $this->ensureTenantToken($tenantId);
        $deviceHash = DB::table('users')->where('id', $user->id)->value('active_device_token_hash');
        $tokenHash = DB::table('tenants')->where('id', $tenantId)->value('workspace_token_hash');
        if (! is_string($deviceHash) || $deviceHash === '' || ! is_string($tokenHash) || $tokenHash === '') {
            return;
        }
        DB::table('workspace_device_grants')->updateOrInsert(
            ['user_id' => $user->id, 'tenant_id' => $tenantId],
            ['device_hash' => $deviceHash, 'token_hash' => $tokenHash, 'created_at' => now()],
        );
    }

    /**
     * Whether the member's current device may enter this workspace. A session that predates
     * device binding, and a workspace that has no token yet, have nothing to prove.
     */
    public function hasGrant(User $user, int $tenantId): bool
    {
        $deviceHash = $user->active_device_token_hash;
        if (! is_string($deviceHash) || $deviceHash === '') {
            return true;
        }
        $row = DB::table('tenants as t')
            ->leftJoin('workspace_device_grants as g', fn ($join) => $join->on('g.tenant_id', '=', 't.id')
                ->where('g.user_id', $user->id)->where('g.device_hash', $deviceHash))
            ->where('t.id', $tenantId)
            ->first(['t.workspace_token_hash', 'g.token_hash']);
        if ($row === null) {
            return false;
        }
        if (! is_string($row->workspace_token_hash) || $row->workspace_token_hash === '') {
            return true;
        }

        return is_string($row->token_hash) && hash_equals($row->workspace_token_hash, $row->token_hash);
    }

    /**
     * Devices already admitted stay admitted when a token is issued or rotated; only devices
     * that have never proven this workspace's token are asked for it.
     */
    private function carryGrantsForward(int $tenantId, string $previousHash, string $newHash): void
    {
        if ($previousHash !== '') {
            DB::table('workspace_device_grants')->where('tenant_id', $tenantId)->where('token_hash', $previousHash)
                ->update(['token_hash' => $newHash]);

            return;
        }
        $members = DB::table('memberships as m')->join('users as u', 'u.id', '=', 'm.user_id')
            ->where('m.tenant_id', $tenantId)->where('m.status', 'active')->whereNotNull('u.active_device_token_hash')
            ->get(['u.id', 'u.active_device_token_hash']);
        foreach ($members as $member) {
            DB::table('workspace_device_grants')->updateOrInsert(
                ['user_id' => $member->id, 'tenant_id' => $tenantId],
                ['device_hash' => $member->active_device_token_hash, 'token_hash' => $newHash, 'created_at' => now()],
            );
        }
    }

    /**
     * Attaches the current device via HttpOnly cookie and increments security_version
     * so any previously signed-in device (e.g. Laptop A) is immediately logged out.
     */
    public function bindDeviceAndKickOthers(User $user): User
    {
        $deviceToken = bin2hex(random_bytes(32));
        $deviceHash = hash('sha256', $deviceToken);
        $now = now();

        // Whatever the previous device had proven does not carry over to this one.
        DB::table('workspace_device_grants')->where('user_id', $user->id)->delete();
        DB::table('users')
            ->where('id', $user->id)
            ->update([
                'active_device_token_hash' => $deviceHash,
                'active_device_bound_at' => $now,
                'security_version' => DB::raw('security_version + 1'),
                'updated_at' => $now,
            ]);

        Cookie::queue(Cookie::make(
            self::COOKIE_NAME,
            $deviceToken,
            self::COOKIE_MINUTES,
            '/',
            null,
            app()->isProduction() && (bool) config('session.secure', false),
            true,
            false,
            'lax',
        ));

        return $user->fresh() ?? $user;
    }
}
