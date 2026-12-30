<?php

use App\Console\Commands\LearnAiKnowledge;
use App\Console\Commands\RefreshSubscriptions;
use App\Domain\Crm\VisitFileCleanup;
use App\Domain\Crm\VisitTrail;
use App\Domain\Integrations\MetaAutoSync;
use App\Domain\Platform\Actions\PlatformSettings;
use App\Domain\Platform\Actions\RecordPlatformAudit;
use App\Domain\Platform\Actions\SaasEmails;
use App\Domain\Retention\FreeLimitRules;
use App\Domain\WhatsApp\BackgroundWork;
use App\Domain\WhatsApp\Jobs\SendCampaignBatch;
use App\Domain\WhatsApp\StoppedNumbers;
use App\Support\DevelopmentSentryEvent;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Str;
use Sentry\SentrySdk;

// First and every minute: new Meta leads. It also catches up when the server starts the scheduler less often.
Schedule::call(static fn () => MetaAutoSync::fromCron())->name('meta:recover-leads')->everyMinute()->withoutOverlapping(3);
// A server for many studios asks Meta with several processes at once: each connection belongs to the one that reaches it first.
for ($runner = 2; $runner <= (int) config('queue.meta_runners', 1); $runner++) {
    Schedule::command('meta:sync-leads '.$runner)->everyMinute()->withoutOverlapping(3)->runInBackground();
}
// Keep maintenance off the same minute as backups and each other (UTC).
Schedule::call(static fn () => VisitFileCleanup::run())->name('visits:cleanup')->cron('5-59/10 * * * *')->withoutOverlapping();
// A visitor's live location is kept for 30 days.
Schedule::call(static fn () => VisitTrail::prune())->name('visits:trail-prune')->hourlyAt(27)->withoutOverlapping();
Schedule::command('foundation:prune')->hourlyAt(10)->withoutOverlapping();
Schedule::command('quotations:recover')->cron('1-59/5 * * * *')->withoutOverlapping();
Schedule::command('workspace:recover')->cron('3-59/5 * * * *')->withoutOverlapping();
Schedule::command('quotations:prune')->hourlyAt(40)->withoutOverlapping();
Schedule::command('platform:backup-scheduled')->dailyAt('02:00')->withoutOverlapping(15);
Schedule::command('subscriptions:refresh')->everyMinute()
    ->when(fn () => RefreshSubscriptions::due()->exists())->withoutOverlapping();
Schedule::command('renewals:refresh')->cron('4-59/15 * * * *')->withoutOverlapping();
Schedule::command('platform:send-saas-emails')->everyMinute()
    ->when(fn () => DB::table('saas_email_outbox')->where('state', 'pending')
        ->orWhere(fn ($rows) => $rows->where('state', 'sending')->where('updated_at', '<', now()->subMinutes(15)))
        ->exists())->withoutOverlapping(15);
// Studios without a paid plan that keep more than the Free plan allows. Does nothing until SaaS Admin switches it on.
Schedule::command('plans:over-limit')->hourlyAt(47)->when(static fn (): bool => app(FreeLimitRules::class)->on())->withoutOverlapping(30);
Schedule::command('billing:expire-orders')->dailyAt('03:20')->withoutOverlapping();
Schedule::command('billing:process-webhooks')->everyMinute()
    ->when(fn () => DB::table('billing_webhook_inbox')->where('status', 'pending')->where('available_at', '<=', now())->exists())
    ->withoutOverlapping();
Schedule::call(static fn () => StoppedNumbers::tellOwners())->name('whatsapp:tell-owners')->cron('7-59/15 * * * *')->withoutOverlapping();
// What changed in the studios that use the AI assistant, so that it finds the newest records.
Schedule::command('ai:learn')->cron('9-59/15 * * * *')->when(static fn (): bool => LearnAiKnowledge::due())->withoutOverlapping(10);
Schedule::command('whatsapp:work')->everyMinute()->when(static fn (): bool => BackgroundWork::due())->withoutOverlapping(5);
if ((bool) config('queue.scheduled_worker', true)) {
    $queues = ['notifications', 'mail', 'whatsapp', 'documents', 'integrations', 'backups', 'foundation', 'default', SendCampaignBatch::QUEUE];
    Schedule::command('queue:work database --queue='.implode(',', $queues).' --stop-when-empty --sleep=0 --max-time=30 --max-jobs=20 --tries=3')
        ->everyMinute()
        ->when(function () use ($queues): bool {
            // Match DatabaseQueue::pop, including retries after a worker crash.
            $db = config('queue.connections.database');
            $now = now()->timestamp;

            return DB::connection($db['connection'])->table($db['table'])->whereIn('queue', $queues)
                ->where(fn ($jobs) => $jobs->where(fn ($ready) => $ready->whereNull('reserved_at')->where('available_at', '<=', $now))
                    ->orWhere('reserved_at', '<=', $now - $db['retry_after']))
                ->exists();
        })->withoutOverlapping(5);
}
Schedule::command('queue:prune-batches --hours=168')->dailyAt('00:20')->withoutOverlapping();
Schedule::command('queue:prune-failed --hours=168')->dailyAt('00:30')->withoutOverlapping();

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('meta:sync-leads {runner}', function (): void {
    MetaAutoSync::fromCron();
})->purpose('Bring in new Meta leads beside the scheduler (META_SYNC_RUNNERS)');

