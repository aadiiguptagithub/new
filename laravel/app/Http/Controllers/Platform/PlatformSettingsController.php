<?php

namespace App\Http\Controllers\Platform;

use App\Domain\Billing\SaleTax;
use App\Domain\Entitlements\Actions\RunPlanMutation;
use App\Domain\Identity\Models\PlatformUser;
use App\Domain\Identity\Panel;
use App\Domain\Platform\Actions\CronHealth;
use App\Domain\Platform\Actions\DatabaseBackups;
use App\Domain\Platform\Actions\EmailTemplates;
use App\Domain\Platform\Actions\MailDomainCheck;
use App\Domain\Platform\Actions\PlatformSettings;
use App\Domain\Platform\Actions\RecordPlatformAudit;
use App\Domain\Platform\Jobs\TestPlatformSmtp;
use App\Domain\Retention\FreeLimitCountdown;
use App\Domain\Retention\FreeLimitRules;
use App\Domain\Retention\OverLimitList;
use App\Domain\Tenancy\ClientTheme;
use App\Http\Controllers\Controller;
use App\Infrastructure\Billing\RazorpayAccount;
use App\Support\DocumentImage;
use App\Support\GstState;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use RuntimeException;

class PlatformSettingsController extends Controller
{
    public const TITLES = ['general' => 'General settings', 'theme' => 'Theme & Appearance', 'branding' => 'Branding & legal', 'website' => 'Website & landing', 'smtp' => 'SMTP & email', 'captcha' => 'CAPTCHA & security', 'gateway' => 'Payment gateway', 'tax' => 'GST on plans', 'over-limit' => 'Data without a plan', 'email-templates' => 'Email templates', 'cron' => 'Cron & background jobs', 'backup' => 'Backup & restore'];

    public function __construct(private PlatformSettings $settings, private RecordPlatformAudit $audit, private RunPlanMutation $mutations) {}

    public function show(Request $request, string $section): View
    {
        Gate::authorize('manage', PlatformUser::class);
        abort_unless(isset(self::TITLES[$section]), 404);

        $settingsSection = $section === 'theme' ? 'branding' : $section;
        $settings = $this->settings->display($settingsSection);
        $data = ['panel' => Panel::Platform, 'account' => $request->user(), 'section' => $section,
            'title' => self::TITLES[$section], 'settings' => $settings];

        if ($section === 'theme') {
            $rawTheme = (string) ($settings['values']['brand_theme'] ?? 'navy');
            $data['themes'] = ClientTheme::presets();
            $stored = ClientTheme::fromStored($rawTheme);
            $data['currentTheme'] = $stored === ClientTheme::Custom ? ClientTheme::Ivory : $stored;
        }
        if ($section === 'branding') {
            $data['brandThemes'] = ClientTheme::labels();
        }
        if ($section === 'website') {
            $data['websiteDefaults'] = $this->settings->websiteContent();
            $data['websiteLeadCount'] = DB::table('website_leads')->where('status', 'new')->count();
        }

        if ($section === 'smtp') {
            $values = $this->settings->read('smtp');
            $data += ['smtpEndpoints' => config('platform_settings.smtp_endpoints'), 'smtpProviders' => PlatformSettings::SMTP_PROVIDERS,
                // Asks the DNS of the sender's domain, so only when somebody presses the button.
                'inboxChecked' => $request->boolean('inbox_check'), 'inboxCheck' => $request->boolean('inbox_check') ? app(MailDomainCheck::class)->report($values) : null,
                'smtpVerified' => $this->settings->smtpVerified($values), 'smtpConfigured' => $this->settings->smtpScheme($values) !== null,
                'checks' => DB::table('platform_mail_checks')->where('actor_id', $request->user()->id)->latest('id')->limit(10)->get(['public_id', 'status', 'created_at'])];
        }
        if ($section === 'email-templates') {
            $library = EmailTemplates::library($settings['values']);
            $selection = $request->validate(['edit' => ['nullable', 'string', Rule::in(array_keys($library))],
                'preview' => ['nullable', 'string', Rule::in(array_keys($library))], 'add' => ['nullable', 'boolean']]);
            $data += ['templates' => $library, 'editing' => $selection['edit'] ?? null, 'creating' => (bool) ($selection['add'] ?? false),
                'tokens' => array_keys(EmailTemplates::sampleFor(($selection['add'] ?? false) ? '' : ($selection['edit'] ?? ''))),
                'previewKey' => $selection['preview'] ?? null, 'preview' => $library[$selection['preview'] ?? ''] ?? null,
                'previewSample' => EmailTemplates::sampleFor((string) ($selection['preview'] ?? ''))];
        }
        if ($section === 'cron') {
            $health = app(CronHealth::class);
            $data += ['cron' => $health->status(), 'cronTasks' => $health->tasks(), 'connections' => $health->connections(),
                'failedJobs' => $health->failedJobs(), 'setup' => $health->setup()];
        }
        if ($section === 'backup') {
            $backups = app(DatabaseBackups::class);
            $data += ['archives' => $backups->archives(), 'backupConfigured' => $backups->configured(), 'restoreConfigured' => $backups->canRestore(),
                'backupEvents' => DB::table('platform_audit_events')->where('action', 'like', 'backup.%')->latest('id')->limit(10)->get(['action', 'subject', 'created_at'])];
        }

        if ($section === FreeLimitRules::SECTION) {
            $data += ['rules' => app(FreeLimitRules::class), 'overLimit' => app(OverLimitList::class)->page($request), 'mailReady' => $this->settings->mailReady()];
        }

        if ($section === 'email-templates' && $request->header('X-Template-Drawer') === '1') {
            return view('platform.settings.template-drawer', $data);
        }

        return view('platform.settings.show', $data);
    }

