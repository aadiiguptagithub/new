<?php

namespace App\Http\Controllers\Website;

use App\Domain\WhatsApp\BackgroundWork;
use App\Domain\WhatsApp\BridgeClient;
use App\Domain\WhatsApp\LinkedNumbers;
use App\Domain\WhatsApp\WebhookInbox;
use App\Domain\WhatsApp\WhatsAppModule;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The address the WhatsApp bridge calls for messages, receipts and changes of numbers linked with a QR code. */
final class WhatsAppLinkWebhookController extends Controller
{
    private const MAX_BYTES = 1048576;

    public function __invoke(Request $request, WebhookInbox $inbox, string $channel): JsonResponse
    {
        abort_unless(WhatsAppModule::enabled() && BridgeClient::configured(), 404);
        abort_if((int) $request->header('Content-Length') > self::MAX_BYTES, 413);
        $body = $request->getContent();
        abort_if(strlen($body) > self::MAX_BYTES, 413);
        abort_unless(BridgeClient::signed((string) $request->header('X-Bridge-Time', ''), (string) $request->header('X-Bridge-Signature', ''), 'POST', '/'.$request->path(), $body), 403);
        // The bridge drops an event for a number that is gone; it repeats after any other answer.
        $inbox->receive(LinkedNumbers::endpoint($channel) ?? abort(404), $body);
        BackgroundWork::afterResponse();

        return response()->json(['received' => true]);
    }
}
