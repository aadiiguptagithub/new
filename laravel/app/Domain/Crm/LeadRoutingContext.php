<?php

namespace App\Domain\Crm;

use Illuminate\Support\Str;

final class LeadRoutingContext
{
    /** @var array<string, string> */
    public const OPERATORS = [
        'equals' => 'is exactly',
        'in' => 'is any of (several values — OR)',
        'not_in' => 'is none of (exclude several)',
        'contains' => 'contains',
        'contains_any' => 'contains any of (several values — OR)',
        'starts_with' => 'starts with',
        'ends_with' => 'ends with',
        'not_equals' => 'is not',
        'is_empty' => 'is empty',
        'is_not_empty' => 'is not empty',
    ];

    /** @var array<string, array<string, string>> */
    public const FIELD_GROUPS = [
        'Channel & Source' => [
            'source' => 'source',
            'source_platform' => 'source_platform (META / GOOGLE / WEBSITE / WORDPRESS / WIDGET)',
            'traffic' => 'traffic (paid / organic)',
            'platform' => 'platform (fb / ig)',
        ],
        'Meta (Facebook & Instagram)' => [
            'form_name' => 'form_name',
            'form_id' => 'form_id',
            'ad_name' => 'ad_name',
            'ad_id' => 'ad_id',
            'adset_name' => 'adset_name',
            'ad_set_id' => 'ad_set_id',
            'campaign_name' => 'campaign_name',
            'campaign_id' => 'campaign_id',
            'page_name' => 'page_name',
            'page_id' => 'page_id',
            'ad_account_id' => 'ad_account_id',
            'placement' => 'placement',
            'site_source_name' => 'site_source_name',
        ],
        'Google Ads' => [
            'gad_campaignid' => 'gad_campaignid',
            'adgroupname' => 'adgroupname',
            'ad_group_id' => 'ad_group_id',
            'creative' => 'creative',
            'keyword' => 'keyword',
            'matchtype' => 'matchtype',
            'network' => 'network',
            'device' => 'device',
            'devicemodel' => 'devicemodel',
            'target' => 'target',
            'extension' => 'extension',
            'gad_source' => 'gad_source',
            'gclid' => 'gclid',
        ],
        'Website, WordPress & Widget' => [
            'site_domain' => 'site_domain',
            'website_page' => 'website_page',
            'landing_page' => 'landing_page',
            'widget_id' => 'widget_id',
            'source_ref' => 'source_ref (referrer)',
        ],
        'UTM & Click Parameters' => [
            'utm_source' => 'utm_source',
            'utm_medium' => 'utm_medium',
            'utm_campaign' => 'utm_campaign',
            'utm_content' => 'utm_content',
            'utm_term' => 'utm_term',
            'utm_id' => 'utm_id',
            'fbclid' => 'fbclid',
        ],
        'Lead Profile' => [
            'name' => 'name',
            'phone' => 'phone',
            'email' => 'email',
            'city' => 'city',
            'company' => 'company',
            'service' => 'product / service',
            'property_type' => 'property_type',
            'budget' => 'budget',
            'notes' => 'notes / requirements',
        ],
        'Custom Key (Manual)' => [
            'custom_field' => 'custom_field (enter any form field key)',
            'custom_param' => 'custom_param (enter any URL parameter key)',
        ],
    ];

    /** @return list<string> */
    public static function standardFieldKeys(): array
    {
        $keys = [];
        foreach (self::FIELD_GROUPS as $group) {
            foreach (array_keys($group) as $key) {
                $keys[] = $key;
            }
        }

        return $keys;
    }

