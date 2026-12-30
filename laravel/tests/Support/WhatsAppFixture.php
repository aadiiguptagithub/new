<?php

namespace Tests\Support;

use App\Domain\WhatsApp\BridgeClient;
use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/** A company with WhatsApp in its plan, a connected number, and signed calls as Meta sends them. */
trait WhatsAppFixture
{
    protected string $wa = 'http://app.atelier.test/api/v1/whatsapp';

    /** @return array<string, mixed> */
    protected function whatsAppCompany(): array
    {
        config(['whatsapp.enabled' => true]);
        $company = $this->entitlementFixture();
        DB::table('plan_versions')->where('id', $company['plan']->latest_version_id)->update(['whatsapp_business_api' => true, 'storage_limit_bytes' => 50 * 1024 * 1024]);
        $company['membership'] = DB::table('memberships')->where('user_id', $company['user']->id)->first();

        return $company;
    }

    protected function whatsAppMember(int $tenantId, string $role): User
    {
        $user = User::factory()->create(['password' => 'acceptance-test-passphrase']);
        DB::table('memberships')->insert(['public_id' => (string) Str::ulid(), 'tenant_id' => $tenantId, 'user_id' => $user->id, 'role' => $role, 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);

        return $user;
    }

    /** @param  array<string, mixed>  $fields */
    protected function whatsAppChannel(array $company, array $fields = []): object
    {
        $id = DB::table('whatsapp_channels')->insertGetId($fields + [
            'public_id' => (string) Str::ulid(), 'tenant_id' => $company['tenant']->id, 'name' => 'Studio main', 'status' => 'connected', 'is_default' => true,
            'phone' => '+91 90000 00001', 'phone_number_id' => (string) random_int(10 ** 14, 10 ** 15), 'waba_id' => (string) random_int(10 ** 14, 10 ** 15), 'app_id' => '700000000001',
            'credentials_encrypted' => Crypt::encryptString(json_encode(['access_token' => 'EAAG-fixture-token-000000', 'app_secret' => 'fixtureappsecret0001', 'verify_token' => 'wa_fixture_verify'])),
            'webhook_verified_at' => now(), 'checked_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('whatsapp_channel_members')->insert(['tenant_id' => $company['tenant']->id, 'channel_id' => $id, 'membership_id' => $company['membership']->id]);

        return DB::table('whatsapp_channels')->where('id', $id)->first();
    }

    /** @param  array<string, mixed>  $fields */
    protected function whatsAppTemplate(object $channel, array $fields = []): object
    {
        $id = DB::table('whatsapp_templates')->insertGetId($fields + [
            'public_id' => (string) Str::ulid(), 'tenant_id' => $channel->tenant_id, 'channel_id' => $channel->id, 'waba_id' => $channel->waba_id, 'meta_id' => (string) random_int(10 ** 14, 10 ** 15),
            'name' => 'site_visit_'.Str::lower(Str::random(6)), 'language' => 'en', 'category' => 'utility', 'status' => 'approved', 'body' => 'Hello {{1}}, your visit is on {{2}} as planned.',
            'buttons' => '[]', 'samples' => '{"1":"Asha","2":"Friday"}', 'created_at' => now(), 'updated_at' => now(),
        ]);

        return DB::table('whatsapp_templates')->where('id', $id)->first();
    }

    /** @param  array<string, mixed>  $value */
    protected function metaCalls(object $channel, array $value, string $field = 'messages', ?string $secret = 'fixtureappsecret0001'): TestResponse
    {
        $body = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => $channel->waba_id, 'changes' => [['field' => $field,
            'value' => $value + ['messaging_product' => 'whatsapp', 'metadata' => ['phone_number_id' => $channel->phone_number_id]]]]]]]);
        $response = $this->call('POST', 'http://forms.atelier.test/webhooks/whatsapp/'.$channel->public_id, server: [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $body, (string) $secret),
        ], content: $body);
        $this->resumeWorkspaceRequests();

        return $response;
    }

    /** @param  array<string, mixed>  $message */
    protected function customerWrites(object $channel, array $message = [], string $phone = '919812345678', string $name = 'Asha Verma'): TestResponse
    {
        return $this->metaCalls($channel, [
            'contacts' => [['wa_id' => $phone, 'profile' => ['name' => $name]]],
            'messages' => [$message + ['id' => 'wamid.'.Str::random(24), 'from' => $phone, 'timestamp' => (string) now()->timestamp, 'type' => 'text', 'text' => ['body' => 'Hello, do you do full homes?']]],
        ]);
    }

    protected function bridgeConfigured(): void
    {
        config(['whatsapp.bridge_url' => 'http://127.0.0.1:18095', 'whatsapp.bridge_secret' => str_repeat('fixture-bridge-', 3)]);
    }

    /** @param  array<string, mixed>  $fields */
    protected function linkedChannel(array $company, array $fields = []): object
    {
        $session = (string) Str::ulid();
        DB::table('plan_versions')->where('id', $company['plan']->latest_version_id)->update(['personal_whatsapp' => true]);
        $this->bridgeConfigured();

        return $this->whatsAppChannel($company, $fields + ['type' => 'qr', 'name' => 'Sales phone', 'phone' => '+91 90000 00009', 'phone_number_id' => $session, 'waba_id' => $session,
            'app_id' => 'link', 'credentials_encrypted' => null, 'webhook_verified_at' => null, 'is_default' => false]);
    }

    /**
     * A call as the bridge makes it.
     *
     * @param  array<string, mixed>  $value
     */
    protected function bridgeCalls(object $channel, string $field, array $value, int $age = 0, ?string $signature = null, ?string $event = null): TestResponse
    {
        $path = '/webhooks/whatsapp-link/'.$channel->phone_number_id;
        $body = json_encode(['object' => 'whatsapp_link', 'event' => $event ?? (string) Str::uuid(), 'entry' => [['id' => $channel->phone_number_id, 'changes' => [['field' => $field,
            'value' => ['metadata' => ['phone_number_id' => $channel->phone_number_id]] + $value]]]]]);
        $time = (string) (now()->timestamp - $age);
        $response = $this->call('POST', 'http://forms.atelier.test'.$path, server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_BRIDGE_TIME' => $time, 'HTTP_X_BRIDGE_SIGNATURE' => $signature ?? BridgeClient::signature($time, 'POST', $path, $body)], content: $body);
        $this->resumeWorkspaceRequests();

        return $response;
    }

    /** @param  array<string, mixed>  $message */
    protected function customerWritesToPhone(object $channel, array $message = [], string $phone = '919812345678'): TestResponse
    {
        return $this->bridgeCalls($channel, 'messages', ['contacts' => [['wa_id' => $phone, 'profile' => ['name' => 'Asha Verma']]],
            'messages' => [$message + ['id' => $channel->phone_number_id.'.t.'.Str::random(20), 'from' => $phone, 'timestamp' => (string) now()->timestamp, 'type' => 'text', 'text' => ['body' => 'Is the site open today?']]]]);
    }

    protected function chatOf(object $channel): object
    {
        return DB::table('whatsapp_conversations')->where('channel_id', $channel->id)->orderByDesc('id')->first();
    }
}
