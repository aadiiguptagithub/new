<?php

namespace App\Domain\Integrations;

final class IntegrationCatalog
{
    /** @var list<string> */
    public const PROVIDERS = [
        'meta_ads',
        'meta_capi',
        'website',
        'google_ads',
        'google_oci',
        'wordpress',
    ];

    /** @var list<string> */
    public const SITE_PROVIDERS = [
        'website',
        'wordpress',
    ];

    /** @var array<string, string> */
    public const CRM_FIELD_TARGETS = [
        'full_name' => 'Full name',
        'first_name' => 'First name',
        'last_name' => 'Last name',
        'phone' => 'Phone',
        'whatsapp' => 'WhatsApp number',
        'email' => 'Email',
        'city' => 'City / location',
        'company' => 'Company',
        'message' => 'Message / notes',
        'budget' => 'Estimated budget (₹)',
        'service' => 'Service required',
        'property_type' => 'Property type',
        'utm_source' => 'UTM source',
        'utm_medium' => 'UTM medium',
        'utm_campaign' => 'UTM campaign',
        'utm_term' => 'UTM term',
        'utm_content' => 'UTM content',
        'gclid' => 'Google click ID (gclid)',
        'custom' => 'Custom field',
        'ignore' => "Don't import",
    ];

    /** Field names Meta and Google use themselves. */
    private const STANDARD_FIELDS = [
        'full_name' => 'full_name',
        'first_name' => 'first_name',
        'last_name' => 'last_name',
        'phone_number' => 'phone',
        'phone' => 'phone',
        'whatsapp_number' => 'whatsapp',
        'email' => 'email',
        'city' => 'city',
        'company_name' => 'company',
    ];

    /** @var array<string, array{label: string, hint: string}> */
    public const META_CAPI_MATCH_KEYS = [
        'lead_id' => ['label' => 'Meta lead ID', 'hint' => 'Strongest match for Meta lead-form leads. Sent as is.'],
        'email' => ['label' => 'Email', 'hint' => 'Hashed (SHA-256) before it leaves the CRM.'],
        'phone' => ['label' => 'Phone', 'hint' => 'Digits with country code, hashed.'],
        'first_name' => ['label' => 'First name', 'hint' => 'Hashed.'],
        'last_name' => ['label' => 'Last name', 'hint' => 'Hashed.'],
        'city' => ['label' => 'City', 'hint' => "Lead's city, hashed."],
        'country' => ['label' => 'Country', 'hint' => 'The country below, hashed. Improves phone matching.'],
        'external_id' => ['label' => 'CRM lead ID', 'hint' => "This CRM's lead ID, hashed. Lets Meta join repeat events of one lead."],
        'fbc' => ['label' => 'Click ID (fbc)', 'hint' => 'From the ad click on your website. Sent as is.'],
        'fbp' => ['label' => 'Browser ID (fbp)', 'hint' => 'From the Meta pixel cookie. Sent as is.'],
    ];

    /** @var array<string, array{label: string, hint: string}> */
    public const GOOGLE_OCI_MATCH_KEYS = [
        'gclid' => ['label' => 'Google click ID (gclid / gbraid / wbraid)', 'hint' => 'Primary click identifier for offline conversion import'],
        'email' => ['label' => 'Email (Enhanced conversions)', 'hint' => 'Normalized & SHA-256 hex encoded when consent is granted'],
        'phone' => ['label' => 'Phone E.164 (Enhanced conversions)', 'hint' => 'E.164 formatted & SHA-256 hex encoded when consent is granted'],
    ];

