<?php

use App\Domain\Identity\Notifications\PanelResetPassword;
use App\Domain\Identity\Panel;
use App\Domain\Platform\Actions\MailDomainCheck;
use App\Domain\Platform\Actions\PlatformSettings;
use App\Domain\Platform\Actions\RecordPlatformAudit;
use App\Models\User;
use App\Support\MailPage;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\HtmlString;
use Symfony\Component\Mime\Email;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;

/*
 * Every email leaves as a page and as plain text, in one look, and its button leads only to this software.
 */
uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

beforeEach(fn () => config(['mail.default' => 'array']));

function lastMail(): Email
{
    return collect(app('mailer')->getSymfonyTransport()->messages())->last()->getOriginalMessage();
}

test('an email written as text or as a page leaves as both', function (string $case) {
    $write = fn ($mail) => $mail->to('asha@example.test')->subject('Hello <b>Asha</b>');
    match ($case) {
        'text' => Mail::raw("First line.\n\nOpen Plan & Billing: http://app.atelier.test/billing", $write),
        'page' => Mail::html('<p>First line.</p><a href="http://app.atelier.test/billing">Open Plan &amp; Billing</a>', $write),
        'both' => Mail::send(['html' => new HtmlString('<p>Own page</p>'), 'raw' => 'Own text'], [], $write),
    };
    $mail = lastMail();
    expect($mail->getHeaders()->get('Auto-Submitted')?->getBodyAsString())->toBe('auto-generated');
    if ($case === 'both') {
        expect($mail->getHtmlBody())->toBe('<p>Own page</p>')->and($mail->getTextBody())->toBe('Own text');

        return;
    }
    expect($mail->getTextBody())->toContain('First line.')->toContain('Open Plan & Billing: http://app.atelier.test/billing')
        ->and($mail->getHtmlBody())->toContain('First line.')->toContain('href="http://app.atelier.test/billing"')->not->toContain('<b>Asha</b>');
    if ($case === 'text') {
        // Mail programs drop pictures and styles that are put inside the page.
        expect($mail->getHtmlBody())->toContain('Hello &lt;b&gt;Asha&lt;/b&gt;')->not->toContain('data:image')->not->toContain('<style')->not->toContain('<script');
    }
})->with(['text', 'page', 'both']);

test('text becomes paragraphs, lists and buttons', function (string $text, array $blocks) {
    expect(MailPage::blocks($text))->toBe($blocks);
})->with([
    'a sentence' => ['Hello there.', [['text' => 'Hello there.']]],
    'nothing' => ['', []],
    'a list' => ["Lead: Asha\nPhone: 98111", [['rows' => [['Lead', 'Asha'], ['Phone', '98111']]]]],
    'a sentence, then a list' => ["Quotation Q-1\nPrepared for: Asha\nGrand total: ₹100", [['text' => 'Quotation Q-1'], ['rows' => [['Prepared for', 'Asha'], ['Grand total', '₹100']]]]],
    'one such line stays a sentence' => ['Reason: Wrong ID', [['text' => 'Reason: Wrong ID']]],
    'a short name before the link' => ['Open lead: http://app.atelier.test/leads/1', [['button' => ['Open lead', 'http://app.atelier.test/leads/1']]]],
    'a long sentence before the link' => ['Sign in and open this link within 7 days to accept: http://app.atelier.test/a?x=1&y=2', [['text' => 'Sign in and open this link within 7 days to accept.'], ['button' => ['Open', 'http://app.atelier.test/a?x=1&y=2']]]],
    'the link on its own line' => ["Print it here:\nhttp://app.atelier.test/i", [['text' => 'Print it here.'], ['button' => ['Open', 'http://app.atelier.test/i']]]],
    'a foreign link a visitor typed' => ["Lead: http://evil.test/x\nPhone: 98111", [['rows' => [['Lead', 'http://evil.test/x'], ['Phone', '98111']]]]],
    'a foreign link that looks like ours' => ['Open lead: http://app.atelier.test.evil.test/x', [['text' => 'Open lead: http://app.atelier.test.evil.test/x']]],
    'script' => ["Lead: javascript:alert(1)\nName: <script>", [['rows' => [['Lead', 'javascript:alert(1)'], ['Name', '<script>']]]]],
]);

