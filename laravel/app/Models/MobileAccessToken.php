<?php

namespace App\Models;

use DateTimeInterface;
use Illuminate\Support\Str;
use Laravel\Sanctum\NewAccessToken;
use Laravel\Sanctum\PersonalAccessToken;

class MobileAccessToken extends PersonalAccessToken
{
    public const ABILITY = 'mobile:call-log';

    public const TTL_DAYS = 90;

    protected $table = 'personal_access_tokens';

    /** @var list<string> */
    protected $fillable = [
        'name',
        'token',
        'abilities',
        'expires_at',
        'tenant_id',
        'membership_id',
        'device_id',
        'device_name',
        'security_version',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return array_merge(parent::casts(), [
            'tenant_id' => 'integer',
            'membership_id' => 'integer',
            'security_version' => 'integer',
        ]);
    }

    /**
     * Atomically create a mobile device token bound to user + tenant + membership + device + security_version.
     */
    public static function issueFor(
        User $user,
        int $tenantId,
        int $membershipId,
        string $deviceId,
        string $deviceName,
        ?DateTimeInterface $expiresAt = null,
    ): NewAccessToken {
        $entropy = sprintf('%s%s%s', '', $tokenEntropy = Str::random(40), hash('crc32b', $tokenEntropy));
        $expiresAt ??= now()->addDays(self::TTL_DAYS);

        /** @var self $token */
        $token = $user->tokens()->create([
            'name' => $deviceName,
            'token' => hash('sha256', $entropy),
            'abilities' => [self::ABILITY],
            'expires_at' => $expiresAt,
            'tenant_id' => $tenantId,
            'membership_id' => $membershipId,
            'device_id' => $deviceId,
            'device_name' => $deviceName,
            'security_version' => (int) $user->security_version,
        ]);

        return new NewAccessToken($token, $token->getKey().'|'.$entropy);
    }
}
