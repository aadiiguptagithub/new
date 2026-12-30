<?php

use App\Domain\Entitlements\Actions\ManageSubscriptions;
use App\Domain\Entitlements\Models\Plan;
use App\Domain\Entitlements\Models\PlanVersion;
use App\Domain\Identity\Models\PlatformUser;
use App\Infrastructure\Billing\RazorpayGateway;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

function gatewayPayload(array $overrides = []): array
{
    return array_replace([
        'request_key' => (string) Str::uuid(),
        'revision' => (int) (DB::table('platform_settings')->where('section', 'gateway')->value('revision') ?? 0),
        'gateway_mode' => 'disabled', 'razorpay_enabled' => 0, 'manual_payment_enabled' => 1,
        'bank_account_holder' => 'Atelier Software Pvt Ltd', 'bank_name' => 'HDFC Bank',
        'bank_account_number' => '5010 0123 4567 89', 'bank_ifsc' => 'hdfc0001234', 'bank_branch' => 'Andheri East', 'bank_account_type' => 'current',
        'manual_payment_instructions' => 'Write your studio name in the remarks.',
        'admin_password' => 'acceptance-test-passphrase',
    ], $overrides);
}

function screenshot(string $name = 'payment.png'): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jR1sAAAAASUVORK5CYII=', true));
}

beforeEach(function () {
    Storage::fake('local');
    config(['company_documents.scanner' => null, 'company_documents.required' => false]);
    $this->withCredentials();
});

test('the SaaS admin saves the bank account, switches Razorpay off without losing the keys, and half-filled details are refused', function () {
    ['actor' => $admin] = $this->entitlementFixture();
    $this->signIntoPanel($admin);
    $url = 'http://admin.atelier.test/settings/gateway';

    $this->patchJson($url, gatewayPayload(['bank_ifsc' => null, 'bank_account_holder' => '']))->assertUnprocessable()->assertJsonValidationErrors(['bank_ifsc', 'bank_account_holder']);
    $this->patchJson($url, gatewayPayload(['bank_ifsc' => 'HDFC1234']))->assertUnprocessable()->assertJsonValidationErrors(['bank_ifsc']);
    $keys = ['gateway_mode' => 'test', 'razorpay_enabled' => 1, 'key_id' => 'rzp_test_Keep123', 'gateway_account_id' => 'acc_Keep123', 'gateway_secret' => 'secret-keep', 'webhook_secret' => 'webhook-keep'];
    config(['billing.razorpay_test_checkout' => true]);
    $this->patch($url, gatewayPayload($keys))->assertSessionHasNoErrors()->assertRedirect($url);
    expect(app(RazorpayGateway::class)->account()?->canReceiveWebhooks())->toBeTrue();

    $this->patch($url, gatewayPayload(array_replace(array_diff_key($keys, ['gateway_secret' => 1, 'webhook_secret' => 1]), ['razorpay_enabled' => 0])))->assertSessionHasNoErrors();
    expect(app(RazorpayGateway::class)->account()?->canReceiveWebhooks())->toBeTrue();
    $this->get($url)->assertOk()->assertSee('account ending 6789')->assertSee('HDFC0001234')->assertSee('your keys are kept')->assertDontSee('secret-keep');
});

