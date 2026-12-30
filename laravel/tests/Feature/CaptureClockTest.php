<?php

// The time of an incoming enquiry.
//  Every time written for an enquiry comes from the app clock (UTC), never from the clock of the database server.
//  A database server that keeps India time would otherwise write a time 5 h 30 min ahead, and the lead page and the
//  bell would show the enquiry in the future.
// Each way an enquiry can come in is checked against three database time zones.

use App\Domain\Crm\LeadForms;
use App\Domain\Crm\LeadFormSchema;
use App\Domain\Integrations\IntegrationCredentialVault;
use App\Domain\Integrations\MetaAutoSync;
use App\Domain\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\EntitlementFixture;
use Tests\Support\FakeMeta;
use Tests\Support\PanelSession;
use Tests\TestCase;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

const CLOCK_APP = 'http://app.atelier.test';
const CLOCK_FORMS = 'http://forms.atelier.test';
const CLOCK_NOW = '2026-07-15 12:00:00';

afterEach(function () {
    DB::statement("SET time_zone = '+00:00'");
});

/** A published enquiry form of the studio; its public id. */
function clockForm(int $tenant): string
{
    app(TenantContext::class)->set($tenant);
    $form = app(LeadForms::class)->publish([
        'kind' => 'lead', 'title' => 'Kitchen enquiry', 'origins' => ['https://studio.example.com'], 'theme' => 'orange',
        'fields' => app(LeadFormSchema::class)->fields('City | text'),
    ]);
    app(TenantContext::class)->clear();

    return $form->public_id;
}

/** The studio's website connection, made on the Website screen. */
function clockWebsite(TestCase $test, int $tenant): object
{
    $test->post(CLOCK_APP.'/integrations/website/sites', ['origin' => 'https://studio.example.com', 'name' => 'Studio website'])->assertRedirect();

    return DB::table('integration_connections')->where('tenant_id', $tenant)->where('provider', 'website')->firstOrFail();
}

/**
 * One enquiry by the given way. Returns the tables that must hold a time for it.
 *
 * @return list<string>
 */
function clockEnquiry(TestCase $test, string $way, int $tenant): array
{
    $person = ['name' => 'Meera Shah', 'phone' => '+919811100001', 'email' => 'meera@example.test'];

    switch ($way) {
        case 'hosted form':
            $test->withHeaders(['Origin' => CLOCK_FORMS])->post(CLOCK_FORMS.'/widget/'.clockForm($tenant), $person + [
                'consent' => '1', 'request_key' => (string) Str::uuid(), 'answers' => ['field_1' => 'Jaipur'],
            ])->assertRedirect();

            return ['leads', 'lead_activity', 'lead_form_responses'];
        case 'popup':
            $test->withHeaders(['Origin' => 'https://studio.example.com'])->postJson(CLOCK_FORMS.'/widget/'.clockForm($tenant), $person + [
                'consent' => '1', 'request_key' => (string) Str::uuid(), '_rendered_at' => now()->timestamp - 30,
                'page_url' => 'https://studio.example.com/kitchens', 'answers' => ['field_1' => 'Jaipur'],
            ])->assertSuccessful();

            return ['leads', 'lead_activity', 'lead_form_responses'];
        case 'website script':
            $site = clockWebsite($test, $tenant);
            $test->withHeaders(['Origin' => 'https://studio.example.com'])->postJson(CLOCK_FORMS.'/lead-capture/'.$site->site_key, [
                'request_key' => 'clock-site-1', 'form_id' => 'contact-enquiry', 'page_url' => 'https://studio.example.com/contact',
                'fields' => $person + ['message' => 'Full home interior'],
            ])->assertOk()->assertJsonPath('status', 'processed');

            return ['leads', 'lead_activity', 'integration_webhook_receipts'];
        case 'website server webhook':
            $site = clockWebsite($test, $tenant);
            $secrets = app(IntegrationCredentialVault::class)->decrypt($site->credentials_encrypted);
            $test->withHeaders(['X-Atelier-Webhook-Key' => $secrets['webhook_secret']])
                ->postJson(CLOCK_FORMS.'/webhooks/lead-intake/website/'.$site->public_id, [
                    'submission_id' => 'clock-relay-1', 'form_id' => 'contact-enquiry', 'fields' => $person + ['message' => 'Relay enquiry'],
                ])->assertOk()->assertJsonPath('status', 'processed');

            return ['leads', 'lead_activity', 'integration_webhook_receipts'];
        case 'Google Ads lead form':
            $test->get(CLOCK_APP.'/integrations/google_ads')->assertOk(); // opening the screen makes the connection
            $test->post(CLOCK_APP.'/integrations/google_ads/save', [
                'customer_id' => '123-456-7890', 'form_id' => '200000000001', 'google_key' => 'clock_shared_key_777',
            ])->assertRedirect();
            $google = DB::table('integration_connections')->where('tenant_id', $tenant)->where('provider', 'google_ads')->firstOrFail();
            $test->postJson(CLOCK_FORMS.'/webhooks/lead-intake/google-ads/'.$google->public_id, [
                'lead_id' => 'CLOCK_LEAD_1', 'form_id' => '200000000001', 'campaign_id' => '234567', 'google_key' => 'clock_shared_key_777',
                'is_test' => false,
                'user_column_data' => [
                    ['column_id' => 'FULL_NAME', 'string_value' => $person['name']],
                    ['column_id' => 'PHONE_NUMBER', 'string_value' => $person['phone']],
                ],
            ])->assertOk()->assertJsonPath('status', 'processed');

            return ['leads', 'lead_activity', 'integration_webhook_receipts'];
        default: // Meta lead form: the lead is filled in now and fetched by the cron job in the same minute.
            $meta = (new FakeMeta)->form('101');
            $test->travelTo(CarbonImmutable::parse(CLOCK_NOW, 'UTC')->subMinutes(2));
            $meta->connect($tenant);
            $test->travelTo(CarbonImmutable::parse(CLOCK_NOW, 'UTC')->subMinute());
            MetaAutoSync::fromCron();
            $test->travelTo(CarbonImmutable::parse(CLOCK_NOW, 'UTC'));
            $meta->lead('101', $person['name']);
            MetaAutoSync::fromCron();

            return ['leads', 'lead_activity', 'integration_webhook_receipts'];
    }
}

