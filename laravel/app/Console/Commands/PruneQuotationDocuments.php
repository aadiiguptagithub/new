<?php

namespace App\Console\Commands;

use App\Domain\Boq\QuotationFiles;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PruneQuotationDocuments extends Command
{
    protected $signature = 'quotations:prune';

    protected $description = 'Remove private quotation files after 30 days while retaining immutable quotation history';

    public function handle(TenantContext $context, QuotationFiles $files): int
    {
        $rows = DB::table('boq_quotation_deliveries')->whereNull('pruned_at')->where(function ($query) {
            $query->where('created_at', '<=', now()->subDays(30))->orWhere(fn ($failed) => $failed->whereIn('status', ['failed', 'cancelled'])->whereNull('pdf_hash')->where('updated_at', '<', now()->subMinutes(5)));
        })
            ->whereNotIn('status', ['pending', 'rendering', 'handing_off'])->orderBy('id')->limit(100)->get();
        foreach ($rows as $row) {
            try {
                $context->set($row->tenant_id);
                $files->discard($row);
            } finally {
                $context->clear();
            }
        }

        return self::SUCCESS;
    }
}
