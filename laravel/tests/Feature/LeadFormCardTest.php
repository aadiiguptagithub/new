<?php

// The card over the source chip in the leads list: what the client answered, who they are and which ad brought them.
//  1. The saved text of the answers is read line by line, whatever the form sent.
//  2. The card holds everything that is known, nothing that is empty, and no ID numbers.
//  3. The list shows it for every lead that came from a form, as text, and only to whoever sees the lead.

use App\Domain\Crm\LeadFormCard;
use App\Support\FormAnswer;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\BoqDeskFixture as Desk;
use Tests\Support\EntitlementFixture;
use Tests\Support\PanelSession;
use Tests\TestCase;

uses(DatabaseTransactions::class, EntitlementFixture::class, PanelSession::class);

/** What the ads of the studio send with a lead. */
const FORM_CARD_INTAKE = [
    'form_name' => 'Ecommerce Workshop Form', 'campaign_name' => 'Ecommerce Marketing', 'utm_campaign' => 'Ecommerce Marketing', 'ad_set_name' => 'Delhi 25-45', 'ad_name' => 'Video 2',
    'page_name' => 'Studio Page', 'platform' => 'ig', 'city' => 'Delhi', 'whatsapp' => '+919811122333', 'budget' => '250000', 'property_area' => '1200',
    'page_id' => '556677889900', 'external_lead_id' => '998877665544', 'fbclid' => 'IwAR0secretclick', 'internal_notes' => 'Only for the studio',
];

function formCardOfLead(array $change = []): object
{
    return (object) ($change + [
        'name' => 'Ujjwal', 'phone' => '+919812345678', 'email' => 'ujjwal@client.test', 'alternate_phones' => null, 'alternate_emails' => null, 'campaign_id' => null,
        'requirements' => null, 'submission_count' => 1, 'created_at' => '2026-06-15 06:00:00', 'last_submitted_at' => null,
    ]);
}

/** The card as heading => [label => value]; an answer without a question is listed by its number. */
function formCard(object $lead, array $intake = []): array
{
    return array_map(fn (array $lines): array => collect($lines)->mapWithKeys(fn (array $line, int $n): array => [$line['question'] ?? $n => $line['answer']])->all(), LeadFormCard::of($lead, $intake));
}

it('reads the saved answers line by line', function (?string $text, array $lines): void {
    expect(array_map(fn (array $line): array => [$line['question'], $line['answer']], FormAnswer::lines($text)))->toBe($lines);
})->with([
    'nothing' => [null, []], 'empty lines' => ["\n  \r\n", []],
    'stored keys' => ["why_do_you_want_to_join?: to_start_online_selling\nyour_city: dwarka", [['Why Do You Want To Join?', 'To start online selling'], ['Your City', 'dwarka']]],
    'a field of a website form' => ['quote[city_name]: New Delhi', [['City Name', 'New Delhi']]],
    'a note' => ['Wants a call after 6', [[null, 'Wants a call after 6']]],
    'a web address is a note' => ['https://client.test/plan', [[null, 'https://client.test/plan']]],
    'an answer with a time' => ['Best time: 10:30 am', [['Best Time', '10:30 am']]],
    'an earlier enquiry' => ["City: Agra\n--- Previous (12 Jun 2026, 10:15 am) ---\nCity: Delhi", [['City', 'Agra'], [null, 'Earlier enquiry · 12 Jun 2026, 10:15 am'], ['City', 'Delhi']]],
    'a sentence with a colon far inside' => [str_repeat('long words ', 8).'and then: this', [[null, str_repeat('long words ', 8).'and then: this']]],
    'a long key' => ['what_is_the_exact_size_of_the_flat_or_the_villa_you_want_to_have_designed: 3_bhk', [['What Is The Exact Size Of The Flat Or The Villa You Want To Have Designed', '3 bhk']]],
]);

it('puts everything that is known under its heading', function (): void {
    $card = formCard(formCardOfLead(['requirements' => "platform: amazon,_flipkart\nWants a demo", 'alternate_phones' => '["+919800000001"]', 'submission_count' => 2, 'last_submitted_at' => '2026-06-16 06:00:00']), FORM_CARD_INTAKE);

    expect($card)->toBe([
        'Answers in the form' => ['Platform' => 'Amazon, flipkart', 1 => 'Wants a demo'],
        'Client' => ['Name' => 'Ujjwal', 'Phone' => '+919812345678', 'Other phone' => '+919800000001', 'WhatsApp' => '+919811122333', 'Email' => 'ujjwal@client.test', 'City' => 'Delhi',
            'Property area' => '1200 sq.ft', 'Budget' => '₹2,50,000'],
        'Ad and form' => ['Form' => 'Ecommerce Workshop Form', 'Campaign' => 'Ecommerce Marketing', 'Ad set' => 'Delhi 25-45', 'Ad' => 'Video 2', 'Page' => 'Studio Page', 'Seen on' => 'Instagram',
            'Ad click' => 'Meta click saved (FBC)', 'Submitted' => '15 Jun 2026, 11:30 am', 'Latest' => '16 Jun 2026, 11:30 am'],
    ]);
});

