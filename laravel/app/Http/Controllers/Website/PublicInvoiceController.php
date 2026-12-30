<?php

namespace App\Http\Controllers\Website;

use App\Domain\Billing\SaasInvoiceDocument;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** A subscription invoice behind the signed link of its email: nobody needs to sign in to read or keep it. */
final class PublicInvoiceController extends Controller
{
    public function __construct(private SaasInvoiceDocument $document) {}

    public function show(Request $request, string $number): Response
    {
        $invoice = $this->invoice($request, $number);
        if ($invoice === null) {
            return $this->closed();
        }

        return response()->view('website.invoice', [
            'paper' => $this->document->paper($invoice),
            // The download works until the same moment as the page it stands on.
            'pdfUrl' => $this->document->pdfLink($invoice, Carbon::createFromTimestamp((int) $request->query('expires'))),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function pdf(Request $request, string $number): Response
    {
        $invoice = $this->invoice($request, $number);

        return $invoice === null ? $this->closed() : $this->document->respond($invoice, true);
    }

    private function invoice(Request $request, string $number): ?object
    {
        return $request->hasValidSignature() ? DB::table('saas_invoices')->where('number', $number)->first() : null;
    }

    private function closed(): Response
    {
        return response()->view('website.invoice', ['paper' => null], 403)->header('Cache-Control', 'private, no-store');
    }
}
