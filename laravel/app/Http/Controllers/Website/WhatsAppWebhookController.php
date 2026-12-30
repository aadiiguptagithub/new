<?php

namespace App\Http\Controllers\Website;

use App\Domain\WhatsApp\BackgroundWork;
use App\Domain\WhatsApp\Channels;
use App\Domain\WhatsApp\WebhookInbox;
use App\Domain\WhatsApp\WhatsAppModule;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** The address Meta calls for messages, delivery reports and template reviews. */
final class WhatsAppWebhookController extends Controller
{
    /** Meta sends up to 3 MB in one call. */
    private const MAX_BYTES = 3145728;

    public function __construct(private readonly Channels $channels, private readonly WebhookInbox $inbox) {}

    public function verify(Request $request, string $channel): Response
    {
        $row = $this->row($channel);
        $token = $request->query('hub_verify_token');
        $challenge = $request->query('hub_challenge');
        $expected = $this->channels->secrets($row)['verify_token'] ?? '';
        if ($request->query('hub_mode') !== 'subscribe' || $expected === '' || ! is_string($token) || ! hash_equals($expected, $token)
            || ! is_string($challenge) || preg_match('/\A[\w.\-]{1,200}\z/', $challenge) !== 1) {
            return response('Forbidden', 403, ['Content-Type' => 'text/plain; charset=UTF-8']);
        }
        $this->inbox->verified($row);

        return response($challenge, 200, ['Content-Type' => 'text/plain; charset=UTF-8', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function receive(Request $request, string $channel): JsonResponse
    {
        abort_if((int) $request->header('Content-Length') > self::MAX_BYTES, 413);
        abort_unless(WhatsAppModule::enabled(), 404);
        $body = $request->getContent();
        abort_if(strlen($body) > self::MAX_BYTES, 413);
        $signature = (string) $request->header('X-Hub-Signature-256', '');
        $row = WebhookInbox::endpoint($channel) ?? $this->standIn($request, $body, $signature);
        if ($this->channels->unreadable($row)) {
            // Meta repeats the call for some days, so nothing is lost when the old key comes back.
            $this->channels->noteUnreadable($row);
            abort(503);
        }
        abort_unless($this->signed($row, $body, $signature), 403);
        if (($request->json()->all()['object'] ?? '') !== 'whatsapp_business_account') {
            return response()->json(['received' => false]);
        }
        $this->inbox->receive($row, $body);
        BackgroundWork::afterResponse();

        return response()->json(['received' => true]);
    }

    /** The address belongs to a number that is no longer connected, but the call is for one that is. */
    private function standIn(Request $request, string $body, string $signature): object
    {
        foreach ($signature === '' ? [] : WebhookInbox::namedIn($request->json()->all()) as $row) {
            if ($this->signed($row, $body, $signature)) {
                return $row;
            }
        }
        abort(404);
    }

    /** Meta signs with the secret of the app. Another number of the same app and company may hold the newer one. */
    private function signed(object $row, string $body, string $signature): bool
    {
        foreach ($this->channels->appSecrets($row) as $secret) {
            if (hash_equals('sha256='.hash_hmac('sha256', $body, $secret), $signature)) {
                return true;
            }
        }

        return false;
    }

    private function row(string $channel): object
    {
        abort_unless(WhatsAppModule::enabled(), 404);

        return WebhookInbox::endpoint($channel) ?? abort(404);
    }
}
