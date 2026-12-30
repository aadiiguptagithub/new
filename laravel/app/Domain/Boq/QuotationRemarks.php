<?php

namespace App\Domain\Boq;

use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * What the client writes back on the private link of a quotation: the change they want.
 * A remark stays with the quotation version it was written on, so the next version can answer it.
 */
final class QuotationRemarks
{
    public const MAX_LENGTH = 1000;

    /** One quotation takes this many remarks in a day; beyond that a call is the better way. */
    public const DAILY_LIMIT = 5;

    public function __construct(private TenantContext $context) {}

    /** The remarks on one quotation, newest first. */
    public function of(int $quotationId): Collection
    {
        return DB::table('boq_quotation_remarks')->where('tenant_id', $this->context->id())->where('quotation_id', $quotationId)
            ->orderByDesc('id')->limit(50)->get(['public_id', 'author_name', 'body', 'created_at']);
    }

    /** Every remark the client wrote on any quotation of the lead, newest first, with the version it belongs to. */
    public function ofLead(int $leadId): Collection
    {
        return DB::table('boq_quotation_remarks as remark')
            ->join('boq_quotations as quote', fn ($join) => $join->on('quote.id', '=', 'remark.quotation_id')->on('quote.tenant_id', '=', 'remark.tenant_id'))
            ->where('remark.tenant_id', $this->context->id())->where('quote.lead_id', $leadId)
            ->orderByDesc('remark.id')->limit(50)
            ->get(['remark.public_id', 'remark.author_name', 'remark.body', 'remark.created_at', 'quote.public_id as quotation', 'quote.number', 'quote.edition']);
    }

    /**
     * Saves the client's remark on a quotation that is with them, and notes it on the lead.
     * The caller has already checked the private link and set the studio.
     */
    public function add(object $quote, string $body, ?string $author): object
    {
        $body = trim(preg_replace('/\R{3,}/u', "\n\n", str_replace("\0", '', $body)) ?? '');
        $author = trim((string) $author) ?: null;
        if ($body === '') {
            throw ValidationException::withMessages(['remark' => 'Write the change you want before sending.']);
        }
        if (mb_strlen($body) > self::MAX_LENGTH) {
            throw ValidationException::withMessages(['remark' => 'Keep the note under '.self::MAX_LENGTH.' characters.']);
        }
        if (! in_array($quote->status, ['sent', 'accepted'], true)) {
            throw ValidationException::withMessages(['remark' => 'This quotation is no longer open for notes. Please ask the studio for the latest one.']);
        }

        return DB::transaction(function () use ($quote, $body, $author): object {
            DB::table('boq_quotations')->where('tenant_id', $this->context->id())->where('id', $quote->id)->lockForUpdate()->value('id');
            $today = DB::table('boq_quotation_remarks')->where('tenant_id', $this->context->id())->where('quotation_id', $quote->id)
                ->where('created_at', '>', now()->subDay())->count();
            if ($today >= self::DAILY_LIMIT) {
                throw ValidationException::withMessages(['remark' => 'You have already sent '.self::DAILY_LIMIT.' notes today. Please call the studio for anything more.']);
            }
            $publicId = (string) Str::ulid();
            DB::table('boq_quotation_remarks')->insert([
                'public_id' => $publicId, 'tenant_id' => $this->context->id(), 'quotation_id' => $quote->id,
                'author_name' => $author === null ? null : mb_substr($author, 0, 80), 'body' => $body, 'created_at' => now(),
            ]);
            DB::table('boq_quotation_events')->insert(['tenant_id' => $this->context->id(), 'quotation_id' => $quote->id, 'kind' => 'client_remark',
                'user_id' => null, 'details' => json_encode(['remark' => $publicId], JSON_THROW_ON_ERROR), 'created_at' => now()]);
            DB::table('lead_activity')->insert(['tenant_id' => $this->context->id(), 'lead_id' => $quote->lead_id, 'user_id' => null,
                'kind' => 'quotation.client_remark', 'body' => 'Client asked for a change on quotation '.$quote->number.': '.Str::limit($body, 300),
                'details' => json_encode(['quotation' => $quote->public_id, 'remark' => $publicId], JSON_THROW_ON_ERROR), 'created_at' => now()]);

            return (object) ['public_id' => $publicId, 'body' => $body, 'author_name' => $author];
        }, 3);
    }
}
