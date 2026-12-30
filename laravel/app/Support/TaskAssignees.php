<?php

namespace App\Support;

use App\Domain\Identity\Permission;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * The teammates a person may give a follow-up or site visit to.
 *
 * Saving a task refuses anyone else (403), so the forms list only these people. Someone who cannot
 * see every lead may pick themselves or the lead's owner; admins may pick anyone.
 */
final class TaskAssignees
{
    /**
     * @param  iterable<object>  $members  rows with a public_id
     * @return Collection<int, object>
     */
    public static function options(iterable $members, string $kind, ?string $selfPublicId, ?string $ownerPublicId = null, ?string $keepPublicId = null): Collection
    {
        $members = collect($members);
        $admin = Gate::allows(Permission::ManageTeam->value) || Gate::allows(Permission::ManageCompany->value);
        if ($admin || ($kind !== 'site_visit' && Gate::allows(Permission::ViewAllLeads->value))) {
            return $members->values();
        }
        // $keepPublicId is the person a task already belongs to: leaving it unchanged is always allowed.
        $allowed = array_filter([$selfPublicId, $ownerPublicId, $keepPublicId]);

        return $members->filter(fn (object $member): bool => in_array($member->public_id, $allowed, true))->values();
    }
}
