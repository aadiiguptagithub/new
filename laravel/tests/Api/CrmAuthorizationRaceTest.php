<?php

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

test('D6-C manual lead requests and replays recheck current actor access after the tenant lock', function (string $change, bool $replay) {
    $studio = $this->entitlementFixture();
    $this->withCredentials();
    $this->signIntoPanel($studio['user']);
    $data = ['name' => 'Role change fixture', 'phone' => '+910000000045', 'source' => 'manual', 'request_key' => (string) Str::uuid()];
    if ($replay) {
        $this->postJson('http://app.atelier.test/api/v1/leads', $data)->assertCreated();
    }
    $changed = false;
    DB::listen(function (QueryExecuted $query) use ($studio, $change, &$changed): void {
        if (! $changed && str_contains($query->sql, '`tenants`') && str_contains($query->sql, 'for update')) {
            $changed = true;
            $membership = DB::table('memberships')->where('tenant_id', $studio['tenant']->id)->where('user_id', $studio['user']->id);
            match ($change) {
                'demote' => $membership->update(['role' => 'viewer']),
                'remove' => $membership->update(['status' => 'revoked']),
                'inactive' => DB::table('users')->where('id', $studio['user']->id)->update(['status' => 'suspended']),
            };
        }
    });
    $this->postJson('http://app.atelier.test/api/v1/leads', $data)->assertStatus($change === 'demote' ? 403 : 404);
    expect($changed)->toBeTrue();
    expect(DB::table('leads')->where('tenant_id', $studio['tenant']->id)->count())->toBe($replay ? 1 : 0);
})->with(['demote', 'remove', 'inactive'])->with([false, true]);
