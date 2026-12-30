<?php

namespace App\Domain\Platform\Actions;

use App\Domain\Billing\SaasInvoiceDocument;
use App\Domain\Retention\FreeLimitExcess;
use App\Domain\Retention\FreeLimitRules;
use Illuminate\Database\Query\Builder;
use Illuminate\Mail\SentMessage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Throwable;

class SaasEmails
{
    private const INVOICE = 'subscription-invoice';

    /** An email that waited longer than this for a mail server is old news and is not sent any more. */
    private const NEWS_DAYS = 3;

    public function enqueue(int $tenant, string $template, string $event, array $bindings): void
    {
        $now = now();
        $encoded = json_encode($bindings, JSON_THROW_ON_ERROR);
        $rows = [[
            'tenant_id' => $tenant,
            'template' => $template,
            'event_key' => $event,
            'bindings' => $encoded,
            'created_at' => $now,
            'updated_at' => $now,
        ]];

        $saved = app(PlatformSettings::class)->read('email-templates');
        foreach (($saved['library'] ?? []) as $customKey => $entry) {
            if (! isset(EmailTemplates::DEFAULTS[$customKey]) && is_array($entry) && ($entry['trigger'] ?? null) === $template) {
                $rows[] = [
                    'tenant_id' => $tenant,
                    'template' => mb_substr((string) $customKey, 0, 64),
                    'event_key' => $event,
                    'bindings' => $encoded,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        DB::table('saas_email_outbox')->upsert($rows, ['tenant_id', 'template', 'event_key'], ['event_key']);
    }

    /** Where the button of an email leads; the invoice email has its own link. */
    private function action(string $trigger): ?string
    {
        return match ($trigger) {
            'workspace-welcome', self::INVOICE, 'account-suspension' => null,
            'whatsapp-stopped' => 'Open WhatsApp connections: '.route('workspace.whatsapp.connections'),
            'refund-approved' => 'See your invoices: '.route('workspace.billing.index'),
            'subscription-renewal', 'plan-grace', 'plan-ended' => 'Renew now: '.route('workspace.billing.index'),
            default => 'Open Plan & Billing: '.route('workspace.billing.index'),
        };
    }

    /** One email for every real change of plan; the subscription's revision keeps it to one. */
    public function planChanged(int $tenant, string $from, string $to, string $subscription, int $revision): void
    {
        if ($from !== $to) {
            $this->enqueue($tenant, 'plan-changed', $subscription.':'.$revision, ['old_plan' => $from, 'plan' => $to]);
        }
    }

    /** Send an invoice to its company once more; two clicks in the same minute stay one email. */
    public function invoiceAgain(object $invoice): void
    {
        DB::table('saas_email_outbox')->upsert([[
            'tenant_id' => $invoice->tenant_id,
            'template' => self::INVOICE,
            'event_key' => $invoice->number.':'.now()->format('ymdHi'),
            'bindings' => json_encode(['invoice_no' => $invoice->number], JSON_THROW_ON_ERROR),
            'created_at' => now(),
            'updated_at' => now(),
        ]], ['tenant_id', 'template', 'event_key'], ['event_key']);
    }

    /** The newest email of an invoice: its state and time, or null when none was ever made. */
    public function lastInvoiceEmail(object $invoice): ?object
    {
        return DB::table('saas_email_outbox')->where('tenant_id', $invoice->tenant_id)->where('template', self::INVOICE)
            ->where(fn ($events) => $events->where('event_key', $invoice->number)->orWhere('event_key', 'like', $invoice->number.':%'))
            ->orderByDesc('id')->first(['state', 'last_error', 'updated_at']);
    }

    /** Who gets the emails of a company: its first active owner with a verified address. */
    public function ownerEmail(int $tenant): ?string
    {
        return $this->owners($tenant)->orderBy('member.id')->value('user.email');
    }

    /** Whether an email would really leave this server: with the SMTP of SaaS Admin, or the mailer of its own setup. */
    public function canSend(PlatformSettings $settings): bool
    {
        return $settings->mailReady() || ! app()->isProduction() || ! in_array(config('mail.platform_fallback'), ['log', 'array'], true);
    }

    public function deliver(PlatformSettings $settings): void
    {
        // Without a mail server the emails wait, and leave as soon as SaaS Admin has switched SMTP on.
        if (! $this->canSend($settings)) {
            return;
        }
        $outbox = DB::table('saas_email_outbox');
        (clone $outbox)->where('state', 'sending')->where('updated_at', '<', now()->subMinutes(15))
            ->update(['state' => 'uncertain', 'last_error' => 'Timed out waiting for SMTP handoff.', 'updated_at' => now()]);

        (clone $outbox)->where('state', 'pending')->where('updated_at', '<', now()->subDays(self::NEWS_DAYS))
            ->update(['state' => 'skipped', 'last_error' => 'Waited more than '.self::NEWS_DAYS.' days for a mail server.', 'updated_at' => now()]);

        $templates = EmailTemplates::library($settings->read('email-templates'));
        foreach ((clone $outbox)->where('state', 'pending')->orderBy('id')->limit(10)->get() as $item) {
            $row = (clone $outbox)->where('id', $item->id);
            if ((clone $row)->where('state', 'pending')->update([
                'state' => 'sending',
                'attempts' => DB::raw('attempts + 1'),
                'updated_at' => now(),
            ]) !== 1) {
                continue;
            }
            $state = 'uncertain';
            $error = null;
            try {
                $template = $templates[$item->template] ?? null;
                if ($template === null) {
                    $state = 'skipped';
                    $error = 'Template no longer exists in library.';
                } else {
                    $trigger = (string) ($template['trigger'] ?? $item->template);
                    $recipient = $this->recipient($item, $trigger);
                    if ($recipient === null) {
                        $state = 'skipped';
                        $error = 'No eligible verified workspace owner matched.';
                    } else {
                        // Only what this event really knows is filled in. Preview sample values never reach a customer.
                        $bindings = array_replace(json_decode($item->bindings, true, flags: JSON_THROW_ON_ERROR), ['company' => $recipient->company]);
                        unset($bindings['ends_at'], $bindings['notice']);
                        $invoice = $trigger === self::INVOICE ? $this->invoice($item, $bindings) : null;
                        $bindings = array_replace($bindings, $invoice['bindings'] ?? []);
                        $subject = str_replace(["\r", "\n"], ' ', EmailTemplates::render($template['subject'], $bindings));
                        $body = EmailTemplates::render($template['body'], $bindings);
                        if (preg_match('/\{\{\s*[a-z_]+\s*\}\}/', $subject.' '.$body) === 1) {
                            $state = 'skipped';
                            $error = 'Template uses a placeholder this event does not provide.';
                        } else {
                            // A template that names its own link keeps it as the only button.
                            $action = str_contains($body, '://') ? null : $this->action($trigger);
                            $body .= $action === null ? '' : "\n\n".$action;
                            $address = fn ($message) => $message->to($recipient->email)->subject($subject);
                            $result = $invoice === null ? Mail::raw($body, $address) : $this->mailInvoice($invoice, $template['body'], $bindings, $address);
                            $state = $result === null ? 'uncertain' : 'sent';
                        }
                    }
                }
            } catch (Throwable $e) {
                // Transport may have accepted the message. Leave an auditable state without replaying the handoff.
                $error = mb_substr($e::class, 0, 250);
            }
            $row->where('state', 'sending')->update([
                'state' => $state,
                'last_error' => $state === 'sent' ? null : $error,
                'updated_at' => now(),
            ]);
        }
    }

    /**
     * The invoice an email is about: what the template may name, and what the email shows of it.
     *
     * @param  array<string, mixed>  $bindings
     * @return array{bindings: array<string, string>, paper: array<string, mixed>, link: string}|null
     */
    private function invoice(object $item, array $bindings): ?array
    {
        $invoice = DB::table('saas_invoices')->where('tenant_id', $item->tenant_id)->where('number', $bindings['invoice_no'] ?? '')->first();
        if ($invoice === null) {
            return null;
        }
        $document = app(SaasInvoiceDocument::class);
        $paper = $document->paper($invoice);
        $link = $document->link($invoice);

        return ['paper' => $paper, 'link' => $link, 'bindings' => [
            'invoice_no' => $paper['number'], 'invoice_link' => $link, 'plan' => (string) $invoice->plan_name, 'amount' => $paper['net'],
        ]];
    }

    /**
     * The invoice email: the text of the template, a button to the web page of the invoice, and the same as
     * plain text. A template written before the link existed gets the link all the same.
     *
     * @param  array{bindings: array<string, string>, paper: array<string, mixed>, link: string}  $invoice
     * @param  array<string, mixed>  $bindings
     */
    private function mailInvoice(array $invoice, string $template, array $bindings, callable $address): ?SentMessage
    {
        $text = EmailTemplates::render($template, $bindings);
        if (! str_contains($text, $invoice['link'])) {
            $text .= "\n\nView, print or download it here:\n".$invoice['link'];
        }
        $intro = trim(EmailTemplates::render($template, ['invoice_link' => ''] + $bindings));

        return Mail::send(['html' => 'emails.saas-invoice', 'raw' => $text], ['paper' => $invoice['paper'], 'link' => $invoice['link'], 'intro' => $intro], $address);
    }

    private function owners(int $tenant): Builder
    {
        return DB::table('memberships as member')
            ->join('users as user', 'user.id', '=', 'member.user_id')
            ->join('tenants as tenant', 'tenant.id', '=', 'member.tenant_id')
            ->where('member.tenant_id', $tenant)->where('member.role', 'owner')->where('member.status', 'active')
            ->whereNotNull('user.email_verified_at');
    }

    private function recipient(object $item, string $trigger): ?object
    {
        $query = $this->owners((int) $item->tenant_id);
        if ($trigger === 'subscription-renewal') {
            $bindings = json_decode($item->bindings, true, flags: JSON_THROW_ON_ERROR);
            $query->join('tenant_subscriptions as subscription', 'subscription.tenant_id', '=', 'tenant.id')
                ->where('tenant.status', 'active')->where('subscription.status', 'active')
                ->where('subscription.ends_at', $bindings['ends_at'])->where('subscription.ends_at', '>', now());
        } elseif (in_array($trigger, ['trial-ending', 'plan-grace', 'plan-ended'], true)) {
            // Paid, extended or switched to another plan before the email left: it would no longer be true.
            $bindings = json_decode($item->bindings, true, flags: JSON_THROW_ON_ERROR);
            $query->join('tenant_subscriptions as subscription', 'subscription.tenant_id', '=', 'tenant.id')
                ->where('tenant.status', 'active')->where('subscription.ends_at', $bindings['ends_at'])
                ->where('subscription.ends_at', $trigger === 'trial-ending' ? '>' : '<=', now())
                ->whereIn('subscription.status', $trigger === 'trial-ending' ? ['trial'] : ($trigger === 'plan-grace' ? ['active', 'grace'] : ['trial', 'active', 'grace', 'expired']));
        } elseif (in_array($trigger, ['over-limit', 'over-limit-deletion'], true)) {
            // Paid, left alone or given more days before the email left: its date would no longer be true.
            $bindings = json_decode($item->bindings, true, flags: JSON_THROW_ON_ERROR);
            $query->join(FreeLimitRules::TABLE.' as notice', 'notice.tenant_id', '=', 'tenant.id')
                ->where('tenant.status', 'active')->where('notice.exempt', false)->whereNotNull('notice.started_at')
                ->where('notice.delete_after', $bindings['notice'] ?? null)
                ->whereExists(app(FreeLimitExcess::class)->studios((int) $item->tenant_id)->selectRaw('1'));
        } elseif ($trigger === 'account-suspension') {
            $query->where('tenant.status', 'suspended');
        }

        return $query->orderBy('member.id')->first(['user.email', 'tenant.name as company']);
    }
}
