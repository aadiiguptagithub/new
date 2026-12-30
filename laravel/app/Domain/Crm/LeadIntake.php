<?php

namespace App\Domain\Crm;

use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class LeadIntake
{
    public const LABELS = [
        'whatsapp' => 'WhatsApp number',
        'service' => 'Service required',
        'property_type' => 'Property type',
        'property_area' => 'Property area (sq.ft)',
        'company' => 'Company',
        'budget' => 'Estimated budget (₹)',
        'city' => 'City',
        'website_page' => 'Website page',
    ];

    public static function rules(): array
    {
        return [
            'intake' => ['nullable', 'array:whatsapp,service,property_type,property_area,company,budget,city,website_page,landing_page,referrer,source_platform,form_name,site_domain,page_title,utm_source,utm_medium,utm_campaign,utm_id,utm_term,utm_content,gad_source,gad_campaignid,adgroupid,adgroupname,creative,keyword,matchtype,network,device,devicemodel,target,placement,extension,gclid,gbraid,wbraid,dclid,msclkid,ttclid,li_fat_id,fbclid,fbc,fbp,campaign_name,ad_set_name,ad_name,ad_account_id,page_id,page_name,form_id,external_lead_id,platform,site_source_name,custom_url_params,traffic,assignee,property_address,property_lat,property_lng,internal_notes,contact_permission'],
            'intake.whatsapp' => ['nullable', 'regex:/\A\+?[0-9 ()-]{7,24}\z/'],
            'intake.service' => ['nullable', 'string', 'max:120'],
            'intake.property_type' => ['nullable', 'string', 'max:80'],
            'intake.property_area' => ['nullable', 'regex:/\A[0-9]{1,7}(?:\.[0-9]{1,2})?\z/'],
            'intake.company' => ['nullable', 'string', 'max:120'],
            'intake.budget' => ['nullable', 'regex:/\A[0-9]{1,10}(?:\.[0-9]{1,2})?\z/'],
            'intake.city' => ['nullable', 'string', 'max:80'],
            'intake.website_page' => ['nullable', 'url:http,https', 'max:1200'],
            'intake.landing_page' => ['nullable', 'url:http,https', 'max:1200'],
            'intake.referrer' => ['nullable', 'url:http,https', 'max:1200'],
            'intake.source_platform' => ['nullable', 'string', 'max:32'],
            'intake.form_name' => ['nullable', 'string', 'max:140'],
            'intake.site_domain' => ['nullable', 'string', 'max:140'],
            'intake.page_title' => ['nullable', 'string', 'max:160'],
            'intake.utm_source' => ['nullable', 'string', 'max:120'],
            'intake.utm_medium' => ['nullable', 'string', 'max:120'],
            'intake.utm_campaign' => ['nullable', 'string', 'max:160'],
            'intake.utm_id' => ['nullable', 'string', 'max:120'],
            'intake.utm_term' => ['nullable', 'string', 'max:160'],
            'intake.utm_content' => ['nullable', 'string', 'max:160'],
            'intake.gad_source' => ['nullable', 'string', 'max:40'],
            'intake.gad_campaignid' => ['nullable', 'string', 'max:80'],
            'intake.adgroupid' => ['nullable', 'string', 'max:80'],
            'intake.adgroupname' => ['nullable', 'string', 'max:160'],
            'intake.creative' => ['nullable', 'string', 'max:80'],
            'intake.keyword' => ['nullable', 'string', 'max:200'],
            'intake.matchtype' => ['nullable', 'string', 'max:40'],
            'intake.network' => ['nullable', 'string', 'max:40'],
            'intake.device' => ['nullable', 'string', 'max:40'],
            'intake.devicemodel' => ['nullable', 'string', 'max:120'],
            'intake.target' => ['nullable', 'string', 'max:120'],
            'intake.placement' => ['nullable', 'string', 'max:160'],
            'intake.extension' => ['nullable', 'string', 'max:120'],
            'intake.gclid' => ['nullable', 'string', 'max:300'],
            'intake.gbraid' => ['nullable', 'string', 'max:300'],
            'intake.wbraid' => ['nullable', 'string', 'max:300'],
            'intake.dclid' => ['nullable', 'string', 'max:300'],
            'intake.msclkid' => ['nullable', 'string', 'max:300'],
            'intake.ttclid' => ['nullable', 'string', 'max:300'],
            'intake.li_fat_id' => ['nullable', 'string', 'max:300'],
            'intake.fbclid' => ['nullable', 'string', 'max:500'],
            'intake.fbc' => ['nullable', 'string', 'max:550'],
            'intake.fbp' => ['nullable', 'string', 'max:240'],
            'intake.campaign_name' => ['nullable', 'string', 'max:180'],
            'intake.ad_set_name' => ['nullable', 'string', 'max:180'],
            'intake.ad_name' => ['nullable', 'string', 'max:180'],
            'intake.ad_account_id' => ['nullable', 'string', 'max:80'],
            'intake.page_id' => ['nullable', 'string', 'max:80'],
            'intake.page_name' => ['nullable', 'string', 'max:160'],
            'intake.form_id' => ['nullable', 'string', 'max:80'],
            'intake.external_lead_id' => ['nullable', 'string', 'max:120'],
            'intake.platform' => ['nullable', 'string', 'max:40'],
            'intake.site_source_name' => ['nullable', 'string', 'max:40'],
            'intake.custom_url_params' => ['nullable', 'string', 'max:2500'],
            'intake.traffic' => ['nullable', 'in:paid,organic,unknown'],
            'intake.assignee' => ['nullable', 'ulid'],
            'intake.property_address' => ['nullable', 'string', 'max:1000'],
            'intake.property_lat' => ['nullable', 'numeric', 'between:-90,90'],
            'intake.property_lng' => ['nullable', 'numeric', 'between:-180,180'],
            'intake.internal_notes' => ['nullable', 'string', 'max:4000'],
            'intake.contact_permission' => ['nullable', 'in:recorded'],
        ];
    }

    /** Labels of the intake fields that have their own input but are not in LABELS. */
    private const EXTRA_LABELS = [
        'traffic' => 'Traffic type',
        'assignee' => 'Assignee',
        'property_address' => 'Property address',
        'property_lat' => 'Property latitude',
        'property_lng' => 'Property longitude',
        'internal_notes' => 'Internal notes',
        'contact_permission' => 'Contact permission',
    ];

    /**
     * The name a person reads for every intake field, for validation messages: "intake.budget" is shown as "Estimated budget".
     *
     * @return array<string, string>
     */
    public static function attributes(): array
    {
        $names = ['intake' => 'Lead details'];
        foreach (array_keys(self::rules()) as $key) {
            if (! str_starts_with($key, 'intake.')) {
                continue;
            }
            $field = substr($key, 7);
            $label = self::LABELS[$field] ?? self::EXTRA_LABELS[$field] ?? ucfirst(str_replace('_', ' ', $field));
            $names[$key] = trim((string) preg_replace('/\s*\([^)]*\)\s*\z/u', '', $label));
        }

        return $names;
    }

    /**
     * What to type, for the intake fields whose format rule would only say "format is invalid".
     *
     * @return array<string, string>
     */
    public static function messages(): array
    {
        return [
            'intake.whatsapp.regex' => 'Enter a valid WhatsApp number (7 to 15 digits).',
            'intake.property_area.regex' => 'Enter the property area as a number in sq.ft, for example 1450 or 1450.5.',
            'intake.budget.regex' => 'Enter the estimated budget as a number in rupees, for example 2500000.',
        ];
    }

    public static function encode(array $intake): ?string
    {
        $intake = array_filter($intake, fn ($value) => filled($value));
        if (isset($intake['whatsapp'])) {
            $intake['whatsapp'] = preg_replace('/[ ().-]/', '', $intake['whatsapp']);
            if (! preg_match('/\A\+?[0-9]{7,15}\z/', $intake['whatsapp'])) {
                throw ValidationException::withMessages(['intake.whatsapp' => 'Enter a valid WhatsApp number.']);
            }
        }
        if (isset($intake['assignee']) && ! app(LeadWork::class)->members()->where('member.public_id', $intake['assignee'])->exists()) {
            throw ValidationException::withMessages(['intake.assignee' => 'Choose an active teammate in this workspace.']);
        }
        ksort($intake);

        return $intake === [] ? null : json_encode($intake, JSON_THROW_ON_ERROR);
    }

    /** Contact details kept in the intake record. */
    public const CONTACT_FIELDS = ['whatsapp'];

    /** The address and its map pin are one place: a record takes both from the same hand. */
    private const PLACE_FIELDS = ['property_address', 'property_lat', 'property_lng'];

    /** Where the latest form was filled in. This is about the enquiry, not about the client, so it moves on with every form. */
    private const LATEST_FORM_FIELDS = ['website_page', 'page_title', 'site_domain', 'form_name'];

    /** What stays inside the studio, or belongs to one submission only. */
    private const NOT_OFFERED = ['whatsapp', 'assignee', 'internal_notes', 'contact_permission'];

    /**
     * The fields a public form cannot change on a lead that is already there. Anyone can type a customer's
     * phone number into such a form, so it only fills in what the lead does not have yet.
     *
     * @return list<string>
     */
    public static function settledFields(?string $existingJson): array
    {
        $filled = array_diff(array_keys(array_filter(self::decode($existingJson), filled(...))), self::LATEST_FORM_FIELDS);

        return array_values(array_unique([
            ...self::CONTACT_FIELDS,
            ...$filled,
            ...(array_intersect(self::PLACE_FIELDS, $filled) !== [] ? self::PLACE_FIELDS : []),
        ]));
    }

    /**
     * What a submission says otherwise than the lead it was added to, for a team member to decide about.
     *
     * @return array<string, string>
     */
    public static function offered(?string $existingJson, ?string $incomingJson): array
    {
        $existing = self::decode($existingJson);
        $plain = static fn (mixed $value): string => is_scalar($value) ? mb_strtolower(Str::squish((string) $value)) : '';
        $offered = [];
        foreach (array_intersect_key(self::decode($incomingJson), array_flip(self::settledFields($existingJson))) as $field => $value) {
            if (! in_array($field, self::NOT_OFFERED, true) && $plain($value) !== '' && $plain($value) !== $plain($existing[$field] ?? null)) {
                $offered[$field] = mb_substr((string) $value, 0, 300);
            }
        }

        return $offered;
    }

    /**
     * The offered details a person reads on the lead's timeline, by their label. The ad and page data is left out.
     *
     * @param  array<mixed>  $offered  what offered() returned, as it was stored
     * @return array<string, string>
     */
    public static function offeredLabels(array $offered): array
    {
        $offered = array_filter($offered, 'is_string');
        $lines = [];
        foreach (['property_address' => 'Property address'] + self::LABELS as $field => $label) {
            if (isset($offered[$field])) {
                $lines[$label] = $offered[$field];
            }
        }
        if (isset($offered['property_lat'], $offered['property_lng'])) {
            $lines['Map pin'] = $offered['property_lat'].', '.$offered['property_lng'];
        }

        return $lines;
    }

    /** @return array<string, mixed> */
    private static function decode(?string $json): array
    {
        $record = $json === null || $json === '' ? [] : json_decode($json, true);

        return is_array($record) ? $record : [];
    }

    /**
     * @param  list<string>  $keep  fields that stay as they are stored, whatever the incoming record says
     */
    public static function merge(?string $existingJson, ?string $incomingJson, array $keep = []): ?string
    {
        $existing = self::decode($existingJson);
        $incoming = self::decode($incomingJson);
        if ($incoming === []) {
            return $existing === [] ? null : json_encode($existing, JSON_THROW_ON_ERROR);
        }

        foreach ($incoming as $k => $v) {
            if (! filled($v) || in_array($k, $keep, true)) {
                continue;
            }
            $existing[$k] = $v;
        }
        ksort($existing);

        return $existing === [] ? null : json_encode($existing, JSON_THROW_ON_ERROR);
    }
}
