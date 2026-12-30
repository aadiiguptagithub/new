<?php

namespace App\Http\Controllers\Website;

use App\Domain\Boq\QuotationDelivery;
use App\Domain\Boq\QuotationPdf;
use App\Domain\Boq\QuotationRemarks;
use App\Http\Controllers\Controller;
use App\Support\DisplayTime;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class PublicQuotationController extends Controller
{
    public function show(string $share): View
    {
        return view('website.quotation', compact('share'));
    }

    public function showStudio(string $studio, string $share): View
    {
        return view('website.quotation', compact('share'));
    }

    public function documentStudio(Request $request, string $studio, string $share): Response
    {
        return $this->document($request, $share);
    }

    public function downloadStudio(Request $request, string $studio, string $share): BinaryFileResponse
    {
        return $this->download($request, $share);
    }

    public function document(Request $request, string $share): Response
    {
        // The studio's own "Open web link" preview is not a client open.
        $data = app(QuotationDelivery::class)->publicDocument($share, $request->bearerToken() ?? '', recordOpen: ! $request->hasHeader('X-Quotation-Preview'));

        return response()->view('website.quotation-document', [
            'snapshot' => $data['snapshot'],
            'templateKey' => $data['template'],
            'statusLabel' => $data['status_label'],
            'remarks' => $data['remarks'],
        ] + $data['branding'])
            ->header('X-Pdf-Available', $data['pdf_available'] ? '1' : '0')
            ->header('X-Quotation-Expired', ! empty($data['expired']) ? '1' : '0')
            ->header('X-Quotation-Number', (string) ($data['snapshot']['number'] ?? 'Quotation'));
    }

    /** The client's note from the bottom of the web link: the change they want. */
    public function remark(Request $request, string $share): JsonResponse
    {
        // The studio's own preview of the link is for looking, not for writing as the client.
        abort_if($request->hasHeader('X-Quotation-Preview'), 403, 'Notes are written by the client from their own link.');
        $data = $this->noteInput($request);
        $result = app(QuotationDelivery::class)->publicRemark($share, $request->bearerToken() ?? '', $data['remark'], $data['name'] ?? null);

        return response()->json(['remarks' => $this->remarkList($result['remarks'])], 201);
    }

    /** PDF-only quotations: the signed page where the client writes the change they want. */
    public function note(Request $request, string $quote): Response
    {
        return $this->notePage($request, $quote, app(QuotationDelivery::class)->publicNote($quote));
    }

    public function noteStore(Request $request, string $quote): Response|RedirectResponse
    {
        try {
            $data = $this->noteInput($request);
            app(QuotationDelivery::class)->publicNote($quote, $data['remark'], $data['name'] ?? null);
        } catch (ValidationException $invalid) {
            // No session on public pages: the note comes back on the same page with the reason.
            return $this->notePage($request, $quote, app(QuotationDelivery::class)->publicNote($quote), 422,
                (string) collect($invalid->errors())->flatten()->first(), $request->only(['remark', 'name']));
        }

        // Back to the page itself, so a refresh does not send the note twice.
        return redirect()->to(URL::temporarySignedRoute('public.quotation.note', $this->signedUntil($request), ['quote' => $quote, 'sent' => 1]), 303);
    }

    public function download(Request $request, string $share): BinaryFileResponse
    {
        $data = app(QuotationDelivery::class)->publicPdf($share, $request->bearerToken() ?? '');

        return response()->download(app(QuotationPdf::class)->verifiedPath($data['delivery']), $data['number'].'.pdf', ['Cache-Control' => 'private, no-store']);
    }

    public function downloadDirect(string $share): BinaryFileResponse
    {
        $data = app(QuotationDelivery::class)->signedPublicPdf($share);

        return response()->download(
            app(QuotationPdf::class)->verifiedPath($data['delivery']),
            $data['number'].'.pdf',
            ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']
        );
    }

    /** @return array{remark: string, name?: ?string} */
    private function noteInput(Request $request): array
    {
        return $request->validate([
            'remark' => ['required', 'string', 'max:'.QuotationRemarks::MAX_LENGTH],
            'name' => ['nullable', 'string', 'max:80'],
        ], ['remark.required' => 'Write the change you want before sending.', 'remark.max' => 'Keep the note under '.QuotationRemarks::MAX_LENGTH.' characters.']);
    }

    /**
     * @param  Collection<int, \stdClass>  $remarks
     * @return list<array{body: string, name: ?string, at: string}>
     */
    private function remarkList(Collection $remarks): array
    {
        return $remarks->map(fn (\stdClass $remark): array => ['body' => $remark->body, 'name' => $remark->author_name,
            'at' => DisplayTime::format($remark->created_at, 'd M Y, g:i a', true)])->values()->all();
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $old
     */
    private function notePage(Request $request, string $quote, array $data, int $status = 200, ?string $error = null, array $old = []): Response
    {
        return response()->view('website.quotation-note', $data + [
            // The form is signed until the same moment as the page it sits on.
            'action' => URL::temporarySignedRoute('public.quotation.note.store', $this->signedUntil($request), ['quote' => $quote]),
            'sent' => $request->query('sent') === '1' && $error === null,
            'error' => $error, 'old' => $old, 'maxLength' => QuotationRemarks::MAX_LENGTH,
        ], $status)->header('Cache-Control', 'private, no-store');
    }

    /** The moment the address in hand stops working, as its signature says. */
    private function signedUntil(Request $request): Carbon
    {
        return Carbon::createFromTimestamp((int) $request->query('expires'));
    }
}
