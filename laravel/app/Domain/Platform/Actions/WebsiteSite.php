<?php

namespace App\Domain\Platform\Actions;

use App\Domain\Platform\Models\SoftwareProduct;

/**
 * What the public website's pages share. The brand, logo, texts and the home page are fixed design;
 * contact details come from SaaS Admin (the design's own details until they are changed there)
 * and the software list from the software catalogue.
 */
class WebsiteSite
{
    /** The website sells every software under this name. The BOQ app keeps its own brand inside the panels. */
    public const BRAND = 'SmoothSales';

    public const PAGES = ['home', 'features', 'integrations', 'pricing', 'software'];

    public const INDUSTRIES = [
        'Real Estate Developers & Mandates',
        'Education & EdTech',
        'Channel Partner Brokerages',
        'Finance & Loan Distributors',
        'Healthcare & Clinics',
        'Other High-Growth Business',
    ];

    public const TEAM_SIZES = [
        '1 - 10 Reps (< 500 leads/mo)',
        '11 - 50 Reps (500 - 3,000 leads/mo)',
        '51 - 200 Reps (3,000 - 15,000 leads/mo)',
        '200+ Reps Enterprise (> 15,000 leads/mo)',
    ];

    public function __construct(private PlatformSettings $settings, private SoftwareCatalog $software) {}

    public function software(): SoftwareCatalog
    {
        return $this->software;
    }

    /** @return array<string, mixed> */
    public function details(): array
    {
        $content = $this->settings->websiteContent();
        $branding = $this->settings->read('branding');
        $general = $this->settings->read('general');

        $email = $content['contact_email'] !== '' ? $content['contact_email'] : trim((string) ($general['support_email'] ?? ''));
        $phone = $content['contact_phone'] !== '' ? $content['contact_phone'] : trim((string) ($general['support_phone'] ?? ''));
        $phoneDigits = $this->dialDigits($phone);
        $whatsappDigits = $this->dialDigits($content['whatsapp_number']);

        $legal = [];
        foreach (['privacy_url' => 'Privacy Policy', 'legal_url' => 'Terms of Service', 'support_url' => 'Help & Support'] as $key => $label) {
            $url = trim((string) ($branding[$key] ?? ''));
            if (str_starts_with($url, 'https://')) {
                $legal[] = ['label' => $label, 'url' => $url];
            }
        }

        return [
            'title' => $content['site_title'],
            'description' => $content['meta_description'],
            'footer_note' => $content['footer_note'],
            'company_name' => $content['company_name'],
            'address_lines' => array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', $content['address']) ?: []), fn (string $line): bool => $line !== '')),
            'logo_url' => asset('site/images/branding/logo.jpg'),
            'email' => $email,
            'phone' => $phone,
            'mailto_url' => $email !== '' ? 'mailto:'.$email : null,
            'tel_url' => $phoneDigits !== '' ? 'tel:+'.$phoneDigits : null,
            'whatsapp_url' => $whatsappDigits !== ''
                ? 'https://wa.me/'.$whatsappDigits.'?text='.rawurlencode('Hi '.self::BRAND.' team, I am interested in seeing a demo of the CRM for our team.')
                : null,
            'legal_links' => $legal,
            'software' => $this->software->listed()->map(fn (SoftwareProduct $product): array => [
                'name' => $product->name, 'url' => $product->url(), 'soon' => $product->isComingSoon(),
            ])->all(),
            'urls' => [
                'home' => route('website.home'),
                'features' => route('website.features'),
                'integrations' => route('website.integrations'),
                'pricing' => route('website.pricing'),
                'software' => route('website.software'),
                'sign-in' => $this->software->signInPage(),
                'start' => route('website.sign-up'),
            ],
        ];
    }

    /** Digits ready for tel: and wa.me links; a bare 10-digit number is taken as Indian. */
    private function dialDigits(string $number): string
    {
        $digits = preg_replace('/\D+/', '', $number) ?? '';
        if (strlen($digits) === 10) {
            return '91'.$digits;
        }

        return strlen($digits) >= 11 && strlen($digits) <= 15 ? ltrim($digits, '0') : '';
    }
}
