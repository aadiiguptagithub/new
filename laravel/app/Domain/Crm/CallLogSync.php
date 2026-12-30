<?php

namespace App\Domain\Crm;

use App\Support\PhoneDigits;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Stores synced Android call logs matched against tenant leads.
 *
 * Rules:
 * - Unmatched calls are never stored.
 * - Multiple lead matches store lead_id = null (ambiguous).
 * - Deduplication uses (tenant_id, user_id, device_call_key) so reinstalling the app does not duplicate rows.
 * - Alternate phones lookup is built once per batch, never once per call.
 * - Sync responses must not leak lead details or match counts.
 */
final class CallLogSync
{
    public const DIRECTIONS = ['incoming', 'outgoing', 'missed', 'rejected', 'unknown'];

    public const MAX_BATCH = 100;

    /**
     * @param  list<array{
     *     device_call_key: string,
     *     phone: string,
     *     direction: string,
     *     duration_sec: int,
     *     started_at: string,
     *     sim_slot?: int|null
     * }>  $calls
     * @return list<array{device_call_key: string, status: string}>
     */
    public function sync(int $tenantId, int $userId, int $membershipId, string $deviceId, array $calls): array
    {
        $prepared = [];
        $keysNeeded = [];

        foreach ($calls as $call) {
            $phoneRaw = trim($call['phone']);
            $norm = PhoneDigits::key($phoneRaw);
            $startedAt = CarbonImmutable::parse($call['started_at'])->utc()->toDateTimeString();

            $prepared[] = [
                'device_call_key' => $call['device_call_key'],
                'phone_raw' => mb_substr($phoneRaw, 0, 32),
                'phone_normalized' => mb_substr($norm, 0, 20),
                'direction' => $call['direction'],
                'duration_sec' => max(0, (int) $call['duration_sec']),
                'started_at' => $startedAt,
                'sim_slot' => isset($call['sim_slot']) ? (int) $call['sim_slot'] : null,
            ];

            if ($norm !== '') {
                $keysNeeded[$norm] = true;
            }
        }

        // Build primary + alternate phone lookup ONCE for the whole batch.
        $leadMatchesByPhone = $keysNeeded === [] ? [] : $this->buildPhoneLookup($tenantId, array_keys($keysNeeded));

        $rowsToInsert = [];
        $results = [];
        $now = now();

        foreach ($prepared as $item) {
            $results[] = [
                'device_call_key' => $item['device_call_key'],
                'status' => 'accepted',
            ];

            $norm = $item['phone_normalized'];
            if ($norm === '') {
                continue;
            }

            $matchedLeadIds = $leadMatchesByPhone[$norm] ?? [];
            $matchCount = count($matchedLeadIds);

            // Do NOT store unmatched calls.
            if ($matchCount === 0) {
                continue;
            }

            // If more than one lead matches, store with lead_id = null.
            $leadId = $matchCount === 1 ? $matchedLeadIds[0] : null;
            $matchStatus = $matchCount === 1 ? 'matched' : 'ambiguous';

            $rowsToInsert[] = [
                'public_id' => (string) Str::ulid(),
                'tenant_id' => $tenantId,
                'user_id' => $userId,
                'membership_id' => $membershipId,
                'lead_id' => $leadId,
                'device_id' => $deviceId,
                'device_call_key' => $item['device_call_key'],
                'phone_raw' => $item['phone_raw'],
                'phone_normalized' => $norm,
                'direction' => $item['direction'],
                'duration_sec' => $item['duration_sec'],
                'started_at' => $item['started_at'],
                'sim_slot' => $item['sim_slot'],
                'match_status' => $matchStatus,
                'matched_count' => min($matchCount, 65535),
                'created_at' => $now,
            ];
        }

        if ($rowsToInsert !== []) {
            DB::table('call_logs')->insertOrIgnore($rowsToInsert);
        }

        return $results;
    }

    /**
     * Build a map of normalizedPhone => list of distinct lead IDs within the tenant.
     * Scans alternate_phones once for the entire batch instead of once per call.
     *
     * @param  list<string>  $normalizedKeys
     * @return array<string, list<int>>
     */
    private function buildPhoneLookup(int $tenantId, array $normalizedKeys): array
    {
        $wanted = array_fill_keys($normalizedKeys, true);
        /** @var array<string, array<int, true>> $matches */
        $matches = [];

        // 1. Indexed match on phone_normalized (also handles common Indian spellings).
        $spellings = [];
        foreach ($normalizedKeys as $key) {
            foreach (LeadDirectory::phoneSpellings($key) as $spelling) {
                $spellings[$spelling] = true;
            }
        }

        if ($spellings !== []) {
            $primaryRows = DB::table('leads')
                ->where('tenant_id', $tenantId)
                ->whereIn('phone_normalized', array_keys($spellings))
                ->get(['id', 'phone_normalized']);

            foreach ($primaryRows as $row) {
                $k = PhoneDigits::key((string) ($row->phone_normalized ?? ''));
                if ($k !== '' && isset($wanted[$k])) {
                    $matches[$k][(int) $row->id] = true;
                }
            }
        }

        // 2. Single tenant-scoped scan of leads that have alternate_phones.
        // Stored as a JSON array of raw phone strings (see LeadDirectory::updateDuplicate).
        DB::table('leads')
            ->where('tenant_id', $tenantId)
            ->whereNotNull('alternate_phones')
            ->select(['id', 'alternate_phones'])
            ->orderBy('id')
            ->chunkById(500, function ($rows) use ($wanted, &$matches): void {
                foreach ($rows as $row) {
                    $decoded = json_decode((string) $row->alternate_phones, true);
                    if (! is_array($decoded)) {
                        continue;
                    }
                    foreach ($decoded as $alt) {
                        if (! is_string($alt) || $alt === '') {
                            continue;
                        }
                        $k = PhoneDigits::key($alt);
                        if ($k !== '' && isset($wanted[$k])) {
                            $matches[$k][(int) $row->id] = true;
                        }
                    }
                }
            });

        $out = [];
        foreach ($matches as $phoneKey => $leadIdSet) {
            $out[$phoneKey] = array_keys($leadIdSet);
        }

        return $out;
    }

    /**
     * Format seconds into a compact human duration (e.g. 2m 05s, 45s, 0s).
     */
    public static function formatDuration(int $seconds): string
    {
        if ($seconds < 60) {
            return max(0, $seconds).'s';
        }
        $hours = intdiv($seconds, 3600);
        $minutes = intdiv($seconds % 3600, 60);
        $rem = $seconds % 60;

        return $hours > 0
            ? sprintf('%dh %02dm %02ds', $hours, $minutes, $rem)
            : sprintf('%dm %02ds', $minutes, $rem);
    }
}