it('leaves out what is empty and shortens what is endless', function (array $change, array $intake, string $heading, string $label, ?string $value): void {
    expect(formCard(formCardOfLead($change), $intake)[$heading][$label] ?? null)->toBe($value);
})->with([
    'no answers, no heading' => [[], [], 'Answers in the form', 'Any', null],
    'no email' => [['email' => null], [], 'Client', 'Email', null],
    'the same number for WhatsApp' => [[], ['whatsapp' => '+919812345678'], 'Client', 'WhatsApp', null],
    'a budget in words' => [[], ['budget' => '5-10 lakh'], 'Client', 'Budget', '5-10 lakh'],
    'a value that is a list' => [[], ['city' => ['Delhi']], 'Client', 'City', null],
    'an address without end' => [[], ['property_address' => str_repeat('a', 900)], 'Client', 'Address', str_repeat('a', 300).'...'],
    'only a UTM campaign' => [[], ['utm_source' => 'google', 'utm_medium' => 'cpc', 'utm_campaign' => 'Kitchen'], 'Ad and form', 'Campaign', 'Kitchen'],
    'its source stays' => [[], ['utm_source' => 'google', 'utm_medium' => 'cpc', 'utm_campaign' => 'Kitchen'], 'Ad and form', 'UTM', 'google / cpc'],
    'only the number of a campaign' => [['campaign_id' => '120200'], [], 'Ad and form', 'Campaign', '120200'],
    'only a site' => [[], ['site_domain' => 'studio.test'], 'Ad and form', 'Website page', 'studio.test'],
    'sent once' => [['last_submitted_at' => '2026-06-16 06:00:00'], [], 'Ad and form', 'Latest', null],
    'network it does not know' => [[], ['platform' => 'xyz'], 'Ad and form', 'Seen on', null],
    'a Google click' => [[], ['gclid' => 'abc'], 'Ad and form', 'Ad click', 'Google click saved (GCLID)'],
]);

/** The leads list of $who, cut into its lines by the name of the lead. */
function formCardRows(TestCase $test, array $studio, string $who): array
{
    Desk::as($test, $studio, $who);
    $rows = [];
    foreach (array_slice(explode('<tr class="ld-row">', $test->get(Desk::APP.'/leads')->assertOk()->getContent()), 1) as $row) {
        $rows[html_entity_decode(Str::betweenFirst($row, '<strong>', '</strong>'))] = $row;
    }

    return $rows;
}

