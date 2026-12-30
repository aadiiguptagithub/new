<?php

namespace App\Domain\Platform\Actions;

use Closure;
use Illuminate\Support\Str;

/**
 * Why Gmail would refuse an email or put it into spam: it asks the domain of the sender who may send for it (SPF),
 * for the key of the signature (DKIM) and what to do with fakes (DMARC). All three are DNS records of that domain.
 */
class MailDomainCheck
{
    /** What a mail company asks for in the SPF record, by a part of its SMTP host. */
    private const SPF = ['hostinger' => '_spf.mail.hostinger.com', 'gmail' => '_spf.google.com', 'google' => '_spf.google.com', 'amazonaws' => 'amazonses.com',
        'mailgun' => 'mailgun.org', 'brevo' => 'spf.brevo.com', 'postmark' => 'spf.mtasv.net', 'zoho' => 'zoho.in', 'office365' => 'spf.protection.outlook.com'];

    /** The names most mail companies keep their key under; another name is possible, so a miss is not an error. */
    private const DKIM = ['hostingermail-a', 'hostingermail-b', 'hostingermail-c', 'default', 'google', 'mail', 'brevo1', 'brevo2', 'k1', 'mx', 'pic', 'selector1', 'selector2', 'zoho', 'zmail', 'titan1', 's1', 's2'];

    /** @param  (Closure(string, int): list<array<string, mixed>>)|null  $lookup  stands in for the DNS in tests */
    public function __construct(private ?Closure $lookup = null) {}

    /**
     * @param  array<string, mixed>  $smtp
     * @return array{domain: string, rows: list<array{name: string, state: string, note: string}>}|null null while no sender is saved
     */
    public function report(array $smtp): ?array
    {
        $domain = Str::lower(Str::after((string) ($smtp['smtp_from'] ?? ''), '@'));
        if (preg_match('/\A(?:[a-z0-9-]+\.)+[a-z]{2,}\z/', $domain) !== 1) {
            return null;
        }
        $rows = [];
        $login = Str::lower((string) ($smtp['smtp_user'] ?? ''));
        if (str_contains($login, '@')) {
            $same = Str::after($login, '@') === $domain;
            $rows[] = ['name' => 'Sender address', 'state' => $same ? 'ok' : 'missing', 'note' => $same
                ? 'The emails come from the same domain that signs in to the mail server.'
                : 'You sign in as '.$login.' but send as '.$smtp['smtp_from'].'. Use a sender address of the same domain.'];
        }

        $spf = $this->text($domain, 'v=spf1');
        $include = collect(self::SPF)->first(fn (string $value, string $host): bool => str_contains((string) ($smtp['smtp_host'] ?? ''), $host));
        $covered = $spf !== null && ($include === null || str_contains($spf, $include));
        $rows[] = ['name' => 'SPF', 'state' => $covered ? 'ok' : 'missing', 'note' => match (true) {
            $covered => 'The domain says who may send for it.',
            $spf !== null => 'The SPF record does not name your mail company. Add include:'.$include.' to it.',
            default => 'Add a TXT record for '.$domain.' with: v=spf1 include:'.($include ?? '(the name your mail company gives you)').' ~all',
        }];

        $key = collect(self::DKIM)->first(fn (string $name): bool => $this->find($name.'._domainkey.'.$domain, DNS_TXT) !== [] || $this->find($name.'._domainkey.'.$domain, DNS_CNAME) !== []);
        $rows[] = ['name' => 'DKIM', 'state' => $key !== null ? 'ok' : 'unknown', 'note' => $key !== null
            ? 'The emails carry a signature Gmail can check.'
            : 'No key was found under the usual names. Open the DNS or email settings of your mail company and switch DKIM on.'];

        $parent = implode('.', array_slice(explode('.', $domain), 1));
        $policy = $this->text('_dmarc.'.$domain, 'v=DMARC1') ?? (substr_count($domain, '.') > 1 ? $this->text('_dmarc.'.$parent, 'v=DMARC1') : null);
        $rows[] = ['name' => 'DMARC', 'state' => $policy !== null ? 'ok' : 'missing', 'note' => $policy !== null
            ? 'The domain says what to do with fake emails.'
            : 'Add a TXT record named _dmarc.'.$domain.' with: v=DMARC1; p=none'];

        return ['domain' => $domain, 'rows' => $rows];
    }

    private function text(string $name, string $start): ?string
    {
        return collect($this->find($name, DNS_TXT))->map(fn (array $record): string => (string) ($record['txt'] ?? ''))
            ->first(fn (string $text): bool => str_starts_with(Str::lower($text), Str::lower($start)));
    }

    /** @return list<array<string, mixed>> */
    private function find(string $name, int $type): array
    {
        return $this->lookup !== null ? ($this->lookup)($name, $type) : (@dns_get_record($name, $type) ?: []);
    }
}
