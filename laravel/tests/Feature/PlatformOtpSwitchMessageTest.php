<?php

use App\Domain\Platform\Actions\PlatformSettings;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\Support\PlanCatalogue;

uses(DatabaseTransactions::class, PlanCatalogue::class);

// SaaS Admin > CAPTCHA & security. An e-mail code can only be switched on while shared mail works. The refusal used to be
// thrown under the switch's own key, which the page never printed: the admin saw only "Check the highlighted fields".

const OTP_SWITCH_PAGE = 'http://admin.atelier.test/settings/captcha';

test('an e-mail code switch refused for lack of working mail says so under that switch', function (array $on, string $refusedSwitch, string $label) {
    $this->planActor();
    $input = ['request_key' => (string) Str::uuid(), 'revision' => 0, 'captcha_provider' => 'disabled',
        'require_platform_email_otp' => '0', 'require_workspace_email_otp' => '0', 'require_registration_email_otp' => '0'];
    foreach ($on as $switch) {
        $input[$switch] = '1';
    }

    $html = $this->from(OTP_SWITCH_PAGE)->followingRedirects()->patch(OTP_SWITCH_PAGE, $input)->assertOk()->getContent();

    $message = 'Turn on shared SMTP and send a successful test email before enabling '.$label.'.';
    expect($html)->toContain('<p class="field-error" role="alert" id="'.$refusedSwitch.'-error">'.$message.'</p>');
    expect(substr_count($html, 'class="field-error"'))->toBe(1);
    // nothing was switched on
    $saved = app(PlatformSettings::class)->read('captcha');
    foreach (['require_platform_email_otp', 'require_workspace_email_otp', 'require_registration_email_otp'] as $switch) {
        expect((bool) ($saved[$switch] ?? false))->toBeFalse();
    }
})->with([
    'admin sign-in code' => [['require_platform_email_otp'], 'require_platform_email_otp', 'Admin Login Email OTP'],
    'user sign-in code' => [['require_workspace_email_otp'], 'require_workspace_email_otp', 'User Login Email OTP'],
    'registration code' => [['require_registration_email_otp'], 'require_registration_email_otp', 'Registration Email OTP'],
    'user + registration: the first one refused is named' => [['require_workspace_email_otp', 'require_registration_email_otp'], 'require_workspace_email_otp', 'User Login Email OTP'],
    'all three: the first one refused is named' => [['require_platform_email_otp', 'require_workspace_email_otp', 'require_registration_email_otp'], 'require_platform_email_otp', 'Admin Login Email OTP'],
]);

test('saving the page with every e-mail code switch off shows no refusal', function () {
    $this->planActor();

    $html = $this->from(OTP_SWITCH_PAGE)->followingRedirects()->patch(OTP_SWITCH_PAGE, [
        'request_key' => (string) Str::uuid(), 'revision' => 0, 'captcha_provider' => 'disabled',
        'require_platform_email_otp' => '0', 'require_workspace_email_otp' => '0', 'require_registration_email_otp' => '0',
    ])->assertOk()->getContent();

    expect($html)->not->toContain('class="field-error"')->not->toContain('Turn on shared SMTP');
});
