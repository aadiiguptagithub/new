<?php

namespace App\Domain\Boq\Jobs;

use App\Domain\Boq\BoqAccess;
use App\Domain\Boq\BoqQuotations;
use App\Domain\Boq\Models\BoqCategory;
use App\Domain\Boq\QuotationDelivery;
use App\Domain\Boq\QuotationFiles;
use App\Domain\Boq\QuotationPdf;
use App\Domain\Boq\QuotationTransport;
use App\Domain\Boq\SmtpQuotationTransport;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Throwable;

class PrepareQuotation implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 110;

    public int $uniqueFor = 600;

    public function uniqueId(): string
    {
        return 'atelier:'.config('app.env').':tenant:'.$this->tenant.':quotation:'.$this->delivery;
    }

    public function durableKey(): string
    {
        return hash('sha256', $this->uniqueId());
    }

    public function uniqueVia(): Repository
    {
        return Cache::store('database');
    }

    public function __construct(public int $tenant, public string $delivery)
    {
        $this->onQueue('documents')->afterCommit();
    }

    public function handle(TenantContext $context, BoqQuotations $quotes, QuotationPdf $pdf): void
    {
        $row = null;
        try {
            $context->set($this->tenant);
            $row = $this->query()->where('public_id', $this->delivery)->where('status', 'pending')->first();
            $row = DB::transaction(function () use ($quotes): ?object {
                app(BoqAccess::class)->lock();
                $row = $this->query()->where('public_id', $this->delivery)->where('status', 'pending')->first();
                if ($row === null) {
                    return null;
                }
                $actor = User::whereKey($row->requested_by)->where('status', 'active')->firstOrFail();
                Gate::forUser($actor)->authorize('create', BoqCategory::class);
                $quote = $quotes->query()->where('id', $row->quotation_id)->firstOrFail();
                $view = $quotes->present($quote);
                if ($row->mode === 'email' && ($quote->status !== 'send_queued' || ! $view['current_source'] || $view['expired'] || $row->revoked_at !== null)) {
                    $this->query()->where('id', $row->id)->update(['status' => 'cancelled', 'updated_at' => now()]);
                    $this->releaseQueuedQuote($quotes, $row);
                    app(QuotationFiles::class)->releaseReservation($row->public_id);

                    return null;
                }
                $this->query()->where('id', $row->id)->update(['status' => 'rendering', 'updated_at' => now()]);

                return $row;
            });
            if ($row === null) {
                return;
            }
            $quote = $quotes->query()->where('id', $row->quotation_id)->firstOrFail();
            $snapshot = $quotes->present($quote)['snapshot'];
            $hash = $pdf->render($row, $snapshot);
            app(QuotationFiles::class)->record($row, $hash);
            if ($row->mode === 'pdf') {
                $this->query()->where('id', $row->id)->where('status', 'rendering')->update(['status' => 'ready', 'updated_at' => now()]);

                return;
            }
            $transport = app()->bound(QuotationTransport::class) ? app(QuotationTransport::class) : app(SmtpQuotationTransport::class);
            if (! $transport->ready()) {
                $this->settle($quotes, $row, 'failed', 'smtp_not_configured');

                return;
            }
            $handoff = DB::transaction(function () use ($quotes, $row): bool {
                app(BoqAccess::class)->lock();
                $actor = User::whereKey($row->requested_by)->where('status', 'active')->firstOrFail();
                Gate::forUser($actor)->authorize('create', BoqCategory::class);
                $quote = $quotes->query()->where('id', $row->quotation_id)->firstOrFail();
                $current = $this->query()->where('id', $row->id)->firstOrFail();
                $view = $quotes->present($quote);
                if ($quote->status !== 'send_queued' || ! $view['current_source'] || $view['expired'] || $current->revoked_at !== null || now()->greaterThanOrEqualTo($current->expires_at)) {
                    $this->query()->where('id', $row->id)->update(['status' => 'cancelled', 'updated_at' => now()]);
                    $this->releaseQueuedQuote($quotes, $row);

                    return false;
                }
                $quotes->assertCanSendOrSupersede($quote, $actor);

                return $this->query()->where('id', $row->id)->where('status', 'rendering')->update(['status' => 'handing_off', 'updated_at' => now()]) === 1;
            });
            if (! $handoff) {
                return;
            }
            // No transaction retry or automatic resend may cross the external SMTP boundary.
            $transport->send($snapshot, app(QuotationDelivery::class)->shareUrl($row), $pdf->path($row), $row->public_id);
            $this->settle($quotes, $row, 'accepted', null);
        } catch (Throwable) {
            if ($row !== null) {
                $state = $this->query()->where('id', $row->id)->value('status');
                $this->settle($quotes, $row, $state === 'handing_off' ? 'uncertain' : 'failed', $state === 'handing_off' ? 'handoff_unknown' : 'preparation_failed');
                if ($state !== 'handing_off') {
                    $saved = $this->query()->where('id', $row->id)->firstOrFail();
                    if ($saved->pdf_hash === null) {
                        app(QuotationFiles::class)->discard($saved);
                    }
                }
            }
            // Error categories are persisted; exception text can contain SMTP credentials/recipients.
        } finally {
            $context->clear();
        }
    }

    private function query(): Builder
    {
        return DB::table('boq_quotation_deliveries')->where('tenant_id', $this->tenant);
    }

    private function settle(BoqQuotations $quotes, object $row, string $status, ?string $failure): void
    {
        DB::transaction(function () use ($quotes, $row, $status, $failure): void {
            DB::table('tenants')->where('id', $this->tenant)->lockForUpdate()->firstOrFail();
            $updated = $this->query()->where('id', $row->id)->whereIn('status', ['pending', 'rendering', 'handing_off'])->update(['status' => $status, 'failure_code' => $failure, 'updated_at' => now()]);
            if ($updated !== 1 || $row->mode !== 'email') {
                return;
            }
            $quote = $quotes->query()->where('id', $row->quotation_id)->firstOrFail();
            if ($quote->status === 'send_queued') {
                $values = ['status' => $status === 'accepted' ? 'sent' : 'draft', 'revision' => $quote->revision + 1, 'updated_at' => now()];
                if ($status === 'accepted') {
                    $values['sent_at'] = now();
                }
                $quotes->query()->where('id', $quote->id)->update($values);
                if ($status === 'accepted') {
                    $quotes->supersedePriorOnSend((int) $quote->id, (int) $row->requested_by);
                }
            }
            $quotes->event($quote->id, 'smtp_'.$status, $row->requested_by);
        });
    }

    private function releaseQueuedQuote(BoqQuotations $quotes, object $row): void
    {
        $quotes->query()->where('id', $row->quotation_id)->where('status', 'send_queued')
            ->update(['status' => 'draft', 'revision' => DB::raw('revision + 1'), 'updated_at' => now()]);
    }

    public function failed(?Throwable $e): void
    {
        $context = app(TenantContext::class);
        $context->clear();
        $context->set($this->tenant);
        try {
            $row = $this->query()->where('public_id', $this->delivery)->first();
            if ($row !== null && in_array($row->status, ['pending', 'rendering', 'handing_off'], true)) {
                $quotes = app(BoqQuotations::class);
                $nextStatus = $row->status === 'handing_off' ? 'uncertain' : 'failed';
                $failureCode = $row->status === 'handing_off' ? 'handoff_unknown' : 'preparation_failed';
                $this->settle($quotes, $row, $nextStatus, $failureCode);
            }
        } catch (Throwable) {
            // Never throw inside failed() handler.
        } finally {
            $context->clear();
        }
    }
}