it('opens the card from the source chip of every lead that came from somewhere', function (string $source, string $chip, array $intake, bool $card, array $sees): void {
    $studio = Desk::studio($this);
    $lead = Desk::lead($studio, 'Client', 'sara', 'none');
    DB::table('leads')->where('id', $lead->id)->update(['source' => $source, 'intake' => json_encode($intake), 'requirements' => 'why_join: to_start_selling']);
    $row = formCardRows($this, $studio, 'sara')['Client'];

    // One chip: a button with its card, or plain text. The name of the form and the campaign stand in the card only.
    expect(preg_match_all('~<(button|span)[^>]*class="ld-source-badge ld-src-[^>]*>'.$chip.'</~', $row, $chips))->toBe(1)->and($chips[1][0])->toBe($card ? 'button' : 'span')
        ->and(substr_count($row, 'ld-form-card'))->toBe($card ? 1 : 0)
        ->and(Str::before($row, 'ld-form-card').Str::after($row, 'Open lead details'))->not->toContain('Ecommerce Workshop Form')->not->toContain('Ecommerce Marketing')->not->toContain('studio.test/contact');
    foreach ($sees as $text) {
        expect($row)->toContain($text);
    }
    expect($row)->not->toContain('Camp: ')->not->toContain('href="javascript')->not->toContain('556677889900')->not->toContain('998877665544')->not->toContain('IwAR0secretclick')->not->toContain('Only for the studio');
})->with([
    'Meta form' => ['meta', 'META', FORM_CARD_INTAKE, true, ['<dt>Form</dt><dd>Ecommerce Workshop Form</dd>', '<dt>Campaign</dt><dd>Ecommerce Marketing</dd>', '<dt>Why Join</dt><dd>To start selling</dd>', '<dt>Ad set</dt><dd>Delhi 25-45</dd>', 'Open lead details']],
    'Facebook form' => ['facebook', 'META', FORM_CARD_INTAKE, true, ['<dt>Form</dt><dd>Ecommerce Workshop Form</dd>', '<span class="ld-network">Facebook</span>']],
    'Instagram form' => ['instagram', 'META', FORM_CARD_INTAKE, true, ['<dt>Seen on</dt><dd>Instagram</dd>']],
    'Google ad' => ['google_ads', 'GOOGLE', ['gclid' => 'abc', 'utm_campaign' => 'Kitchen'], true, ['<dt>Campaign</dt><dd>Kitchen</dd>', 'Google click saved (GCLID)']],
    'WhatsApp from an ad' => ['whatsapp', 'WHATSAPP', ['ad_name' => 'Video 2'], true, ['<dt>Ad</dt><dd>Video 2</dd>']],
    'WhatsApp without a form' => ['whatsapp', 'WHATSAPP', [], false, []],
    'referral with a form' => ['referral', 'REFERRAL', ['form_name' => 'Refer a friend'], true, ['<dt>Form</dt><dd>Refer a friend</dd>']],
    'website page only' => ['organic_website', 'WEBSITE', ['website_page' => 'https://studio.test/contact'], true, ['<dt>Website page</dt><dd><a href="https://studio.test/contact" target="_blank" rel="noopener noreferrer"']],
    'website page and form' => ['organic_website', 'WEBSITE', ['website_page' => 'https://studio.test/contact', 'form_name' => 'Contact'], true, ['href="https://studio.test/contact"', '<dt>Form</dt><dd>Contact</dd>']],
    'only a site' => ['organic_website', 'WEBSITE', ['site_domain' => 'studio.test'], true, ['<dt>Website page</dt><dd>studio.test</dd>']],
    'a script as address is no link' => ['organic_website', 'WEBSITE', ['website_page' => 'javascript:alert(1)//x', 'form_name' => 'Contact'], true, ['<dt>Form</dt><dd>Contact</dd>']],
    'typed in by hand' => ['manual', 'MANUAL', [], false, []], 'only details of the client' => ['manual', 'MANUAL', ['city' => 'Delhi', 'budget' => '250000'], false, []],
    'imported with a form' => ['manual', 'MANUAL', ['form_name' => 'Contact'], true, ['<dt>Form</dt><dd>Contact</dd>']], 'unknown source' => ['unknown', 'DIRECT', [], false, []],
]);

it('prints what a stranger typed into the form as text', function (): void {
    $studio = Desk::studio($this);
    $bad = '<img src=x onerror=alert(1)>';
    $lead = Desk::lead($studio, 'Client', 'sara', 'none');
    DB::table('leads')->where('id', $lead->id)->update(['intake' => json_encode(['form_name' => $bad, 'city' => $bad, 'utm_campaign' => $bad]), 'requirements' => $bad.": $bad\n$bad"]);

    expect(formCardRows($this, $studio, 'owner')['Client'])->not->toContain($bad)->toContain('&lt;img src=x');
});

it('shows a card only to whoever sees the lead', function (string $who, array $names): void {
    $studio = Desk::studio($this);
    foreach (['Of Sara' => 'sara', 'Of Sohan' => 'sohan', 'Of nobody' => 'nobody'] as $name => $holder) {
        DB::table('leads')->where('id', Desk::lead($studio, $name, $holder, 'none')->id)->update(['intake' => json_encode(FORM_CARD_INTAKE)]);
    }

    expect(array_keys(array_filter(formCardRows($this, $studio, $who), fn (string $row): bool => str_contains($row, 'ld-form-card'))))->toEqualCanonicalizing($names);
})->with([['owner', ['Of Sara', 'Of Sohan', 'Of nobody']], ['mona', ['Of Sara', 'Of Sohan', 'Of nobody']], ['sara', ['Of Sara']], ['sohan', ['Of Sohan']]]);

it('does not ask the database once for every card', function (): void {
    $studio = Desk::studio($this);
    $asked = [];
    foreach ([2, 8] as $leads) {
        for ($n = 0; $n < $leads; $n++) {
            DB::table('leads')->where('id', Desk::lead($studio, 'Client '.$leads.$n, 'sara', 'none')->id)->update(['intake' => json_encode(FORM_CARD_INTAKE), 'requirements' => 'City: Delhi']);
        }
        formCardRows($this, $studio, 'sara');
        DB::flushQueryLog();
        DB::enableQueryLog();
        formCardRows($this, $studio, 'sara');
        $asked[] = count(DB::getQueryLog());
        DB::disableQueryLog();
    }

    // Eight leads more; one or two questions of the session come and go.
    expect($asked[1] - $asked[0])->toBeLessThan(4);
});
