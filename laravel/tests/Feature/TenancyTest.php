<?php

use App\Domain\Identity\Panel;
use App\Domain\Identity\Permission;
use App\Domain\Tenancy\Models\Membership;
use Illuminate\Foundation\Testing\DatabaseTransactions;

uses(DatabaseTransactions::class);

test('F05 missing tenant context fails closed for scoped membership queries', function () {
    expect(fn () => Membership::query()->count())->toThrow(LogicException::class);
});

test('F05 role permissions deny unknown roles and enforce least privilege', function () {
    expect(Permission::ManageFinance->allowed(Panel::Platform, 'support'))->toBeFalse();
    expect(Permission::ManageFinance->allowed(Panel::Platform, 'finance'))->toBeTrue();
    foreach (['owner', 'manager', 'estimator', 'sales', 'viewer', 'attacker'] as $role) {
        expect(Permission::ManageFinance->allowed(Panel::Workspace, $role))->toBeFalse();
    }
    expect(Permission::EditBoq->allowed(Panel::Workspace, 'viewer'))->toBeFalse();
    expect(Permission::EditBoq->allowed(Panel::Workspace, 'estimator'))->toBeTrue();
});
