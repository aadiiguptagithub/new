<?php

use App\Domain\Platform\Jobs\InfrastructureProbe;
use Cron\CronExpression;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

uses(DatabaseTransactions::class);

test('the scheduler skips idle commands and detects due, stale and delayed work', function () {
    $this->freezeTime();
    $this->artisan('schedule:list')->assertSuccessful();
    $events = collect(app(Schedule::class)->events());
    $event = fn (string $name) => $events->sole(fn ($e) => str_contains($e->command, $name));
    $ready = fn (string $name) => $event($name)->filtersPass(app());
    $tables = [
        'scheduler_test_jobs' => 'queue varchar(80), available_at bigint, reserved_at bigint null',
        'saas_email_outbox' => 'state varchar(30), updated_at datetime',
        'billing_webhook_inbox' => 'status varchar(30), available_at datetime',
        'tenant_subscriptions' => 'status varchar(30), ends_at datetime, grace_ends_at datetime, plan_version_id bigint null',
    ];
    config(['queue.connections.database.table' => 'scheduler_test_jobs']);
    // Connection-local MySQL temporary tables shadow the fixtures without editing them.
    try {
        foreach ($tables as $name => $columns) {
            DB::statement("CREATE TEMPORARY TABLE $name ($columns)");
        }
        foreach (['queue:work', 'platform:send-saas-emails', 'billing:process-webhooks', 'subscriptions:refresh'] as $command) {
            expect($ready($command))->toBeFalse();
        }
        $jobs = DB::table('scheduler_test_jobs');
        $now = now()->timestamp;
        $jobs->insert(['queue' => 'documents', 'available_at' => $now + 1]);
        expect($ready('queue:work'))->toBeFalse();
        $jobs->update(['available_at' => $now]);
        foreach (['notifications', 'mail', 'documents', 'integrations', 'backups', 'foundation', 'default'] as $queue) {
            $jobs->update(['queue' => $queue]);
            expect($ready('queue:work'))->toBeTrue();
        }
        $jobs->update(['queue' => 'unrelated']);
        expect($ready('queue:work'))->toBeFalse();
        $expiry = $now - config('queue.connections.database.retry_after');
        $jobs->update(['queue' => 'backups', 'reserved_at' => $expiry + 1]);
        expect($ready('queue:work'))->toBeFalse();
        $jobs->update(['reserved_at' => $expiry]);
        expect($ready('queue:work'))->toBeTrue();
        $mail = DB::table('saas_email_outbox');
        $mail->insert(['state' => 'sending', 'updated_at' => now()]);
        expect($ready('platform:send-saas-emails'))->toBeFalse();
        $mail->update(['updated_at' => now()->subMinutes(16)]);
        expect($ready('platform:send-saas-emails'))->toBeTrue();
        $mail->update(['state' => 'pending']);
        expect($ready('platform:send-saas-emails'))->toBeTrue();
        $hooks = DB::table('billing_webhook_inbox');
        $hooks->insert(['status' => 'pending', 'available_at' => now()->addMinute()]);
        expect($ready('billing:process-webhooks'))->toBeFalse();
        $hooks->update(['available_at' => now()]);
        expect($ready('billing:process-webhooks'))->toBeTrue();
        $subs = DB::table('tenant_subscriptions');
        $subs->insert(['status' => 'grace', 'ends_at' => now()->subDay(), 'grace_ends_at' => now()->addDay()]);
        expect($ready('subscriptions:refresh'))->toBeFalse();
        $subs->update(['grace_ends_at' => now()]);
        expect($ready('subscriptions:refresh'))->toBeTrue();
        $subs->update(['status' => 'suspended']);
        expect($ready('subscriptions:refresh'))->toBeFalse();
        foreach (['trial', 'active'] as $state) {
            $subs->update(['status' => $state, 'ends_at' => now()]);
            expect($ready('subscriptions:refresh'))->toBeTrue();
        }
    } finally {
        foreach (array_keys($tables) as $name) {
            DB::statement("DROP TEMPORARY TABLE IF EXISTS $name");
        }
    }
});

test('background scans are staggered across a full UTC day', function () {
    $this->artisan('schedule:list')->assertSuccessful();
    $events = collect(app(Schedule::class)->events());
    $worker = $events->sole(fn ($e) => str_contains($e->command, 'queue:work'));
    expect($worker->command)->toContain('--stop-when-empty', '--max-jobs=20', '--max-time=30', '--sleep=0')
        ->and($worker->withoutOverlapping)->toBeTrue();
    $slots = [];
    foreach ($events as $event) {
        if ($event->expression === '* * * * *') {
            continue;
        }
        $cron = new CronExpression($event->expression);
        for ($minute = 0; $minute < 1440; $minute++) {
            if ($cron->isDue(now('UTC')->startOfDay()->addMinutes($minute))) {
                $slots[] = $minute;
            }
        }
    }
    // Two 5-minute scans, renewals, stopped WhatsApp numbers and the AI's records every 15 minutes, visit clean-up every 10, three hourly prunes, the hourly check of studios above the Free limits, four daily jobs.
    expect($slots)->toHaveCount(288 + 288 + 96 + 96 + 96 + 144 + 24 + 24 + 24 + 24 + 4)
        ->and(array_unique($slots))->toHaveCount(count($slots));
});

test('a bounded database worker leaves excess work for the next tick', function () {
    $id = (string) Str::uuid();
    DB::statement('CREATE TEMPORARY TABLE scheduler_batch_jobs LIKE jobs');
    try {
        config(['queue.connections.scheduler_probe' => array_replace(config('queue.connections.database'), [
            'table' => 'scheduler_batch_jobs', 'after_commit' => false,
        ])]);
        DB::table('infrastructure_probes')->insert(['run_id' => $id]);
        $queue = Queue::connection('scheduler_probe');
        for ($i = 0; $i < 21; $i++) {
            $queue->push(new InfrastructureProbe($id), '', 'foundation');
        }
        foreach ([1, 0] as $remaining) {
            $this->artisan('queue:work', [
                'connection' => 'scheduler_probe', '--queue' => 'foundation', '--stop-when-empty' => true,
                '--sleep' => 0, '--max-jobs' => 20, '--max-time' => 30, '--tries' => 3,
            ])->assertSuccessful();
            expect(DB::table('scheduler_batch_jobs')->count())->toBe($remaining)
                ->and((int) DB::table('infrastructure_probes')->where('run_id', $id)->value('attempts'))->toBe(21 - $remaining);
        }
    } finally {
        DB::statement('DROP TEMPORARY TABLE IF EXISTS scheduler_batch_jobs');
    }
});
