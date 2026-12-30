<?php

use App\Domain\Identity\Models\PlatformUser;
use App\Domain\Platform\Actions\EmailTemplates;
use App\Domain\Platform\Actions\PlatformSettings;
use App\Domain\Platform\Actions\RecordPlatformAudit;
use App\Domain\Platform\Actions\SaasEmails;
use App\Support\DisplayTime;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

const PHASE_D_ADMIN = 'http://admin.atelier.test';

function phaseDRevision(string $section): int
{
    return (int) (DB::table('platform_settings')->where('section', $section)->value('revision') ?? 0);
}

/** @return array<string, array<string, mixed>> */
function phaseDCustomTemplates(): array
{
    return array_filter(
        EmailTemplates::library(app(PlatformSettings::class)->read('email-templates')),
        fn (string $key): bool => str_starts_with($key, 'template-'),
        ARRAY_FILTER_USE_KEY,
    );
}

test('a custom email template can lose its trigger, cannot use fields its trigger lacks, and can be deleted', function () {
    $this->withCredentials();
    $fixture = $this->entitlementFixture(false);
    $this->signIntoPanel($fixture['actor']);
    $url = PHASE_D_ADMIN.'/settings/email-templates';
    $before = array_keys(phaseDCustomTemplates());
    $save = fn (array $fields) => $this->patchJson($url, $fields + ['request_key' => (string) Str::uuid(), 'revision' => phaseDRevision('email-templates')]);

    // The invoice event knows the invoice number, not a renewal date.
    $save(['create_template' => 1, 'template_name' => 'Invoice follow-up', 'template_trigger' => 'subscription-invoice',
        'template_subject' => 'Invoice {{invoice_no}}', 'template_body' => 'Renews on {{renewal_date}}.'])
        ->assertUnprocessable()->assertJsonValidationErrors('template_body');
    $save(['create_template' => 1, 'template_name' => 'Invoice follow-up', 'template_trigger' => 'subscription-invoice',
        'template_subject' => 'Invoice {{invoice_no}}', 'template_body' => 'Thank you, {{company}}.'])->assertRedirect();
    $key = collect(array_keys(phaseDCustomTemplates()))->diff($before)->first();
    expect($key)->not->toBeNull()->and(phaseDCustomTemplates()[$key]['trigger'])->toBe('subscription-invoice');

    // "None" really removes the trigger instead of silently keeping the old one.
    $save(['template_key' => $key, 'template_name' => 'Invoice follow-up', 'template_trigger' => '',
        'template_subject' => 'Invoice {{invoice_no}}', 'template_body' => 'Thank you, {{company}}.'])->assertRedirect();
    expect(phaseDCustomTemplates()[$key]['trigger'])->toBeNull();
    $this->get($url.'?edit='.$key)->assertOk()->assertSee('Delete template');

    $save(['template_key' => 'subscription-invoice', 'delete_template' => 1])->assertUnprocessable()->assertJsonValidationErrors('template_key');
    $save(['template_key' => $key, 'delete_template' => 1])->assertRedirect();
    expect(phaseDCustomTemplates())->not->toHaveKey($key);
    $this->get($url.'?edit=subscription-invoice')->assertOk()->assertDontSee('Delete template');
});

test('preview sample values are never emailed to a real customer', function () {
    config(['mail.default' => 'array']);
    $fixture = $this->entitlementFixture();
    $settings = app(PlatformSettings::class);
    // A template saved before the placeholder rule existed: it asks for a date the invoice event does not have.
    $settings->update('email-templates', phaseDRevision('email-templates'), [
        'create_template' => true, 'template_key' => 'template-phase-d-legacy', 'template_name' => 'Legacy invoice note',
        'template_trigger' => 'subscription-invoice', 'template_subject' => 'Invoice {{invoice_no}}', 'template_body' => 'Renews on {{renewal_date}}.',
    ], $fixture['actor']->id, app(RecordPlatformAudit::class));
    DB::table('saas_email_outbox')->where('state', 'pending')->update(['state' => 'skipped']);

    $emails = app(SaasEmails::class);
    $emails->enqueue((int) $fixture['tenant']->id, 'subscription-invoice', 'phase-d-invoice', ['invoice_no' => 'ABQ-MN-PHASED']);
    $emails->deliver($settings);

    $rows = DB::table('saas_email_outbox')->where('tenant_id', $fixture['tenant']->id)->where('event_key', 'phase-d-invoice')->get()->keyBy('template');
    expect($rows['subscription-invoice']->state)->toBe('sent')
        ->and($rows['template-phase-d-legacy']->state)->toBe('skipped')
        ->and($rows['template-phase-d-legacy']->last_error)->toContain('placeholder');
    $sent = collect(app('mailer')->getSymfonyTransport()->messages())->map(fn ($message) => $message->toString())->implode("\n");
    expect($sent)->toContain('ABQ-MN-PHASED')->not->toContain('INV-SAMPLE')->not->toContain('15 December 2026')->not->toContain('Example Studio');
});

