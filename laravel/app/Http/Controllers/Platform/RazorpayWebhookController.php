<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Infrastructure\Billing\RazorpayGateway;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class RazorpayWebhookController extends Controller
{
    public function __invoke(Request $request, RazorpayGateway $gateway): JsonResponse
    {
        $account = $gateway->account();
        abort_unless($account?->canReceiveWebhooks() === true, 503);

        $raw = $request->getContent();
        abort_if(strlen($raw) > 131072, 413);
        $signature = $request->header('X-Razorpay-Signature', '');
        abort_unless(preg_match('/\A[a-f0-9]{64}\z/', $signature)
            && $account->matchesWebhookSignature($raw, $signature), 401);
        $event = json_decode($raw, true, 32);
        $id = $request->header('X-Razorpay-Event-Id', '');
        $type = $event['event'] ?? null;
        abort_unless(is_array($event) && ($event['account_id'] ?? null) === $account->webhookAccountId
            && preg_match('/\A[A-Za-z0-9_-]{1,128}\z/', $id)
            && is_string($type) && preg_match('/\A[a-z._]{1,48}\z/', $type), 422);

        $capture = in_array($type, ['payment.captured', 'order.paid'], true);
        $mandate = $account->mode === 'test' && config('billing.razorpay_test_mandates') && in_array($type, [
            'subscription.authenticated', 'subscription.activated', 'subscription.charged', 'subscription.pending',
            'subscription.halted', 'subscription.cancelled', 'subscription.completed', 'subscription.paused',
            'subscription.resumed', 'subscription.updated', 'subscription.expired',
        ], true);
        $charged = $mandate && $type === 'subscription.charged';
        $payment = $capture || $charged ? data_get($event, 'payload.payment.entity.id') : null;
        $order = $capture ? data_get($event, 'payload.payment.entity.order_id') : null;
        $subscription = $mandate ? data_get($event, 'payload.subscription.entity.id') : null;
        $eventAt = $mandate ? ($event['created_at'] ?? null) : null;
        abort_if(($capture || $charged) && (! is_string($payment) || ! preg_match('/\Apay_[A-Za-z0-9]{1,40}\z/', $payment)), 422);
        abort_if($capture && (! is_string($order) || ! preg_match('/\Aorder_[A-Za-z0-9]{1,40}\z/', $order)), 422);
        abort_if($mandate && (! is_string($subscription) || ! preg_match('/\Asub_[A-Za-z0-9]{1,40}\z/', $subscription)
            || ! is_int($eventAt) || $eventAt < 1 || $eventAt > now()->addMinutes(5)->timestamp), 422);

        $hash = hash('sha256', $raw);
        if (count($account->fingerprints()) > 1) {
            $matching = DB::table('billing_webhook_inbox')->whereIn('provider_account', $account->fingerprints())
                ->where(fn ($query) => $query->where('event_id', $id)->orWhere('payload_hash', $hash))
                ->get(['event_id', 'payload_hash']);
            abort_if($matching->contains(fn (object $row) => $row->event_id === $id && $row->payload_hash !== $hash),
                409, 'This event ID was received with different data.');
            if ($matching->isNotEmpty()) {
                return response()->json(['received' => true], 202);
            }
        }
        $pending = $capture || $mandate;
        try {
            DB::table('billing_webhook_inbox')->insert([
                'provider_account' => $account->fingerprint(), 'event_id' => $id, 'payload_hash' => $hash,
                'event_type' => $type, 'provider_order_id' => $order, 'provider_payment_id' => $payment,
                'provider_subscription_id' => $subscription, 'provider_event_at' => $eventAt,
                'status' => $pending ? 'pending' : 'ignored', 'processed_at' => $pending ? null : now(),
                // Set here, not by the column default: the database clock may run in another time zone.
                'available_at' => now(), 'received_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException) {
            $previous = DB::table('billing_webhook_inbox')->where('provider_account', $account->fingerprint())->where('event_id', $id)->value('payload_hash');
            abort_if($previous !== null && $previous !== $hash, 409, 'This event ID was received with different data.');
        }

        return response()->json(['received' => true], 202);
    }
}
