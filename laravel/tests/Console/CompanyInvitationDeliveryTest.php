<?php

use App\Domain\Identity\Models\PlatformUser;
use App\Domain\Tenancy\Actions\ManageCompanies;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

test('S01 encrypted database queue delivers the actual owner setup URL via local SMTP', function () {
    expect(DB::connection()->getDatabaseName())->toEndWith('_test');
    $actor = PlatformUser::factory()->create(['role' => 'owner']);
    $email = 'invite-'.Str::lower(Str::random(18)).'@example.test';
    $key = (string) Str::uuid();
    $slug = 'smtp-'.Str::lower(Str::random(18));
    try {
        app(ManageCompanies::class)->create($actor, ['request_key' => $key, 'name' => 'Isolated mail fixture', 'slug' => $slug, 'contact_name' => 'Fixture owner', 'contact_email' => $email]);
        $invitation = DB::table('account_invitations')->where('email', $email)->firstOrFail();
        $queued = DB::table('jobs')->where('queue', 'notifications')->latest('id')->firstOrFail();
        expect(str_contains($queued->payload, $email))->toBeFalse();
        $queue = 'invitation-fixture-'.Str::ulid();
        DB::table('jobs')->where('id', $queued->id)->update(['queue' => $queue]);
        $worker = new Process([PHP_BINARY, 'artisan', 'queue:work', 'database', '--queue='.$queue, '--stop-when-empty', '--sleep=0', '--tries=1', '--no-interaction'], base_path(), ['APP_ENV' => 'testing', 'APP_URL' => 'http://app.atelier.test:8000', 'MAIL_MAILER' => 'smtp', 'MAIL_HOST' => '127.0.0.1', 'MAIL_PORT' => '1025']);
        $worker->setTimeout(45)->mustRun();
        $messages = Http::timeout(5)->get('http://127.0.0.1:8025/api/v1/search', ['query' => 'to:'.$email])->throw()->json('messages');
        $matches = collect($messages)->where('Subject', 'Your Atelier BOQ invitation')->values();
        expect($matches)->toHaveCount(1);
        $message = Http::timeout(5)->get('http://127.0.0.1:8025/api/v1/message/'.$matches[0]['ID'])->throw()->json();
        $pattern = '~http://app\.atelier\.test:8000/invitations/'.preg_quote($invitation->public_id, '~').'#([a-f0-9]{64})~';
        expect(preg_match($pattern, ($message['HTML'] ?? '').($message['Text'] ?? ''), $token))->toBe(1);
        expect(hash_equals($invitation->token_hash, hash('sha256', $token[1])))->toBeTrue();
    } finally {
        $tenant = DB::table('tenants')->where('slug', $slug)->value('id');
        if ($tenant !== null) {
            DB::table('platform_audit_events')->where('tenant_id', $tenant)->delete();
            DB::table('account_invitations')->where('tenant_id', $tenant)->delete();
            DB::table('tenants')->where('id', $tenant)->delete();
        }
        DB::table('idempotency_keys')->where('scope', 'atelier:testing:platform:actor:'.$actor->id)->delete();
        $actor->delete();
    }
});
