<?php

namespace App\Support;

use App\Domain\Platform\Actions\PlatformSettings;
use App\Domain\Tenancy\Actions\EmailWorkspacePin;
use App\Domain\Tenancy\PaperColors;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Symfony\Component\Mime\Email;
use Throwable;

/**
 * The one look of every email. An email written as plain text gets the page around it, an email made as a page gets
 * its plain text: mail services such as Gmail trust a message that carries both.
 */
final class MailPage
{
    /**
     * SaaS Admin as the sender: its theme and logo, and the address and contact details of the website.
     *
     * @return array{name: string, logo: ?string, accent: string, deep: string, lines: list<string>}
     */
    public static function brand(): array
    {
        $settings = app(PlatformSettings::class);
        $branding = $settings->read('branding');
        $general = $settings->read('general');
        $website = $settings->websiteContent();
        $logo = (string) ($branding['logo_path'] ?? '');
        $name = (string) ($branding['brand_name'] ?? '') ?: (string) config('app.name');

        return [
            'name' => $name,
            // Outlook shows no WebP; there the name stands alone.
            'logo' => preg_match('/\.(?:png|jpe?g)\z/i', $logo) === 1 ? route('website.brand.asset', ['logo', 'v' => $branding['asset_v'] ?? 1]) : null,
            ...self::colors(PaperColors::ofPlatform()),
            'lines' => array_values(array_filter([
                implode(', ', array_filter(array_map('trim', preg_split('/\R/', $website['address']) ?: []))),
                implode(' · ', array_filter([($general['support_phone'] ?? '') ?: $website['contact_phone'], ($general['support_email'] ?? '') ?: $website['contact_email']])),
            ])),
        ];
    }

    /**
     * A studio as the sender, in an email to its own client: its name and its theme.
     *
     * @param  array<string, mixed>  $company  name, and address, phone and email where they are known
     * @return array{name: string, logo: ?string, accent: string, deep: string, lines: list<string>}
     */
    public static function studio(array $company, int $tenantId): array
    {
        return ['name' => (string) $company['name'], 'logo' => null, ...self::colors(PaperColors::ofStudio($tenantId)), 'lines' => array_values(array_filter([
            (string) ($company['address'] ?? ''), implode(' · ', array_filter([$company['phone'] ?? null, $company['email'] ?? null])),
        ]))];
    }

    /**
     * A studio as the sender, in an email to its own team.
     *
     * @return array{name: string, logo: ?string, accent: string, deep: string, lines: list<string>}
     */
    public static function team(int $tenantId): array
    {
        return ['lines' => ['Sent with '.self::brand()['name']]] + self::studio(['name' => EmailWorkspacePin::safeStudioName($tenantId)], $tenantId);
    }

    /**
     * The studio of somebody who signs in to the workspace. Who works for several studios, or for none yet, is written
     * to by SaaS Admin.
     *
     * @return array{name: string, logo: ?string, accent: string, deep: string, lines: list<string>}
     */
    public static function member(string $email): array
    {
        $studios = DB::table('memberships as m')->join('users as u', 'u.id', '=', 'm.user_id')->join('tenants as t', 't.id', '=', 'm.tenant_id')
            ->where('u.normalized_email', Str::lower(trim($email)))->where('m.status', 'active')->where('t.status', 'active')->limit(2)->pluck('m.tenant_id');

        return $studios->count() === 1 ? self::team((int) $studios->first()) : self::brand();
    }

    /**
     * @param  array{main: string, deep: string}  $paper
     * @return array{accent: string, deep: string}
     */
    private static function colors(array $paper): array
    {
        return ['accent' => $paper['main'], 'deep' => $paper['deep']];
    }

    /** @param  array{name: string, logo: ?string, accent: string, deep: string, lines: list<string>}|null  $brand */
    public static function html(string $title, string $text, ?array $brand = null): string
    {
        return view('emails.notice', ['title' => $title, 'blocks' => self::blocks($text), 'brand' => $brand ?? self::brand()])->render();
    }

    /**
     * A text as both parts of an email, for Mail::send().
     *
     * @param  array{name: string, logo: ?string, accent: string, deep: string, lines: list<string>}  $brand
     * @return array{html: HtmlString, raw: string}
     */
    public static function parts(string $title, string $text, array $brand): array
    {
        return ['html' => new HtmlString(self::html($title, $text, $brand)), 'raw' => $text];
    }