test('a plan smaller than what the studio already uses is refused before the customer pays, not after', function () {
    ['tenant' => $tenant, 'user' => $owner, 'plan' => $plan, 'actor' => $admin] = $this->entitlementFixture();
    $this->signIntoPanel($admin);
    $this->patch('http://admin.atelier.test/settings/gateway', gatewayPayload())->assertSessionHasNoErrors();
    $copy = static fn (string $table, int $id, array $changes): int => DB::table($table)->insertGetId(array_replace(
        array_diff_key((array) DB::table($table)->find($id), ['id' => 1, 'short_id' => 1]), ['public_id' => (string) Str::ulid()], $changes));
    $smallId = $copy('plans', $plan->id, ['code' => 'tiny-'.Str::lower(Str::random(6)), 'published_version_id' => null, 'latest_version_id' => null, 'status' => 'draft']);
    $versionId = $copy('plan_versions', $plan->latest_version_id, ['plan_id' => $smallId, 'name' => 'Tiny Studio', 'seat_limit' => 2, 'monthly_amount_minor' => 99900]);
    DB::table('plans')->where('id', $smallId)->update(['published_version_id' => $versionId, 'latest_version_id' => $versionId, 'status' => 'published']);
    DB::table('entitlement_usage')->updateOrInsert(['tenant_id' => $tenant->id, 'resource' => 'seats'], ['used' => 4]);

    $this->signIntoPanel($owner);
    $this->get('http://app.atelier.test/billing')->assertOk()->assertSee('This plan is too small for your studio')
        ->assertSee('Right now the team has 4 people and this plan allows 2')->assertSee('Please do not transfer money for this plan yet');
    $this->postJson('http://app.atelier.test/billing/bank-transfer', ['plan_version' => PlanVersion::query()->findOrFail($versionId)->public_id, 'cycle' => 'monthly',
        'transaction_id' => 'HDFCN52026122399999', 'proof' => screenshot(), 'request_key' => (string) Str::uuid()])->assertConflict();
    expect(DB::table('manual_subscription_payments')->where('tenant_id', $tenant->id)->count())->toBe(0);
});

test('an owner pays by bank transfer, the proof opens a support chat, and approving it there starts the plan', function () {
    ['actor' => $admin, 'tenant' => $tenant, 'user' => $owner, 'plan' => $plan] = $this->entitlementFixture();
    $version = PlanVersion::query()->findOrFail($plan->latest_version_id);
    $this->signIntoPanel($admin);
    $this->patch('http://admin.atelier.test/settings/gateway', gatewayPayload())->assertSessionHasNoErrors();

    $this->signIntoPanel($owner);
    $billing = 'http://app.atelier.test/billing';
    $this->get($billing)->assertOk()->assertSee('50100123456789')->assertSee('HDFC0001234')->assertSee('Write your studio name in the remarks.')
        ->assertSee('Transaction ID / UTR')->assertDontSee('UPI')->assertDontSee('Pay with Razorpay');

    $form = ['plan_version' => $version->public_id, 'cycle' => 'monthly', 'request_key' => (string) Str::uuid(), 'transaction_id' => 'HDFCN52026122312345', 'note' => 'Paid from my current account'];
    $this->postJson($billing.'/bank-transfer', $form)->assertUnprocessable()->assertJsonValidationErrors(['proof']);
    $this->postJson($billing.'/bank-transfer', $form + ['amount_minor' => 100, 'proof' => screenshot()])->assertUnprocessable()->assertJsonValidationErrors(['amount_minor']);
    $response = $this->post($billing.'/bank-transfer', $form + ['proof' => screenshot()])->assertSessionHasNoErrors()->assertRedirect();
    $payment = DB::table('manual_subscription_payments')->where('tenant_id', $tenant->id)->sole();
    $ticket = DB::table('support_tickets')->where('id', $payment->support_ticket_id)->sole();
    $chat = 'http://app.atelier.test/support/tickets/'.$ticket->url_reference;
    $response->assertRedirect($chat);
    expect($payment->state)->toBe('pending')->and($payment->recorded_by)->toBeNull()->and((int) $payment->submitted_by)->toBe($owner->id)
        ->and((int) $payment->amount_minor)->toBe($version->amountForCycle('monthly'))->and($payment->method)->toBe('bank_transfer');

    // The same click twice changes nothing; a second payment has to wait.
    $this->post($billing.'/bank-transfer', $form + ['proof' => screenshot()])->assertRedirect($chat);
    $this->postJson($billing.'/bank-transfer', array_replace($form, ['request_key' => (string) Str::uuid(), 'transaction_id' => 'HDFCN52026122399999']) + ['proof' => screenshot()])->assertConflict();
    expect(DB::table('manual_subscription_payments')->where('tenant_id', $tenant->id)->count())->toBe(1)
        ->and(Storage::disk('local')->allFiles('manual-payment-proof'))->toHaveCount(1);

    $this->get($chat)->assertOk()->assertSee('HDFCN52026122312345')->assertSee('Payment being verified')->assertSee('Paid from my current account');
    $message = DB::table('support_messages')->where('ticket_id', $ticket->id)->sole();
    $image = $this->get($chat.'/files/'.$message->id)->assertOk()->assertHeader('Content-Type', 'image/png')->assertHeader('X-Content-Type-Options', 'nosniff');
    expect($image->headers->get('Content-Disposition'))->toContain('inline');
    $this->get($billing)->assertOk()->assertSee('Payment being verified')->assertSee('Being verified');

    $this->signIntoPanel($admin);
    $list = 'http://admin.atelier.test/payments/manual';
    $this->get($list)->assertOk()->assertSee('Sent by '.$owner->name)->assertSee('Verify by');
    $adminChat = 'http://admin.atelier.test/tickets/'.$ticket->url_reference;
    $this->get($adminChat)->assertOk()->assertSee('Payment waiting for your check')->assertSee('Approve payment');
    $this->post($list.'/'.$payment->public_id.'/review', ['decision' => 'approve', 'return_to' => 'chat', 'admin_password' => 'acceptance-test-passphrase'])->assertRedirect($adminChat);
    $this->post($list.'/'.$payment->public_id.'/review', ['decision' => 'approve', 'return_to' => 'chat'])->assertRedirect($adminChat);

    $subscription = DB::table('tenant_subscriptions')->where('tenant_id', $tenant->id)->sole();
    expect($subscription->status)->toBe('active')
        ->and(DB::table('subscription_period_grants')->where('tenant_id', $tenant->id)->count())->toBe(1)
        ->and(DB::table('saas_invoices')->where('tenant_id', $tenant->id)->where('source', 'manual')->count())->toBe(1)
        ->and(DB::table('support_messages')->where('ticket_id', $ticket->id)->whereNotNull('platform_user_id')->count())->toBe(1);

    $this->signIntoPanel($owner);
    $this->get($chat)->assertOk()->assertSee('Payment verified')->assertSee('Your plan is active until');
    $this->getJson($chat.'/updates?after='.$message->id)->assertOk()->assertJsonPath('payment', 'approved')->assertJsonPath('messages.0.from_support', true);
});