/**
 * Every time the enquiry left behind, by table and column.
 *
 * @return array<string, list<string>>
 */
function clockTimes(int $tenant): array
{
    $found = [];
    foreach ([
        'leads' => ['created_at', 'updated_at', 'last_submitted_at', 'assigned_at', 'distribution_queued_at'],
        'lead_activity' => ['created_at'],
        'lead_form_responses' => ['created_at'],
        'integration_webhook_receipts' => ['received_at', 'processed_at'],
        'lead_distribution_logs' => ['created_at'],
    ] as $table => $columns) {
        foreach (DB::table($table)->where('tenant_id', $tenant)->get($columns) as $row) {
            foreach ($columns as $column) {
                if ($row->{$column} !== null) {
                    $found[$table][] = (string) $row->{$column};
                }
            }
        }
    }

    return array_map(static fn (array $times): array => array_values(array_unique($times)), $found);
}

dataset('ways in', ['hosted form', 'popup', 'website script', 'website server webhook', 'Google Ads lead form', 'Meta lead form']);
dataset('database zones', ['+00:00', '+05:30', '-08:00']);

it('writes every time of an enquiry from the app clock, whatever time zone the database server keeps', function (string $way, string $serverZone) {
    // The database default would write the server's own wall clock; the app reads every time as UTC.
    DB::statement("SET time_zone = '".$serverZone."'");
    $this->travelTo(CarbonImmutable::parse(CLOCK_NOW, 'UTC'));
    $this->withoutMiddleware(ThrottleRequests::class);
    $company = $this->integrationFixture();
    $tenant = (int) $company['tenant']->id;
    $this->withCredentials();
    $this->signIntoPanel($company['user']);

    $tables = clockEnquiry($this, $way, $tenant);

    $times = clockTimes($tenant);
    expect(array_keys($times))->toContain(...$tables);
    foreach ($times as $table => $written) {
        expect($written)->toBe([CLOCK_NOW], $table);
    }

    // 12:00 UTC is 5:30 pm in India: that is what the lead page shows.
    $lead = DB::table('leads')->where('tenant_id', $tenant)->sole();
    $page = $this->withHeaders(['Origin' => CLOCK_APP])->followingRedirects()->get(CLOCK_APP.'/leads/'.$lead->public_id.'?tab=requirements')->assertOk();
    expect(strtolower((string) $page->getContent()))->toContain('15 jul 2026, 5:30 pm');
    if (in_array('lead_form_responses', $tables, true)) {
        $page->assertSee('Kitchen enquiry · 15 Jul 2026, 5:30 pm');
    }
})->with('ways in')->with('database zones');
