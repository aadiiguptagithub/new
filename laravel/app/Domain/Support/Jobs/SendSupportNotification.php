<?php

namespace App\Domain\Support\Jobs;

use App\Domain\Boq\SmtpQuotationTransport;
use App\Domain\Platform\Actions\PlatformSmtp;
use App\Domain\Support\SupportNotifications;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class SendSupportNotification implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    /**
     * Create a new job instance.
     */
    public int $tries = 3;

    public int $timeout = 45;

    public int $uniqueFor = 600;

    public array $backoff = [15, 60, 120];

    public function __construct(public int $tenant, public string $notification)
    {
        $this->onQueue('notifications')->afterCommit();
    }

    /**
     * Execute the job.
     */
    public function durableKey(): string
    {
        return hash('sha256', 'support-notification:'.$this->tenant.':'.$this->notification);
    }

    public function uniqueId(): string
    {
        return $this->durableKey();
    }

    public function handle(SupportNotifications $notifications, PlatformSmtp $smtp, SmtpQuotationTransport $readiness, TenantContext $context): void
    {
        try {
            $context->set($this->tenant);
            $notifications->deliver($this->notification, $smtp, $readiness);
        } finally {
            $context->clear();
        }
    }

    public function failed(?Throwable $exception): void
    {
        $context = app(TenantContext::class);
        try {
            $context->set($this->tenant);
            app(SupportNotifications::class)->query()->where('public_id', $this->notification)->whereIn('state', ['pending', 'queued'])
                ->update(['state' => 'failed', 'error_code' => 'retry_exhausted', 'updated_at' => now()]);
        } finally {
            $context->clear();
        }
    }
}