test('a free company moves to the plan it paid for, and a paid one keeps the worth of its remaining days', function () {
    ['actor' => $admin, 'tenant' => $tenant, 'user' => $owner] = $this->entitlementFixture(false);
    $free = Plan::factory()->create();
    DB::table('plan_versions')->where('id', $free->latest_version_id)->update(['monthly_amount_minor' => 0, 'annual_amount_minor' => 0]);
    $free->forceFill(['status' => 'published', 'published_version_id' => $free->latest_version_id])->save();
    $target = Plan::factory()->create();
    $target->forceFill(['status' => 'published', 'published_version_id' => $target->latest_version_id])->save();
    $version = PlanVersion::query()->findOrFail($target->latest_version_id);
    app(ManageSubscriptions::class)->activateFree($admin, ['request_key' => (string) Str::uuid(), 'tenant' => $tenant->public_id, 'plan' => $free->public_id, 'cycle' => 'annual']);
    $this->signIntoPanel($admin);
    $this->patch('http://admin.atelier.test/settings/gateway', gatewayPayload())->assertSessionHasNoErrors();
    $list = 'http://admin.atelier.test/payments/manual';
    $pay = function (PlanVersion $plan, string $cycle, string $transaction) use ($owner, $admin, $tenant, $list): object {
        $this->signIntoPanel($owner);
        $this->post('http://app.atelier.test/billing/bank-transfer', ['plan_version' => $plan->public_id, 'cycle' => $cycle, 'request_key' => (string) Str::uuid(), 'transaction_id' => $transaction, 'proof' => screenshot()])->assertSessionHasNoErrors()->assertRedirect();
        $payment = DB::table('manual_subscription_payments')->where('tenant_id', $tenant->id)->where('state', 'pending')->sole();
        $this->signIntoPanel($admin);
        $this->post($list.'/'.$payment->public_id.'/review', ['decision' => 'approve', 'admin_password' => 'acceptance-test-passphrase'])->assertRedirect($list);

        return DB::table('tenant_subscriptions')->where('tenant_id', $tenant->id)->sole();
    };

    // The year of the free plan is not added in front of the paid month.
    $row = $pay($version, 'monthly', 'UTR0000001');
    expect((int) $row->plan_version_id)->toBe($version->id)->and($row->status)->toBe('active')->and($row->cycle)->toBe('monthly');
    $firstEnd = CarbonImmutable::parse($row->ends_at, 'UTC');
    expect($firstEnd->between(now()->addDays(27), now()->addDays(32)))->toBeTrue();

    $bigger = Plan::factory()->create();
    $bigger->forceFill(['status' => 'published', 'published_version_id' => $bigger->latest_version_id])->save();
    $biggerVersion = PlanVersion::query()->findOrFail($bigger->latest_version_id);
    $row = $pay($biggerVersion, 'annual', 'UTR0000002');
    expect((int) $row->plan_version_id)->toBe($biggerVersion->id)->and($row->cycle)->toBe('annual')->and($row->status)->toBe('active')
        // The year costs 10,000 less than twelve months, so the money of the paid month lasts a little longer: 12/10 of its days.
        ->and(CarbonImmutable::parse($row->ends_at, 'UTC')->diffInSeconds(now()->addSeconds((int) (now()->diffInSeconds($firstEnd) * 1.2))->addYear(), true))->toBeLessThan(120.0);
});

