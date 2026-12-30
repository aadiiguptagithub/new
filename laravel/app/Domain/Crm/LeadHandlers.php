<?php

namespace App\Domain\Crm;

use App\Domain\Identity\Panel;
use App\Domain\Identity\Permission;
use App\Domain\Tenancy\WorkspaceRoles;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;

/**
 * Who may own a lead: the Owner, and any member whose role grants CRM & Leads access (Manager,
 * Sales, or a custom role). A BOQ person or a Site Visitor cannot open a lead, so a lead given
 * to them would be stuck.
 */
final class LeadHandlers
{
    public const REFUSAL = 'Leads can only be given to the Owner, a Manager or a Sales co-worker.';

    /** Narrows a memberships query to lead handlers. $member is the alias of the memberships table. */
    public static function constrain(Builder $memberships, string $member = 'member'): Builder
    {
        $role = $member.'_lead_role';

        return $memberships
            ->leftJoin('workspace_roles as '.$role, fn (JoinClause $join) => $join
                ->on($role.'.id', '=', $member.'.custom_role_id')->on($role.'.tenant_id', '=', $member.'.tenant_id'))
            ->where(fn (Builder $allowed) => $allowed
                ->where($member.'.role', 'owner')
                ->orWhere(fn (Builder $builtin) => $builtin->whereNull($member.'.custom_role_id')
                    ->whereIn($member.'.role', self::builtinRoles()))
                ->orWhere(fn (Builder $custom) => $custom->whereNotNull($member.'.custom_role_id')
                    ->whereJsonContains($role.'.permissions', Permission::EditLeads->value)));
    }

    /**
     * The entries of the owner list of a lead table, for whoever may choose an owner.
     *
     * @param  Collection<int, \stdClass>  $members
     * @return list<array{value: string, label: string, tone: string}>
     */
    public static function picks(Collection $members, ?string $me): array
    {
        return $members->isEmpty() ? [] : [['value' => '', 'label' => 'Unassigned', 'tone' => 'red'],
            ...$members->map(fn (object $member): array => ['value' => $member->public_id, 'label' => $member->name.($member->public_id === $me ? ' (Me)' : ''), 'tone' => 'green'])->values()->all()];
    }

    /** @return list<string> */
    private static function builtinRoles(): array
    {
        return array_values(array_filter(
            array_keys(WorkspaceRoles::BUILTIN_ROLES),
            static fn (string $role): bool => Permission::EditLeads->allowed(Panel::Workspace, $role),
        ));
    }
}
