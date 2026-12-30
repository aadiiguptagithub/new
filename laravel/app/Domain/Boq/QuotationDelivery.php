<?php

namespace App\Domain\Boq;

use App\Domain\Boq\Jobs\PrepareQuotation;
use App\Domain\Boq\Jobs\SendDirectQuotationEmail;
use App\Domain\Boq\Models\BoqCategory;
use App\Domain\Entitlements\EntitlementDenied;
use App\Domain\Entitlements\PlanConflict;
use App\Domain\Entitlements\PlanPrice;
use App\Domain\Integrations\IntegrationPlan;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use App\Support\DisplayTime;
use App\Support\FriendlyUrl;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

class QuotationDelivery
{
    public const PDF_UNAVAILABLE = 'This server cannot make PDFs right now, so nothing was sent. Send the web link instead, or ask your administrator to check the PDF setup.';

    public const PDF_FAILED = 'The PDF could not be made, so nothing was sent. Try again in a minute, or send the web link instead.';

    public const PDF_FAILED_AFTER_SENT = 'The quotation is marked as sent, but its PDF could not be made. Try the PDF again in a minute, or share the web link.';

    public function __construct(private TenantContext $context, private BoqQuotations $quotes) {}

    public function query(): Builder
    {
        return DB::table('boq_quotation_deliveries')->where('tenant_id', $this->context->id());
    }