test('a rejected payment tells the customer why and lets them send it again', function () {
    ['actor' => $admin, 'tenant' => $tenant, 'user' => $owner, 'plan' => $plan] = $this->entitlementFixture();
    $version = PlanVersion::query()->findOrFail($plan->latest_version_id);
    $this->signIntoPanel($admin);
    $this->patch('http://admin.atelier.test/settings/gateway', gatewayPayload())->assertSessionHasNoErrors();
    $this->signIntoPanel($owner);
    $form = fn (): array => ['plan_version' => $version->public_id, 'cycle' => 'monthly', 'request_key' => (string) Str::uuid(), 'transaction_id' => 'UTR-REJECT-1', 'proof' => screenshot()];
    $this->post('http://app.atelier.test/billing/bank-transfer', $form())->assertRedirect();
    $payment = DB::table('manual_subscription_payments')->where('tenant_id', $tenant->id)->sole();

    // Finance checks money without the support permission; a support agent cannot approve it.
    $support = PlatformUser::factory()->create(['role' => 'support', 'password' => 'acceptance-test-passphrase']);
    $this->signIntoPanel($support);
    $ticket = DB::table('support_tickets')->where('id', $payment->support_ticket_id)->value('public_id');
    $this->get('http://admin.atelier.test/tickets/'.$ticket)->assertOk()->assertSee('Payment waiting for your check')->assertDontSee('Approve payment');
    $this->postJson('http://admin.atelier.test/payments/manual/'.$payment->public_id.'/review', ['decision' => 'approve', 'admin_password' => 'acceptance-test-passphrase'])->assertForbidden();
    $finance = PlatformUser::factory()->create(['role' => 'finance', 'password' => 'acceptance-test-passphrase']);
    $this->signIntoPanel($finance);
    $this->post('http://admin.atelier.test/payments/manual/'.$payment->public_id.'/review', ['decision' => 'reject', 'note' => 'This transaction ID is not in our account.', 'return_to' => 'chat', 'admin_password' => 'acceptance-test-passphrase'])
        ->assertRedirect('http://admin.atelier.test/payments/manual');

    $this->signIntoPanel($owner);
    $this->get('http://app.atelier.test/support/tickets/'.$ticket)->assertOk()->assertSee('This transaction ID is not in our account.')->assertSee('Send payment details again');
    $this->get('http://app.atelier.test/billing')->assertOk()->assertSee('Not verified');
    $this->post('http://app.atelier.test/billing/bank-transfer', $form())->assertSessionHasNoErrors()->assertRedirect();
    expect(DB::table('manual_subscription_payments')->where('tenant_id', $tenant->id)->orderBy('id')->pluck('state')->all())->toBe(['rejected', 'pending'])
        ->and(DB::table('subscription_period_grants')->where('tenant_id', $tenant->id)->exists())->toBeFalse();
});

