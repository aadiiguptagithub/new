<?php

use App\Domain\Identity\Models\PlatformUser;
use App\Domain\Platform\Actions\PlatformSettings;
use App\Domain\Platform\Actions\RecordPlatformAudit;
use App\Domain\Platform\Jobs\TestPlatformSmtp;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

test('B07 a real database worker retries SMTP failure before recording terminal failure', function () {
    expect(DB::connection()->getDatabaseName())->toEndWith('_test');
    expect(DB::table('platform_settings')->where('section', 'smtp')->exists())->toBeFalse();
    $actor = PlatformUser::factory()->create(['role' => 'owner']);
    $id = (string) Str::ulid();
    $queue = 'verify-smtp-'.Str::lower(Str::random(18));
    try {
        DB::transaction(function () use ($actor, $id, $queue) {
            app(PlatformSettings::class)->update('smtp', 0, ['smtp_host' => '127.0.0.1', 'smtp_port' => 1], $actor->id, app(RecordPlatformAudit::class));
            DB::table('platform_mail_checks')->insert(['public_id' => $id, 'actor_id' => $actor->id, 'created_at' => now(), 'updated_at' => now()]);
            TestPlatformSmtp::dispatch($id)->onQueue($queue);
        });
        $worker = fn () => (new Process([PHP_BINARY, 'artisan', 'queue:work', 'database', '--queue='.$queue, '--once', '--sleep=0', '--no-interaction'], base_path(), [
            'APP_ENV' => 'testing', 'XDEBUG_MODE' => 'off', 'PLATFORM_SMTP_ALLOWED_ENDPOINTS' => 'smtp://127.0.0.1:1',
        ]))->setTimeout(30)->mustRun();
        foreach ([1, 2] as $attempt) {
            $worker();
            $pending = DB::table('jobs')->where('queue', $queue)->firstOrFail();
            expect($pending->attempts)->toBe($attempt);
            expect($pending->available_at)->toBeGreaterThan(now()->timestamp);
            expect(DB::table('platform_mail_checks')->where('public_id', $id)->value('status'))->toBe('queued');
            DB::table('jobs')->where('queue', $queue)->update(['available_at' => now()->subSecond()->timestamp]);
        }
        $worker();
        expect(DB::table('jobs')->where('queue', $queue)->count())->toBe(0);
        expect(DB::table('platform_mail_checks')->where('public_id', $id)->value('status'))->toBe('failed');
        $failed = DB::table('failed_jobs')->where('queue', $queue)->firstOrFail();
        expect($failed->exception)->toContain('SMTP test delivery failed.')->not->toContain('Connection could not');
    } finally {
        DB::table('failed_jobs')->where('queue', $queue)->delete();
        DB::table('jobs')->where('queue', $queue)->delete();
        DB::table('platform_mail_checks')->where('actor_id', $actor->id)->delete();
        DB::table('platform_audit_events')->where('actor_id', $actor->id)->delete();
        DB::table('platform_settings')->where('section', 'smtp')->delete();
        $actor->delete();
    }
});