    /**
     * Build a normalized routing context map from lead insert details + optional raw submitted fields.
     *
     * @param  array<string, mixed>  $leadDetails
     * @param  array<string, mixed>  $rawFields
     * @return array{fields: array<string, string>, custom_fields: array<string, string>, custom_params: array<string, string>}
     */
    public static function build(array $leadDetails, array $rawFields = []): array
    {
        $intake = [];
        if (isset($leadDetails['intake'])) {
            if (is_array($leadDetails['intake'])) {
                $intake = $leadDetails['intake'];
            } elseif (is_string($leadDetails['intake']) && $leadDetails['intake'] !== '') {
                $decoded = json_decode($leadDetails['intake'], true);
                if (is_array($decoded)) {
                    $intake = $decoded;
                }
            }
        }

        $source = strtolower(trim((string) ($leadDetails['source'] ?? '')));
        $platform = strtoupper(trim((string) ($intake['source_platform'] ?? '')));
        if ($platform === '') {
            $platform = match ($source) {
                'meta', 'facebook', 'instagram' => 'META',
                'google_ads' => 'GOOGLE',
                'organic_website' => 'WEBSITE',
                'manual' => 'MANUAL',
                default => strtoupper($source ?: 'UNKNOWN'),
            };
        }

        $formId = self::strVal($leadDetails['form_id'] ?? $intake['form_id'] ?? null);
        $adGroupId = self::strVal($leadDetails['ad_group_id'] ?? $intake['adgroupid'] ?? $intake['ad_group_id'] ?? null);
        $adSetId = self::strVal($leadDetails['ad_set_id'] ?? $intake['ad_set_id'] ?? null);
        $adSetName = self::strVal($intake['ad_set_name'] ?? $intake['adset_name'] ?? null);
        $campaignId = self::strVal($leadDetails['campaign_id'] ?? $intake['gad_campaignid'] ?? $intake['utm_id'] ?? null);
        $adId = self::strVal($leadDetails['ad_id'] ?? $intake['creative'] ?? null);
        $referrer = self::strVal($intake['referrer'] ?? null);

        $fields = [
            'source' => $source,
            'source_platform' => $platform,
            'traffic' => self::strVal($intake['traffic'] ?? null),
            'platform' => self::strVal($intake['platform'] ?? null),
            'form_name' => self::strVal($intake['form_name'] ?? null),
            'form_id' => $formId,
            'widget_id' => $platform === 'WIDGET' ? $formId : self::strVal($intake['widget_id'] ?? null),
            'ad_name' => self::strVal($intake['ad_name'] ?? null),
            'ad_id' => $adId,
            'adset_name' => $adSetName,
            'ad_set_name' => $adSetName,
            'ad_set_id' => $adSetId,
            'campaign_name' => self::strVal($intake['campaign_name'] ?? null),
            'campaign_id' => $campaignId,
            'page_name' => self::strVal($intake['page_name'] ?? null),
            'page_id' => self::strVal($intake['page_id'] ?? null),
            'ad_account_id' => self::strVal($intake['ad_account_id'] ?? null),
            'placement' => self::strVal($intake['placement'] ?? null),
            'site_source_name' => self::strVal($intake['site_source_name'] ?? null),
            'gad_campaignid' => self::strVal($intake['gad_campaignid'] ?? null),
            'adgroupname' => self::strVal($intake['adgroupname'] ?? null),
            'ad_group_id' => $adGroupId,
            'creative' => self::strVal($intake['creative'] ?? null),
            'keyword' => self::strVal($intake['keyword'] ?? null),
            'matchtype' => self::strVal($intake['matchtype'] ?? null),
            'network' => self::strVal($intake['network'] ?? null),
            'device' => self::strVal($intake['device'] ?? null),
            'devicemodel' => self::strVal($intake['devicemodel'] ?? null),
            'target' => self::strVal($intake['target'] ?? null),
            'extension' => self::strVal($intake['extension'] ?? null),
            'gad_source' => self::strVal($intake['gad_source'] ?? null),
            'gclid' => self::strVal($intake['gclid'] ?? null),
            'site_domain' => self::strVal($intake['site_domain'] ?? null),
            'website_page' => self::strVal($intake['website_page'] ?? null),
            'landing_page' => self::strVal($intake['landing_page'] ?? null),
            'source_ref' => $referrer,
            'referrer' => $referrer,
            'utm_source' => self::strVal($intake['utm_source'] ?? null),
            'utm_medium' => self::strVal($intake['utm_medium'] ?? null),
            'utm_campaign' => self::strVal($intake['utm_campaign'] ?? null),
            'utm_content' => self::strVal($intake['utm_content'] ?? null),
            'utm_term' => self::strVal($intake['utm_term'] ?? null),
            'utm_id' => self::strVal($intake['utm_id'] ?? null),
            'fbclid' => self::strVal($intake['fbclid'] ?? null),
            'name' => self::strVal($leadDetails['name'] ?? null),
            'phone' => self::strVal($leadDetails['phone'] ?? null),
            'email' => self::strVal($leadDetails['email'] ?? null),
            'city' => self::strVal($intake['city'] ?? null),
            'company' => self::strVal($intake['company'] ?? null),
            'service' => self::strVal($intake['service'] ?? null),
            'product' => self::strVal($intake['service'] ?? null),
            'property_type' => self::strVal($intake['property_type'] ?? null),
            'budget' => self::strVal($intake['budget'] ?? null),
            'notes' => self::strVal($leadDetails['requirements'] ?? null),
            'requirements' => self::strVal($leadDetails['requirements'] ?? null),
        ];

        $customFields = [];
        foreach ($rawFields as $k => $v) {
            if (trim($k) === '') {
                continue;
            }
            $normKey = self::normalizeCustomKey($k);
            $val = self::strVal($v);
            if ($normKey !== '' && $val !== '') {
                $customFields[$normKey] = $val;
                $rawLower = strtolower(trim($k));
                if ($rawLower !== $normKey) {
                    $customFields[$rawLower] = $val;
                }
            }
        }

        $customParams = [];
        $rawCustomParams = $intake['custom_url_params'] ?? null;
        if (is_string($rawCustomParams) && $rawCustomParams !== '') {
            $decodedParams = json_decode($rawCustomParams, true);
            if (is_array($decodedParams)) {
                $rawCustomParams = $decodedParams;
            }
        }
        if (is_array($rawCustomParams)) {
            foreach ($rawCustomParams as $k => $v) {
                if (! is_string($k) || trim($k) === '') {
                    continue;
                }
                $normKey = self::normalizeCustomKey($k);
                $val = self::strVal($v);
                if ($normKey !== '' && $val !== '') {
                    $customParams[$normKey] = $val;
                    $rawLower = strtolower(trim($k));
                    if ($rawLower !== $normKey) {
                        $customParams[$rawLower] = $val;
                    }
                }
            }
        }

        return [
            'fields' => $fields,
            'custom_fields' => $customFields,
            'custom_params' => $customParams,
        ];
    }

