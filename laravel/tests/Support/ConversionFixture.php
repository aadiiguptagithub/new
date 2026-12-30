<?php

namespace Tests\Support;

use App\Domain\Boq\BoqQuotations;
use App\Domain\Boq\BoqWorkspace;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ConversionFixture
{
    public static function make(array $fixture): array
    {
        $state = BoqWorkspaceFixture::make($fixture);
        app(TenantContext::class)->set($fixture['tenant']->id);
        try {
            $version = app(BoqWorkspace::class)->mutate($fixture['user'], $state['scope']['document'], 'snapshot', ['revision' => 4, 'request_key' => (string) Str::uuid()]);
            $quote = app(BoqQuotations::class)->create($fixture['user'], $version['version'], ['request_key' => (string) Str::uuid()]);
            // D4-G verifies real SMTP handoff; conversion tests start at its persisted sent state.
            DB::table('boq_quotations')->where('public_id', $quote['quotation'])->update(['status' => 'sent', 'sent_at' => now(), 'revision' => 2]);
            app(BoqQuotations::class)->transition($fixture['user'], $quote['quotation'], 'accept', ['revision' => 2, 'request_key' => (string) Str::uuid()]);

            return $state + ['quote' => $quote['quotation'], 'version' => $version['version'], 'input' => ['revision' => 3, 'lead_revision' => (int) $state['lead']->revision, 'project_name' => 'Confirmed interior project', 'request_key' => (string) Str::uuid()]];
        } finally {
            app(TenantContext::class)->clear();
        }
    }
}