    /** @var array<string, string> */
    public const WORDPRESS_PLUGINS = [
        'cf7' => 'Contact Form 7',
        'wpforms' => 'WPForms',
        'elementor' => 'Elementor Forms',
        'gravity' => 'Gravity Forms',
        'custom' => 'Custom HTML / PHP Form (Coded)',
    ];

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function all(): array
    {
        return [
            'meta_ads' => [
                'id' => 'meta_ads',
                'slug' => 'meta_ads',
                'lab_id' => 'metaLead',
                'name' => 'Meta Lead Ads',
                'category' => 'ads',
                'category_label' => 'Ads',
                'direction' => 'inbound',
                'direction_label' => 'Lead import',
                'archetype' => 'ad_inbound',
                'brand' => 'meta',
                'requires_meta_plan' => true,
                'summary' => 'New enquiries from your Facebook and Instagram lead forms come into your lead list by themselves.',
                'detail_subtitle' => 'Leads from Facebook and Instagram lead forms, with every answer and the campaign and ad they came from.',
                'default_fields' => [
                    'full_name' => 'full_name',
                    'phone_number' => 'phone',
                    'email' => 'email',
                    'city' => 'city',
                    'requirements' => 'message',
                ],
                'sample_fields' => [
                    'full_name' => 'Aarav Khanna',
                    'phone_number' => '+919811223344',
                    'email' => 'aarav.khanna@example.test',
                    'city' => 'Gurugram',
                    'requirements' => '3BHK full home modular interior & BOQ estimate',
                ],
                'docs_url' => 'https://developers.facebook.com/docs/graph-api/webhooks/getting-started/webhooks-for-leadgen/',
                'guide_steps' => [
                    'In Meta Business settings → Users → System users add a system user with the Admin role, and assign your Facebook page and ad account to it with full control.',
                    'Press “Generate new token”, choose your app, set the expiry to “Never” and tick leads_retrieval, pages_show_list, pages_read_engagement, pages_manage_metadata and ads_read.',
                    'Open Meta Lead Ads here, paste the token under “Access token” and press Save & check. Your pages and Instant Forms appear by themselves.',
                    'Switch “New leads” on next to your page. Every form with Capture ON is now fetched, and a new form in Meta joins by itself.',
                    'Nothing more to do for new leads: they arrive within a minute while the server cron job is on, and otherwise every 5 minutes while someone has the app open. Leads from the time in between come in when it is opened again.',
                    'Optional, for leads within seconds: save the App ID and App Secret (Meta for Developers → your app → App settings → Basic). Then open Webhooks in that app, choose Page, paste the Callback URL and Verify token, subscribe to leadgen, and press “Subscribe” next to your page here.',
                    'Try it with Meta’s Lead Ads Testing Tool: the lead appears under Leads with every answer of the form. The same phone number again is added to the lead you already have.',
                ],
            ],
            'meta_capi' => [
                'id' => 'meta_capi',
                'slug' => 'meta_capi',
                'lab_id' => 'metaCapi',
                'name' => 'Meta Conversions API',
                'category' => 'ads',
                'category_label' => 'Ads',
                'direction' => 'outbound',
                'direction_label' => 'Conversion export',
                'archetype' => 'conversion_outbound',
                'brand' => 'meta',
                'requires_meta_plan' => true,
                'summary' => 'Tells Meta which leads became qualified or confirmed clients, so ad delivery optimizes for real studio projects.',
                'detail_subtitle' => 'Tells Meta which leads moved forward, so campaigns find more people like them.',
                'default_stages' => [
                    'Contacted' => 'Contacted',
                    'Qualified' => 'QualifiedLead',
                    'Converted' => 'ConvertedLead',
                ],
                'docs_url' => 'https://developers.facebook.com/documentation/ads-commerce/conversions-api/conversion-leads-integration/crm-integration/3-implementing-the-crm-integration',
                'guide_steps' => [
                    'In Meta Events Manager choose the dataset (pixel) of your ads, open Settings and copy the Dataset ID. Under “Conversions API” press “Generate access token”.',
                    'Open Meta Conversions API here, paste both under “Dataset”, write an event name next to each stage you want to report and press Save.',
                    'Optional: copy the code from Events Manager → Test events, save it as “Test event code” and press “Send test event”. It appears in Events Manager and does not count as a real lead.',
                    'Press “Report conversions”. From now on Meta hears about a lead as soon as it reaches one of these stages.',
                    'When the token expires, events wait here. Save a new token within 7 days and they are sent.',
                ],
            ],
            'website' => [
                'id' => 'website',
                'slug' => 'website',
                'lab_id' => 'website',
                'name' => 'Website',
                'category' => 'forms',
                'category_label' => 'Forms',
                'direction' => 'inbound',
                'direction_label' => 'Lead import',
                'archetype' => 'site_capture',
                'brand' => 'website',
                'requires_meta_plan' => false,
                'summary' => 'Capture leads from custom website HTML forms, React/Next.js apps, Webflow, or authenticated backend webhooks.',
                'detail_subtitle' => 'Install one lightweight script to auto-discover forms on your website, map fields into BOQ leads, or POST from your server webhook.',
                'default_fields' => [
                    'name' => 'full_name',
                    'phone' => 'phone',
                    'email' => 'email',
                    'message' => 'message',
                ],
                'sample_fields' => [
                    'name' => 'Meera Nair',
                    'phone' => '+919845012345',
                    'email' => 'meera.nair@example.test',
                    'message' => 'Looking for 4BHK villa interior turnkey quotation',
                ],
                'docs_url' => '',
                'install_title' => 'Add it to your website HTML',
                'guide_steps' => [
                    'Add your published HTTPS website origin below to generate your unique site capture script.',
                    'Paste the <script> tag right before </head> on your website layout so UTMs and click IDs are preserved across pages.',
                    'Submit any enquiry form once (or click Simulate test submission) — then map its fields and set it to Creating leads.',
                ],
            ],
            'google_ads' => [
                'id' => 'google_ads',
                'slug' => 'google_ads',
                'lab_id' => 'googleLead',
                'name' => 'Google Ads Lead Forms',
                'category' => 'ads',
                'category_label' => 'Ads',
                'direction' => 'inbound',
                'direction_label' => 'Lead import',
                'archetype' => 'ad_inbound',
                'brand' => 'google',
                'requires_meta_plan' => false,
                'requires_google_plan' => true,
                'summary' => 'Receive enquiries directly from Google Ads lead form assets with shared-key verification and gclid attribution.',
                'detail_subtitle' => 'Generate a per-account Webhook URL and confidential Google Key, isolate test payloads (is_test=true), and map user_column_data.',
                'default_fields' => [
                    'FULL_NAME' => 'full_name',
                    'PHONE_NUMBER' => 'phone',
                    'EMAIL' => 'email',
                    'CITY' => 'city',
                    'ENQUIRY' => 'message',
                ],
                'sample_fields' => [
                    'FULL_NAME' => 'Rohan Deshmukh',
                    'PHONE_NUMBER' => '+919822114455',
                    'EMAIL' => 'rohan.d@example.test',
                    'CITY' => 'Pune',
                    'ENQUIRY' => 'Modular kitchen + wardrobe BOQ estimate',
                ],
                'docs_url' => 'https://developers.google.com/google-ads/webhook/docs/implementation',
                'guide_steps' => [
                    'Connect your Google Ads customer ID and lead form asset ID below to issue a unique BOQ Webhook URL and Google Key.',
                    'In Google Ads → Assets → Lead form → Lead delivery option (Webhook), paste the BOQ Webhook URL and Key.',
                    'Click Send test data in Google Ads (or Run sample test below) — BOQ verifies the key in isolated test mode without polluting live leads.',
                ],
            ],
            'google_oci' => [
                'id' => 'google_oci',
                'slug' => 'google_oci',
                'lab_id' => 'googleConv',
                'name' => 'Google Ads Conversions',
                'category' => 'ads',
                'category_label' => 'Ads',
                'direction' => 'outbound',
                'direction_label' => 'Conversion export',
                'archetype' => 'conversion_outbound',
                'brand' => 'google',
                'requires_meta_plan' => false,
                'requires_google_plan' => true,
                'summary' => 'Uploads qualified BOQ lead stages to Google Ads as offline click conversions via Google Data Manager API.',
                'detail_subtitle' => 'Authorize Google OAuth with single-use state, map BOQ stages to conversion action IDs, and validate payloads with validateOnly.',
                'default_stages' => [
                    'Qualified' => '',
                    'Converted' => '',
                ],
                'docs_url' => 'https://developers.google.com/data-manager/api/devguides/events/google-ads/offline',
                'guide_steps' => [
                    'Enable Data Manager API in Google Cloud and add the Authorised Redirect URI shown below to your Web OAuth client.',
                    'Save your OAuth Client ID/Secret and Customer ID (10 digits), then authorize Google access.',
                    'Map BOQ lead stages to Google Ads Conversion Action IDs and run Validate sample payload before switching uploads on.',
                ],
            ],
            'wordpress' => [
                'id' => 'wordpress',
                'slug' => 'wordpress',
                'lab_id' => 'wordpress',
                'name' => 'WordPress',
                'category' => 'forms',
                'category_label' => 'Forms',
                'direction' => 'inbound',
                'direction_label' => 'Lead import',
                'archetype' => 'site_capture',
                'brand' => 'wordpress',
                'requires_meta_plan' => false,
                'summary' => 'Direct capture & server webhook relay for Contact Form 7, WPForms, Elementor Forms, Gravity Forms, and custom coded HTML/PHP forms.',
                'detail_subtitle' => 'Connect your WordPress studio site via header script, wp_head snippet, or PHP webhook relay (CF7, WPForms, Elementor, Gravity & custom forms).',
                'default_fields' => [
                    'your-name' => 'full_name',
                    'your-phone' => 'phone',
                    'your-email' => 'email',
                    'your-message' => 'message',
                ],
                'sample_fields' => [
                    'your-name' => 'Siddharth Verma',
                    'your-phone' => '+919871234560',
                    'your-email' => 'siddharth.v@example.test',
                    'your-message' => 'Need interior consultation for 2400 sqft apartment',
                ],
                'docs_url' => '',
                'install_title' => 'Add it in WordPress',
                'guide_steps' => [
                    'Register your WordPress site URL and choose your form plugin or Custom HTML / PHP Form.',
                    'Paste the script before </head> (header.php / WPCode / wp_head snippet) — custom HTML <form> tags capture automatically, or call wp_remote_post / AtelierCapture.sendLead().',
                    'Submit a test enquiry, check mapped fields, and see leads arrive instantly.',
                ],
            ],
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function find(string $provider): ?array
    {
        return self::all()[$provider] ?? null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function labProviders(): array
    {
        return [
            [
                'id' => 'metaLead', 'name' => 'Meta Lead Ads', 'direction' => 'Lead import', 'kind' => 'lead',
                'summary' => 'Connect a Meta Page and import submissions from its selected Instant Forms.',
                'endpoint' => '/webhooks/lead-intake/meta/{connection}',
                'fields' => [
                    ['key' => 'page', 'label' => 'Facebook Page ID', 'demo' => '100000000000001'],
                    ['key' => 'form', 'label' => 'Instant Form ID', 'demo' => '100000000000002'],
                    ['key' => 'app', 'label' => 'Meta App ID', 'demo' => '100000000000003'],
                    ['key' => 'account', 'label' => 'Ad account ID (optional)', 'demo' => '100000000000004'],
                ],
                'guide' => self::all()['meta_ads']['guide_steps'],
                'sourceFields' => [['full_name', 'Full name', 'name'], ['email', 'Email', 'email'], ['phone_number', 'Phone number', 'phone'], ['requirements', 'Custom question', 'message']],
            ],
            [
                'id' => 'metaCapi', 'name' => 'Meta Conversions API', 'direction' => 'Conversion export', 'kind' => 'stage',
                'summary' => 'Report eligible BOQ stage changes back to a Meta CRM dataset.',
                'endpoint' => 'Graph API · POST /{dataset-id}/events',
                'fields' => [
                    ['key' => 'dataset', 'label' => 'Dataset / Pixel ID', 'demo' => '100000000000005'],
                    ['key' => 'currency', 'label' => 'Currency', 'demo' => 'INR'],
                ],
                'guide' => self::all()['meta_capi']['guide_steps'],
                'stageLabel' => 'Meta event name', 'stageValues' => ['Lead', 'QualifiedLead', 'ConvertedLead', ''],
            ],
            [
                'id' => 'website', 'name' => 'Website', 'direction' => 'Lead import', 'kind' => 'lead',
                'summary' => 'Connect an approved website form via auto-discovery script or server webhook.',
                'endpoint' => '/webhooks/lead-intake/website/{connection}',
                'fields' => [
                    ['key' => 'origin', 'label' => 'Website origin', 'demo' => 'https://studio.example'],
                    ['key' => 'form', 'label' => 'Form identifier', 'demo' => 'contact-enquiry'],
                    ['key' => 'method', 'label' => 'Capture method', 'demo' => 'embed', 'options' => [['embed', 'Browser script'], ['webhook', 'Server webhook']]],
                ],
                'guide' => self::all()['website']['guide_steps'],
                'sourceFields' => [['name', 'Name', 'name'], ['email', 'Email', 'email'], ['phone', 'Phone', 'phone'], ['message', 'Message', 'message']],
            ],
            [
                'id' => 'googleLead', 'name' => 'Google Ads Lead Forms', 'direction' => 'Lead import', 'kind' => 'lead',
                'summary' => 'Receive Google Ads lead form asset webhooks verified with a shared Google Key.',
                'endpoint' => '/webhooks/lead-intake/google-ads/{connection}',
                'fields' => [
                    ['key' => 'customer', 'label' => 'Google Ads customer ID', 'demo' => '1234567890'],
                    ['key' => 'form', 'label' => 'Lead form asset ID', 'demo' => '200000000001'],
                ],
                'guide' => self::all()['google_ads']['guide_steps'],
                'sourceFields' => [['FULL_NAME', 'Full name', 'name'], ['EMAIL', 'Email', 'email'], ['PHONE_NUMBER', 'Phone number', 'phone'], ['ENQUIRY', 'Enquiry question', 'message']],
            ],
            [
                'id' => 'googleConv', 'name' => 'Google Ads Conversions', 'direction' => 'Conversion export', 'kind' => 'stage',
                'summary' => 'Upload BOQ status transitions to Google Ads via Data Manager API.',
                'endpoint' => '/integrations/oauth/google-ads-conversions/callback',
                'fields' => [
                    ['key' => 'customer', 'label' => 'Google Ads customer ID', 'demo' => '1234567890'],
                    ['key' => 'manager', 'label' => 'Manager account ID (optional)', 'demo' => ''],
                    ['key' => 'currency', 'label' => 'Currency', 'demo' => 'INR'],
                ],
                'guide' => self::all()['google_oci']['guide_steps'],
                'stageLabel' => 'Conversion action ID', 'stageValues' => ['', '200000002001', '200000002002', ''],
            ],
            [
                'id' => 'wordpress', 'name' => 'WordPress', 'direction' => 'Lead import', 'kind' => 'lead',
                'summary' => 'Connect Contact Form 7, WPForms, Elementor Forms, Gravity Forms, or custom coded forms.',
                'endpoint' => '/webhooks/lead-intake/wordpress/{connection}',
                'fields' => [
                    ['key' => 'origin', 'label' => 'Website origin', 'demo' => 'https://wp-studio.example'],
                    ['key' => 'form', 'label' => 'Form identifier', 'demo' => 'wp-custom-enquiry'],
                    ['key' => 'plugin', 'label' => 'Form type / plugin', 'demo' => 'cf7', 'options' => [['cf7', 'Contact Form 7'], ['wpforms', 'WPForms'], ['elementor', 'Elementor Forms'], ['gravity', 'Gravity Forms'], ['custom', 'Custom HTML / PHP Form (Coded)']]],
                ],
                'guide' => self::all()['wordpress']['guide_steps'],
                'sourceFields' => [['your-name', 'Name field', 'name'], ['your-email', 'Email field', 'email'], ['your-phone', 'Phone field', 'phone'], ['your-message', 'Message field', 'message']],
            ],
        ];
    }

    /**
     * @return list<string>
     */
    public static function wordpressPluginKeys(string $plugin): array
    {
        return match ($plugin) {
            'wpforms' => ['wpforms[fields][1]', 'wpforms[fields][2]', 'wpforms[fields][3]', 'wpforms[fields][4]'],
            'elementor' => ['form_fields[name]', 'form_fields[phone]', 'form_fields[email]', 'form_fields[message]'],
            'gravity' => ['input_1', 'input_2', 'input_3', 'input_4'],
            'custom' => ['name', 'phone', 'email', 'message'],
            default => ['your-name', 'your-phone', 'your-email', 'your-message'],
        };
    }

    /**
     * Gives every form field a place on the lead. The platforms' own fields (full_name, phone_number …) are placed
     * first, so a studio's question such as "Society name" never takes the place of the person's name.
     *
     * @param  array<int|string, string>  $fields  label (or nothing) by field name
     * @param  array<int|string, string>  $map  places already given; they stay as they are
     * @return array<int|string, string>
     */
    public static function mapFields(array $fields, array $map = []): array
    {
        $single = static fn (string $target): bool => ! in_array($target, ['custom', 'ignore', 'message'], true);
        $taken = array_fill_keys(array_filter($map, $single), true);
        $places = [];
        foreach ([true, false] as $own) {
            foreach ($fields as $key => $label) {
                $standard = self::STANDARD_FIELDS[strtolower((string) $key)] ?? null;
                if (isset($map[$key]) || ($standard !== null) !== $own) {
                    continue;
                }
                $target = $standard ?? self::guessFieldTarget(trim($key.' '.$label));
                if ($target === 'full_name' && $standard === null && isset($taken['first_name'])) {
                    $target = 'custom';
                }
                if ($single($target)) {
                    $target = isset($taken[$target]) ? 'custom' : $target;
                    $taken[$target] = true;
                }
                $places[$key] = $target;
            }
        }
        foreach (array_keys($fields) as $key) {
            $map[$key] ??= $places[$key];
        }

        return $map;
    }

    /**
     * Auto-guess a default CRM mapping target for an incoming raw HTML field name.
     */
    public static function guessFieldTarget(string $rawKey): string
    {
        $norm = strtolower(trim($rawKey));
        if (in_array($norm, ['utf8', 'form_type', '_token', 'csrf_token', 'authenticity_token', 'g-recaptcha-response', 'cf-turnstile-response', 'submit', 'action', '_wpnonce', '_wpcf7', '_wpcf7_version', '_wpcf7_locale', '_wpcf7_unit_tag', '_wpcf7_container_post'], true)
            || str_ends_with($norm, '[id]')) {
            return 'ignore';
        }
        if (str_contains($norm, 'whatsapp')) {
            return 'whatsapp';
        }
        if (str_contains($norm, 'phone') || str_contains($norm, 'mobile') || str_contains($norm, 'tel') || $norm === 'contact_number'
            || preg_match('/(?:call|mob|contact|cell).{0,12}(?:num|no\b)/', $norm) === 1) {
            return 'phone';
        }
        if (str_contains($norm, 'email') || str_contains($norm, 'e-mail')) {
            return 'email';
        }
        if ($norm === 'first_name' || $norm === 'firstname' || str_ends_with($norm, '[first_name]')) {
            return 'first_name';
        }
        if ($norm === 'last_name' || $norm === 'lastname' || str_ends_with($norm, '[last_name]')) {
            return 'last_name';
        }
        if (str_contains($norm, 'name')) {
            return match (1) {
                preg_match('/company|business|brand|firm/', $norm) => 'company',
                // "Society name" and the like are about the home, not about the person.
                preg_match('/society|project|building|apartment|tower|product|course/', $norm) => 'custom',
                default => 'full_name',
            };
        }
        if (str_contains($norm, 'city') || str_contains($norm, 'location')) {
            return 'city';
        }
        if (str_contains($norm, 'company') || str_contains($norm, 'studio') || str_contains($norm, 'firm')) {
            return 'company';
        }
        if (str_contains($norm, 'budget')) {
            return 'budget';
        }
        if (str_contains($norm, 'service')) {
            return 'service';
        }
        if (str_contains($norm, 'property')) {
            return 'property_type';
        }
        if (in_array($norm, ['utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content', 'gclid'], true)) {
            return $norm;
        }
        if (str_contains($norm, 'message') || str_contains($norm, 'body') || str_contains($norm, 'note') || str_contains($norm, 'enquiry') || str_contains($norm, 'requirement') || str_contains($norm, 'comment')) {
            return 'message';
        }

        return 'custom';
    }

    /**
     * Humanize a raw HTML / provider input key (e.g. `your-phone`, `quote_full_name`, `form_fields[email]`) into a friendly title.
     */
    public static function friendlyFieldLabel(string $rawKey): string
    {
        $clean = trim($rawKey);
        if (preg_match('/\[([^\[\]]+)\]\z/', $clean, $m) === 1 && ! ctype_digit($m[1])) {
            $clean = $m[1];
        }
        $clean = (string) preg_replace('/\A(?:your[-_]|quote[-_]|contact[-_]|lead[-_]|cf7[-_]|wp[-_])/i', '', $clean);
        $words = trim((string) preg_replace('/[_\-\.\[\]]+/', ' ', $clean));
        if ($words === '') {
            return $rawKey;
        }

        return ucwords(strtolower($words));
    }
}
