<?php

namespace App\Domain\Platform\Actions;

use App\Domain\Entitlements\PlanConflict;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PlatformSettings
{
    public const SECRETS = ['smtp_password', 'captcha_secret', 'gateway_secret', 'webhook_secret'];

    /** Sign-in steps that only work while the platform can send email. */
    public const EMAIL_OTP_SWITCHES = [
        'require_platform_email_otp' => 'Admin Login Email OTP',
        'require_workspace_email_otp' => 'User Login Email OTP',
        'require_registration_email_otp' => 'Registration Email OTP',
    ];

    public const SMTP_PROVIDERS = ['custom' => 'Custom SMTP', 'ses' => 'Amazon SES', 'mailgun' => 'Mailgun', 'brevo' => 'Brevo', 'postmark' => 'Postmark'];

    /**
     * The website details SaaS Admin edits, with the design's own values. The pages themselves are fixed;
     * the software list has its own screen.
     */
    public const WEBSITE_FIELDS = [
        'site_title' => 'Sales CRM & WhatsApp Lead Management',
        'meta_description' => 'Capture leads, automate follow-ups and track your sales pipeline with SmoothSales CRM for Indian sales teams.',
        'footer_note' => "The high-velocity sales & partner CRM built for India's fastest-growing companies.",
        'company_name' => 'SmoothSales Technologies Pvt Ltd',
        'address' => "Metro Pillar No. 786, 2nd Floor, Above Aggarwal Sweets, Near Dwarka Mor Red Light\nNew Delhi 110059",
        'contact_email' => 'sell@smoothsales.in',
        'contact_phone' => '+91 97112 98017',
        'whatsapp_number' => '+91 97112 98017',
    ];

    /** Saved empty, these are left out of the website instead of going back to the design's value. */
    public const WEBSITE_OPTIONAL = ['address', 'contact_email', 'contact_phone', 'whatsapp_number'];

    /** @return array<string, string> */
    public function websiteContent(): array
    {
        $saved = $this->read('website');

        $merged = [];
        foreach (self::WEBSITE_FIELDS as $key => $fallback) {
            $val = $saved[$key] ?? null;
            $cleared = in_array($key, self::WEBSITE_OPTIONAL, true) && array_key_exists($key, $saved);
            $merged[$key] = is_string($val) && trim($val) !== '' ? trim($val) : ($cleared ? '' : $fallback);
        }

        return $merged;
    }

    public function read(string $section): array
    {
        $req = app()->bound('request') ? request() : null;
        $canMemoize = $req !== null && $req->attributes->get('_active_http_dispatch') === true;
        $attrKey = 'platform_settings_sec:'.$section;

        if ($canMemoize && $req->attributes->has($attrKey)) {
            $cached = $req->attributes->get($attrKey);

            return is_array($cached) ? $cached : [];
        }

        $loader = function () use ($section): array {
            $row = DB::table('platform_settings')->where('section', $section)->first();

            return $row ? $this->decode($row->sealed_value) : [];
        };

        $value = (! app()->environment('testing') && in_array($section, ['general', 'branding', 'website'], true))
            ? Cache::remember('atelier:'.config('app.env').':platform_settings:v1:'.$section, 300, $loader)
            : $loader();

        if ($canMemoize) {
            $req->attributes->set($attrKey, $value);
        }

        return $value;
    }

    public function requiresPlatformPassword(): bool
    {
        return ! in_array($this->read('captcha')['require_platform_password'] ?? true, [false, 0, '0'], true);
    }

    public function display(string $section): array
    {
        $row = DB::table('platform_settings')->where('section', $section)->first();
        $values = $row ? $this->decode($row->sealed_value) : [];

        return ['revision' => $row->revision ?? 0, 'values' => array_diff_key($values, array_flip(self::SECRETS)),
            'configured' => array_intersect(array_keys(array_filter($values, fn ($value) => $value !== null && $value !== '')), self::SECRETS)];
    }

    public function smtpScheme(array $values): ?string
    {
        $host = $values['smtp_host'] ?? null;
        $port = filter_var($values['smtp_port'] ?? null, FILTER_VALIDATE_INT);
        $endpoints = config('platform_settings.smtp_endpoints');

        $scheme = is_string($host) && $port !== false ? ($endpoints[$host][$port] ?? null) : null;
        $encryption = $values['smtp_encryption'] ?? null;

        return match ($encryption) {
            'tls' => $scheme === 'smtp' ? $scheme : null,
            'ssl' => $scheme === 'smtps' ? $scheme : null,
            'none' => $scheme === 'smtp' && $this->localSmtp($host) ? $scheme : null,
            null => $scheme,
            default => null,
        };
    }

    public function localSmtp(?string $host): bool
    {
        return $host === '127.0.0.1' && app()->environment('local', 'testing');
    }

    public function smtpConfigurationKey(array $values): string
    {
        return hash_hmac('sha256', json_encode([
            $values['smtp_host'] ?? null, (int) ($values['smtp_port'] ?? 0), $this->smtpScheme($values),
            $values['smtp_encryption'] ?? null, $values['smtp_user'] ?? null, $values['smtp_password'] ?? null,
            $values['smtp_from'] ?? config('mail.from.address'), $values['smtp_from_name'] ?? config('mail.from.name'),
            $values['smtp_reply_to'] ?? null,
        ], JSON_THROW_ON_ERROR), (string) config('app.key'));
    }

    /** Shared SMTP is switched on and its current configuration passed a test send. */
    public function mailReady(): bool
    {
        $smtp = $this->read('smtp');

        return (bool) ($smtp['smtp_enabled'] ?? false) && $this->smtpVerified($smtp);
    }

    public function smtpVerified(array $values): bool
    {
        return $this->smtpScheme($values) !== null && DB::table('platform_mail_checks')
            ->where('configuration_key', $this->smtpConfigurationKey($values))->where('status', 'sent')->exists();
    }

    public function update(string $section, int $revision, array $submitted, int $actor, RecordPlatformAudit $audit): void
    {
        $row = DB::table('platform_settings')->where('section', $section)->lockForUpdate()->first();
        if ((int) ($row->revision ?? 0) !== $revision) {
            throw new PlanConflict('These settings changed. Refresh before saving.');
        }
        $previous = $row ? $this->decode($row->sealed_value) : [];
        foreach (self::SECRETS as $secret) {
            if (($submitted[$secret] ?? null) === null) {
                unset($submitted[$secret]);
            }
        }
        $next = array_replace($previous, $submitted);
        if ($section === 'website') {
            $next = array_intersect_key($next, self::WEBSITE_FIELDS);
        }
        if ($section === 'smtp' && (($previous['smtp_host'] ?? null) !== $next['smtp_host']
            || (int) ($previous['smtp_port'] ?? 0) !== (int) $next['smtp_port']
            || ($previous['smtp_encryption'] ?? null) !== ($next['smtp_encryption'] ?? null)
            || ($previous['smtp_user'] ?? null) !== ($next['smtp_user'] ?? null)) && ! isset($submitted['smtp_password'])) {
            unset($next['smtp_password']);
        }
        if ($section === 'smtp' && ($next['smtp_enabled'] ?? false) && ! $this->smtpVerified($next)) {
            throw ValidationException::withMessages(['smtp_enabled' => 'Save with shared SMTP disabled, send a successful test, then enable it.']);
        }
        // An email code nobody can receive locks people out, the admins included. So a code can only be
        // switched on while mail works, and mail cannot be switched off while a code depends on it.
        if ($section === 'captcha') {
            foreach (self::EMAIL_OTP_SWITCHES as $switch => $label) {
                if (($next[$switch] ?? false) && ! ($previous[$switch] ?? false) && ! $this->mailReady()) {
                    throw ValidationException::withMessages([$switch => 'Turn on shared SMTP and send a successful test email before enabling '.$label.'.']);
                }
            }
        }
        if ($section === 'smtp' && ! ($next['smtp_enabled'] ?? false) && ($previous['smtp_enabled'] ?? false)) {
            $security = $this->read('captcha');
            foreach (self::EMAIL_OTP_SWITCHES as $switch => $label) {
                if ($security[$switch] ?? false) {
                    throw ValidationException::withMessages(['smtp_enabled' => 'Turn off '.$label.' in CAPTCHA & security first. It needs working email to let people sign in.']);
                }
            }
        }
        if ($section === 'email-templates' && isset($submitted['template_key'])) {
            $key = $submitted['template_key'];
            $library = $previous['library'] ?? [];
            if (($submitted['create_template'] ?? false) && (isset(EmailTemplates::DEFAULTS[$key]) || isset($library[$key]) || count($library) >= 50)) {
                throw ValidationException::withMessages(['template_key' => 'Use a unique template key. The library accepts up to 50 saved templates.']);
            }
            if (! ($submitted['create_template'] ?? false) && ! isset(EmailTemplates::DEFAULTS[$key]) && ! isset($library[$key])) {
                throw ValidationException::withMessages(['template_key' => 'Choose a saved template to edit.']);
            }
            if ($submitted['delete_template'] ?? false) {
                // A system template that was edited goes back to its built-in text; it cannot be removed.
                if (isset(EmailTemplates::DEFAULTS[$key])) {
                    throw ValidationException::withMessages(['template_key' => 'System templates cannot be deleted. Only custom templates can.']);
                }
                unset($library[$key]);
            } else {
                $library[$key] = [
                    'name' => $submitted['template_name'],
                    'subject' => $submitted['template_subject'],
                    'body' => $submitted['template_body'],
                    // An empty trigger is a choice too: "None" turns the template back into a saved draft.
                    'trigger' => match (true) {
                        isset(EmailTemplates::DEFAULTS[$key]) => $key,
                        array_key_exists('template_trigger', $submitted) => ($submitted['template_trigger'] ?? '') !== '' ? $submitted['template_trigger'] : null,
                        default => $library[$key]['trigger'] ?? null,
                    },
                ];
            }
            if (strlen(json_encode($library, JSON_THROW_ON_ERROR)) > 30000) {
                throw ValidationException::withMessages(['template_body' => 'The template library has reached its storage limit. Shorten this template before saving.']);
            }
            $next = array_replace($previous, ['library' => $library]);
        }
        // A disabled provider must not retain its old credential.
        if ($section === 'captcha' && $next['captcha_provider'] === 'disabled') {
            unset($next['captcha_secret'], $next['site_key']);
            $next['protect_platform_login'] = $next['protect_workspace_login'] = false;
        } elseif ($section === 'captcha') {
            if ((($previous['captcha_provider'] ?? null) !== $next['captcha_provider'] || ($previous['site_key'] ?? null) !== $next['site_key']) && ! isset($submitted['captcha_secret'])) {
                unset($next['captcha_secret']);
            }
            if ((($next['protect_platform_login'] ?? false) || ($next['protect_workspace_login'] ?? false)) && empty($next['captcha_secret'])) {
                throw ValidationException::withMessages(['captcha_secret' => 'Provide the provider secret before enabling sign-in protection.']);
            }
        }
        if ($section === 'gateway' && $next['gateway_mode'] === 'disabled') {
            unset($next['gateway_secret'], $next['webhook_secret'], $next['key_id'], $next['gateway_account_id']);
        } elseif ($section === 'gateway') {
            if (($previous['key_id'] ?? null) !== ($next['key_id'] ?? null) && ! isset($submitted['gateway_secret'])) {
                unset($next['gateway_secret']);
            }
            if ((($previous['gateway_mode'] ?? null) !== $next['gateway_mode'] || ($previous['gateway_account_id'] ?? null) !== ($next['gateway_account_id'] ?? null)) && ! isset($submitted['webhook_secret'])) {
                unset($next['webhook_secret']);
            }
            if ($next['gateway_mode'] === 'live' && (empty($next['gateway_secret']) || empty($next['webhook_secret']))) {
                throw ValidationException::withMessages(['gateway_secret' => 'Live mode requires a Live API secret and a Live webhook signing secret.']);
            }
        }
        $this->store($section, $revision, $next);
        $audit->handle($actor, 'settings.updated', (string) Str::ulid(), changes: ['section' => $section, 'fields' => array_keys($submitted)]);
    }

    /** Changes one part of a section that has no settings page of its own. Its row stays locked while it changes. */
    public function change(string $section, Closure $change): void
    {
        DB::transaction(function () use ($section, $change): void {
            $row = DB::table('platform_settings')->where('section', $section)->lockForUpdate()->first();
            $this->store($section, (int) ($row->revision ?? 0), $change($row ? $this->decode($row->sealed_value) : []));
        }, 3);
    }

    private function store(string $section, int $revision, array $next): void
    {
        $sealed = Crypt::encryptString(json_encode($next, JSON_THROW_ON_ERROR));
        DB::table('platform_settings')->updateOrInsert(['section' => $section], ['sealed_value' => $sealed, 'revision' => $revision + 1, 'updated_at' => now()]);
        Cache::forget('platform_settings:v1:'.$section);
        Cache::forget('atelier:'.config('app.env').':platform_settings:v1:'.$section);
        if (app()->bound('request')) {
            request()->attributes->remove('platform_settings_all');
            request()->attributes->remove('platform_settings_sec:'.$section);
        }
    }

    /**
     * Server-side way back in when email stopped working while a sign-in code was required.
     *
     * @return list<string> the switches that were on
     */
    public function switchOffEmailOtp(RecordPlatformAudit $audit): array
    {
        return DB::transaction(function () use ($audit): array {
            $row = DB::table('platform_settings')->where('section', 'captcha')->lockForUpdate()->first();
            $values = $row ? $this->decode($row->sealed_value) : [];
            $wereOn = array_values(array_intersect_key(self::EMAIL_OTP_SWITCHES, array_filter(array_intersect_key($values, self::EMAIL_OTP_SWITCHES))));
            if ($row === null || $wereOn === []) {
                return [];
            }
            foreach (array_keys(self::EMAIL_OTP_SWITCHES) as $switch) {
                $values[$switch] = false;
            }
            DB::table('platform_settings')->where('section', 'captcha')->update([
                'sealed_value' => Crypt::encryptString(json_encode($values, JSON_THROW_ON_ERROR)), 'revision' => (int) $row->revision + 1, 'updated_at' => now(),
            ]);
            Cache::forget('platform_settings:v1:captcha');
            Cache::forget('atelier:'.config('app.env').':platform_settings:v1:captcha');
            $audit->handle(null, 'settings.updated', (string) Str::ulid(), changes: ['section' => 'captcha', 'fields' => array_keys(self::EMAIL_OTP_SWITCHES), 'via' => 'console']);

            return $wereOn;
        });
    }

    private function decode(string $sealed): array
    {
        return json_decode(Crypt::decryptString($sealed), true, flags: JSON_THROW_ON_ERROR);
    }
}