Artisan::command('platform:email-otp-off', function (PlatformSettings $settings, RecordPlatformAudit $audit): int {
    $wereOn = $settings->switchOffEmailOtp($audit);
    $this->info($wereOn === [] ? 'No email OTP step was switched on.' : 'Switched off: '.implode(', ', $wereOn).'. Sign in, fix SMTP, then turn them back on.');

    return 0;
})->purpose('Recovery: switch off email OTP sign-in steps when email cannot be sent');

Artisan::command('platform:send-saas-emails', function (SaasEmails $emails, PlatformSettings $settings): void {
    $emails->deliver($settings);
})->purpose('Deliver pending subscription and workspace emails in bounded batches');

Artisan::command('atelier:seed-plans', function (): int {
    $ownerId = DB::table('platform_users')
        ->where('role', 'owner')
        ->where('status', 'active')
        ->orderBy('id')
        ->value('id');
    if ($ownerId === null) {
        $this->error('Create an active Platform Owner first before seeding baseline SaaS plans.');

        return 1;
    }
    $now = now();
    $definitions = [
        [
            'code' => 'atelier-free',
            'name' => 'Free',
            'description' => 'Web access with unlimited leads, 2 users, 150 MB storage, and PDF BOQ exports.',
            'monthly' => 0,
            'quarterly' => 0,
            'half_yearly' => 0,
            'annual' => 0,
            'seat_limit' => 2,
            'project_limit' => 50,
            'boq_limit' => 0,
            'quotation_limit' => 0,
            'widget_limit' => 4,
            'storage_limit_bytes' => 150_000_000,
            'meta_integration' => false,
            'google_integration' => false,
            'unlimited_leads' => true,
            'boq_pdf_only' => true,
            'conversion_api' => false,
            'personal_whatsapp' => false,
            'whatsapp_business_api' => false,
            'automation_level' => 'none',
            'site_visit' => false,
            'mobile_app' => false,
            'web_access' => true,
            'custom_seats' => false,
            'custom_storage' => false,
        ],
        [
            'code' => 'starter',
            'name' => 'Starter',
            'description' => 'Growing studios with Meta & Google Ads, Personal WhatsApp, 2 GB storage, and unlimited BOQs.',
            'monthly' => 99900,
            'quarterly' => 279900,
            'half_yearly' => 539900,
            'annual' => 999000,
            'seat_limit' => 2,
            'project_limit' => 250,
            'boq_limit' => 0,
            'quotation_limit' => 0,
            'widget_limit' => 0,
            'storage_limit_bytes' => 2_000_000_000,
            'meta_integration' => true,
            'google_integration' => true,
            'unlimited_leads' => true,
            'boq_pdf_only' => false,
            'conversion_api' => false,
            'personal_whatsapp' => true,
            'whatsapp_business_api' => false,
            'automation_level' => 'none',
            'site_visit' => false,
            'mobile_app' => false,
            'web_access' => true,
            'custom_seats' => false,
            'custom_storage' => false,
        ],
        [
            'code' => 'interior-pro',
            'name' => 'Interior Pro',
            'description' => 'Full interior CRM with Conversion API, Automation, Site Visits, Mobile App, 5 GB storage & WhatsApp Business API.',
            'monthly' => 199900,
            'quarterly' => 559900,
            'half_yearly' => 1079900,
            'annual' => 1999000,
            'seat_limit' => 2,
            'project_limit' => 1000,
            'boq_limit' => 0,
            'quotation_limit' => 0,
            'widget_limit' => 0,
            'storage_limit_bytes' => 5_000_000_000,
            'meta_integration' => true,
            'google_integration' => true,
            'unlimited_leads' => true,
            'boq_pdf_only' => false,
            'conversion_api' => true,
            'personal_whatsapp' => true,
            'whatsapp_business_api' => true,
            'automation_level' => 'standard',
            'site_visit' => true,
            'mobile_app' => true,
            'web_access' => true,
            'custom_seats' => false,
            'custom_storage' => false,
        ],
        [
            'code' => 'studio-enterprise',
            'name' => 'Studio Enterprise',
            'description' => 'Custom users, 10 GB storage, Advanced Automation, Conversion API, Site Visits, Mobile App & WhatsApp Business API.',
            'monthly' => 499900,
            'quarterly' => 1399900,
            'half_yearly' => 2699900,
            'annual' => 4999000,
            'seat_limit' => 999,
            'project_limit' => 10000,
            'boq_limit' => 0,
            'quotation_limit' => 0,
            'widget_limit' => 0,
            'storage_limit_bytes' => 10_000_000_000,
            'meta_integration' => true,
            'google_integration' => true,
            'unlimited_leads' => true,
            'boq_pdf_only' => false,
            'conversion_api' => true,
            'personal_whatsapp' => true,
            'whatsapp_business_api' => true,
            'automation_level' => 'advanced',
            'site_visit' => true,
            'mobile_app' => true,
            'web_access' => true,
            'custom_seats' => true,
            'custom_storage' => false,
        ],
    ];
    foreach ($definitions as $def) {
        if (DB::table('plans')->where('code', $def['code'])->exists()) {
            $this->line("Plan '{$def['code']}' already exists — skipped.");

            continue;
        }
        DB::transaction(function () use ($def, $ownerId, $now): void {
            $publicId = (string) Str::ulid();
            $planId = DB::table('plans')->insertGetId([
                'public_id' => $publicId,
                'code' => $def['code'],
                'name' => $def['name'],
                'description' => $def['description'],
                'status' => 'draft',
                'revision' => 1,
                'created_by' => $ownerId,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $versionId = DB::table('plan_versions')->insertGetId([
                'public_id' => (string) Str::ulid(),
                'plan_id' => $planId,
                'version' => 1,
                'name' => $def['name'],
                'description' => $def['description'],
                'currency' => 'INR',
                'monthly_amount_minor' => $def['monthly'],
                'quarterly_amount_minor' => $def['quarterly'],
                'half_yearly_amount_minor' => $def['half_yearly'],
                'annual_amount_minor' => $def['annual'],
                'seat_limit' => $def['seat_limit'],
                'project_limit' => $def['project_limit'],
                'boq_limit' => $def['boq_limit'],
                'quotation_limit' => $def['quotation_limit'],
                'widget_limit' => $def['widget_limit'],
                'storage_limit_bytes' => $def['storage_limit_bytes'],
                'meta_integration' => $def['meta_integration'],
                'google_integration' => $def['google_integration'],
                'unlimited_leads' => $def['unlimited_leads'],
                'boq_pdf_only' => $def['boq_pdf_only'],
                'conversion_api' => $def['conversion_api'],
                'personal_whatsapp' => $def['personal_whatsapp'],
                'whatsapp_business_api' => $def['whatsapp_business_api'],
                'automation_level' => $def['automation_level'],
                'site_visit' => $def['site_visit'],
                'mobile_app' => $def['mobile_app'],
                'web_access' => $def['web_access'],
                'custom_seats' => $def['custom_seats'],
                'custom_storage' => $def['custom_storage'],
                'created_by' => $ownerId,
                'created_at' => $now,
            ]);
            DB::table('plans')->where('id', $planId)->update([
                'status' => 'published',
                'latest_version_id' => $versionId,
                'published_version_id' => $versionId,
                'updated_at' => $now,
            ]);
        });
        $this->info("Published plan '{$def['code']}'.");
    }

    return 0;
})->purpose('Idempotently seed the 4 final published SaaS plans (Free, Starter, Interior Pro, Studio Enterprise)');

Artisan::command('foundation:sentry-smoke', function (): int {
    if (! class_exists(SentrySdk::class) || ! DevelopmentSentryEvent::enabled()) {
        $this->error('An isolated testing environment with a development Sentry DSN is required.');

        return 1;
    }

    report(new RuntimeException('Atelier BOQ synthetic runtime verification'));
    $eventId = SentrySdk::getCurrentHub()->getLastEventId();
    if ($eventId === null) {
        $this->error('The SDK did not return an event identifier.');

        return 1;
    }

    $this->line((string) $eventId);

    return 0;
})->purpose('Send a sanitized synthetic fixture exception for Sentry runtime verification');
