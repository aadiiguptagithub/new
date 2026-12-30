<?php

namespace App\Http\Controllers\Platform;

use App\Domain\Billing\KeptInvoices;
use App\Domain\Billing\SaasFinanceReport;
use App\Domain\Identity\Models\PlatformUser;
use App\Domain\Identity\Panel;
use App\Domain\Identity\Permission;
use App\Domain\Platform\Actions\PlatformSettings;
use App\Domain\Platform\Actions\RecordPlatformAudit;
use App\Http\Controllers\Controller;
use App\Support\PerPage;
use Carbon\CarbonImmutable;
use DateTimeZone;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SaasFinanceReportController extends Controller
{
    public function __construct(private SaasFinanceReport $reports, private PlatformSettings $settings) {}

    public function index(Request $request): View
    {
        $actor = $this->financeActor($request);
        $filters = $this->filters($request);
        $activity = $this->activity($filters);
        $totals = (clone $activity)
            ->select('kind')
            ->selectRaw('SUM(amount_minor) AS total, COUNT(*) AS row_count')
            ->groupBy('kind')
            // Everything owed today, whatever the date range: the same figure the dashboard shows.
            ->unionAll($this->reports->outstanding()->selectRaw("'owed' AS kind, COALESCE(SUM(amount_minor), 0) AS total, 0 AS row_count"))
            ->get()
            ->keyBy('kind');
        $paidRow = $totals->get('paid');
        $refundRow = $totals->get('refunded');
        $unpaidRow = $totals->get('unpaid');
        $statusRow = $totals->get($filters['status']);
        $paid = $paidRow !== null ? (int) $paidRow->total : 0;
        $refunds = $refundRow !== null ? (int) $refundRow->total : 0;
        $unpaid = $unpaidRow !== null ? (int) $unpaidRow->total : 0;
        $totalRows = $filters['status'] === 'all'
            ? (int) $totals->sum('row_count')
            : ($statusRow !== null ? (int) $statusRow->row_count : 0);

        $perPage = PerPage::resolve(25, $request);
        $page = max(1, (int) $request->query('page', 1));
        $items = $totalRows > 0
            ? $this->listed($activity, $filters['status'])->forPage($page, $perPage)->get()
            : collect();
        $entries = (new LengthAwarePaginator(
            $items,
            $totalRows,
            $perPage,
            $page,
            ['path' => LengthAwarePaginator::resolveCurrentPath()],
        ))->withQueryString();

        $today = CarbonImmutable::today($filters['timezone']);
        $presetDefinitions = [
            ['label' => 'Last 7 days', 'from' => $today->subDays(6)->toDateString(), 'to' => $today->toDateString()],
            ['label' => 'Last 30 days', 'from' => $today->subDays(29)->toDateString(), 'to' => $today->toDateString()],
            ['label' => 'This month', 'from' => $today->startOfMonth()->toDateString(), 'to' => $today->toDateString()],
            ['label' => 'This quarter', 'from' => $today->startOfQuarter()->toDateString(), 'to' => $today->toDateString()],
        ];
        $presets = array_map(static function (array $preset) use ($filters): array {
            $query = array_filter([
                'from' => $preset['from'],
                'to' => $preset['to'],
                'timezone' => $filters['timezone'],
                'cycle' => $filters['cycle'],
                'status' => $filters['status'] !== 'all' ? $filters['status'] : null,
            ], static fn (mixed $value): bool => $value !== null && $value !== '');

            return [
                'label' => $preset['label'],
                'href' => route('platform.saas-reports.index', $query),
                'active' => $filters['from'] === $preset['from'] && $filters['to'] === $preset['to'],
            ];
        }, $presetDefinitions);

        return view('platform.finance-reports.index', [
            'panel' => Panel::Platform,
            'account' => $actor,
            'filters' => $filters,
            'presets' => $presets,
            'commonTimezones' => ['Asia/Kolkata', 'UTC', 'Asia/Dubai', 'Asia/Singapore', 'Europe/London', 'America/New_York', 'America/Los_Angeles', 'Australia/Sydney'],
            'paid' => $paid,
            'refunded' => $refunds,
            'net' => $paid - $refunds,
            'unpaid' => $unpaid,
            'outstandingTotal' => (int) ($totals->get('owed')->total ?? 0),
            'entries' => $entries,
            'deletedCompanies' => KeptInvoices::among($items->pluck('invoice_id')),
        ]);
    }

    public function export(Request $request, RecordPlatformAudit $audit): StreamedResponse
    {
        $actor = $this->financeActor($request);
        $filters = $this->filters($request);
        $rows = $this->listed($this->activity($filters), $filters['status'])->limit(5001)->get();
        if ($rows->count() > 5000) {
            throw ValidationException::withMessages(['from' => 'Narrow the date range or status to export at most 5,000 rows.']);
        }
        $audit->handle($actor->id, 'billing.finance.exported', $actor->public_id, changes: $filters + ['rows' => $rows->count()]);

        return response()->streamDownload(function () use ($rows, $filters): void {
            $out = fopen('php://output', 'wb');
            if ($out === false) {
                throw new RuntimeException('The finance export could not be written.');
            }
            try {
                fputcsv($out, ['Date', 'Timezone', 'Status', 'Reference', 'Company', 'Plan', 'Cycle', 'Amount (minor units)', 'Currency'], escape: '');
                foreach ($rows as $row) {
                    fputcsv($out, [
                        CarbonImmutable::parse($row->occurred_at, 'UTC')->setTimezone($filters['timezone'])->toDateTimeString(),
                        $filters['timezone'], $row->kind, $row->reference, $this->spreadsheetText($row->company_name),
                        $this->spreadsheetText($row->plan_name), $row->cycle, $row->amount_minor, $row->currency,
                    ], escape: '');
                }
            } finally {
                fclose($out);
            }
        }, 'saas-finance.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'private, no-store']);
    }

    private function filters(Request $request): array
    {
        $input = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d'],
            'timezone' => ['nullable', 'timezone'], 'cycle' => ['nullable', 'in:monthly,quarterly,half_yearly,annual'],
            'status' => ['nullable', 'in:all,paid,refunded,unpaid'], 'page' => ['nullable', 'integer', 'between:1,10000'],
        ]);
        $configured = $this->settings->read('general')['display_timezone'] ?? 'UTC';
        $timezone = $input['timezone'] ?? (is_string($configured) && in_array($configured, DateTimeZone::listIdentifiers(), true) ? $configured : 'UTC');
        $to = isset($input['to']) ? CarbonImmutable::parse($input['to'], $timezone) : CarbonImmutable::today($timezone);
        $from = isset($input['from']) ? CarbonImmutable::parse($input['from'], $timezone) : $to->subDays(29);
        if ($from->greaterThan($to) || $from->addDays(365)->lessThan($to)) {
            throw ValidationException::withMessages(['from' => 'Select a date range of up to 366 days with the start on or before the end.']);
        }

        return ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'timezone' => $timezone,
            'cycle' => $input['cycle'] ?? null, 'status' => $input['status'] ?? 'all'];
    }

    private function activity(array $filters): Builder
    {
        $from = CarbonImmutable::parse($filters['from'], $filters['timezone'])->startOfDay()->utc();
        $until = CarbonImmutable::parse($filters['to'], $filters['timezone'])->addDay()->startOfDay()->utc();

        return $this->reports->activity($from, $until, $filters['cycle']);
    }

    private function listed(Builder $activity, string $status): Builder
    {
        return $activity->when($status !== 'all', fn (Builder $rows) => $rows->where('kind', $status))
            ->orderByDesc('occurred_at')->orderByDesc('event_key');
    }

    private function financeActor(Request $request): PlatformUser
    {
        Gate::authorize(Permission::ManageFinance->value);
        $actor = $request->user();
        abort_unless($actor instanceof PlatformUser, 403);

        return $actor;
    }

    private function spreadsheetText(string $text): string
    {
        return preg_match('/\A(?:[\x00-\x1f]|[\p{Z}\x00-\x20\x{FEFF}]*[=+@\-＝＋＠－])/u', $text) ? 'Text: '.$text : $text;
    }
}
