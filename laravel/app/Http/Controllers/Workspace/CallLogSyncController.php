<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Crm\CallLogSync;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use App\Models\MobileAccessToken;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class CallLogSyncController extends Controller
{
    /**
     * Ingest a batch of Android device call logs (max 100 per request).
     * Returns a uniform "accepted" status per valid call without leaking lead details or match counts.
     */
    public function sync(Request $request, TenantContext $context, CallLogSync $sync): JsonResponse
    {
        $input = $request->validate([
            'calls' => ['required', 'array', 'min:1', 'max:'.CallLogSync::MAX_BATCH],
            'calls.*.device_call_key' => ['required', 'string', 'min:1', 'max:128'],
            'calls.*.phone' => ['required', 'string', 'min:3', 'max:32'],
            'calls.*.direction' => ['required', Rule::in(CallLogSync::DIRECTIONS)],
            'calls.*.duration_sec' => ['required', 'integer', 'min:0', 'max:86400'],
            'calls.*.started_at' => ['required', 'date'],
            'calls.*.sim_slot' => ['nullable', 'integer', 'between:0,3'],
            'calls.*.contact_name' => ['prohibited'],
            'calls.*.raw_meta' => ['prohibited'],
            'tenant_id' => ['prohibited'],
        ]);

        /** @var MobileAccessToken $token */
        $token = $request->attributes->get('mobile_token');
        $membership = $request->attributes->get('membership');

        $results = $sync->sync(
            $context->id(),
            (int) $request->user()->id,
            (int) ($membership->membership_id ?? $membership->id),
            (string) $token->device_id,
            $input['calls'],
        );

        return response()->json([
            'results' => $results,
        ]);
    }
}
