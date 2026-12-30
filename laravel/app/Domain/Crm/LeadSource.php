<?php

namespace App\Domain\Crm;

enum LeadSource: string
{
    case Unknown = 'unknown';
    case Manual = 'manual';
    case Meta = 'meta';
    case Facebook = 'facebook';
    case Instagram = 'instagram';
    case GoogleAds = 'google_ads';
    case WhatsApp = 'whatsapp';
    case OrganicWebsite = 'organic_website';
    case Referral = 'referral';

    public const ATTRIBUTION = ['campaign_id', 'ad_set_id', 'ad_group_id', 'ad_id', 'form_id'];

    public function label(): string
    {
        return match ($this) {
            self::GoogleAds => 'Google Ads',
            self::WhatsApp => 'WhatsApp',
            self::OrganicWebsite => 'Organic website',
            default => $this->name,
        };
    }

    public function supports(string $field): bool
    {
        return match ($field) {
            'ad_set_id' => in_array($this, [self::Meta, self::Facebook, self::Instagram], true),
            'ad_group_id' => $this === self::GoogleAds,
            'form_id' => in_array($this, [self::Meta, self::Facebook, self::Instagram, self::GoogleAds, self::OrganicWebsite], true),
            default => in_array($this, [self::Meta, self::Facebook, self::Instagram, self::GoogleAds], true),
        };
    }
}
