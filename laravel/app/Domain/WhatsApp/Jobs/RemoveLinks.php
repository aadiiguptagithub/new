<?php

namespace App\Domain\WhatsApp\Jobs;

use App\Domain\WhatsApp\LinkedNumbers;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Takes links off their phones that could not be removed at once, because the bridge was away. Tries for two weeks. */
final class RemoveLinks implements ShouldQueue
{
    use Queueable;

    private const PAUSES = [60, 300, 1800, 3600, 21600];

    public int $tries = 60;

    public int $timeout = 60;

    /** @param  list<string>  $sessions */
    public function __construct(public array $sessions)
    {
        $this->onQueue('whatsapp');
    }

    public function handle(LinkedNumbers $linked): void
    {
        // One that is gone already counts as removed, so the whole list can be asked for again.
        if ($linked->remove($this->sessions) !== []) {
            $this->release(self::PAUSES[min($this->attempts(), count(self::PAUSES)) - 1]);
        }
    }
}