    public function update(Request $request, string $section): RedirectResponse
    {
        Gate::authorize('manage', PlatformUser::class);
        $rules = match ($section) {
            'general' => [
                'support_email' => ['required', 'email:rfc', 'max:254'],
                'support_phone' => ['nullable', 'string', 'regex:/\A\+?[0-9 ()-]{7,24}\z/'],
                'display_timezone' => ['required', 'timezone'],
                // Plans, invoices and payments are INR only, so there is nothing else to choose here.
                'default_currency' => ['nullable', 'in:INR'],
                'default_trial_days' => ['nullable', 'integer', 'between:1,60'],
                'default_grace_days' => ['nullable', 'integer', 'between:1,30'],
                'status_notice' => ['nullable', 'string', 'max:180'],
            ],
            'theme' => [
                'theme' => ['required', Rule::in(array_map(fn (ClientTheme $t): string => $t->value, ClientTheme::presets()))],
            ],
            'branding' => [
                'brand_name' => ['required', 'string', 'max:28'],
                'title_suffix' => ['nullable', 'string', 'max:48'],
                'brand_mark' => ['nullable', 'string', 'max:3'],
                'brand_theme' => ['nullable', Rule::in(array_keys(ClientTheme::labels()))],
                'tagline' => ['nullable', 'string', 'max:180'],
                'legal_url' => ['nullable', 'url:https', 'max:255'],
                'privacy_url' => ['nullable', 'url:https', 'max:255'],
                'support_url' => ['nullable', 'url:https', 'max:255'],
                'logo_file' => ['nullable', 'file', 'mimes:png,jpg,jpeg,webp', 'max:2048'],
                'favicon_file' => ['nullable', 'file', 'mimes:png,ico,jpg,jpeg,webp', 'max:512'],
                'signature_file' => ['nullable', 'file', 'mimes:png,jpg,jpeg,webp', 'max:2048'],
                'remove_logo' => ['sometimes', 'boolean'],
                'remove_signature' => ['sometimes', 'boolean'],
                'remove_favicon' => ['sometimes', 'boolean'],
            ],
            'website' => [
                'site_title' => ['nullable', 'string', 'max:70'],
                'meta_description' => ['nullable', 'string', 'max:200'],
                'footer_note' => ['nullable', 'string', 'max:240'],
                'company_name' => ['nullable', 'string', 'max:120'],
                'address' => ['nullable', 'string', 'max:300'],
                'contact_email' => ['nullable', 'email:rfc', 'max:254'],
                'contact_phone' => ['nullable', 'string', 'regex:/\A\+?[0-9 ()-]{7,24}\z/'],
                'whatsapp_number' => ['nullable', 'string', 'regex:/\A\+?[0-9 ]{10,16}\z/'],
            ],
            'smtp' => ['smtp_provider' => ['sometimes', 'required', Rule::in(array_keys(PlatformSettings::SMTP_PROVIDERS))],
                'smtp_host' => ['required', 'string', Rule::in(array_keys(config('platform_settings.smtp_endpoints')))],
                'smtp_port' => ['required', 'integer', 'between:1,65535'], 'smtp_encryption' => ['sometimes', 'required', 'in:tls,ssl,none'],
                'smtp_user' => ['nullable', 'string', 'max:254'], 'smtp_password' => ['nullable', 'string', 'max:512'],
                'smtp_from' => ['sometimes', 'required', 'email:rfc', 'max:254', 'not_regex:/[\r\n]/'],
                'smtp_from_name' => ['sometimes', 'required', 'string', 'max:120', 'not_regex:/[\r\n]/'],
                'smtp_reply_to' => ['nullable', 'email:rfc', 'max:254', 'not_regex:/[\r\n]/'], 'smtp_per_minute' => ['sometimes', 'required', 'integer', 'between:1,600'],
                'smtp_enabled' => ['sometimes', 'boolean'], 'smtp_queue' => ['sometimes', 'boolean']],
            'captcha' => ['captcha_provider' => ['required', 'in:disabled,google-v2,google-v3,turnstile'],
                'site_key' => ['required_unless:captcha_provider,disabled', 'nullable', 'string', 'regex:/\A[A-Za-z0-9_-]{1,250}\z/'],
                'captcha_secret' => ['nullable', 'string', 'max:512'], 'captcha_score' => ['sometimes', 'numeric', 'between:0.1,1'],
                'protect_platform_login' => ['sometimes', 'boolean'], 'protect_workspace_login' => ['sometimes', 'boolean'],
                'require_platform_password' => ['sometimes', 'boolean'],
                'require_platform_email_otp' => ['sometimes', 'boolean'],
                'require_workspace_email_otp' => ['sometimes', 'boolean'],
                'require_registration_email_otp' => ['sometimes', 'boolean']],
            'gateway' => ['gateway_mode' => ['required', 'in:disabled,test,live'],
                'razorpay_enabled' => ['sometimes', 'boolean'],
                'manual_payment_enabled' => ['sometimes', 'boolean'],
                'manual_payment_instructions' => ['nullable', 'string', 'max:2000'],
                'bank_account_holder' => ['nullable', 'string', 'max:120'],
                'bank_name' => ['nullable', 'string', 'max:120'],
                'bank_account_number' => ['nullable', 'string', 'regex:/\A[0-9]{6,20}\z/'],
                'bank_ifsc' => ['nullable', 'string', 'regex:/\A[A-Z]{4}0[A-Z0-9]{6}\z/'],
                'bank_branch' => ['nullable', 'string', 'max:120'],
                'bank_account_type' => ['nullable', 'in:current,savings'],
                'key_id' => ['required_if:gateway_mode,test,live', 'nullable', 'string', 'regex:/\Arzp_(test|live)_[A-Za-z0-9]{1,70}\z/'],
                'gateway_account_id' => ['required_if:gateway_mode,live', 'nullable', 'string', 'regex:/\Aacc_[A-Za-z0-9]{1,40}\z/'],
                'gateway_secret' => ['nullable', 'string', 'max:512'], 'webhook_secret' => ['nullable', 'string', 'max:512']],
            'tax' => ['gst_mode' => ['required', Rule::in([SaleTax::OFF, SaleTax::EXTRA, SaleTax::INCLUDED])],
                'gst_rate' => ['exclude_if:gst_mode,off', 'required', 'string', 'regex:/\A\d{1,2}(?:\.\d{1,2})?\z/', 'numeric', 'gt:0'],
                'gst_gstin' => ['exclude_if:gst_mode,off', 'required', 'string', function (string $attribute, mixed $value, Closure $fail): void {
                    if (GstState::code((string) $value) === null) {
                        $fail('Enter your 15-character GSTIN, for example 27ABCDE1234F1Z5.');
                    }
                }],
                'gst_legal_name' => ['exclude_if:gst_mode,off', 'required', 'string', 'max:160'],
                'gst_address' => ['exclude_if:gst_mode,off', 'required', 'string', 'max:400'],
                'gst_sac' => ['exclude_if:gst_mode,off', 'required', 'string', 'regex:/\A99\d{2,4}\z/']],
            FreeLimitRules::SECTION => ['limit_mode' => ['required', Rule::in([FreeLimitRules::OFF, FreeLimitRules::REMIND, FreeLimitRules::DELETE])],
                'limit_days' => ['required', 'integer', 'between:'.FreeLimitRules::MIN_DAYS.','.FreeLimitRules::MAX_DAYS]],
            'email-templates' => ['template_key' => ['sometimes', 'required', 'string', 'regex:/\A[a-z][a-z0-9-]{1,59}\z/', 'not_in:smtp-test'],
                'template_name' => [Rule::requiredIf(! $request->boolean('delete_template') && ($request->has('template_key') || $request->boolean('create_template'))), 'nullable', 'string', 'max:100'], 'create_template' => ['sometimes', 'boolean'],
                'delete_template' => ['sometimes', 'boolean'],
                'template_trigger' => ['nullable', Rule::in(array_keys(EmailTemplates::TRIGGERS))],
                'template_subject' => [Rule::requiredIf(! $request->boolean('delete_template')), 'nullable', 'string', 'max:140', 'not_regex:/[\r\n]/'],
                'template_body' => [Rule::requiredIf(! $request->boolean('delete_template')), 'nullable', 'string', 'max:4000']],
            'backup' => ['backup_enabled' => ['required', 'boolean'], 'backup_frequency' => ['required', 'in:daily,weekly'], 'backup_retention' => ['required', 'integer', 'between:7,90']],
            default => abort(404),
        };
        if ($section === 'gateway') {
            // People paste these with spaces and in small letters.
            $request->merge(array_map(static fn (string $value): string => strtoupper((string) preg_replace('/\s+/', '', $value)),
                array_filter($request->only(['bank_account_number', 'bank_ifsc']), 'is_string')));
        }
        if ($section === 'tax') {
            $request->merge(['gst_gstin' => strtoupper((string) preg_replace('/\s+/', '', (string) $request->string('gst_gstin')))]);
        }
        $payload = $request->validate(['request_key' => ['required', 'uuid'], 'revision' => ['required', 'integer', 'between:0,2147483647']] + $rules, [
            'bank_account_number.regex' => 'Enter the account number using 6 to 20 digits only.',
            'bank_ifsc.regex' => 'Enter the 11-character IFSC code, for example HDFC0001234.',
            'gst_rate.*' => 'Enter the GST rate in percent, for example 18.',
            'gst_gstin.required' => 'Enter your GSTIN.',
            'gst_legal_name.required' => 'Enter the business name on your GST registration.',
            'gst_address.required' => 'Enter the address on your GST registration.',
            'gst_sac.*' => 'Enter the SAC code: 4 to 6 digits that start with 99.',
        ]);
        if ($section === 'tax' && $payload['gst_mode'] !== SaleTax::OFF && ! Schema::hasColumn('billing_orders', 'tax')) {
            throw ValidationException::withMessages(['gst_mode' => 'Run the latest database update first. GST can be switched on after that.']);
        }
        if ($section === FreeLimitRules::SECTION && $payload['limit_mode'] !== FreeLimitRules::OFF) {
            if (! FreeLimitRules::available()) {
                throw ValidationException::withMessages(['limit_mode' => FreeLimitRules::NOT_READY]);
            }
            if ($payload['limit_mode'] === FreeLimitRules::DELETE && ! app(FreeLimitRules::class)->deletes() && ! $request->boolean('limit_understood')) {
                throw ValidationException::withMessages(['limit_understood' => 'Tick this first: data deleted by this rule cannot be brought back.']);
            }
        }
        if ($section === 'gateway' && $payload['gateway_mode'] !== 'disabled' && ! str_starts_with($payload['key_id'], 'rzp_'.$payload['gateway_mode'].'_')) {
            throw ValidationException::withMessages(['key_id' => 'Use a Razorpay key for the selected mode.']);
        }
        if ($section === 'gateway') {
            $needed = ['bank_account_holder' => 'account holder name', 'bank_name' => 'bank name', 'bank_account_number' => 'account number', 'bank_ifsc' => 'IFSC code'];
            $missing = array_filter($needed, static fn (string $field): bool => trim((string) ($payload[$field] ?? '')) === '', ARRAY_FILTER_USE_KEY);
            if ($missing !== [] && count($missing) < count($needed)) {
                throw ValidationException::withMessages(array_map(static fn (string $label): string => 'Enter the '.$label.' too, or clear all bank details.', $missing));
            }
        }
        if ($section === 'smtp' && $this->settings->smtpScheme($payload) === null) {
            throw ValidationException::withMessages(['smtp_port' => 'Select an approved port and encryption mode for this SMTP host.']);
        }
        if ($section === 'email-templates' && ($payload['delete_template'] ?? false)) {
            if (! isset($payload['template_key'])) {
                throw ValidationException::withMessages(['template_key' => 'Choose a saved template to delete.']);
            }
        } elseif ($section === 'email-templates') {
            if (($payload['create_template'] ?? false) && ! isset($payload['template_key'])) {
                $payload['template_key'] = 'template-'.Str::lower($payload['request_key']);
            }
            // A custom template is sent on its trigger event, so it may only use what that event fills in.
            $key = $payload['template_key'] ?? 'smtp-test';
            $custom = $key !== 'smtp-test' && ! isset(EmailTemplates::DEFAULTS[$key]);
            $trigger = $custom ? (string) ($payload['template_trigger'] ?? '') : '';
            $bindings = EmailTemplates::sampleFor($trigger !== '' ? $trigger : $key);
            $allowed = $bindings === [] ? 'none' : implode(', ', array_map(fn (string $token): string => '{{'.$token.'}}', array_keys($bindings)));
            foreach (['template_subject', 'template_body'] as $field) {
                $remaining = EmailTemplates::render($payload[$field], $bindings);
                if (str_contains($remaining, '{{') || str_contains($remaining, '}}')) {
                    throw ValidationException::withMessages([$field => $trigger !== ''
                        ? 'This trigger event only fills in: '.$allowed.'. Remove the other placeholders or pick another trigger.'
                        : 'Use only the placeholders listed for this template.']);
                }
            }
        }

        $actor = $request->user();
        abort_unless($actor instanceof PlatformUser, 403);
        $mutationPayload = array_diff_key($payload, array_flip(['logo_file', 'favicon_file', 'signature_file'])) + ['section' => $section];
        if ($section === 'branding') {
            foreach (['logo_file', 'favicon_file', 'signature_file'] as $uploadKey) {
                if ($request->hasFile($uploadKey)) {
                    $mutationPayload[$uploadKey.'_hash'] = hash_file('sha256', $request->file($uploadKey)->getRealPath());
                }
            }
        }
        $signature = $section === 'branding' && $request->hasFile('signature_file')
            ? DocumentImage::signature((string) file_get_contents((string) $request->file('signature_file')->getRealPath())) : null;
        if ($signature === null && $section === 'branding' && $request->hasFile('signature_file')) {
            throw ValidationException::withMessages(['signature_file' => 'No signature could be seen in this picture. Upload dark ink on white paper, or a PNG with a clear background.']);
        }
        $this->mutations->handle($actor, $payload['request_key'], 'settings.update', $mutationPayload, function () use ($actor, $payload, $section, $rules, $request, $signature) {
            if ($section === 'theme') {
                $this->settings->update('branding', (int) $payload['revision'], ['brand_theme' => (string) $payload['theme']], $actor->id, $this->audit);

                return ['body' => [], 'status' => 200];
            }
            $values = array_intersect_key($payload, $rules);
            $createdAssets = [];
            if ($section === 'branding') {
                $values = $this->handleBrandAssets($request, $values, $createdAssets, $signature);
            }
            if ($section === FreeLimitRules::SECTION && app(FreeLimitRules::class)->mode() !== $values['limit_mode']) {
                app(FreeLimitCountdown::class)->restart();
            }
            try {
                $this->settings->update($section, (int) $payload['revision'], $values, $actor->id, $this->audit);
            } catch (\Throwable $e) {
                foreach ($createdAssets as $newFile) {
                    if (is_file($newFile)) {
                        @unlink($newFile);
                    }
                }
                throw $e;
            }

            return ['body' => [], 'status' => 200];
        }, PlatformUser::class);

        return redirect()->route('platform.settings.show', $section)->with('status', 'Settings saved.');
    }

