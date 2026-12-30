<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Billing\SubmitBankTransfer;
use App\Domain\Entitlements\BillingCycle;
use App\Domain\Support\SupportAttachments;
use App\Domain\Tenancy\Models\Membership;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\FriendlyUrl;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Throwable;

class BankTransferController extends Controller
{
    /** The owner paid by bank transfer: open a support chat with the transaction ID and screenshot. */
    public function store(Request $request, SubmitBankTransfer $transfers, SupportAttachments $attachments): RedirectResponse
    {
        Gate::authorize('purchaseSubscription', Membership::class);
        $actor = $request->user();
        abort_unless($actor instanceof User, 403);
        $data = $request->validate([
            'plan_version' => ['required', 'ulid'], 'cycle' => ['required', Rule::in(BillingCycle::VALUES)],
            'request_key' => ['required', 'uuid'],
            'transaction_id' => ['required', 'string', 'regex:/\A[A-Za-z0-9][A-Za-z0-9._\/-]{5,79}\z/'],
            'proof' => ['required', 'file', 'image', 'mimetypes:image/jpeg,image/png,image/webp', 'dimensions:max_width=8192,max_height=8192', 'max:4096'],
            'note' => ['nullable', 'string', 'max:1000'],
            'amount' => ['prohibited'], 'amount_minor' => ['prohibited'], 'currency' => ['prohibited'], 'tenant_id' => ['prohibited'],
        ], [
            'transaction_id.regex' => 'Enter the transaction ID / UTR exactly as your bank shows it: 6 or more letters and numbers, no spaces.',
            'proof.required' => 'Attach the payment screenshot.',
            'proof.max' => 'The screenshot must be 4 MB or smaller.',
        ], ['transaction_id' => 'transaction ID', 'proof' => 'payment screenshot']);

        $ticket = $transfers->replay($actor, $data['request_key']);
        if ($ticket === null) {
            $id = (string) Str::ulid();
            $proof = $attachments->store($request->file('proof'), 'manual-payment-proof', $id, 'proof');
            try {
                $ticket = $transfers->handle($actor, $id, $data['plan_version'], $data['cycle'], $data['request_key'], $data['transaction_id'], $proof, $data['note'] ?? null);
            } catch (Throwable $exception) {
                if (! DB::table('manual_subscription_payments')->where('public_id', $id)->exists()) {
                    $attachments->discard($proof);
                }

                throw $exception;
            }
        }

        return redirect()->route('workspace.tickets.chat.show', FriendlyUrl::of('support_tickets', $ticket))
            ->with('status', 'Payment details sent. We verify bank transfers within 24 hours and reply in this chat.');
    }
}
