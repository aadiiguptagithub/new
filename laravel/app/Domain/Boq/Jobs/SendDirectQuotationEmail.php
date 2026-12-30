<?php

namespace App\Domain\Boq\Jobs;

use App\Domain\Boq\BoqAccess;
use App\Domain\Boq\BoqQuotations;
use App\Domain\Boq\Models\BoqCategory;
use App\Domain\Boq\QuotationDelivery;
use App\Domain\Boq\QuotationPdf;
use App\Domain\Boq\QuotationTransport;
use App\Domain\Boq\SmtpQuotationTransport;
use App\Domain\Entitlements\PlanConflict;
use App\Domain\Platform\Actions\PlatformSmtp;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use App\Support\MailPage;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Symfony\Component\Mime\Email;
use Throwable;

class SendDirectQuotationEmail implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 90;

    public function __construct(
        public int $tenantId,
        public int $actorId,
        public string $quotationPublicId,
        public string $toEmail,
        public string $include,
        public string $bodyText,
        public ?string $webLinkUrl = null,
        public ?string $pdfDeliveryPublicId = null,
    ) {
        $this->onQueue('mail')->afterCommit();
    }

    public function handle(TenantContext $context, BoqQuotations $quotes, QuotationDelivery $deliveries, QuotationPdf $pdfService): void
    {
        try {
            $context->set($this->tenantId);
            if (! app(BoqAccess::class)->allows()) {
                $this->releaseQueuedDraft($quotes, 'Workspace subscription is currently inactive or does not allow quotation delivery.');

                return;
            }
            $actor = User::whereKey($this->actorId)->where('status', 'active')->first();
            if ($actor === null || ! Gate::forUser($actor)->allows('create', BoqCategory::class)) {
                $this->releaseQueuedDraft($quotes, 'The sender no longer has permission to deliver quotations.');

                return;
            }

            $preFlight = DB::transaction(function () use ($quotes, $actor): ?array {
                app(BoqAccess::class)->lock();
                $quote = $quotes->query()->where('public_id', $this->quotationPublicId)->lockForUpdate()->first();
                if ($quote === null || ! in_array($quote->status, ['draft', 'send_queued', 'sent', 'accepted'], true)) {
                    return null;
                }
                $view = $quotes->present($quote);
                if ($quote->status !== 'accepted' && $view['expired']) {
                    $this->releaseQueuedDraft($quotes, 'Quotation expired before email delivery.');

                    return null;
                }
                if (in_array($quote->status, ['draft', 'send_queued'], true)) {
                    if (! $view['current_source']) {
                        if ($quote->status === 'send_queued') {
                            $quotes->query()->where('id', $quote->id)->update(['status' => 'draft', 'revision' => (int) $quote->revision + 1, 'updated_at' => now()]);
                        }
                        $quotes->event((int) $quote->id, 'email_failed', $actor->id, [
                            'recipient' => $this->toEmail,
                            'include' => $this->include,
                            'reason' => 'Quotation is out of date with the current BOQ.',
                        ]);

                        return null;
                    }
                    try {
                        $quotes->assertCanSendOrSupersede($quote, $actor);
                    } catch (PlanConflict $conflict) {
                        if ($quote->status === 'send_queued') {
                            $quotes->query()->where('id', $quote->id)->update(['status' => 'draft', 'revision' => (int) $quote->revision + 1, 'updated_at' => now()]);
                        }
                        $quotes->event((int) $quote->id, 'email_failed', $actor->id, [
                            'recipient' => $this->toEmail,
                            'include' => $this->include,
                            'reason' => Str::limit($conflict->getMessage(), 200, ''),
                        ]);

                        return null;
                    }
                }

                return ['quote' => $quote, 'view' => $view];
            }, 3);
            if ($preFlight === null) {
                return;
            }
            $quote = $preFlight['quote'];
            $snapshot = $preFlight['view']['snapshot'];
            $pdfRow = $this->pdfDeliveryPublicId !== null
                ? $deliveries->query()->where('quotation_id', $quote->id)->where('public_id', $this->pdfDeliveryPublicId)->first()
                : null;
            // An email that promised the PDF never leaves without it.
            $pdfOnDisk = $pdfRow !== null && is_string($pdfRow->pdf_hash) && is_file($pdfService->path($pdfRow));
            if (in_array($this->include, ['pdf', 'both'], true) && ! $pdfOnDisk) {
                $this->releaseQueuedDraft($quotes, 'The quotation PDF was not available, so the email was not sent.', always: true);

                return;
            }

            $subject = $snapshot['company']['name'].' · Quotation '.$quote->number;
            $page = MailPage::html($subject, $this->bodyText, MailPage::studio($snapshot['company'], (int) $quote->tenant_id));
            $platformTransport = app()->bound(QuotationTransport::class) ? app(QuotationTransport::class) : app(SmtpQuotationTransport::class);
            if ($platformTransport->ready()) {
                $mime = (new Email)
                    ->from((string) config('mail.from.address'), (string) ($snapshot['company']['name'] ?: config('mail.from.name')))
                    ->to($this->toEmail)
                    ->subject($subject)
                    ->text($this->bodyText)->html($page);
                if ($pdfRow !== null) {
                    $mime->attachFromPath($pdfService->verifiedPath($pdfRow), $quote->number.'.pdf', 'application/pdf');
                }
                if (app()->bound(QuotationTransport::class) && ! ($platformTransport instanceof SmtpQuotationTransport) && $pdfRow !== null && $this->webLinkUrl !== null) {
                    $platformTransport->send($snapshot, $this->webLinkUrl, $pdfService->verifiedPath($pdfRow), $pdfRow->public_id);
                } else {
                    app(PlatformSmtp::class)->send($mime);
                }
            } else {
                $toEmail = $this->toEmail;
                Mail::raw($this->bodyText, function ($mail) use ($toEmail, $subject, $snapshot, $pdfRow, $pdfService, $quote, $page): void {
                    $mail->html($page)->to($toEmail)
                        ->subject($subject)
                        ->from((string) config('mail.from.address'), (string) ($snapshot['company']['name'] ?: config('mail.from.name')));
                    if ($pdfRow !== null) {
                        $mail->attach($pdfService->verifiedPath($pdfRow), [
                            'as' => $quote->number.'.pdf',
                            'mime' => 'application/pdf',
                        ]);
                    }
                });
            }

            DB::transaction(function () use ($quotes, $actor, $quote): void {
                app(BoqAccess::class)->lock();
                $fresh = $quotes->query()->where('id', $quote->id)->lockForUpdate()->firstOrFail();
                if (in_array($fresh->status, ['draft', 'send_queued'], true)) {
                    $quotes->query()->where('id', $fresh->id)->update([
                        'status' => 'sent',
                        'sent_at' => $fresh->sent_at ?? now(),
                        'revision' => (int) $fresh->revision + 1,
                        'updated_at' => now(),
                    ]);
                    $quotes->supersedePriorOnSend((int) $fresh->id, $actor->id);
                }
                $quotes->event($fresh->id, 'email_sent', $actor->id, [
                    'include' => $this->include,
                    'recipient' => $this->toEmail,
                ]);
            }, 3);
        } finally {
            $context->clear();
        }
    }

    /**
     * The email did not go: a queued draft is a draft again and the reason is written on the quotation.
     * With $always the reason is also recorded for a quotation that was already sent earlier (a re-send).
     */
    private function releaseQueuedDraft(BoqQuotations $quotes, string $reason, bool $always = false): void
    {
        DB::transaction(function () use ($quotes, $reason, $always): void {
            $quote = $quotes->query()->where('public_id', $this->quotationPublicId)->lockForUpdate()->first(['id', 'status', 'revision']);
            if ($quote === null || ($quote->status !== 'send_queued' && ! $always)) {
                return;
            }
            $quotes->query()->where('id', $quote->id)->where('status', 'send_queued')->update([
                'status' => 'draft',
                'revision' => (int) $quote->revision + 1,
                'updated_at' => now(),
            ]);
            $quotes->event((int) $quote->id, 'email_failed', $this->actorId, [
                'recipient' => $this->toEmail,
                'include' => $this->include,
                'reason' => Str::limit($reason, 200, ''),
            ]);
        }, 3);
    }

    public function failed(?Throwable $e): void
    {
        $context = app(TenantContext::class);
        $context->clear();
        $context->set($this->tenantId);
        try {
            $quotes = app(BoqQuotations::class);
            $quote = $quotes->query()->where('public_id', $this->quotationPublicId)->first(['id', 'status', 'revision']);
            if ($quote !== null) {
                if ($quote->status === 'send_queued') {
                    $quotes->query()->where('id', $quote->id)->where('status', 'send_queued')->update([
                        'status' => 'draft',
                        'revision' => (int) $quote->revision + 1,
                        'updated_at' => now(),
                    ]);
                }
                $quotes->event((int) $quote->id, 'email_failed', $this->actorId, [
                    'recipient' => $this->toEmail,
                    'include' => $this->include,
                    'reason' => Str::limit($e?->getMessage() ?? 'SMTP delivery failed', 200, ''),
                ]);
            }
        } catch (Throwable) {
            // Never throw inside failed() handler.
        } finally {
            $context->clear();
        }
    }
}
