<?php

namespace App\Domain\Tenancy\Actions;

use App\Domain\Tenancy\Notifications\WorkspacePinIssued;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Throwable;

/**
 * The SaaS Admin issues a workspace's PIN; the company and its co-workers receive it by email.
 */
class EmailWorkspacePin
{
    /** Queue the email. Used where the page must not wait for, or fail because of, the mail server. */
    public function queue(int $tenantId, string $email, bool $changed = false): void
    {
        Notification::route('mail', $email)->notify(new WorkspacePinIssued($tenantId, $changed));
    }

    /** Send at once and say whether the mail server took it, so the sender can pass the PIN on another way. */
    public function sendNow(int $tenantId, string $email): bool
    {
        try {
            Notification::route('mail', $email)->notifyNow(new WorkspacePinIssued($tenantId));

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Everyone who signs in with this workspace's PIN: owners and co-workers, those still invited, and
     * an owner who has not accepted the SaaS Admin's invitation yet.
     *
     * @return list<string>
     */
    public function recipients(int $tenantId, bool $ownersOnly = false): array
    {
        $members = DB::table('memberships as m')->join('users as u', 'u.id', '=', 'm.user_id')
            ->where('m.tenant_id', $tenantId)->whereIn('m.status', ['active', 'invited'])->where('u.status', 'active')
            ->when($ownersOnly, fn ($query) => $query->where('m.role', 'owner'))
            ->orderBy('m.id')->pluck('u.email');
        $invitedOwners = DB::table('account_invitations')->where('tenant_id', $tenantId)->where('panel', 'workspace')->where('role', 'owner')
            ->whereNull('accepted_at')->whereNull('revoked_at')->where('expires_at', '>', now())->pluck('email');

        return $members->merge($invitedOwners)->map(fn ($email): string => Str::lower((string) $email))->unique()->values()->all();
    }

    /**
     * The studio picks its own name and this mail can go to someone outside it, so the name must not
     * be able to carry a link or extra lines (a platform-branded phishing mail).
     */
    public static function safeStudioName(int $tenantId): string
    {
        $name = (string) DB::table('tenants')->where('id', $tenantId)->value('name');
        $name = trim((string) preg_replace('/\s+/u', ' ', (string) preg_replace('~(?:https?://|www\.)\S+|\S+/\S*|[\x00-\x1F\x7F<>]~iu', ' ', $name)));

        return $name === '' ? 'a studio' : Str::limit($name, 60, '…');
    }
}