    /** Adds what an outgoing email lacks. An email that cannot be dressed leaves as it was written. */
    public static function dress(Email $message): void
    {
        try {
            $html = $message->getHtmlBody();
            $text = $message->getTextBody();
            if ($html === null && is_string($text)) {
                $message->html(self::html((string) $message->getSubject(), $text));
            } elseif ($text === null && is_string($html)) {
                $message->text(self::plain($html));
            }
            // Out-of-office replies to a machine help nobody.
            if (! $message->getHeaders()->has('Auto-Submitted')) {
                $message->getHeaders()->addTextHeader('Auto-Submitted', 'auto-generated')->addTextHeader('X-Auto-Response-Suppress', 'OOF, AutoReply');
            }
        } catch (Throwable $problem) {
            report($problem);
        }
    }

    /**
     * Plain text as parts of a page: paragraphs, lists of "Label: value" lines, and a button for a link. Only a link to
     * this software becomes a button; an address somebody typed into a form stays text.
     *
     * @return list<array{text?: string, rows?: list<array{0: string, 1: string}>, button?: array{0: string, 1: string}}>
     */
    public static function blocks(string $text): array
    {
        $blocks = [];
        foreach (preg_split('/\R{2,}/', trim($text)) ?: [] as $part) {
            [$written, $rows] = [[], []];
            foreach (preg_split('/\R/', $part) ?: [] as $line) {
                $line = trim($line);
                if (preg_match('#\A(.*?)(https?://\S+?)[.)]?\z#u', $line, $found) === 1 && self::isOwn($found[2])) {
                    $label = trim(rtrim(trim($found[1]), ':'));
                    $short = $label !== '' && mb_strlen($label) <= 32;
                    if ($label !== '' && ! $short) {
                        $written[] = $label.'.';
                    }
                    $blocks = [...$blocks, ...self::closed($written, $rows), ['button' => [$short ? $label : 'Open', $found[2]]]];
                    [$written, $rows] = [[], []];
                } elseif (preg_match('/\A([A-Z][\w &\/-]{1,24}): (\S.*)\z/u', $line, $found) === 1) {
                    $rows[] = [$found[1], $found[2]];
                } else {
                    if ($rows !== []) {
                        $blocks = [...$blocks, ...self::closed($written, $rows)];
                        [$written, $rows] = [[], []];
                    }
                    $written[] = $line;
                }
            }
            $blocks = [...$blocks, ...self::closed($written, $rows)];
        }

        return $blocks;
    }

    /**
     * The lines read so far as a paragraph and a list. One "Label: value" line alone reads better as a sentence.
     *
     * @param  list<string>  $written
     * @param  list<array{0: string, 1: string}>  $rows
     * @return list<array{text?: string, rows?: list<array{0: string, 1: string}>}>
     */
    private static function closed(array $written, array $rows): array
    {
        if (count($rows) === 1) {
            $written[] = implode(': ', $rows[0]);
            $rows = [];
        }
        $text = (string) preg_replace('/:\z/', '.', trim(implode("\n", $written)));

        return [...($text === '' ? [] : [['text' => $text]]), ...($rows === [] ? [] : [['rows' => $rows]])];
    }

    public static function plain(string $html): string
    {
        $text = (string) preg_replace(['#<(head|style|script)\b.*?</\1>#is', '#<(\w+)[^>]*\bdata-preheader\b.*?</\1>#is', '#\s+#u'], ['', '', ' '], $html);
        $text = (string) preg_replace_callback('#<a\b[^>]*href="([^"]*)"[^>]*>(.*?)</a>#is', function (array $link): string {
            $label = trim(strip_tags($link[2]));

            return $label === '' || html_entity_decode($label) === html_entity_decode($link[1]) ? $link[1] : $label.': '.$link[1];
        }, $text);
        $text = (string) preg_replace('#</td>\s*(<td\b[^>]*align="right")#i', ': $1', $text);
        $text = (string) preg_replace(['#<br\s*/?>#i', '#</(?:tr|div)>#i', '#</(?:p|h\d|table)>#i'], ["\n", "\n", "\n\n"], $text);
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5);

        return trim((string) preg_replace(['/[ \t\x{A0}]+/u', '/ ?\n ?/', '/\n{3,}/'], [' ', "\n", "\n\n"], $text));
    }

    private static function isOwn(string $url): bool
    {
        $host = Str::lower((string) parse_url($url, PHP_URL_HOST));

        return $host !== '' && in_array($host, array_map(fn (mixed $own): string => Str::lower((string) $own), [
            parse_url((string) config('app.url'), PHP_URL_HOST), config('tenancy.single_host'), config('tenancy.platform_host'),
            config('tenancy.workspace_host'), config('tenancy.forms_host'), config('tenancy.website_host'),
        ]), true);
    }
}
