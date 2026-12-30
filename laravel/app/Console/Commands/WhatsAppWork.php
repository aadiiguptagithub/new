<?php

namespace App\Console\Commands;

use App\Domain\WhatsApp\BackgroundWork;
use App\Domain\WhatsApp\WhatsAppModule;
use Illuminate\Console\Command;

class WhatsAppWork extends Command
{
    protected $signature = 'whatsapp:work';

    protected $description = 'Start due WhatsApp campaigns, read waiting messages from Meta and clear interrupted sends';

    public function handle(BackgroundWork $work): int
    {
        if (WhatsAppModule::enabled()) {
            $work->run();
        }

        return self::SUCCESS;
    }
}
