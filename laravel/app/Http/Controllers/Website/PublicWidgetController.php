<?php

namespace App\Http\Controllers\Website;

use App\Domain\Crm\LeadDirectory;
use App\Domain\Crm\LeadForms;
use App\Domain\Crm\LeadFormSchema;
use App\Domain\Crm\LeadIntake;
use App\Domain\Crm\LeadSource;
use App\Domain\Crm\WidgetDesigns;
use App\Domain\Entitlements\PlanConflict;
use App\Domain\Integrations\IntegrationPlan;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use App\Support\FriendlyUrl;
use App\Support\StudioName;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class PublicWidgetController extends Controller
{
    public const DAILY_ENQUIRIES_PER_WORKSPACE = 2000;

    /** A big office, or a mobile operator, can be one network for many visitors. */
    public const DAILY_ENQUIRIES_PER_NETWORK = 200;

    public function show(Request $request, string $form, LeadForms $forms, LeadFormSchema $schema): View
    {
        return $this->page($request, $this->published($forms, $form), $schema);
    }

    /**
     * The hosted form page. $extra carries what a refused submission sends back: the messages and what was typed.
     *
     * @param  array<string, mixed>  $extra
     */
    private function page(Request $request, object $published, LeadFormSchema $schema, array $extra = []): View
    {
        $request->attributes->set('widget_origins', $this->allowedOrigins($published, $schema));
        $appearance = $published->appearance === null ? [] : json_decode($published->appearance, true, flags: JSON_THROW_ON_ERROR);
        $widget = ['button' => $appearance['button'] ?? 'Submit enquiry'] + WidgetDesigns::form($published);
        $savedPalettes = WidgetDesigns::tenantPalettes((int) $published->tenant_id);
        $slug = $appearance['slug'] ?? Str::slug($published->title);

        return view('website.widget', [
            'form' => $published,
            'studioName' => StudioName::of((int) $published->tenant_id),
            'friendlyForm' => FriendlyUrl::id($published->public_id, $slug ?: $published->title),
            'hasCustomPalette' => ($savedPalettes[$widget['design']] ?? []) !== [],
            'widget' => $widget,
            'appearance' => $appearance,
            'requestKey' => (string) Str::uuid(),
        ] + $extra);
    }

    /**
     * What the visitor typed, as plain text only, to put back into the form after a refusal.
     *
     * @return array{name: string, phone: string, email: string, consent: bool, answers: array<string, string>}
     */
    private function typed(Request $request): array
    {
        $text = static fn (mixed $value): string => is_scalar($value) ? Str::limit((string) $value, 4000, '') : '';
        $answers = [];
        foreach (is_array($request->input('answers')) ? $request->input('answers') : [] as $key => $value) {
            $answers[(string) $key] = $text($value);
        }

        return [
            'name' => $text($request->input('name')),
            'phone' => $text($request->input('phone')),
            'email' => $text($request->input('email')),
            'consent' => $request->boolean('consent'),
            'answers' => $answers,
        ];
    }

    public function paletteCss(string $form, LeadForms $forms): Response
    {
        $published = $this->published($forms, $form);
        $css = WidgetDesigns::renderCss(WidgetDesigns::tenantPalettes((int) $published->tenant_id), WidgetDesigns::form($published)['design']);

        return response($css, 200, [
            'Content-Type' => 'text/css; charset=UTF-8',
        ]);
    }

    public function preflight(Request $request, string $form, LeadForms $forms, LeadFormSchema $schema): Response
    {
        $published = $this->published($forms, $form);
        $allowed = $this->allowedOrigins($published, $schema);
        $origin = $request->header('Origin');
        $selfOrigin = $request->getSchemeAndHttpHost();
        if ($origin === null || ($origin !== $selfOrigin && ! in_array($origin, $allowed, true))) {
            return response('', 403);
        }

        return response('', 204, [
            'Access-Control-Allow-Origin' => $origin,
            'Access-Control-Allow-Methods' => 'POST, OPTIONS',
            'Access-Control-Allow-Headers' => 'Content-Type, Accept',
            'Access-Control-Max-Age' => '600',
            'Vary' => 'Origin',
        ]);
    }

    public function popupScript(string $form, LeadForms $forms): Response
    {
        $published = $this->published($forms, $form);
        $appearance = $published->appearance === null ? [] : json_decode($published->appearance, true, flags: JSON_THROW_ON_ERROR);
        $slug = $appearance['slug'] ?? Str::slug($published->title);
        $friendly = FriendlyUrl::id($published->public_id, $slug ?: $published->title);
        $savedPalettes = WidgetDesigns::tenantPalettes((int) $published->tenant_id);
        $widget = WidgetDesigns::form($published);

        $config = [
            'id' => $published->public_id,
            'friendly' => $friendly,
            'slug' => $slug,
            'colors' => WidgetDesigns::resolvedPalettes($savedPalettes)[$widget['design']],
            'vars' => (object) WidgetDesigns::vars($savedPalettes, $widget['design']),
            'css' => WidgetDesigns::css($widget['design']),
            'intro' => $appearance['intro'] ?? 'Share your project details and our interior team will get back with a tailored estimate.',
            'success' => $appearance['success'] ?? 'Thank you! Your enquiry has been received. Our design team will contact you shortly.',
            'triggerMode' => $appearance['trigger_mode'] ?? 'button',
            'triggerLabel' => $appearance['trigger_label'] ?? $widget['button'],
            'submitUrl' => route('public.widget.submit', $published->public_id),
            'hostedUrl' => route('public.widget.show', $friendly),
        ] + $widget;

        $js = $this->buildPopupJavascript($config);

        return response($js, 200, [
            'Content-Type' => 'application/javascript; charset=UTF-8',
            'Cross-Origin-Resource-Policy' => 'cross-origin',
            'Cache-Control' => 'no-store, private',
        ]);
    }

    public function submit(
        Request $request,
        string $form,
        LeadForms $forms,
        LeadFormSchema $schema,
        LeadDirectory $leads,
        TenantContext $context,
    ): JsonResponse|RedirectResponse|Response {
        abort_if(strlen($request->getContent()) > 131072, 413);
        $published = $this->published($forms, $form);
        $allowed = $this->allowedOrigins($published, $schema);
        $origin = $request->header('Origin');
        $selfOrigin = $request->getSchemeAndHttpHost();
        $secFetchSite = $request->header('Sec-Fetch-Site');
        if ($origin === 'null' && $secFetchSite === 'same-origin') {
            $origin = $selfOrigin;
        }
        if ($origin !== null) {
            abort_unless($origin === $selfOrigin || in_array($origin, $allowed, true), 403);
        } elseif ($allowed !== [] && $secFetchSite !== 'same-origin') {
            abort(403);
        }

        $corsHeaders = ($origin !== null && ($origin === $selfOrigin || in_array($origin, $allowed, true)))
            ? ['Access-Control-Allow-Origin' => $origin, 'Vary' => 'Origin']
            : [];

        try {
            if ($request->filled('website_url')) {
                throw ValidationException::withMessages(['consent' => 'Automated submission rejected.']);
            }
            $renderedAt = $request->input('_rendered_at');
            if (is_numeric($renderedAt) && (now()->timestamp - (int) $renderedAt) < 2) {
                throw ValidationException::withMessages(['consent' => 'Please review the form before submitting.']);
            }

            $dailyCapKey = 'atelier:'.config('app.env').':widget-tenant-day:'.$published->tenant_id;
            $ipCapKey = 'atelier:'.config('app.env').':widget-tenant-ip-day:'.$published->tenant_id.':'.hash('sha256', (string) $request->ip());
            // One network may send a limited number a day, so it cannot use up the allowance
            // that every other visitor of this workspace's forms depends on.
            if (RateLimiter::tooManyAttempts($ipCapKey, self::DAILY_ENQUIRIES_PER_NETWORK)) {
                abort(429, 'Too many enquiries were sent from this network today. Please try again tomorrow.');
            }
            if (RateLimiter::tooManyAttempts($dailyCapKey, self::DAILY_ENQUIRIES_PER_WORKSPACE)) {
                abort(429, 'Daily enquiry limit reached for this workspace.');
            }

            $phone = $request->input('phone');
            if (is_string($phone)) {
                $request->merge(['phone' => preg_replace('/[ ().-]/', '', $phone)]);
            }
            // The popup script keeps bookkeeping of its own next to the attribution ("_exp", a number). It is not
            // an answer of the visitor, so it must not get the whole enquiry refused.
            $sentAttribution = $request->input('attribution');
            if (is_array($sentAttribution)) {
                $request->merge(['attribution' => array_filter($sentAttribution, static fn (int|string $key): bool => ! str_starts_with((string) $key, '_'), ARRAY_FILTER_USE_KEY)]);
            }

            $attributionRules = array_fill_keys(LeadSource::ATTRIBUTION, ['nullable', 'string', 'regex:/\A[A-Za-z0-9][A-Za-z0-9._:-]{0,79}\z/']);
            $input = $request->validate([
                'name' => ['required', 'string', 'max:120'],
                'email' => ['required_without:phone', 'nullable', 'email:rfc', 'max:254'],
                'phone' => ['required_without:email', 'nullable', 'regex:/\A\+?[0-9]{7,15}\z/'],
                'consent' => ['accepted'],
                'request_key' => ['required', 'uuid'],
                'source' => ['nullable', Rule::enum(LeadSource::class)],
                'answers' => ['nullable', 'array'],
                'page_url' => ['nullable', 'string', 'max:1200'],
                'page_title' => ['nullable', 'string', 'max:160'],
                'landing_page' => ['nullable', 'string', 'max:1200'],
                'referrer' => ['nullable', 'string', 'max:1200'],
                'attribution' => ['nullable', 'array'],
                'attribution.*' => ['nullable', 'string', 'max:2500'],
                'tenant_id' => ['prohibited'],
                'status_id' => ['prohibited'],
                'client_id' => ['prohibited'],
                'project_id' => ['prohibited'],
                'converted_at' => ['prohibited'],
            ] + $attributionRules);

            $cleanAttribution = $this->sanitizeWidgetAttribution($input['attribution'] ?? []);
            $source = isset($input['source'])
                ? LeadSource::from($input['source'])
                : $this->resolveWidgetLeadSource($cleanAttribution);
            foreach (LeadSource::ATTRIBUTION as $field) {
                if (isset($input[$field]) && ! $source->supports($field)) {
                    throw ValidationException::withMessages([$field => 'This attribution field does not apply to the selected lead source.']);
                }
            }

            $fields = json_decode($published->fields, true, flags: JSON_THROW_ON_ERROR);
            $appearance = $published->appearance === null ? [] : (json_decode($published->appearance, true) ?: []);
            $answers = $schema->answers($fields, $input['answers'] ?? []);
            // A-09: Count against the tenant daily cap only after validation succeeds
            RateLimiter::hit($dailyCapKey, 86400);
            RateLimiter::hit($ipCapKey, 86400);
            $key = strtolower($input['request_key']);

            $resolvedPageUrl = $this->resolveSubmittedPageUrl($request, $input['page_url'] ?? null, $origin, $selfOrigin);
            $resolvedLanding = $this->cleanHttpUrl($input['landing_page'] ?? ($cleanAttribution['landing_page'] ?? null)) ?? $resolvedPageUrl;
            $resolvedReferrer = $this->cleanHttpUrl($input['referrer'] ?? ($cleanAttribution['referrer'] ?? null));
            $siteDomain = $resolvedPageUrl !== null ? strtolower((string) parse_url($resolvedPageUrl, PHP_URL_HOST)) : '';
            $mappedAnswers = $this->extractProfileFromAnswers($fields, $answers, $appearance);

            $customUrlParamsJson = $this->extractCustomUrlParamsJson($cleanAttribution['custom_params'] ?? null, $resolvedLanding, $resolvedPageUrl);

            $intakePayload = array_filter([
                'source_platform' => 'WIDGET',
                'form_name' => Str::limit((string) $published->title, 140, ''),
                'site_domain' => $siteDomain !== '' ? Str::limit($siteDomain, 140, '') : null,
                'website_page' => $resolvedPageUrl,
                'page_title' => isset($input['page_title']) && trim($input['page_title']) !== '' ? Str::limit(trim($input['page_title']), 160, '') : null,
                'landing_page' => $resolvedLanding,
                'referrer' => $resolvedReferrer,
                'traffic' => $this->resolveWidgetTraffic($source, $cleanAttribution),
                'contact_permission' => 'recorded',
                'whatsapp' => $mappedAnswers['whatsapp'],
                'service' => $mappedAnswers['service'],
                'property_type' => $mappedAnswers['property_type'],
                'property_area' => $mappedAnswers['property_area'],
                'company' => $mappedAnswers['company'],
                'budget' => $mappedAnswers['budget'],
                'city' => $mappedAnswers['city'],
                'property_address' => $mappedAnswers['property_address'],
                'property_lat' => $mappedAnswers['property_lat'],
                'property_lng' => $mappedAnswers['property_lng'],
                'utm_source' => $cleanAttribution['utm_source'] ?? null,
                'utm_medium' => $cleanAttribution['utm_medium'] ?? null,
                'utm_campaign' => $cleanAttribution['utm_campaign'] ?? ($cleanAttribution['campaign_name'] ?? null),
                'utm_id' => $cleanAttribution['utm_id'] ?? null,
                'utm_term' => $cleanAttribution['utm_term'] ?? null,
                'utm_content' => $cleanAttribution['utm_content'] ?? ($cleanAttribution['ad_name'] ?? null),
                'campaign_name' => $cleanAttribution['campaign_name'] ?? null,
                'ad_set_name' => $cleanAttribution['ad_set_name'] ?? null,
                'ad_name' => $cleanAttribution['ad_name'] ?? null,
                'site_source_name' => $cleanAttribution['site_source_name'] ?? null,
                'gclid' => $cleanAttribution['gclid'] ?? null,
                'gbraid' => $cleanAttribution['gbraid'] ?? null,
                'wbraid' => $cleanAttribution['wbraid'] ?? null,
                'dclid' => $cleanAttribution['dclid'] ?? null,
                'msclkid' => $cleanAttribution['msclkid'] ?? null,
                'ttclid' => $cleanAttribution['ttclid'] ?? null,
                'li_fat_id' => $cleanAttribution['li_fat_id'] ?? null,
                'gad_source' => $cleanAttribution['gad_source'] ?? null,
                'gad_campaignid' => $cleanAttribution['gad_campaignid'] ?? ($cleanAttribution['campaign_id'] ?? null),
                'adgroupname' => $cleanAttribution['adgroupname'] ?? ($cleanAttribution['ad_set_name'] ?? null),
                'adgroupid' => $cleanAttribution['adgroupid'] ?? ($cleanAttribution['ad_group_id'] ?? null),
                'creative' => $cleanAttribution['creative'] ?? ($cleanAttribution['ad_id'] ?? null),
                'keyword' => $cleanAttribution['keyword'] ?? ($cleanAttribution['utm_term'] ?? null),
                'matchtype' => $cleanAttribution['matchtype'] ?? null,
                'network' => $cleanAttribution['network'] ?? null,
                'device' => $cleanAttribution['device'] ?? null,
                'devicemodel' => $cleanAttribution['devicemodel'] ?? null,
                'target' => $cleanAttribution['target'] ?? null,
                'placement' => $cleanAttribution['placement'] ?? null,
                'extension' => $cleanAttribution['extension'] ?? null,
                'fbclid' => $cleanAttribution['fbclid'] ?? null,
                'fbc' => $cleanAttribution['fbc'] ?? null,
                'fbp' => $cleanAttribution['fbp'] ?? null,
                'custom_url_params' => $customUrlParamsJson,
            ], fn ($v): bool => $v !== null && $v !== '');

            $details = [
                'name' => $input['name'],
                'email' => isset($input['email']) ? Str::lower($input['email']) : null,
                'phone' => $input['phone'] ?? null,
                'source' => $source->value,
                'form_id' => $source->supports('form_id') ? ($input['form_id'] ?? $published->public_id) : null,
            ];
            if ($mappedAnswers['requirements'] !== null) {
                $details['requirements'] = $mappedAnswers['requirements'];
            }
            foreach (['campaign_id', 'ad_set_id', 'ad_group_id', 'ad_id'] as $attr) {
                if (isset($input[$attr])) {
                    $details[$attr] = $input[$attr];
                } elseif (isset($cleanAttribution[$attr]) && $source->supports($attr) && preg_match('/\A[A-Za-z0-9][A-Za-z0-9._:-]{0,79}\z/', $cleanAttribution[$attr])) {
                    $details[$attr] = $cleanAttribution[$attr];
                }
            }

            $context->set((int) $published->tenant_id);
            try {
                $encodedIntake = LeadIntake::encode($intakePayload);
                if ($encodedIntake !== null) {
                    $details['intake'] = $encodedIntake;
                }
                $activityMeta = array_filter([
                    'provider' => 'widget',
                    'source_platform' => 'WIDGET',
                    'form_id' => (string) $published->public_id,
                    'form_name' => (string) $published->title,
                    'site_domain' => $siteDomain ?: null,
                    'page_url' => $resolvedPageUrl,
                    'landing_page' => $resolvedLanding,
                    'referrer' => $resolvedReferrer,
                    'utm_source' => $cleanAttribution['utm_source'] ?? null,
                    'utm_medium' => $cleanAttribution['utm_medium'] ?? null,
                    'utm_campaign' => $cleanAttribution['utm_campaign'] ?? null,
                    'gclid' => $cleanAttribution['gclid'] ?? null,
                    'fbclid' => $cleanAttribution['fbclid'] ?? null,
                ], fn ($v): bool => $v !== null && $v !== '');

                $lead = DB::transaction(function () use ($leads, $published, $details, $answers, $key, $activityMeta): object {
                    $lead = $leads->record($details, 'widget:'.$published->public_id.':'.$key, null, deduplicate: true, routingFields: $answers, publicSubmission: true);
                    $submissionKey = hash('sha256', 'widget:'.$published->public_id.':'.$key);
                    $fingerprint = hash('sha256', json_encode($answers, JSON_THROW_ON_ERROR));
                    $existing = DB::table('lead_form_responses')
                        ->where('tenant_id', $published->tenant_id)
                        ->where('submission_key', $submissionKey)
                        ->first(['fingerprint']);
                    if ($existing !== null) {
                        if (! hash_equals($existing->fingerprint, $fingerprint)) {
                            throw new PlanConflict('This submission key is already in use for a different enquiry.');
                        }

                        return $lead;
                    }
                    if ($answers !== []) {
                        DB::table('lead_form_responses')->insert([
                            'tenant_id' => $published->tenant_id,
                            'lead_id' => $lead->id,
                            'version_id' => $published->version_id,
                            'submission_key' => $submissionKey,
                            'fingerprint' => $fingerprint,
                            'answers' => json_encode($answers, JSON_THROW_ON_ERROR),
                            'created_at' => now(),
                        ]);
                    }
                    $leads->activity($lead, null, 'widget.submitted', details: $activityMeta);

                    return $lead;
                }, 3);
            } finally {
                $context->clear();
            }

        } catch (ValidationException $e) {
            if ($request->expectsJson() && $corsHeaders !== []) {
                return response()->json([
                    'message' => $e->getMessage(),
                    'errors' => $e->errors(),
                ], $e->status, $corsHeaders);
            }
            if (! $request->expectsJson()) {
                // This host keeps no session, so a redirect would lose the messages and everything typed.
                return response($this->page($request, $published, $schema, [
                    'formErrors' => array_values(array_unique(array_merge(...array_values($e->errors())))),
                    'refused' => array_keys($e->errors()),
                    'typed' => $this->typed($request),
                ]), 422);
            }
            throw $e;
        } catch (PlanConflict $e) {
            if ($request->expectsJson() && $corsHeaders !== []) {
                return response()->json(['message' => $e->getMessage()], 409, $corsHeaders);
            }
            throw $e;
        }

        if ($request->expectsJson()) {
            // No lead ID: it would tell a stranger whether, and since when, this contact is a customer.
            return response()->json([
                'received' => true,
                'reference' => substr(hash('sha256', 'widget-receipt:'.$published->public_id.':'.$key), 0, 12),
            ], 201, $corsHeaders);
        }

        return redirect()->route('public.widget.show', ['form' => $form, 'submitted' => '1']);
    }

    public function showStudio(Request $request, string $studio, string $form, LeadForms $forms, LeadFormSchema $schema): View
    {
        return $this->show($request, $form, $forms, $schema);
    }

    public function submitStudio(
        Request $request,
        string $studio,
        string $form,
        LeadForms $forms,
        LeadFormSchema $schema,
        LeadDirectory $leads,
        TenantContext $context,
    ): JsonResponse|RedirectResponse|Response {
        return $this->submit($request, $form, $forms, $schema, $leads, $context);
    }

    private function published(LeadForms $forms, string $form): object
    {
        $query = $forms->latest()->join('tenants as tenant', 'tenant.id', '=', 'form.tenant_id')
            ->where('tenant.status', 'active')
            ->where('form.kind', 'lead');

        $published = FriendlyUrl::where($query, $form, 'form')->firstOrFail();
        abort_if(IntegrationPlan::onHold((int) $published->tenant_id), 404);

        return $published;
    }

    private function allowedOrigins(object $published, LeadFormSchema $schema): array
    {
        $stored = json_decode($published->origins, true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($stored)) {
            return [];
        }

        $normalized = array_map(static fn (mixed $origin): string => is_string($origin) ? trim($origin) : '', $stored);
        $safe = array_values(array_filter($normalized, static function (string $origin): bool {
            if ($origin === '') {
                return false;
            }
            if (preg_match('/\Ahttps:\/\/[a-z0-9]+(?:[.-][a-z0-9]+)*(?::[1-9][0-9]{0,4})?\z/', $origin) === 1) {
                return true;
            }

            return app()->environment(['local', 'testing'])
                && preg_match('/\Ahttp:\/\/(?:localhost|127\.0\.0\.1|[a-z0-9.-]+\.test)(?::[1-9][0-9]{0,4})?\z/', $origin) === 1;
        }));

        return $safe === [] ? [] : $schema->origins(implode("\n", array_slice($safe, 0, 10)));
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array<string, string>
     */
    private function sanitizeWidgetAttribution(array $raw): array
    {
        $allowed = [
            'utm_source', 'utm_medium', 'utm_campaign', 'utm_id', 'utm_term', 'utm_content',
            'gclid', 'gbraid', 'wbraid', 'dclid', 'msclkid', 'ttclid', 'li_fat_id',
            'gad_source', 'gad_campaignid',
            'campaign_id', 'campaignid', 'campaign_name',
            'ad_group_id', 'adgroupid', 'adgroupname',
            'ad_set_id', 'adset_id', 'adsetid', 'ad_set_name', 'adset_name',
            'ad_id', 'ad_name', 'creative',
            'keyword', 'term', 'matchtype', 'network', 'device', 'devicemodel',
            'target', 'placement', 'site_source_name', 'extension',
            'fbclid', 'fbc', 'fbp', 'landing_page', 'referrer', 'custom_params',
        ];
        $maxLengths = [
            'landing_page' => 1200,
            'referrer' => 1200,
            'custom_params' => 2400,
            'fbclid' => 500,
            'fbc' => 550,
            'fbp' => 240,
            'gclid' => 300,
            'gbraid' => 300,
            'wbraid' => 300,
            'dclid' => 300,
            'msclkid' => 300,
            'ttclid' => 300,
            'li_fat_id' => 300,
            'utm_source' => 120,
            'utm_medium' => 120,
            'utm_campaign' => 160,
            'utm_id' => 120,
            'utm_term' => 160,
            'utm_content' => 160,
            'campaign_name' => 180,
            'ad_set_name' => 180,
            'adset_name' => 180,
            'ad_name' => 180,
            'site_source_name' => 40,
            'gad_source' => 40,
            'gad_campaignid' => 80,
            'campaign_id' => 80,
            'campaignid' => 80,
            'adgroupid' => 80,
            'ad_group_id' => 80,
            'ad_set_id' => 80,
            'adset_id' => 80,
            'adsetid' => 80,
            'adgroupname' => 160,
            'ad_id' => 80,
            'creative' => 80,
            'matchtype' => 40,
            'network' => 40,
            'device' => 40,
            'devicemodel' => 120,
            'target' => 120,
            'placement' => 160,
            'extension' => 120,
            'keyword' => 200,
            'term' => 160,
        ];
        $clean = [];
        foreach ($allowed as $key) {
            $val = $raw[$key] ?? null;
            if (is_scalar($val)) {
                $trimmed = trim((string) $val);
                if ($trimmed !== '' && preg_match('/\A\{\{?[^}]+\}?\}\z/', $trimmed) !== 1) {
                    $clean[$key] = Str::limit($trimmed, $maxLengths[$key], '');
                }
            }
        }
        foreach ([
            'campaign_id' => ['gad_campaignid', 'campaignid'],
            'ad_group_id' => ['adgroupid'],
            'ad_set_id' => ['adset_id', 'adsetid'],
            'ad_set_name' => ['adset_name'],
            'ad_id' => ['creative'],
            'utm_term' => ['keyword', 'term'],
        ] as $canonical => $aliases) {
            if (! isset($clean[$canonical])) {
                foreach ($aliases as $alias) {
                    if (isset($clean[$alias])) {
                        $clean[$canonical] = Str::limit($clean[$alias], $maxLengths[$canonical], '');
                        break;
                    }
                }
            }
        }

        // Auto-fill Meta numeric Campaign / AdSet / Ad IDs from utm_id / utm_campaign / utm_term / utm_content
        $isMetaTraffic = ! empty($clean['fbclid'])
            || ! empty($clean['fbc'])
            || ! empty($clean['site_source_name'])
            || preg_match('/facebook|instagram|meta|\A(?:fb|ig|msg|an)\z/i', (string) ($clean['utm_source'] ?? '')) === 1;
        if ($isMetaTraffic) {
            if (! isset($clean['campaign_id'])) {
                foreach (['utm_id', 'utm_campaign'] as $cKey) {
                    if (isset($clean[$cKey]) && preg_match('/\A\d{8,25}\z/', $clean[$cKey]) === 1) {
                        $clean['campaign_id'] = $clean[$cKey];
                        break;
                    }
                }
            }
            if (! isset($clean['ad_set_id']) && isset($clean['utm_term']) && preg_match('/\A\d{8,25}\z/', $clean['utm_term']) === 1) {
                $clean['ad_set_id'] = $clean['utm_term'];
            }
            if (! isset($clean['ad_id']) && isset($clean['utm_content']) && preg_match('/\A\d{8,25}\z/', $clean['utm_content']) === 1) {
                $clean['ad_id'] = $clean['utm_content'];
            }
        } elseif (! isset($clean['campaign_id']) && isset($clean['utm_id']) && preg_match('/\A[A-Za-z0-9][A-Za-z0-9._:-]{2,79}\z/', $clean['utm_id']) === 1) {
            $clean['campaign_id'] = $clean['utm_id'];
        }

        if (! isset($clean['fbc']) && isset($clean['fbclid'])) {
            $clean['fbc'] = Str::limit('fb.1.'.now()->timestamp.'.'.$clean['fbclid'], 550, '');
        }

        return $clean;
    }

    /**
     * Extract non-standard custom query parameters into a safe JSON map (max 25 keys).
     */
    private function extractCustomUrlParamsJson(?string $rawCustomJson, ?string $landingUrl, ?string $pageUrl): ?string
    {
        $knownKeys = array_flip([
            'utm_source', 'utm_medium', 'utm_campaign', 'utm_id', 'utm_term', 'utm_content',
            'gclid', 'gbraid', 'wbraid', 'dclid', 'msclkid', 'ttclid', 'li_fat_id',
            'fbclid', 'fbc', 'fbp', 'gad_source', 'gad_campaignid',
            'campaign_id', 'campaignid', 'campaign_name', 'ad_group_id', 'adgroupid', 'adgroupname',
            'ad_set_id', 'adset_id', 'adsetid', 'ad_set_name', 'adset_name', 'ad_id', 'ad_name', 'creative',
            'keyword', 'term', 'matchtype', 'network', 'device', 'devicemodel', 'target', 'placement',
            'site_source_name', 'extension', 'page_url', 'submitted', 'page', 'per_page', 'tab', 'view',
            'sort', 'preview', 's', 'p', 'replytocom', 'ver', 'code', 'state',
        ]);
        $custom = [];
        if ($rawCustomJson !== null && $rawCustomJson !== '') {
            $decoded = json_decode($rawCustomJson, true);
            if (is_array($decoded)) {
                foreach ($decoded as $k => $v) {
                    if (is_string($k) && is_scalar($v)) {
                        $custom[$k] = (string) $v;
                    }
                }
            }
        }
        foreach ([$landingUrl, $pageUrl] as $candidateUrl) {
            if (! is_string($candidateUrl) || $candidateUrl === '') {
                continue;
            }
            $qs = (string) parse_url($candidateUrl, PHP_URL_QUERY);
            if ($qs === '') {
                continue;
            }
            parse_str($qs, $parsed);
            foreach ($parsed as $qk => $qv) {
                if (is_string($qk) && is_scalar($qv) && ! isset($custom[$qk])) {
                    $custom[$qk] = (string) $qv;
                }
            }
        }
        $filtered = [];
        foreach ($custom as $rawKey => $rawVal) {
            if (count($filtered) >= 25) {
                break;
            }
            $ck = Str::limit(trim($rawKey), 64, '');
            $cv = Str::limit(trim($rawVal), 200, '');
            $lower = strtolower($ck);
            if ($ck === '' || $cv === '' || isset($knownKeys[$lower]) || preg_match('/\A\{\{?[^}]+\}?\}\z/', $cv) === 1) {
                continue;
            }
            if (preg_match('/password|passwd|secret|token|nonce|csrf|otp|cvv|card/i', $lower) === 1) {
                continue;
            }
            $filtered[$ck] = $cv;
        }

        return $filtered === [] ? null : Str::limit(json_encode($filtered, JSON_THROW_ON_ERROR), 2400, '');
    }

    /**
     * @param  array<string, string>  $attribution
     */
    private function resolveWidgetLeadSource(array $attribution): LeadSource
    {
        $utm = strtolower($attribution['utm_source'] ?? '');
        $siteSrc = strtolower($attribution['site_source_name'] ?? '');
        if (! empty($attribution['gclid'])
            || ! empty($attribution['gbraid'])
            || ! empty($attribution['wbraid'])
            || ! empty($attribution['gad_source'])
            || ! empty($attribution['gad_campaignid'])
            || str_contains($utm, 'google')) {
            return LeadSource::GoogleAds;
        }
        if (str_contains($utm, 'instagram') || $utm === 'ig' || $siteSrc === 'ig' || str_contains($siteSrc, 'instagram')) {
            return LeadSource::Instagram;
        }
        if (! empty($attribution['fbclid']) || str_contains($utm, 'facebook') || $utm === 'fb' || in_array($siteSrc, ['fb', 'msg', 'an'], true)) {
            return LeadSource::Facebook;
        }
        if (str_contains($utm, 'meta')) {
            return LeadSource::Meta;
        }
        if (str_contains($utm, 'whatsapp')) {
            return LeadSource::WhatsApp;
        }

        return LeadSource::OrganicWebsite;
    }

    /**
     * @param  array<string, string>  $attribution
     */
    private function resolveWidgetTraffic(LeadSource $source, array $attribution): string
    {
        if (in_array($source, [LeadSource::Meta, LeadSource::Facebook, LeadSource::Instagram, LeadSource::GoogleAds], true)
            || ! empty($attribution['gclid'])
            || ! empty($attribution['gbraid'])
            || ! empty($attribution['wbraid'])
            || ! empty($attribution['gad_source'])
            || ! empty($attribution['gad_campaignid'])
            || ! empty($attribution['fbclid'])) {
            return 'paid';
        }
        $medium = strtolower($attribution['utm_medium'] ?? '');
        if (in_array($medium, ['cpc', 'ppc', 'paid', 'paid_social', 'paidsocial', 'paid_search', 'search', 'cpm', 'display'], true)) {
            return 'paid';
        }

        return 'organic';
    }

    private function resolveSubmittedPageUrl(Request $request, ?string $inputPageUrl, ?string $origin, string $selfOrigin): ?string
    {
        $direct = $this->cleanHttpUrl($inputPageUrl);
        if ($direct !== null) {
            return $direct;
        }
        $referer = $this->cleanHttpUrl($request->headers->get('Referer'));
        if ($referer !== null) {
            return $referer;
        }
        if ($origin !== null && $origin !== $selfOrigin) {
            return $this->cleanHttpUrl($origin.'/');
        }

        return null;
    }

    private function cleanHttpUrl(?string $url): ?string
    {
        if (! is_string($url) || trim($url) === '') {
            return null;
        }
        $candidate = Str::limit(trim($url), 1200, '');
        if (! filter_var($candidate, FILTER_VALIDATE_URL)) {
            return null;
        }
        $scheme = strtolower((string) parse_url($candidate, PHP_URL_SCHEME));

        return in_array($scheme, ['http', 'https'], true) ? $candidate : null;
    }

    /**
     * @param  array<int, array<string, mixed>>  $fields
     * @param  array<string, mixed>  $answers
     * @param  array<string, mixed>  $appearance
     * @return array{
     *   whatsapp: ?string,
     *   service: ?string,
     *   property_type: ?string,
     *   property_area: ?string,
     *   company: ?string,
     *   budget: ?string,
     *   city: ?string,
     *   property_address: ?string,
     *   property_lat: ?string,
     *   property_lng: ?string,
     *   requirements: ?string
     * }
     */
    private function extractProfileFromAnswers(array $fields, array $answers, array $appearance): array
    {
        $out = [
            'whatsapp' => null,
            'service' => isset($appearance['service']) && is_string($appearance['service']) && trim($appearance['service']) !== '' ? Str::limit(trim($appearance['service']), 120, '') : null,
            'property_type' => null,
            'property_area' => null,
            'company' => null,
            'budget' => null,
            'city' => null,
            'property_address' => null,
            'property_lat' => null,
            'property_lng' => null,
            'requirements' => null,
        ];
        $lines = [];
        foreach ($fields as $field) {
            $fKey = (string) ($field['key'] ?? '');
            if ($fKey === '' || ! isset($answers[$fKey])) {
                continue;
            }
            $val = trim((string) $answers[$fKey]);
            if ($val === '') {
                continue;
            }
            $label = trim((string) ($field['label'] ?? $fKey));
            $lower = strtolower($label);
            $type = (string) ($field['type'] ?? 'text');

            if ($type === 'location' || str_contains($lower, 'address') || str_contains($lower, 'site location')) {
                $addr = $val;
                if (preg_match('/\[(-?\d{1,2}\.\d{3,8})\s*,\s*(-?\d{1,3}\.\d{3,8})\]\s*\z/', $val, $cm)) {
                    $out['property_lat'] = $cm[1];
                    $out['property_lng'] = $cm[2];
                    $addr = trim((string) preg_replace('/\s*\[(-?\d{1,2}\.\d{3,8})\s*,\s*(-?\d{1,3}\.\d{3,8})\]\s*\z/', '', $val));
                }
                $out['property_address'] ??= Str::limit($addr !== '' ? $addr : $val, 1000, '');
                $lines[] = $label.': '.$val;
            } elseif (str_contains($lower, 'city') || $lower === 'location') {
                $out['city'] ??= Str::limit($val, 80, '');
                $lines[] = $label.': '.$val;
            } elseif (str_contains($lower, 'whatsapp')) {
                $digits = preg_replace('/[ ().-]/', '', $val) ?? '';
                if (preg_match('/\A\+?[0-9]{7,15}\z/', $digits)) {
                    $out['whatsapp'] ??= $digits;
                }
            } elseif (str_contains($lower, 'budget')) {
                $parsedBudget = $this->parseIndianBudgetToRupees($val);
                if ($parsedBudget !== null) {
                    $out['budget'] ??= $parsedBudget;
                }
                $lines[] = $label.': '.$val;
            } elseif (str_contains($lower, 'property type') || str_contains($lower, 'bhk') || str_contains($lower, 'apartment')) {
                $out['property_type'] ??= Str::limit($val, 80, '');
                $lines[] = $label.': '.$val;
            } elseif (str_contains($lower, 'area') || str_contains($lower, 'sqft') || str_contains($lower, 'sq.ft') || str_contains($lower, 'carpet')) {
                $numArea = preg_replace('/[^0-9.]/', '', $val) ?? '';
                if (preg_match('/\A[0-9]{1,7}(?:\.[0-9]{1,2})?\z/', $numArea)) {
                    $out['property_area'] ??= $numArea;
                }
                $lines[] = $label.': '.$val;
            } elseif (str_contains($lower, 'service')) {
                $out['service'] = Str::limit($val, 120, '');
                $lines[] = $label.': '.$val;
            } elseif (str_contains($lower, 'company') || str_contains($lower, 'firm')) {
                $out['company'] ??= Str::limit($val, 120, '');
            } elseif (str_contains($lower, 'requirement') || str_contains($lower, 'scope') || str_contains($lower, 'message') || str_contains($lower, 'detail')) {
                array_unshift($lines, $val);
            } else {
                $lines[] = $label.': '.$val;
            }
        }
        if ($lines !== []) {
            $out['requirements'] = Str::limit(implode("\n", $lines), 7500, '');
        }

        return $out;
    }

    private function parseIndianBudgetToRupees(string $raw): ?string
    {
        $lower = strtolower($raw);
        if (preg_match('/(\d+(?:\.\d+)?)\s*(?:to|–|-)\s*(\d+(?:\.\d+)?)\s*(lakh|lac|cr|crore)/i', $lower, $m)) {
            $mult = str_starts_with($m[3], 'c') ? 10000000 : 100000;

            return (string) round((float) $m[2] * $mult);
        }
        if (preg_match('/(\d+(?:\.\d+)?)\s*\+?\s*(lakh|lac|cr|crore)/i', $lower, $m)) {
            $mult = str_starts_with($m[2], 'c') ? 10000000 : 100000;

            return (string) round((float) $m[1] * $mult);
        }
        $clean = preg_replace('/[^0-9.]/', '', $raw) ?? '';

        return preg_match('/\A[0-9]{4,10}(?:\.[0-9]{1,2})?\z/', $clean) ? $clean : null;
    }

    /**
     * The popup is one script: the form's settings and the three files of resources/js/widget that draw and run it.
     *
     * @param  array<string, mixed>  $config
     */
    private function buildPopupJavascript(array $config): string
    {
        $json = json_encode($config, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_THROW_ON_ERROR);
        $code = implode("\n", array_map(static fn (string $file): string => (string) file_get_contents(resource_path("js/widget/{$file}.js")), ['wizard', 'form', 'popup']));
        $code = preg_replace('/^(?:import .*\R|export )/m', '', $code);

        return "(function () {\n{$code}\nstartPopup({$json});\n})();\n";
    }
}