    /**
     * @param  list<string>  $createdAssets
     */
    private function handleBrandAssets(Request $request, array $values, array &$createdAssets = [], ?string $signature = null): array
    {
        unset($values['logo_file'], $values['favicon_file'], $values['signature_file'], $values['remove_logo'], $values['remove_favicon'], $values['remove_signature']);
        $current = $this->settings->read('branding');
        $dir = storage_path('app/branding');
        if (! is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        foreach (['logo' => 'logo_file', 'favicon' => 'favicon_file', 'signature' => 'signature_file'] as $kind => $inputName) {
            $pathKey = $kind.'_path';
            $existing = $current[$pathKey] ?? null;
            if ($request->boolean('remove_'.$kind)) {
                if (is_string($existing) && $existing !== '') {
                    $oldPath = $dir.'/'.$existing;
                    DB::afterCommit(static function () use ($oldPath): void {
                        if (is_file($oldPath)) {
                            @unlink($oldPath);
                        }
                    });
                }
                $values[$pathKey] = null;

                continue;
            }
            if ($request->hasFile($inputName)) {
                $file = $request->file($inputName);
                $ext = $kind === 'signature' ? 'png' : strtolower($file->extension() ?: 'png');
                $filename = $kind.'-'.strtolower((string) Str::ulid()).'.'.$ext;
                // A signature is saved cut out, on a clear background; the other pictures as they were uploaded.
                $kind === 'signature' ? file_put_contents($dir.'/'.$filename, (string) $signature) : $file->move($dir, $filename);
                $createdAssets[] = $dir.'/'.$filename;
                if (is_string($existing) && $existing !== '') {
                    $oldPath = $dir.'/'.$existing;
                    DB::afterCommit(static function () use ($oldPath): void {
                        if (is_file($oldPath)) {
                            @unlink($oldPath);
                        }
                    });
                }
                $values[$pathKey] = $filename;
                $values['asset_v'] = (int) ($current['asset_v'] ?? 0) + 1;
            }
        }

        return $values;
    }

    public function testMail(Request $request): RedirectResponse
    {
        Gate::authorize('manage', PlatformUser::class);
        $data = $request->validate(['request_key' => ['required', 'uuid']]);
        $actor = $request->user();
        abort_unless($actor instanceof PlatformUser, 403);
        $result = $this->mutations->handle($actor, $data['request_key'], 'settings.smtp-test', [], function () use ($actor, $request) {
            $values = $this->settings->read('smtp');
            if ($this->settings->smtpScheme($values) === null) {
                if ($request->expectsJson()) {
                    abort(409, 'Save an approved SMTP endpoint before running a test.');
                }
                throw ValidationException::withMessages([
                    'smtp_host' => 'Save an approved SMTP endpoint before running a test.',
                ]);
            }
            $check = (string) Str::ulid();
            $queued = (bool) ($values['smtp_queue'] ?? true);
            DB::table('platform_mail_checks')->insert(['public_id' => $check, 'actor_id' => $actor->id,
                'configuration_key' => $this->settings->smtpConfigurationKey($values), 'created_at' => now(), 'updated_at' => now()]);
            $this->audit->handle($actor->id, 'settings.smtp-test-queued', $check);
            if ($queued) {
                TestPlatformSmtp::dispatch($check);
            } else {
                DB::afterCommit(function () use ($check): void {
                    $job = new TestPlatformSmtp($check);
                    try {
                        $job->handle($this->settings);
                    } catch (RuntimeException) {
                        $job->failed();
                    }
                });
            }

            return ['body' => ['queued' => $queued], 'status' => 201];
        }, PlatformUser::class);

        return redirect()->route('platform.settings.show', 'smtp')->with('status', ($result['body']['queued'] ?? true)
            ? 'SMTP test queued for your verified address.' : 'SMTP check finished. See the delivery status below.');
    }

    public function checkGateway(Request $request): RedirectResponse
    {
        Gate::authorize('manage', PlatformUser::class);
        $request->validate(['request_key' => ['required', 'uuid']]);
        $actor = $request->user();
        abort_unless($actor instanceof PlatformUser, 403);

        $values = $this->settings->read('gateway');
        $mode = (string) ($values['gateway_mode'] ?? 'disabled');
        $keyId = (string) ($values['key_id'] ?? '');
        $secret = (string) ($values['gateway_secret'] ?? '');

        if (! in_array($mode, ['test', 'live'], true) || $keyId === '' || $secret === '') {
            throw ValidationException::withMessages([
                'key_id' => 'Save an active Razorpay mode, Key ID and API secret before checking the gateway.',
            ]);
        }

        $account = new RazorpayAccount(
            $keyId,
            $secret,
            is_string($values['gateway_account_id'] ?? null) ? $values['gateway_account_id'] : null,
            is_string($values['webhook_secret'] ?? null) ? $values['webhook_secret'] : null,
            [],
            $mode,
        );

        $status = 0;
        $ok = false;
        try {
            $response = $account->client()->get('orders', ['count' => 1]);
            $status = $response->status();
            $ok = $response->successful() && is_array($response->json('items'));
        } catch (ConnectionException) {
            $status = 0;
            $ok = false;
        }

        $this->audit->handle($actor->id, 'settings.gateway-checked', $actor->public_id, changes: [
            'mode' => $mode,
            'verified' => $ok,
            'http_status' => $status,
        ]);

        if (! $ok) {
            throw ValidationException::withMessages([
                'key_id' => $status > 0
                    ? "Razorpay API check failed (HTTP {$status}). Verify your saved Key ID and API secret."
                    : 'Could not reach Razorpay API. Check network connectivity and try again.',
            ]);
        }

        return redirect()->route('platform.settings.show', 'gateway')
            ->with('status', 'Razorpay '.ucfirst($mode).' API credentials verified.');
    }
}
