<?php

namespace App\Domain\Identity\Actions;

use App\Domain\Identity\Panel;
use App\Domain\Platform\Actions\PlatformSettings;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

final class VerifyLoginCaptcha
{
    public function __construct(private PlatformSettings $settings) {}

    public function forPanel(Panel $panel): ?array
    {
        if (! config('platform_settings.captcha_login_enabled')) {
            return null;
        }
        $settings = $this->settings->read('captcha');
        $provider = $settings['captcha_provider'] ?? 'disabled';

        return ($settings['protect_'.$panel->value.'_login'] ?? false) && $provider !== 'disabled' ? $settings : null;
    }

    public function verify(Request $request, Panel $panel, string $expectedAction = 'login'): void
    {
        $config = $this->forPanel($panel);
        if ($config === null) {
            return;
        }

        $turnstile = $config['captcha_provider'] === 'turnstile';
        $token = $request->input($turnstile ? 'cf-turnstile-response' : 'g-recaptcha-response');
        if (is_string($token) && $token !== '' && strlen($token) <= 4096 && ! empty($config['captcha_secret'])) {
            try {
                $result = Http::asForm()->withoutRedirecting()->connectTimeout(2)->timeout(5)->post($turnstile
                    ? 'https://challenges.cloudflare.com/turnstile/v0/siteverify'
                    : 'https://www.google.com/recaptcha/api/siteverify', ['secret' => $config['captcha_secret'], 'response' => $token]);
                $data = $result->successful() ? $result->json() : null;
                if (is_array($data) && ($data['success'] ?? false) === true && ($data['hostname'] ?? null) === $request->getHost()
                    && empty($data['error-codes']) && ($this->matchesChallenge($config, $data, $expectedAction))) {
                    return;
                }
            } catch (ConnectionException) {
                throw ValidationException::withMessages(['captcha' => 'Bot verification is temporarily unavailable. Try again shortly.']);
            }
        }

        throw ValidationException::withMessages(['captcha' => 'Complete bot verification and try again.']);
    }

    private function matchesChallenge(array $config, array $result, string $expectedAction = 'login'): bool
    {
        return match ($config['captcha_provider']) {
            'google-v2' => true,
            'turnstile' => ($result['action'] ?? null) === $expectedAction,
            'google-v3' => ($result['action'] ?? null) === $expectedAction && is_numeric($result['score'] ?? null)
                && $result['score'] >= (float) ($config['captcha_score'] ?? 0.5) && $result['score'] <= 1,
            default => false,
        };
    }
}
