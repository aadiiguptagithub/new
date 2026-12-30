<?php

namespace App\Domain\Tenancy\Models;

use App\Domain\Identity\Actions\RevokeSessions;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class Membership extends TenantModel
{
    protected $fillable = [];

    protected static function booted(): void
    {
        parent::booted();
        static::creating(function (self $membership) {
            $membership->public_id ??= (string) Str::ulid();
        });
        static::updated(function (self $membership) {
            if ($membership->wasChanged(['role', 'status'])) {
                app(RevokeSessions::class)->handle(User::query()->findOrFail($membership->user_id));
                $key = app(TenantContext::class)->key('membership-summary', $membership->user_id);
                DB::afterCommit(fn () => Cache::forget($key));
            }
        });
    }
}
