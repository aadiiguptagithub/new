<?php

namespace App\Domain\Identity\Actions;

use App\Domain\Identity\Models\PlatformUser;
use App\Domain\Identity\Panel;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PlatformSessions
{
    public const LIMIT = 2;

    private function active(PlatformUser $user): Builder
    {
        return DB::table('platform_login_slots')->where('platform_user_id', $user->id)
            ->where('security_version', $user->security_version)
            ->where('seen_at', '>=', now()->subMinutes(Panel::Platform->idleTimeoutMinutes())->timestamp)
            ->where('signed_at', '>=', now()->subHours(8)->timestamp);
    }

    public function devices(PlatformUser $user): Collection
    {
        return $this->active($user)->orderByDesc('seen_at')->get();
    }

    public function valid(Request $request, PlatformUser $user): bool
    {
        $query = $this->active($user)->where('device', $request->session()->get('platform_device'));
        $seen = $query->value('seen_at');
        if ($seen === null) {
            return false;
        }
        $activity = (int) $request->session()->get('last_seen_at');
        if ($activity > $seen) {
            $query->where('seen_at', '<', $activity)->update(['seen_at' => $activity, 'ip' => $request->ip()]);
        }

        return true;
    }

    public function admit(Request $request, PlatformUser $user, ?string $replace = null): bool
    {
        $session = $request->session();
        abort_if($session->has('platform_device'), 409);
        $device = (string) Str::ulid();
        // Serialize concurrent logins on the account, including the first empty slot.
        $accepted = DB::transaction(function () use ($request, $user, $replace, $device, $session) {
            $locked = PlatformUser::query()->lockForUpdate()->findOrFail($user->id);
            abort_unless($locked->status === 'active' && $locked->security_version === $session->get('security_version'), 403);
            $slots = $this->active($locked)->lockForUpdate()->pluck('slot', 'device');
            if ($replace !== null) {
                if (! $slots->has($replace)) {
                    return false;
                }
                $slot = $slots[$replace];
                SecurityEvent::record($locked, 'session.replaced');
            } else {
                $slot = array_values(array_diff(range(1, self::LIMIT), $slots->all()))[0] ?? null;
                if ($slot === null) {
                    return false;
                }
            }
            DB::table('platform_login_slots')->updateOrInsert(['platform_user_id' => $locked->id, 'slot' => $slot], [
                'device' => $device, 'security_version' => $locked->security_version,
                'ip' => $request->ip(), 'browser' => $this->browser((string) $request->userAgent()),
                'signed_at' => $session->get('authenticated_at'), 'seen_at' => now()->timestamp,
            ]);

            return true;
        });
        if ($accepted) {
            $session->put('platform_device', $device);
            $session->forget('platform_waiting');
        } else {
            $session->put('platform_waiting', true);
        }

        return $accepted;
    }

    public function remove(PlatformUser $user, string $device): bool
    {
        return DB::table('platform_login_slots')->where('platform_user_id', $user->id)
            ->where('device', $device)->delete() === 1;
    }

    private function browser(string $agent): string
    {
        $browser = match (true) {
            preg_match('/Edg(e|A|iOS)?\//', $agent) === 1 => 'Edge',
            str_contains($agent, 'OPR/') => 'Opera',
            preg_match('/Firefox|FxiOS/', $agent) === 1 => 'Firefox',
            preg_match('/Chrome|CriOS/', $agent) === 1 => 'Chrome',
            str_contains($agent, 'Safari') => 'Safari',
            default => 'Browser',
        };
        $os = match (true) {
            str_contains($agent, 'Android') => 'Android',
            str_contains($agent, 'iPhone') => 'iPhone',
            str_contains($agent, 'iPad') => 'iPad',
            str_contains($agent, 'Windows') => 'Windows',
            str_contains($agent, 'Macintosh') => 'macOS',
            str_contains($agent, 'Linux') => 'Linux',
            default => 'Unknown device',
        };

        return $browser.' on '.$os;
    }
}