    public function request(User $actor, string $public, string $mode, array $data): array
    {
        return DB::transaction(function () use ($actor, $public, $mode, $data): array {
            app(BoqAccess::class)->lock();
            Gate::forUser(User::whereKey($actor->id)->where('status', 'active')->firstOrFail())->authorize('create', BoqCategory::class);
            abort_unless(in_array($mode, ['pdf', 'email', 'link'], true), 404);
            $quote = $this->quotes->find($public);
            if ($mode !== 'pdf') {
                $this->assertWebLinkAllowed((int) $quote->tenant_id);
            }
            $request = hash('sha256', strtolower($data['request_key']));
            $hash = $this->quotes->fingerprint([$quote->public_id, $mode, $data['revision']]);
            $prior = $this->query()->where('request_hash', $request)->first();
            if ($prior !== null) {
                if (! hash_equals($prior->payload_hash, $hash)) {
                    throw new PlanConflict('The request key was already used for another quotation action.');
                }

                $response = ['delivery' => $prior->public_id, 'status' => $prior->status];
                if ($prior->mode === 'link') {
                    $response['url'] = $this->shareUrl($prior, $quote);
                }

                return $response;
            }
            $view = $this->quotes->present($quote);
            if ((int) $quote->revision !== (int) $data['revision']) {
                throw new PlanConflict('The quotation changed or cannot be sent. Reload before continuing.');
            }
            if ($mode !== 'pdf' && $quote->status !== 'accepted' && $view['expired']) {
                throw new PlanConflict('This quotation has expired. Revise its validity before sharing.');
            }
            if ($mode === 'email' && ($quote->status !== 'draft' || ! $view['current_source'])) {
                throw new PlanConflict('The quotation changed or cannot be sent. Reload before continuing.');
            }
            if ($mode === 'link' && (! in_array($quote->status, ['draft', 'sent', 'accepted'], true) || ($quote->status === 'draft' && ! $view['current_source']))) {
                throw new PlanConflict('A web link can only be generated for a current draft, sent, or accepted quotation.');
            }
            if ($mode === 'email' && (! filter_var($view['snapshot']['recipient']['email'], FILTER_VALIDATE_EMAIL) || $this->query()->where('quotation_id', $quote->id)->where('status', 'uncertain')->exists())) {
                throw new PlanConflict('A valid saved recipient and a resolved delivery state are required. Revise the BOQ/quotation if recipient details changed.');
            }
            if ($mode === 'pdf') {
                $this->assertMayExport($quote, $actor);
            }
            if ($quote->status === 'draft' && in_array($mode, ['email', 'link'], true)) {
                $this->quotes->assertCanSendOrSupersede($quote, $actor);
                $this->quotes->releaseToClient($quote, $actor);
            }
            $publicId = (string) Str::ulid();
            $token = bin2hex(random_bytes(32));
            if ($mode === 'link') {
                $this->query()->insert([
                    'tenant_id' => $this->context->id(), 'quotation_id' => $quote->id, 'public_id' => $publicId,
                    'requested_by' => $actor->id, 'request_hash' => $request, 'payload_hash' => $hash, 'mode' => 'link',
                    'status' => 'accepted', 'job_key' => null, 'pdf_hash' => null,
                    'token_hash' => hash('sha256', $token), 'encrypted_token' => Crypt::encryptString($token),
                    'expires_at' => now()->addDays(30), 'dispatched_at' => now(),
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                if ($quote->status === 'draft') {
                    $this->quotes->query()->where('id', $quote->id)->update([
                        'status' => 'sent',
                        'sent_at' => $quote->sent_at ?? now(),
                        'revision' => $quote->revision + 1,
                        'updated_at' => now(),
                    ]);
                    $this->quotes->supersedePriorOnSend((int) $quote->id, $actor->id);
                }
                $this->quotes->event($quote->id, 'link_shared', $actor->id);
                $recipientName = $view['snapshot']['recipient']['name'] ?? null;
                $friendlyShare = FriendlyUrl::id($publicId, $quote->number, $recipientName);

                return [
                    'delivery' => $publicId,
                    'status' => 'accepted',
                    'url' => route('public.quotation.show', $friendlyShare).'#'.$token,
                ];
            }
            if ($this->query()->whereIn('status', ['pending', 'rendering', 'handing_off'])->count() >= 5) {
                throw new PlanConflict('Five quotation documents are already being prepared. Wait for completion before starting another.');
            }
            app(QuotationFiles::class)->reserve($publicId);
            $this->query()->insert(['tenant_id' => $this->context->id(), 'quotation_id' => $quote->id, 'public_id' => $publicId,
                'requested_by' => $actor->id, 'request_hash' => $request, 'payload_hash' => $hash, 'mode' => $mode,
                'job_key' => (new PrepareQuotation($this->context->id(), $publicId))->durableKey(),
                'token_hash' => hash('sha256', $token), 'encrypted_token' => Crypt::encryptString($token), 'expires_at' => now()->addDays(7),
                'dispatched_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
            if ($mode === 'email') {
                $this->quotes->query()->where('id', $quote->id)->update(['status' => 'send_queued', 'revision' => $quote->revision + 1, 'updated_at' => now()]);
            }
            $this->quotes->event($quote->id, $mode.'_queued', $actor->id);
            PrepareQuotation::dispatch($this->context->id(), $publicId)->afterCommit();

            return ['delivery' => $publicId, 'status' => 'pending'];
        }, 3);
    }

    /** The PDF of a draft that is not approved yet stays with whoever runs the BOQ desk. */
    public function assertMayExport(object $quote, User $actor): void
    {
        if (! $this->quotes->mayExport($quote, $actor)) {
            throw new PlanConflict('This draft is not approved yet. Its PDF opens once the BOQ Lead approves it.');
        }
    }

    /** Plans marked "BOQ as PDF only" send the quotation as a PDF: no client web link. */
    private function assertWebLinkAllowed(int $tenantId): void
    {
        if (IntegrationPlan::pdfOnly($tenantId)) {
            throw new PlanConflict('Your current plan sends quotations as a PDF only. Send the PDF by email or download it, or upgrade in Plan & Billing to share a client web link.');
        }
    }

    public function revoke(User $actor, string $public, string $delivery): void
    {
        DB::transaction(function () use ($actor, $public, $delivery): void {
            DB::table('tenants')->where('id', $this->context->id())->where('status', 'active')->lockForUpdate()->firstOrFail();
            Gate::forUser(User::whereKey($actor->id)->where('status', 'active')->firstOrFail())->authorize('create', BoqCategory::class);
            $quote = $this->quotes->find($public);
            $row = FriendlyUrl::where($this->query()->where('quotation_id', $quote->id), $delivery)->firstOrFail();
            $this->query()->where('id', $row->id)->update(['revoked_at' => now(), 'updated_at' => now()]);
            $this->quotes->event($quote->id, 'share_revoked', $actor->id);
        });
    }

    public function shareUrl(object $delivery, ?object $quote = null): string
    {
        if ($quote === null && isset($delivery->quotation_id)) {
            $quote = DB::table('boq_quotations')->where('id', $delivery->quotation_id)->first(['number', 'snapshot']);
        }
        $recipient = null;
        if ($quote !== null && isset($quote->snapshot)) {
            $decoded = json_decode((string) $quote->snapshot, true);
            $recipient = is_array($decoded) ? ($decoded['recipient']['name'] ?? null) : null;
        }
        $friendly = $quote !== null
            ? FriendlyUrl::id($delivery->public_id, $quote->number ?? null, $recipient)
            : $delivery->public_id;

        return route('public.quotation.show', $friendly).'#'.Crypt::decryptString($delivery->encrypted_token);
    }

    /** The live private link behind a share address and its key; anything else is "not found". */
    private function clientLink(string $public, string $token): object
    {
        abort_unless(preg_match('/^[a-f0-9]{64}$/D', $token) === 1, 404);
        $row = FriendlyUrl::where(DB::table('boq_quotation_deliveries'), $public)
            ->whereIn('mode', ['email', 'link'])->where('status', 'accepted')
            ->whereNull('revoked_at')->where('expires_at', '>', now())->first();
        abort_unless($row !== null && hash_equals($row->token_hash, hash('sha256', $token)), 404);
        abort_unless(DB::table('tenants')->where('id', $row->tenant_id)->where('status', 'active')->exists(), 404);

        return $row;
    }

    /**
     * The quotation a client may read or answer: it went out and is still open or final. Needs the studio set.
     * An ended plan stops the studio from sending new ones, never its client from reading the one they were sent.
     */
    private function clientQuote(int $quotationId): object
    {
        $quote = $this->quotes->query()->where('id', $quotationId)->firstOrFail();
        abort_unless(in_array($quote->status, ['sent', 'accepted'], true) && $quote->sent_at !== null, 404);

        return $quote;
    }

    /**
     * The client's note on the quotation behind their private link: the change they want.
     *
     * @return array{remark: object, remarks: Collection<int, \stdClass>}
     */
    public function publicRemark(string $public, string $token, string $body, ?string $author): array
    {
        $row = $this->clientLink($public, $token);
        $this->context->set($row->tenant_id);
        try {
            $quote = $this->clientQuote((int) $row->quotation_id);
            $remarks = app(QuotationRemarks::class);

            return ['remark' => $remarks->add($quote, $body, $author), 'remarks' => $remarks->of((int) $quote->id)];
        } finally {
            $this->context->clear();
        }
    }

    /**
     * A signed address where the client of a PDF-only quotation writes the change they want.
     * It opens for 30 days, or until the quotation's validity date when that is later.
     */
    public function noteUrl(object $quote, array $snapshot): string
    {
        $expiry = now()->addDays(30);
        if (! empty($snapshot['quote_valid_until'])) {
            try {
                $validUntil = CarbonImmutable::parse((string) $snapshot['quote_valid_until'], DisplayTime::timezone())->endOfDay()->setTimezone('UTC');
                $expiry = $validUntil->greaterThan($expiry) ? $validUntil : $expiry;
            } catch (\Throwable) {
            }
        }

        // The quotation's own id, never its number: numbers repeat from studio to studio.
        return URL::temporarySignedRoute('public.quotation.note', $expiry, ['quote' => $quote->public_id]);
    }

    /**
     * What the signed note page shows: which quotation it is about and the notes already written.
     * The signature on the address is the client's key; the full document stays in the PDF they received.
     *
     * @return array{quotation: string, number: string, client: string, company: string, total_minor: int, remarks: Collection<int, \stdClass>}
     */
    public function publicNote(string $quotePublic, ?string $body = null, ?string $author = null): array
    {
        abort_unless(Str::isUlid($quotePublic), 404);
        $found = DB::table('boq_quotations')->where('public_id', strtoupper($quotePublic))->first(['id', 'tenant_id']);
        abort_unless($found !== null && DB::table('tenants')->where('id', $found->tenant_id)->where('status', 'active')->exists(), 404);
        $this->context->set($found->tenant_id);
        try {
            $quote = $this->clientQuote((int) $found->id);
            $snapshot = $this->quotes->present($quote)['snapshot'];
            $remarks = app(QuotationRemarks::class);
            if ($body !== null) {
                $remarks->add($quote, $body, $author);
            }

            return ['quotation' => $quote->public_id, 'number' => (string) $quote->number, 'client' => (string) ($snapshot['recipient']['name'] ?? ''),
                'company' => (string) ($snapshot['company']['name'] ?? ''), 'total_minor' => (int) $snapshot['totals']['grand_total_minor'],
                'remarks' => $remarks->of((int) $quote->id)];
        } finally {
            $this->context->clear();
        }
    }

    public function publicDocument(string $public, string $token, bool $recordOpen = false): array
    {
        $row = $this->clientLink($public, $token);
        // Stateless public requests never inherit another request's tenant context.
        $this->context->set($row->tenant_id);
        try {
            $quote = $this->clientQuote((int) $row->quotation_id);
            $view = $this->quotes->present($quote);

            if ($recordOpen) {
                DB::table('boq_quotation_deliveries')
                    ->where('tenant_id', $row->tenant_id)
                    ->where('id', $row->id)
                    ->update([
                        'open_count' => DB::raw('open_count + 1'),
                        'last_opened_at' => now(),
                        'updated_at' => now(),
                    ]);
            }

            // The PDF that looks like the page. One of an older design is only used where a new one cannot be made.
            $current = $this->findReadyDirectPdf($quote);
            $redesignedAt = $this->quotes->events((int) $quote->id)->where('kind', 'template_changed')->max('created_at');
            $older = $row->pdf_hash !== null && ($redesignedAt === null || $row->created_at > $redesignedAt) ? $row : $this->query()
                ->where('quotation_id', $quote->id)
                ->whereNotNull('pdf_hash')
                ->whereNull('revoked_at')
                ->where('expires_at', '>', now())
                ->whereIn('status', ['ready', 'accepted'])
                ->when($redesignedAt !== null, fn (Builder $rows) => $rows->where('created_at', '>=', $redesignedAt))
                ->orderByDesc('id')
                ->first();

            return [
                'delivery' => $row,
                'pdf_delivery' => $current,
                'older_pdf' => $older !== null && is_file(app(QuotationPdf::class)->path($older)) ? $older : null,
                'snapshot' => $view['snapshot'],
                'template' => QuotationTemplates::normalize($quote->template ?? null),
                'status_label' => ucfirst(str_replace('_', ' ', (string) $quote->status)),
                'branding' => app(QuotationBranding::class)->of($quote),
                // An accepted quotation stays valid whatever its "valid until" date says.
                'expired' => $quote->status !== 'accepted' && (bool) $view['expired'],
                'remarks' => app(QuotationRemarks::class)->of((int) $quote->id),
                // A PDF that was made before is always there for the client; a new one needs the studio's plan.
                'pdf_available' => $current !== null || ($older !== null && is_file(app(QuotationPdf::class)->path($older)))
                    || (app(QuotationPdf::class)->hasRenderer() && app(BoqAccess::class)->allows()),
            ];
        } finally {
            $this->context->clear();
        }
    }

    /**
     * The PDF behind a client's private link. When none exists yet (the design or a picture of the studio was just
     * changed, or the studio never downloaded one) it is made now, once, and kept for the next click. Where that
     * fails the client still gets the PDF that was made before.
     *
     * @return array{delivery: object, number: string}
     */
    public function publicPdf(string $public, string $token): array
    {
        $data = $this->publicDocument($public, $token);
        $ready = $data['pdf_delivery'] ?? $data['older_pdf'];
        $canMake = app(QuotationPdf::class)->hasRenderer();
        abort_unless($ready !== null || $canMake, 404);
        if ($data['pdf_delivery'] === null && $canMake) {
            $link = $data['delivery'];
            $this->context->set($link->tenant_id);
            try {
                $ready = Cache::lock('atelier:'.config('app.env').':tenant:'.$link->tenant_id.':public-pdf:'.$link->quotation_id, 120)
                    ->block(45, function () use ($link): object {
                        $quote = $this->quotes->query()->where('id', $link->quotation_id)->firstOrFail();

                        return $this->findReadyDirectPdf($quote) ?? $this->buildDirectPdf((int) $link->requested_by, $quote);
                    });
            } catch (LockTimeoutException|QuotationPdfFailed) {
                abort_if($ready === null, 503, 'The PDF is not ready. Please try again in a minute.');
            } catch (EntitlementDenied) {
                abort_if($ready === null, 404);
            } finally {
                $this->context->clear();
            }
        }

        return ['delivery' => $ready, 'number' => (string) $data['snapshot']['number']];
    }

    /** One PDF for each revision, design and set of studio pictures. */
    private function directPdfHash(object $quote): string
    {
        return $this->quotes->fingerprint([$quote->public_id, 'direct-pdf', $quote->revision, $quote->template ?? 'editorial', app(QuotationBranding::class)->look((int) $quote->tenant_id)]);
    }

    public function findReadyDirectPdf(object $quote): ?object
    {
        $pdf = app(QuotationPdf::class);
        $existing = $this->query()
            ->where('quotation_id', $quote->id)
            ->where('mode', 'pdf')
            ->where('status', 'ready')
            ->where('payload_hash', $this->directPdfHash($quote))
            ->whereNotNull('pdf_hash')
            ->whereNull('revoked_at')
            ->orderByDesc('id')
            ->first();

        return ($existing !== null && is_file($pdf->path($existing))) ? $existing : null;
    }

    public function ensureDirectPdf(User $actor, string $public): ?object
    {
        $pdf = app(QuotationPdf::class);
        if (! $pdf->hasRenderer()) {
            return null;
        }

        $quote = $this->quotes->find($public);
        $this->assertMayExport($quote, $actor);
        $existing = $this->findReadyDirectPdf($quote);
        if ($existing !== null) {
            return $existing;
        }

        return $this->buildDirectPdf($actor->id, $quote, function () use ($actor): void {
            Gate::forUser(User::whereKey($actor->id)->where('status', 'active')->firstOrFail())->authorize('create', BoqCategory::class);
        });
    }

    private function buildDirectPdf(int $requestedBy, object $quote, ?\Closure $authorize = null): object
    {
        $pdf = app(QuotationPdf::class);
        $view = $this->quotes->present($quote);
        $deliveryRow = DB::transaction(function () use ($requestedBy, $quote, $authorize): object {
            app(BoqAccess::class)->lock();
            if ($authorize !== null) {
                $authorize();
            }
            $publicId = (string) Str::ulid();
            $token = bin2hex(random_bytes(32));
            app(QuotationFiles::class)->reserve($publicId);
            $this->query()->insert([
                'tenant_id' => $this->context->id(),
                'quotation_id' => $quote->id,
                'public_id' => $publicId,
                'requested_by' => $requestedBy,
                'request_hash' => hash('sha256', 'direct-pdf:'.$publicId),
                'payload_hash' => $this->directPdfHash($quote),
                'mode' => 'pdf',
                'status' => 'rendering',
                'job_key' => null,
                'token_hash' => hash('sha256', $token),
                'encrypted_token' => Crypt::encryptString($token),
                'expires_at' => now()->addDays(30),
                'dispatched_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return $this->query()->where('public_id', $publicId)->firstOrFail();
        }, 3);

        try {
            $hash = $pdf->render($deliveryRow, $view['snapshot']);
            app(QuotationFiles::class)->record($deliveryRow, $hash);
            $this->query()->where('id', $deliveryRow->id)->update(['status' => 'ready', 'pdf_hash' => $hash, 'updated_at' => now()]);

            return $this->query()->where('id', $deliveryRow->id)->firstOrFail();
        } catch (\Throwable $e) {
            $this->query()->where('id', $deliveryRow->id)->update(['status' => 'failed', 'failure_code' => 'render_failed', 'updated_at' => now()]);
            app(QuotationFiles::class)->discard($deliveryRow);
            report($e);
            throw new QuotationPdfFailed('The quotation PDF could not be made.', previous: $e);
        }
    }

    public function ensureActiveWebLink(User $actor, string $public, bool $markSent = true): string
    {
        return DB::transaction(function () use ($actor, $public, $markSent): string {
            app(BoqAccess::class)->lock();
            Gate::forUser(User::whereKey($actor->id)->where('status', 'active')->firstOrFail())->authorize('create', BoqCategory::class);
            $quote = $this->quotes->find($public);
            $this->assertWebLinkAllowed((int) $quote->tenant_id);
            $view = $this->quotes->present($quote);
            if (! in_array($quote->status, ['draft', 'sent', 'accepted'], true) || ($quote->status === 'draft' && ! $view['current_source'])) {
                throw new PlanConflict('A web link can only be shared for a current draft, sent, or accepted quotation.');
            }
            if ($quote->status !== 'accepted' && $view['expired']) {
                throw new PlanConflict('This quotation has expired. Revise its validity before sharing.');
            }
            if ($markSent) {
                $this->quotes->releaseToClient($quote, $actor);
            }
            $existing = $this->query()
                ->where('quotation_id', $quote->id)
                ->whereIn('mode', ['link', 'email'])
                ->where('status', 'accepted')
                ->whereNull('revoked_at')
                ->where('expires_at', '>', now())
                ->orderByDesc('id')
                ->first();
            if ($existing !== null) {
                if ($markSent && $quote->status === 'draft') {
                    $this->quotes->query()->where('id', $quote->id)->update([
                        'status' => 'sent',
                        'sent_at' => $quote->sent_at ?? now(),
                        'revision' => $quote->revision + 1,
                        'updated_at' => now(),
                    ]);
                    $this->quotes->supersedePriorOnSend((int) $quote->id, $actor->id);
                }

                return $this->shareUrl($existing, $quote);
            }

            $publicId = (string) Str::ulid();
            $token = bin2hex(random_bytes(32));
            $this->query()->insert([
                'tenant_id' => $this->context->id(),
                'quotation_id' => $quote->id,
                'public_id' => $publicId,
                'requested_by' => $actor->id,
                'request_hash' => hash('sha256', 'share-link:'.$publicId),
                'payload_hash' => $this->quotes->fingerprint([$quote->public_id, 'link', $quote->revision]),
                'mode' => 'link',
                'status' => 'accepted',
                'job_key' => null,
                'pdf_hash' => null,
                'token_hash' => hash('sha256', $token),
                'encrypted_token' => Crypt::encryptString($token),
                'expires_at' => now()->addDays(30),
                'dispatched_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            if ($markSent && $quote->status === 'draft') {
                $this->quotes->query()->where('id', $quote->id)->update([
                    'status' => 'sent',
                    'sent_at' => $quote->sent_at ?? now(),
                    'revision' => $quote->revision + 1,
                    'updated_at' => now(),
                ]);
                $this->quotes->supersedePriorOnSend((int) $quote->id, $actor->id);
            }
            $this->quotes->event($quote->id, 'link_shared', $actor->id);
            $friendlyShare = FriendlyUrl::id($publicId, $quote->number, $view['snapshot']['recipient']['name'] ?? null);

            return route('public.quotation.show', $friendlyShare).'#'.$token;
        }, 3);
    }

    /**
     * @param  array{channel: string, include: string, recipient_email?: ?string, phone?: ?string, message?: ?string}  $data
     * @return array<string, mixed>
     */
    public function shareDirect(User $actor, string $public, array $data): array
    {
        Gate::forUser($actor)->authorize('create', BoqCategory::class);
        $quote = $this->quotes->find($public);
        $view = $this->quotes->present($quote);
        $channel = $data['channel'];
        if ($channel === 'whatsapp' && ! IntegrationPlan::allows((int) $quote->tenant_id, 'personal_whatsapp')) {
            throw new PlanConflict('Sending quotations on WhatsApp is not part of your current plan. Upgrade in Plan & Billing, or use Download PDF or Send via Email.');
        }
        if ($data['include'] !== 'pdf') {
            $this->assertWebLinkAllowed((int) $quote->tenant_id);
        }
        $allowedStatuses = $channel === 'whatsapp'
            ? ['draft', 'send_queued', 'sent', 'accepted']
            : ['draft', 'sent', 'accepted'];
        if (! in_array($quote->status, $allowedStatuses, true) || (in_array($quote->status, ['draft', 'send_queued'], true) && ! $view['current_source'])) {
            throw new PlanConflict('This quotation revision is closed, superseded, or out of date with the BOQ. Open the latest quotation to share.');
        }
        if ($quote->status !== 'accepted' && $view['expired']) {
            throw new PlanConflict('This quotation has expired. Revise its validity before sharing.');
        }
        if (in_array($quote->status, ['draft', 'send_queued'], true)) {
            $this->quotes->assertCanSendOrSupersede($quote, $actor);
        }
        // A promised PDF that cannot be made stops everything here: nothing is approved, marked sent or queued.
        $wantsPdf = in_array($data['include'], ['pdf', 'both'], true);
        if ($wantsPdf && ! app(QuotationPdf::class)->hasRenderer()) {
            throw new PlanConflict(self::PDF_UNAVAILABLE);
        }
        if ($quote->status === 'draft') {
            // Nothing is rendered or linked for the client before the draft is approved.
            DB::transaction(function () use ($actor, $quote): void {
                app(BoqAccess::class)->lock();
                $this->quotes->releaseToClient($this->quotes->query()->where('id', $quote->id)->lockForUpdate()->firstOrFail(), $actor);
            }, 3);
            $quote = $this->quotes->find($quote->public_id);
        }

        $include = $data['include'];
        $snapshot = $view['snapshot'];

        // H-12: For WhatsApp, promote draft/send_queued -> sent BEFORE rendering PDF so PDF is stamped "Sent" with post-send revision
        if ($channel === 'whatsapp') {
            DB::transaction(function () use ($actor, $quote, $include): void {
                app(BoqAccess::class)->lock();
                $fresh = $this->quotes->query()->where('id', $quote->id)->lockForUpdate()->firstOrFail();
                if (in_array($fresh->status, ['draft', 'send_queued'], true)) {
                    $this->quotes->query()->where('id', $fresh->id)->update([
                        'status' => 'sent',
                        'sent_at' => $fresh->sent_at ?? now(),
                        'revision' => (int) $fresh->revision + 1,
                        'updated_at' => now(),
                    ]);
                    $this->quotes->supersedePriorOnSend((int) $fresh->id, $actor->id);
                }
                $this->quotes->event($fresh->id, 'whatsapp_shared', $actor->id, ['include' => $include]);
            }, 3);
            $quote = $this->quotes->find($quote->public_id);
        }

        $webLinkUrl = in_array($include, ['weblink', 'both'], true)
            ? $this->ensureActiveWebLink($actor, $quote->public_id, markSent: false)
            : null;

        $pdfRow = null;
        if ($wantsPdf) {
            try {
                $pdfRow = $this->ensureDirectPdf($actor, $quote->public_id);
            } catch (QuotationPdfFailed) {
                $pdfRow = null;
            }
            if ($pdfRow === null) {
                // WhatsApp marks the quotation sent before its PDF is made (the PDF carries that status), so say so.
                throw new PlanConflict($channel === 'whatsapp' ? self::PDF_FAILED_AFTER_SENT : self::PDF_FAILED);
            }
        }
        $publicPdfUrl = null;
        if ($pdfRow !== null) {
            $pdfExpiry = now()->addDays(7);
            if (! empty($snapshot['quote_valid_until'])) {
                try {
                    $validUntil = CarbonImmutable::parse((string) $snapshot['quote_valid_until'], DisplayTime::timezone())
                        ->endOfDay()
                        ->setTimezone('UTC');
                    if ($validUntil->greaterThan($pdfExpiry)) {
                        $pdfExpiry = $validUntil;
                    }
                } catch (\Throwable) {
                }
            }
            if (! empty($pdfRow->expires_at) && CarbonImmutable::parse((string) $pdfRow->expires_at, 'UTC')->lessThan($pdfExpiry)) {
                $this->query()->where('id', $pdfRow->id)->update(['expires_at' => $pdfExpiry, 'updated_at' => now()]);
            }
            $friendlyPdfShare = FriendlyUrl::id($pdfRow->public_id, $quote->number, $snapshot['recipient']['name'] ?? null);
            $publicPdfUrl = URL::temporarySignedRoute('public.quotation.pdf', $pdfExpiry, ['share' => $friendlyPdfShare]);
        }

        $totalFormatted = '₹'.PlanPrice::formatIndian((int) $snapshot['totals']['grand_total_minor']);
        $customNote = trim((string) ($data['message'] ?? ''));
        $lines = [];
        if ($customNote !== '') {
            $lines[] = $customNote;
            $lines[] = '';
        }
        $lines[] = 'Quotation '.$quote->number.' (V'.$quote->edition.')';
        $lines[] = 'Prepared for: '.$snapshot['recipient']['name'];
        $lines[] = 'Grand total: '.$totalFormatted;
        if ($webLinkUrl !== null) {
            $lines[] = '';
            $lines[] = 'View quotation online: '.$webLinkUrl;
        }
        if ($publicPdfUrl !== null && $channel === 'whatsapp') {
            $lines[] = ($webLinkUrl === null ? "\n" : '').'Download PDF: '.$publicPdfUrl;
        }
        if ($webLinkUrl !== null) {
            $lines[] = 'Want a change? Write it at the bottom of that page.';
        } else {
            // Without a web link the client still needs a place to write the change they want.
            $lines[] = '';
            $lines[] = 'Want a change? Write it here: '.$this->noteUrl($quote, $snapshot);
        }
        $bodyText = trim(implode("\n", $lines));

        if ($channel === 'email') {
            $toEmail = trim((string) ($data['recipient_email'] ?? $snapshot['recipient']['email'] ?? ''));
            if (! filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
                throw new PlanConflict('Enter a valid client email address before sending.');
            }
            $tenantId = $this->context->id();
            $pdfDeliveryPublicId = $pdfRow !== null ? (string) $pdfRow->public_id : null;

            DB::transaction(function () use ($actor, $quote, $include, $toEmail, $tenantId, $bodyText, $webLinkUrl, $pdfDeliveryPublicId): void {
                app(BoqAccess::class)->lock();
                $fresh = $this->quotes->query()->where('id', $quote->id)->lockForUpdate()->firstOrFail();
                if ($fresh->status === 'send_queued') {
                    throw new PlanConflict('This quotation email is already queued for delivery.');
                }
                if ($fresh->status === 'draft') {
                    $this->quotes->assertCanSendOrSupersede($fresh, $actor);
                    $this->quotes->query()->where('id', $fresh->id)->update([
                        'status' => 'send_queued',
                        'revision' => (int) $fresh->revision + 1,
                        'updated_at' => now(),
                    ]);
                }
                $this->quotes->event($fresh->id, 'email_queued', $actor->id, ['include' => $include, 'recipient' => $toEmail]);
                SendDirectQuotationEmail::dispatch(
                    $tenantId,
                    (int) $actor->id,
                    (string) $fresh->public_id,
                    $toEmail,
                    $include,
                    $bodyText,
                    $webLinkUrl,
                    $pdfDeliveryPublicId,
                )->afterCommit();
            }, 3);

            return [
                'channel' => 'email',
                'include' => $include,
                'recipient' => $toEmail,
                'queued' => true,
                'web_link_url' => $webLinkUrl,
            ];
        }

        $rawPhone = preg_replace('/\D+/', '', (string) ($data['phone'] ?? $snapshot['recipient']['phone'] ?? '')) ?? '';
        if (strlen($rawPhone) === 11 && str_starts_with($rawPhone, '0')) {
            $rawPhone = '91'.substr($rawPhone, 1);
        } elseif (strlen($rawPhone) === 10) {
            $rawPhone = '91'.$rawPhone;
        }
        $waBase = strlen($rawPhone) >= 10 && strlen($rawPhone) <= 15 && ! preg_match('/0{6}$/', $rawPhone)
            ? 'https://wa.me/'.$rawPhone
            : 'https://wa.me/';
        $friendlyQuote = FriendlyUrl::quote($quote->public_id, $quote->number);

        return [
            'channel' => 'whatsapp',
            'include' => $include,
            'whatsapp_url' => $waBase.'?text='.rawurlencode($bodyText),
            'web_link_url' => $webLinkUrl,
            'public_pdf_url' => $publicPdfUrl,
            'pdf_download_url' => in_array($include, ['pdf', 'both'], true)
                ? route('workspace.quotations.pdf-direct', $friendlyQuote)
                : null,
            'pdf_filename' => $quote->number.'.pdf',
        ];
    }

    public function signedPublicPdf(string $share): array
    {
        $row = FriendlyUrl::where(DB::table('boq_quotation_deliveries'), $share)
            ->where('mode', 'pdf')
            ->where('status', 'ready')
            ->whereNotNull('pdf_hash')
            ->whereNull('revoked_at')
            ->where('expires_at', '>', now())
            ->first();
        abort_unless($row !== null, 404);
        abort_unless(DB::table('tenants')->where('id', $row->tenant_id)->where('status', 'active')->exists(), 404);

        $this->context->set($row->tenant_id);
        try {
            $quote = $this->quotes->query()->where('id', $row->quotation_id)->firstOrFail();
            abort_unless(in_array($quote->status, ['sent', 'accepted'], true), 404);

            return [
                'delivery' => $row,
                'number' => (string) $quote->number,
            ];
        } finally {
            $this->context->clear();
        }
    }
}
