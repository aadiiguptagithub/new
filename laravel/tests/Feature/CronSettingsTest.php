<?php

use App\Domain\Platform\Actions\CronHealth;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Tests\Support\PanelSession;
use Tests\Support\PlanCatalogue;

uses(DatabaseTransactions::class, PanelSession::class, PlanCatalogue::class);

const CRON_PAGE = 'http://admin.atelier.test/settings/cron';

test('the owner sees whether the cron job runs, what waits for it and how to connect it', function () {
    foreach (['cron-beat', 'cron-task:foundation:prune'] as $key) {
        Cache::forget($key);
    }
    $this->withCredentials();
    $this->planActor();
    $this->get(CRON_PAGE)->assertOk()->assertSee('Not connected')->assertSee('No run seen on this server yet')
        ->assertSee('Needs cron')->assertSee('Works without cron')
        ->assertSee('Hostinger')->assertSee('Advanced → Cron Jobs')->assertSee('VPS or own server')->assertSee('sudo crontab -u')
        ->assertSee('artisan schedule:run &gt;&gt; /dev/null', false)->assertSee(str_replace('\\', '/', base_path('artisan')));

    DB::table('jobs')->insert(['queue' => 'mail', 'payload' => '{}', 'attempts' => 0, 'available_at' => now()->timestamp, 'created_at' => now()->timestamp]);
    $emails = collect(app(CronHealth::class)->tasks())->firstWhere('name', 'Emails');
    expect($emails['waiting'])->toBeGreaterThanOrEqual(1);
    $this->get(CRON_PAGE)->assertOk()->assertSee('Waiting for cron');

    // What the server does every minute.
    event(new CommandStarting('schedule:run', new ArrayInput([]), new NullOutput));
    $task = collect(app(Schedule::class)->events())->first(fn ($event) => str_contains((string) $event->command, 'foundation:prune'));
    $task->exitCode = 0;
    event(new ScheduledTaskFinished($task, 0.1));
    expect(app(CronHealth::class)->status()['state'])->toBe('running')
        ->and(collect(app(CronHealth::class)->tasks())->firstWhere('name', 'Clean-up')['last']['ok'])->toBeTrue();
    $this->get(CRON_PAGE)->assertOk()->assertSee('Running')->assertSee('Working')->assertDontSee('Needs cron')->assertDontSee('Not seen yet');

    // It goes quiet: the page says so instead of staying green.
    $this->travel(10)->minutes();
    expect(app(CronHealth::class)->status()['state'])->toBe('stopped');
    $this->get(CRON_PAGE)->assertOk()->assertSee('Stopped')->assertSee('It ran before but has stopped');
});

test('only the platform owner opens the cron page and it cannot be saved to', function () {
    $this->withCredentials();
    $this->planActor('support');
    $this->get(CRON_PAGE)->assertForbidden();
    $this->planActor();
    $this->patch(CRON_PAGE, [])->assertNotFound();
});
