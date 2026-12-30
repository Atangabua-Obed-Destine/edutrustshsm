<?php

namespace App\Console\Commands;

use App\Services\WhatsApp\Outbox;
use App\Services\WhatsApp\Planner;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * The automatic WhatsApp messages: makes the day's lists once, then sends what
 * is due. Run every two minutes; does nothing until the school has connected
 * its number and switched it on.
 */
class WhatsAppWork extends Command
{
    protected $signature = 'whatsapp:work';

    protected $description = 'Prepare and send the automatic WhatsApp messages that are due';

    public function handle(Planner $planner, Outbox $outbox): int
    {
        // One run at a time, or two would each count the daily limit alone.
        $lock = Cache::lock('whatsapp-work', 300);
        if (! $lock->get()) {
            $this->info('Another run is still at it.');

            return self::SUCCESS;
        }

        try {
            foreach ($planner->day() as $kind => $n) {
                $this->info("List made: {$kind}, {$n} message(s).");
            }
            $r = $outbox->run();
            $this->info(sprintf('Sent: %d. Left out: %d. Not sent: %d. Still waiting: %d.%s', $r['sent'], $r['skipped'], $r['failed'], $r['left'], $r['why'] ? ' '.$r['why'] : ''));
        } finally {
            $lock->release();
        }

        return self::SUCCESS;
    }
}
