<?php

namespace App\Domain\Crm;

use App\Support\DisplayTime;
use App\Support\FormAnswer;
use Illuminate\Support\Str;

/**
 * What the card over the source chip in the leads list shows: the client's answers, their details, and the ad and form
 * they came from. Everything is read from the row of the list; the numbers of ads and clicks are only on the lead's page.
 */
final class LeadFormCard
{
    /** The heading of the client's own answers. */
    public const ANSWERS = 'Answers in the form';

    /** The label of the page the form was filled in on. */
    public const PAGE = 'Website page';

    private const ORIGIN = 'Ad and form';

    private const NETWORKS = [
        'fb' => 'Facebook', 'facebook' => 'Facebook', 'ig' => 'Instagram', 'instagram' => 'Instagram',
        'msg' => 'Messenger', 'messenger' => 'Messenger', 'an' => 'Audience Network', 'audience_network' => 'Audience Network',
    ];

    private const LONGEST = 300;

    /**
     * @param  object  $lead  a row of LeadDirectory::list() with its requirements
     * @param  array<string, mixed>  $intake
     * @return array<string, list<array{question: ?string, answer: string}>> what is known, by heading
     */
    public static function of(object $lead, array $intake): array
    {
        $text = static fn (string $key): string => is_scalar($intake[$key] ?? null) ? trim((string) $intake[$key]) : '';
        $also = static fn (mixed $stored): string => implode(', ', array_filter(json_decode((string) ($stored ?? '[]'), true) ?: [], 'is_string'));
        $time = static fn (mixed $at): string => empty($at) ? '' : DisplayTime::format($at, 'd M Y, g:i a');
        $budget = $text('budget');
        $campaign = $text('campaign_name') ?: $text('utm_campaign') ?: (string) ($lead->campaign_id ?? '');
        $network = strtolower($text('platform') ?: $text('site_source_name'));

        return array_filter([
            self::ANSWERS => array_map(
                static fn (array $line): array => ['answer' => Str::limit($line['answer'], self::LONGEST)] + $line,
                FormAnswer::lines($lead->requirements ?? null),
            ),
            'Client' => self::filled([
                'Name' => (string) $lead->name,
                'Phone' => (string) $lead->phone,
                'Other phone' => $also($lead->alternate_phones ?? null),
                'WhatsApp' => $text('whatsapp') !== (string) $lead->phone ? $text('whatsapp') : '',
                'Email' => (string) $lead->email,
                'Other email' => $also($lead->alternate_emails ?? null),
                'Company' => $text('company'),
                'City' => $text('city'),
                'Address' => $text('property_address'),
                'Service' => $text('service'),
                'Property type' => $text('property_type'),
                'Property area' => $text('property_area') !== '' ? $text('property_area').' sq.ft' : '',
                'Budget' => is_numeric($budget) ? '₹'.DisplayTime::formatInr((float) $budget) : $budget,
            ]),
            self::ORIGIN => self::filled([
                'Form' => $text('form_name'),
                'Campaign' => $campaign,
                'Ad set' => $text('ad_set_name'),
                'Ad' => $text('ad_name'),
                'Page' => $text('page_name'),
                'Seen on' => self::NETWORKS[$network] ?? '',
                self::PAGE => $text('website_page') ?: $text('site_domain'),
                'UTM' => implode(' / ', array_filter([$text('utm_source'), $text('utm_medium'), $text('utm_campaign') !== $campaign ? $text('utm_campaign') : ''])),
                'Keyword' => $text('keyword'),
                'Ad click' => match (true) {
                    $text('gclid') !== '' => 'Google click saved (GCLID)',
                    $text('fbc') !== '' || $text('fbclid') !== '' => 'Meta click saved (FBC)',
                    default => '',
                },
                'Submitted' => $time($lead->created_at),
                'Latest' => (int) ($lead->submission_count ?? 1) > 1 ? $time($lead->last_submitted_at ?? null) : '',
            ]),
        ]);
    }

    /**
     * Whether the lead came through an ad, a form or a page. One that was typed in by hand only has its time.
     *
     * @param  array<string, list<array{question: ?string, answer: string}>>  $card  what of() found
     */
    public static function hasOrigin(array $card): bool
    {
        return array_diff(array_column($card[self::ORIGIN] ?? [], 'question'), ['Submitted', 'Latest']) !== [];
    }

    /**
     * @param  array<string, string>  $values
     * @return list<array{question: string, answer: string}>
     */
    private static function filled(array $values): array
    {
        $values = array_filter($values, static fn (string $value): bool => $value !== '');

        return array_map(static fn (string $label, string $value): array => ['question' => $label, 'answer' => Str::limit($value, self::LONGEST)], array_keys($values), $values);
    }
}