    /**
     * Evaluate one condition against the normalized routing context.
     *
     * @param  array{fields: array<string, string>, custom_fields: array<string, string>, custom_params: array<string, string>}  $context
     */
    public static function evaluate(
        array $context,
        string $fieldKey,
        ?string $customKey,
        string $operator,
        ?string $expected,
    ): bool {
        $actual = self::resolveValue($context, $fieldKey, $customKey);
        $actualLower = mb_strtolower(trim($actual));
        $expectedRaw = trim((string) ($expected ?? ''));
        $expectedLower = mb_strtolower($expectedRaw);

        return match ($operator) {
            'is_empty' => $actualLower === '',
            'is_not_empty' => $actualLower !== '',
            'equals' => $expectedLower !== '' && $actualLower === $expectedLower,
            'not_equals' => $actualLower !== $expectedLower,
            'contains' => $expectedLower !== '' && str_contains($actualLower, $expectedLower),
            'not_contains' => $expectedLower === '' || ! str_contains($actualLower, $expectedLower),
            'starts_with' => $expectedLower !== '' && str_starts_with($actualLower, $expectedLower),
            'ends_with' => $expectedLower !== '' && str_ends_with($actualLower, $expectedLower),
            'in' => self::matchesAnyExact($actualLower, $expectedRaw),
            'not_in' => ! self::matchesAnyExact($actualLower, $expectedRaw),
            'contains_any' => self::matchesAnyContains($actualLower, $expectedRaw),
            default => false,
        };
    }

    /**
     * @param  array{fields: array<string, string>, custom_fields: array<string, string>, custom_params: array<string, string>}  $context
     */
    public static function resolveValue(array $context, string $fieldKey, ?string $customKey = null): string
    {
        if (str_starts_with($fieldKey, 'custom_field:')) {
            $lookup = self::normalizeCustomKey(substr($fieldKey, 13));

            return $context['custom_fields'][$lookup]
                ?? $context['custom_fields'][strtolower(trim(substr($fieldKey, 13)))]
                ?? '';
        }

        if (str_starts_with($fieldKey, 'custom_param:')) {
            $lookup = self::normalizeCustomKey(substr($fieldKey, 13));

            return $context['custom_params'][$lookup]
                ?? $context['custom_params'][strtolower(trim(substr($fieldKey, 13)))]
                ?? '';
        }

        if ($fieldKey === 'custom_field') {
            $lookup = self::normalizeCustomKey((string) $customKey);
            if ($lookup === '') {
                return '';
            }

            return $context['custom_fields'][$lookup]
                ?? $context['custom_fields'][strtolower(trim((string) $customKey))]
                ?? '';
        }

        if ($fieldKey === 'custom_param') {
            $lookup = self::normalizeCustomKey((string) $customKey);
            if ($lookup === '') {
                return '';
            }

            return $context['custom_params'][$lookup]
                ?? $context['custom_params'][strtolower(trim((string) $customKey))]
                ?? '';
        }

        return $context['fields'][$fieldKey] ?? '';
    }

    public static function normalizeCustomKey(string $key): string
    {
        $clean = strtolower(trim($key));
        $clean = preg_replace('/[^a-z0-9]+/', '_', $clean) ?? '';

        return trim($clean, '_');
    }

    public static function humanizeCustomKey(string $key): string
    {
        return Str::headline(str_replace(['_', '-'], ' ', $key));
    }

    /** @return list<string> */
    private static function splitList(string $expected): array
    {
        $parts = preg_split('/[\r\n,]+/', $expected) ?: [];
        $items = [];
        foreach ($parts as $part) {
            $v = mb_strtolower(trim($part));
            if ($v !== '') {
                $items[] = $v;
            }
        }

        return $items;
    }

    private static function matchesAnyExact(string $actualLower, string $expectedRaw): bool
    {
        $items = self::splitList($expectedRaw);
        if ($items === []) {
            return false;
        }

        return in_array($actualLower, $items, true);
    }

    private static function matchesAnyContains(string $actualLower, string $expectedRaw): bool
    {
        if ($actualLower === '') {
            return false;
        }
        $items = self::splitList($expectedRaw);
        foreach ($items as $needle) {
            if (str_contains($actualLower, $needle)) {
                return true;
            }
        }

        return false;
    }

    private static function strVal(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if (is_array($value)) {
            $flat = array_values(array_filter(array_map(static fn ($v): string => is_scalar($v) ? trim((string) $v) : '', $value)));

            return implode(', ', $flat);
        }
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        if (is_scalar($value)) {
            return trim((string) $value);
        }

        return '';
    }
}