test('support staff can search companies for a new ticket but not the finance list', function () {
    $this->withCredentials();
    $fixture = $this->entitlementFixture();
    $support = PlatformUser::factory()->create(['role' => 'support', 'password' => 'acceptance-test-passphrase']);
    $this->signIntoPanel($support);

    $this->getJson(PHASE_D_ADMIN.'/api/v1/platform/companies-picker?scope=all&q='.$fixture['tenant']->slug)->assertOk()
        ->assertJsonFragment(['value' => $fixture['tenant']->public_id]);
    $this->getJson(PHASE_D_ADMIN.'/api/v1/platform/companies-picker?scope=paid')->assertForbidden();
});

test('date filters cover the picked day in the display timezone', function () {
    $fixture = $this->entitlementFixture();
    $zone = DisplayTime::timezone();
    $day = '2026-11-10';
    $start = CarbonImmutable::parse($day, $zone)->startOfDay()->utc();
    expect(DisplayTime::dayStartUtc($day))->toBe($start->toDateTimeString())
        ->and(DisplayTime::dayEndUtc($day))->toBe($start->addDay()->toDateTimeString());

    $invoice = fn (int $id, CarbonImmutable $issuedAt): array => [
        'number' => 'ABQ-MN-'.Str::ulid(), 'tenant_id' => $fixture['tenant']->id, 'plan_version_id' => $fixture['plan']->latest_version_id,
        'company_name' => $fixture['tenant']->name, 'plan_name' => 'Acceptance plan', 'source' => 'manual', 'source_id' => $id, 'channel' => 'upi',
        'cycle' => 'monthly', 'amount_minor' => 10000, 'currency' => 'INR', 'issued_at' => $issuedAt,
    ];
    $firstMinutes = $invoice(993000001, $start->addMinutes(30));
    $lastMinutes = $invoice(993000002, $start->addDay()->subMinutes(30));
    $dayBefore = $invoice(993000003, $start->subMinutes(30));
    $dayAfter = $invoice(993000004, $start->addDay()->addMinutes(30));
    DB::table('saas_invoices')->insert([$firstMinutes, $lastMinutes, $dayBefore, $dayAfter]);

    $this->signIntoPanel($fixture['actor']);
    $this->get(PHASE_D_ADMIN.'/invoices?from='.$day.'&to='.$day.'&company='.$fixture['tenant']->public_id)->assertOk()
        ->assertSee($firstMinutes['number'])->assertSee($lastMinutes['number'])
        ->assertDontSee($dayBefore['number'])->assertDontSee($dayAfter['number']);
    $this->get(PHASE_D_ADMIN.'/audit?from='.$day.'&to='.$day)->assertOk();
    $this->get(PHASE_D_ADMIN.'/renewals?from='.$day.'&to='.$day)->assertOk();
});

test('editing an announcement draft keeps the company it was written for', function () {
    $fixture = $this->entitlementFixture();
    $tenant = $fixture['tenant'];
    $id = (string) Str::ulid();
    DB::table('platform_announcements')->insert([
        'public_id' => $id, 'tenant_id' => $tenant->id, 'created_by' => $fixture['actor']->id, 'title' => 'Phase D notice', 'message' => 'For one company only.',
        'starts_at' => now()->addDay()->startOfDay(), 'ends_at' => now()->addDays(5)->startOfDay(), 'created_at' => now(), 'updated_at' => now(),
    ]);
    // A company outside the short dropdown list: here it is no longer active.
    DB::table('tenants')->where('id', $tenant->id)->update(['status' => 'suspended']);

    $this->signIntoPanel($fixture['actor']);
    $this->get(PHASE_D_ADMIN.'/announcements')->assertOk()
        ->assertSee('<option value="'.$tenant->public_id.'" selected>', false);

    $this->from(PHASE_D_ADMIN.'/announcements')->patch(PHASE_D_ADMIN.'/announcements/'.$id, [
        'request_key' => (string) Str::uuid(), 'title' => 'Phase D notice edited', 'message' => 'For one company only.', 'tenant' => $tenant->public_id,
        'starts_on' => now()->addDay()->toDateString(), 'ends_on' => now()->addDays(5)->toDateString(), 'admin_password' => 'acceptance-test-passphrase',
    ])->assertRedirect()->assertSessionHasNoErrors();

    $row = DB::table('platform_announcements')->where('public_id', $id)->first();
    expect($row->title)->toBe('Phase D notice edited')->and((int) $row->tenant_id)->toBe((int) $tenant->id);
});

test('the general settings no longer offer a currency that nothing uses', function () {
    $this->withCredentials();
    $fixture = $this->entitlementFixture(false);
    $this->signIntoPanel($fixture['actor']);

    $this->get(PHASE_D_ADMIN.'/settings/general')->assertOk()->assertSee('Billing currency')->assertDontSee('name="default_currency"', false);
    $this->patchJson(PHASE_D_ADMIN.'/settings/general', [
        'request_key' => (string) Str::uuid(), 'revision' => phaseDRevision('general'), 'support_email' => 'care@atelier-phase-d.test',
        'display_timezone' => 'Asia/Kolkata', 'default_currency' => 'USD',
    ])->assertUnprocessable()->assertJsonValidationErrors('default_currency');
});
