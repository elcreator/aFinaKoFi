<?php

namespace Elcreator\aFinaKoFi\Console;

use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFinaKoFi\Webhooks\KofiEventHandler;
use Elcreator\aFinaKoFi\Webhooks\KofiEventStore;
use Illuminate\Console\Command;

/** Hands pending stored events to the event handler; scheduled every minute. */
class DrainEventsCommand extends Command
{
    protected $signature = 'afinakofi:drain {--limit=500 : Most events to process per run}';

    protected $description = 'Process pending Ko-fi events, e.g. accepted while no handler was installed or after a failure.';

    public function handle(ConnectionRepository $connections): int
    {
        if (!$this->laravel->bound(KofiEventHandler::class)) {
            $this->line('[afinakofi:drain] no event handler installed.');

            return self::SUCCESS;
        }

        $done = (new KofiEventStore())->drain($this->laravel->make(KofiEventHandler::class), $connections, max(1, (int) $this->option('limit')));
        $this->info(sprintf('[afinakofi:drain] processed %d events.', $done));

        return self::SUCCESS;
    }
}
