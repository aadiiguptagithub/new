<?php

namespace App\Support;

use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Works through waiting jobs of one queue inside a normal web request, once its response has been sent.
 * This keeps lead integrations moving on hosting without a cron job; with a cron job it simply finds nothing to do.
 */
final class QueuePump
{
    /** Whether this server sends the answer to the browser before it goes on working. */
    public static function answersFirst(): bool
    {
        return function_exists('litespeed_finish_request') || function_exists('fastcgi_finish_request');
    }

    /** Seconds one run may take. A server that cannot send the response first gets a very short one, because the page waits for it. */
    public static function budget(): int
    {
        return self::answersFirst() ? 20 : 1;
    }

    /** The work after an answer goes on when the visitor leaves the page. */
    public static function keepRunning(): void
    {
        ignore_user_abort(true);
        if (function_exists('set_time_limit')) {
            @set_time_limit(120);
        }
    }

    /**
     * Works through the queue as soon as this request has been answered.
     *
     * @param  (callable(): void)|null  $first  something that may add jobs to it
     */
    public static function afterResponse(string $queue, ?callable $first = null): void
    {
        if (! config('queue.web_pump', true)) {
            return;
        }
        app()->terminating(static function () use ($queue, $first): void {
            self::keepRunning();
            try {
                if ($first !== null) {
                    $first();
                }
                self::run($queue);
            } catch (Throwable $exception) {
                report($exception);
            }
        });
    }

    /** @return int how many jobs were picked up */
    public static function run(string $queue, ?int $seconds = null, int $maximum = 40): int
    {
        if (config('queue.default') !== 'database' || ! self::waiting($queue)) {
            return 0;
        }
        $seconds ??= self::budget();
        // One run at a time on the whole server, however many pages are open.
        $lock = Cache::lock('queue-pump:'.$queue, $seconds + 60);
        if (! $lock->get()) {
            return 0;
        }
        $done = 0;
        try {
            $until = microtime(true) + $seconds;
            $options = new WorkerOptions(name: 'pump', sleep: 0, maxTries: 3);
            do {
                app('queue.worker')->runNextJob('database', $queue, $options);
                $done++;
            } while ($done < $maximum && microtime(true) < $until && self::waiting($queue));
        } finally {
            $lock->release();
        }

        return $done;
    }

    /** @phpstan-impure the answer changes as jobs are worked off */
    private static function waiting(string $queue): bool
    {
        $settings = config('queue.connections.database');
        $now = now()->timestamp;

        return DB::connection($settings['connection'])->table($settings['table'])->where('queue', $queue)
            ->where(fn ($jobs) => $jobs->where(fn ($ready) => $ready->whereNull('reserved_at')->where('available_at', '<=', $now))
                ->orWhere('reserved_at', '<=', $now - (int) $settings['retry_after']))
            ->exists();
    }
}
