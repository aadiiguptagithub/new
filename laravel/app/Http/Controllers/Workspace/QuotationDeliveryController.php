<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Boq\BoqQuotations;
use App\Domain\Boq\Models\BoqCategory;
use App\Domain\Boq\QuotationBranding;
use App\Domain\Boq\QuotationDelivery;
use App\Domain\Boq\QuotationPdf;
use App\Domain\Boq\QuotationPdfFailed;
use App\Domain\Boq\QuotationTemplates;
use App\Http\Controllers\Controller;
use App\Support\FriendlyUrl;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class QuotationDeliveryController extends Controller
{
    public function store(Request $request, string $quote, string $mode): JsonResponse|RedirectResponse
    {
        Gate::authorize('create', BoqCategory::class);
        $data = $request->validate(['request_key' => ['required', 'uuid'], 'revision' => ['required', 'integer', 'min:1'],
            'tenant_id' => ['prohibited'], 'recipient' => ['prohibited'], 'path' => ['prohibited'], 'snapshot' => ['prohibited']]);
        $result = app(QuotationDelivery::class)->request($request->user(), $quote, $mode, $data);
        $record = app(BoqQuotations::class)->find($quote);
        $friendlyQuote = FriendlyUrl::quote($record->public_id, $record->number);

        if ($mode === 'link') {
            return $request->expectsJson()
                ? response()->json($result, 201)
                : redirect()->route('workspace.quotations.show', $friendlyQuote)
                    ->with('quotation_share_url', $result['url'] ?? null)
                    ->with('status', 'Client quotation web link created. Share it below to track opens.');
        }

        return $request->expectsJson() ? response()->json($result, 202)
            : redirect()->route('workspace.quotations.show', $friendlyQuote)->with('status', 'Document queued. Refresh to see its preparation and SMTP handoff status.');
    }

    public function download(Request $request, string $quote, string $delivery): BinaryFileResponse
    {
        Gate::authorize('viewAny', BoqCategory::class);
        $record = app(BoqQuotations::class)->find($quote);
        app(BoqQuotations::class)->present($record);
        app(QuotationDelivery::class)->assertMayExport($record, $request->user());
        $row = FriendlyUrl::where(app(QuotationDelivery::class)->query()->where('quotation_id', $record->id), $delivery)
            ->whereIn('status', ['ready', 'accepted', 'failed', 'uncertain'])->firstOrFail();

        return response()->download(app(QuotationPdf::class)->verifiedPath($row), $record->number.'.pdf', ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function revoke(Request $request, string $quote, string $delivery): JsonResponse|RedirectResponse
    {
        app(QuotationDelivery::class)->revoke($request->user(), $quote, $delivery);
        if ($request->expectsJson()) {
            return response()->json(['revoked' => true]);
        }
        $record = app(BoqQuotations::class)->find($quote);

        return redirect()->route('workspace.quotations.show', FriendlyUrl::quote($record->public_id, $record->number))
            ->with('status', 'Secure link revoked.');
    }

    public function downloadDirectPdf(Request $request, string $quote): BinaryFileResponse|Response
    {
        Gate::authorize('viewAny', BoqCategory::class);
        $record = app(BoqQuotations::class)->find($quote);
        $view = app(BoqQuotations::class)->present($record);
        app(QuotationDelivery::class)->assertMayExport($record, $request->user());
        // Building a PDF stores a new document. A link or image on another website must not be
        // able to trigger that, so a cross-site request only gets a PDF that already exists.
        try {
            $deliveryRow = Gate::allows('create', BoqCategory::class) && $request->header('Sec-Fetch-Site') !== 'cross-site'
                ? app(QuotationDelivery::class)->ensureDirectPdf($request->user(), $record->public_id)
                : app(QuotationDelivery::class)->findReadyDirectPdf($record);
        } catch (QuotationPdfFailed) {
            // The printable page below still gives the member the quotation to print or save.
            $deliveryRow = null;
        }

        if ($deliveryRow !== null) {
            return response()->download(
                app(QuotationPdf::class)->verifiedPath($deliveryRow),
                $record->number.'.pdf',
                ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']
            );
        }

        return response()->view('workspace.quotations.print', [
            'snapshot' => $view['snapshot'],
            'fontData' => '',
            'inlineStyles' => false,
            'templateKey' => QuotationTemplates::normalize($record->template ?? null),
            'statusLabel' => ucfirst(str_replace('_', ' ', (string) $record->status)),
        ] + app(QuotationBranding::class)->of($record))->header('Cache-Control', 'private, no-store');
    }

    public function share(Request $request, string $quote): JsonResponse|RedirectResponse
    {
        Gate::authorize('create', BoqCategory::class);
        $validated = $request->validate([
            'channel' => ['required', Rule::in(['email', 'whatsapp'])],
            'include' => ['required', Rule::in(['weblink', 'pdf', 'both'])],
            'recipient_email' => ['required_if:channel,email', 'nullable', 'email:rfc', 'max:254'],
            'phone' => ['nullable', 'string', 'max:32'],
            'message' => ['nullable', 'string', 'max:1200'],
        ]);

        $result = app(QuotationDelivery::class)->shareDirect($request->user(), $quote, $validated);
        if ($request->expectsJson()) {
            return response()->json($result);
        }

        $record = app(BoqQuotations::class)->find($quote);
        $friendlyQuote = FriendlyUrl::quote($record->public_id, $record->number);

        if ($result['channel'] === 'whatsapp' && ! empty($result['whatsapp_url'])) {
            return redirect()->away((string) $result['whatsapp_url']);
        }

        $formatLabel = match ($result['include']) {
            'weblink' => 'web link',
            'pdf' => 'PDF attachment',
            default => 'web link + PDF attachment',
        };

        return redirect()->route('workspace.quotations.show', $friendlyQuote)
            ->with('quotation_share_url', $result['web_link_url'] ?? null)
            ->with('status', 'Quotation email queued for '.$result['recipient'].' ('.$formatLabel.').');
    }
}