test('the foot of an email names the sender', function () {
    $general = (int) (DB::table('platform_settings')->where('section', 'general')->value('revision') ?? 0);
    ['actor' => $admin, 'tenant' => $tenant] = $this->entitlementFixture();
    app(PlatformSettings::class)->update('general', $general, ['support_email' => 'help@saas.test', 'support_phone' => '0532 123456'], $admin->id, app(RecordPlatformAudit::class));
    expect(MailPage::html('Hello', 'Text'))->toContain('help@saas.test')->toContain('0532 123456');

    // A studio writes to its client under its own name, without the details of the SaaS.
    expect(MailPage::html('Hello', 'Text', MailPage::studio(['name' => 'Kapoor <Studio>', 'phone' => '98111'], $tenant->id)))
        ->toContain('Kapoor &lt;Studio&gt;')->toContain('98111')->not->toContain('help@saas.test')->not->toContain('0532 123456');
});

test('a password reset has the same look and a working button', function () {
    $user = User::factory()->create();
    $user->notifyNow(new PanelResetPassword('token-1', Panel::Workspace));
    $mail = lastMail();
    expect($mail->getHtmlBody())->toContain('Reset password')->toContain('token-1')->toContain('Metro Pillar')->not->toContain('Laravel')
        ->and($mail->getTextBody())->toContain('Reset password: http')->toContain('token-1');
});

test('the inbox check says what the domain of the sender lacks', function (array $smtp, array $records, ?array $states) {
    $check = new MailDomainCheck(fn (string $name, int $type): array => $type === DNS_TXT && isset($records[$name]) ? [['txt' => $records[$name]]] : []);
    $report = $check->report($smtp);
    expect($report === null ? null : array_column($report['rows'], 'state', 'name'))->toBe($states);
})->with([
    'nothing saved' => [[], [], null],
    'all there' => [['smtp_from' => 'no-reply@studio.in', 'smtp_user' => 'no-reply@studio.in', 'smtp_host' => 'smtp.hostinger.com'],
        ['studio.in' => 'v=spf1 include:_spf.mail.hostinger.com ~all', 'hostingermail-a._domainkey.studio.in' => 'v=DKIM1; p=abc', '_dmarc.studio.in' => 'v=DMARC1; p=none'],
        ['Sender address' => 'ok', 'SPF' => 'ok', 'DKIM' => 'ok', 'DMARC' => 'ok']],
    'nothing there' => [['smtp_from' => 'no-reply@studio.in', 'smtp_user' => 'no-reply@studio.in', 'smtp_host' => 'smtp.hostinger.com'], ['studio.in' => 'some other text'],
        ['Sender address' => 'ok', 'SPF' => 'missing', 'DKIM' => 'unknown', 'DMARC' => 'missing']],
    'SPF of another mail company' => [['smtp_from' => 'a@studio.in', 'smtp_user' => 'a@studio.in', 'smtp_host' => 'smtp.hostinger.com'], ['studio.in' => 'v=spf1 include:_spf.google.com ~all'],
        ['Sender address' => 'ok', 'SPF' => 'missing', 'DKIM' => 'unknown', 'DMARC' => 'missing']],
    'sent as somebody else, login is no address' => [['smtp_from' => 'a@crm.studio.in', 'smtp_user' => 'AKIA123', 'smtp_host' => 'mail.other.test'], ['crm.studio.in' => 'v=spf1 mx ~all', '_dmarc.studio.in' => 'v=DMARC1; p=reject'],
        ['SPF' => 'ok', 'DKIM' => 'unknown', 'DMARC' => 'ok']],
    'sender of another domain' => [['smtp_from' => 'a@studio.in', 'smtp_user' => 'me@gmail.com', 'smtp_host' => 'smtp.gmail.com'], [],
        ['Sender address' => 'missing', 'SPF' => 'missing', 'DKIM' => 'unknown', 'DMARC' => 'missing']],
]);
