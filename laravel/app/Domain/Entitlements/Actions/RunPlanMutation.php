<?php

namespace App\Domain\Entitlements\Actions;

use App\Domain\Entitlements\Models\Plan;
use App\Domain\Entitlements\PlanConflict;
use App\Domain\Identity\Models\PlatformUser;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class RunPlanMutation
{
    /** @return array{body: array, status: int} */
    public function handle(PlatformUser $actor, string $key, string $operation, array $payload, Closure $mutation, string $subject = Plan::class): array
    {
        try {
            return DB::transaction(function () use ($actor, $key, $operation, $payload, $mutation, $subject) {
                $current = PlatformUser::query()->lockForUpdate()->findOrFail($actor->id);
                Gate::forUser($current)->authorize('manage', $subject);
                $scope = 'atelier:'.config('app.env').':platform:actor:'.$actor->id;
                $keyHash = hash('sha256', $key);
                $payloadHash = hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
                $previous = DB::table('idempotency_keys')->where('scope', $scope)->where('operation', $operation)->where('key_hash', $keyHash)->lockForUpdate()->first();
                if ($previous !== null) {
                    if (! hash_equals($previous->payload_hash, $payloadHash) || now()->greaterThan($previous->expires_at)) {
                        throw new PlanConflict('This request key has expired or was used with different data. Refresh and try again.');
                    }

                    return ['body' => json_decode($previous->response, true, flags: JSON_THROW_ON_ERROR), 'status' => (int) $previous->status_code];
                }
                $result = $mutation();
                DB::table('idempotency_keys')->insert([
                    'scope' => $scope, 'operation' => $operation, 'key_hash' => $keyHash, 'payload_hash' => $payloadHash,
                    'response' => json_encode($result['body'], JSON_THROW_ON_ERROR), 'status_code' => $result['status'],
                    'created_at' => now(), 'expires_at' => now()->addHours(72),
                ]);

                return $result;
            }, 3);
        } catch (UniqueConstraintViolationException $exception) {
            throw new PlanConflict('The plan code or request has already been used. Refresh and try again.', previous: $exception);
        }
    }
}