test('bank transfer is closed while the admin has it off, and only the owner can use it', function () {
    ['actor' => $admin, 'tenant' => $tenant, 'user' => $owner, 'plan' => $plan] = $this->entitlementFixture();
    $version = PlanVersion::query()->findOrFail($plan->latest_version_id);
    $this->signIntoPanel($admin);
    $this->patch('http://admin.atelier.test/settings/gateway', gatewayPayload(['manual_payment_enabled' => 0]))->assertSessionHasNoErrors();
    $this->signIntoPanel($owner);
    $this->get('http://app.atelier.test/billing')->assertOk()->assertDontSee('50100123456789');
    $form = ['plan_version' => $version->public_id, 'cycle' => 'monthly', 'request_key' => (string) Str::uuid(), 'transaction_id' => 'UTR-CLOSED-1', 'proof' => screenshot()];
    $this->postJson('http://app.atelier.test/billing/bank-transfer', $form)->assertServiceUnavailable();
    expect(Storage::disk('local')->allFiles('manual-payment-proof'))->toBe([]);

    $sales = User::factory()->create(['password' => 'acceptance-test-passphrase']);
    DB::table('memberships')->insert(['public_id' => (string) Str::ulid(), 'tenant_id' => $tenant->id, 'user_id' => $sales->id, 'role' => 'sales', 'status' => 'active']);
    $this->signIntoPanel($sales);
    $this->postJson('http://app.atelier.test/billing/bank-transfer', $form)->assertForbidden();
});

test('both sides of a support chat can send an image or PDF that nobody else can open', function () {
    $studio = $this->entitlementFixture(false);
    $other = $this->entitlementFixture(false);
    $this->signIntoPanel($studio['user']);
    $base = 'http://app.atelier.test/support/tickets';
    $this->post($base, ['request_key' => (string) Str::uuid(), 'subject' => 'Logo problem', 'body' => 'See the screenshot', 'attachment' => screenshot('logo problem.png')])->assertSessionHasNoErrors()->assertRedirect();
    $ticket = DB::table('support_tickets')->where('tenant_id', $studio['tenant']->id)->sole();
    $chat = $base.'/'.$ticket->public_id;
    $first = DB::table('support_messages')->where('ticket_id', $ticket->id)->sole();
    $this->get($chat)->assertOk()->assertSee('logo problem.png');

    // A file alone is enough; the same request twice keeps one message and one file.
    $reply = ['request_key' => (string) Str::uuid()];
    $sent = $this->post($chat.'/reply', $reply + ['attachment' => screenshot('second.png')], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('message.attachment.name', 'second.png')->assertJsonPath('message.body', '');
    $this->post($chat.'/reply', $reply + ['attachment' => screenshot('second.png')], ['Accept' => 'application/json'])->assertOk();
    expect(Storage::disk('local')->allFiles('support-attachments'))->toHaveCount(2)
        ->and(DB::table('support_messages')->where('ticket_id', $ticket->id)->count())->toBe(2);
    $this->get($sent->json('message.attachment.url'))->assertOk();
    $this->post($chat.'/reply', ['request_key' => (string) Str::uuid()], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors(['body']);
    $this->post($chat.'/reply', ['request_key' => (string) Str::uuid(), 'attachment' => UploadedFile::fake()->createWithContent('page.png', '<script>alert(1)</script>')], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors(['attachment']);

    $this->signIntoPanel($other['user']);
    $this->get($chat.'/files/'.$first->id)->assertNotFound();
    $this->signIntoPanel($studio['actor']);
    $adminChat = 'http://admin.atelier.test/tickets/'.$ticket->public_id;
    $this->get($adminChat.'/files/'.$first->id)->assertOk();
    $pdf = "%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF";
    $answer = $this->post($adminChat.'/reply', ['body' => 'Guide attached', 'request_key' => (string) Str::uuid(), 'attachment' => UploadedFile::fake()->createWithContent('guide.pdf', $pdf)], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('message.attachment.image', false);
    $file = $this->get($answer->json('message.attachment.url'))->assertOk();
    expect($file->headers->get('Content-Disposition'))->toContain('attachment');

});
