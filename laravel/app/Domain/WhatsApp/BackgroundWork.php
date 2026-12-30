<?php

namespace App\Domain\WhatsApp;

use App\Domain\Tenancy\TenantContext;
use App\Domain\WhatsApp\Jobs\SendCampaignBatch;
use App\Support\QueuePump;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/** Starts due campaigns and tidies up after interruptions. Runs every minute from cron, or behind an open WhatsApp page. */
class BackgroundWork
{
    /** After this long without an answer the result of a send is unknown, and it is not repeated. */
    private const STUCK_MINUTES = 10;

    private const LOST = 'WhatsApp did not confirm this message, so it may have arrived. Check on a phone before you send it again.';

    public function __construct(private TenantContext $context, private WebhookInbox $inbox, private Channels $channels, private LinkedNumbers $linked) {}

    public static function due(): bool
    {
        if (! WhatsAppModule::enabled()) {
            return false;
        }
        foreach ([self::campaignsDue(), self::receiptsDue(), self::stuckMessages(), self::stuckRecipients(), self::checksDue(), self::linksDue(), self::oldReceipts()] as $work) {
            if ($work->exists()) {
                return true;
            }
        }

        return false;
    }

    public function run(): void
    {
        $this->inbox->retry();
        foreach (self::stuckMessages()->limit(500)->get(['id', 'conversation_id']) as $message) {
            DB::table('whatsapp_messages')->where('id', $message->id)->where('status', 'sending')->update(['status' => 'failed', 'error' => self::LOST, 'updated_at' => now()]);
            DB::table('whatsapp_conversations')->where('id', $message->conversation_id)->update(['version' => DB::raw('version + 1')]);
        }
        self::stuckRecipients()->limit(500)->update(['status' => 'failed', 'reason' => self::LOST, 'updated_at' => now()]);
        foreach (self::campaignsDue()->limit(100)->get(['id', 'tenant_id', 'status']) as $campaign) {
            if ($campaign->status === 'scheduled') {
                DB::table('whatsapp_campaigns')->where('id', $campaign->id)->where('status', 'scheduled')->update(['status' => 'running', 'started_at' => now(), 'updated_at' => now()]);
            }
            SendCampaignBatch::dispatch((int) $campaign->tenant_id, (int) $campaign->id);
        }
        foreach (self::checksDue()->limit(10)->get() as $channel) {
            $this->context->set((int) $channel->tenant_id);
            try {
                $this->channels->refresh($channel);
            } catch (Throwable $exception) {
                report($exception);
            } finally {
                $this->context->clear();
            }
        }
        if (self::linksDue()->exists()) {
            $this->linked->compare();
        }
        self::oldReceipts()->limit(1000)->delete();
    }

    /** Does waiting work once the answer has been sent, so nothing depends on a cron job alone. */
    public static function afterResponse(): void
    {
        if (! config('queue.web_pump', true)) {
            return;
        }
        app()->terminating(static function (): void {
            ignore_user_abort(true);
            if (function_exists('set_time_limit')) {
                @set_time_limit(120);
            }
            try {
                if (Cache::add('whatsapp-work', 1, 55) && self::due()) {
                    app(self::class)->run();
                }
                QueuePump::run('whatsapp');
                QueuePump::run(SendCampaignBatch::QUEUE);
            } catch (Throwable $exception) {
                report($exception);
            }
        });
    }

    private static function campaignsDue(): Builder
    {
        return DB::table('whatsapp_campaigns')->where(fn (Builder $due) => $due
            ->where(fn (Builder $planned) => $planned->where('status', 'scheduled')->where('scheduled_at', '<=', now()))
            ->orWhere(fn (Builder $running) => $running->where('status', 'running')
                ->where(fn (Builder $wait) => $wait->whereNull('resume_at')->orWhere('resume_at', '<=', now()))));
    }

    private static function receiptsDue(): Builder
    {
        return WebhookInbox::due();
    }

    private static function stuckMessages(): Builder
    {
        return DB::table('whatsapp_messages')->where('status', 'sending')->where('updated_at', '<', now()->subMinutes(self::STUCK_MINUTES));
    }

    private static function stuckRecipients(): Builder
    {
        return DB::table('whatsapp_campaign_recipients')->where('status', 'sending')->where('claimed_at', '<', now()->subMinutes(self::STUCK_MINUTES));
    }

    /** Quality, limit and token of a number are read again every six hours. */
    private static function checksDue(): Builder
    {
        return DB::table('whatsapp_channels')->whereNotNull('credentials_encrypted')
            ->where(fn (Builder $number) => $number
                ->where(fn (Builder $works) => $works->whereIn('status', ['connected', 'paused'])
                    ->where(fn (Builder $old) => $old->whereNull('checked_at')->orWhere('checked_at', '<', now()->subHours(6))))
                // The old APP_KEY may be back.
                ->orWhere(fn (Builder $sealed) => $sealed->where('status', 'attention')->where('last_error', Channels::UNREADABLE)
                    ->where('checked_at', '<', now()->subMinutes(10))));
    }

    private static function linksDue(): Builder
    {
        return LinkedNumbers::due()->when(! BridgeClient::configured(), static fn (Builder $none) => $none->whereRaw('1 = 0'));
    }

    private static function oldReceipts(): Builder
    {
        // What waits for a suspended company is kept longer: it may come back.
        return DB::table('whatsapp_webhook_receipts')->where('created_at', '<', now()->subDays(14))
            ->where(fn (Builder $old) => $old->where('status', '<>', 'pending')->orWhere('created_at', '<', now()->subDays(60)));
    }
}
