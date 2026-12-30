<?php

namespace App\Console\Commands;

use App\Domain\Entitlements\Actions\ManageQuota;
use App\Domain\Entitlements\EntitlementDenied;
use App\Domain\Entitlements\QuotaResource;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('entitlements:probe {tenant} {resource} {reference} {amount=1}')]
#[Description('Test-schema-only independent process quota probe')]
class EntitlementProbe extends Command
{
    public function handle(TenantContext $context, ManageQuota $quota): int
    {
        if (! app()->environment('testing') || ! str_ends_with((string) config('database.connections.mysql.database'), '_test')) {
            $this->error('An isolated test schema is required.');

            return self::FAILURE;
        }
        $context->set((int) $this->argument('tenant'));
        try {
            $result = $quota->reserve(QuotaResource::from($this->argument('resource')), $this->argument('reference'), (int) $this->argument('amount'));
            $this->line(json_encode($result, JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        } catch (EntitlementDenied) {
            $this->line('ENTITLEMENT_DENIED');

            return 2;
        } finally {
            $context->clear();
        }
    }
}
