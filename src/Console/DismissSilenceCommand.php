<?php

namespace Elcreator\aFinaKoFi\Console;

use Elcreator\aFina\Connections\ConnectionException;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFinaKoFi\Connection\KofiConnector;
use Elcreator\aFinaKoFi\Subscriptions\SubscriptionHealth;
use Illuminate\Console\Command;

/** Hides the silence warning of a connection until its next Ko-fi event, e.g. after every subscriber left. */
class DismissSilenceCommand extends Command
{
    protected $signature = 'afinakofi:dismiss-silence {connection : Connection id}';

    protected $description = 'Hide the Ko-fi silence warning of a connection until the next Ko-fi event arrives.';

    public function handle(ConnectionRepository $connections): int
    {
        try {
            $connection = $connections->get((string) $this->argument('connection'));
        } catch (ConnectionException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if ($connection->provider() !== KofiConnector::ID) {
            $this->error(__('aFinaKoFi::global.error_not_kofi'));

            return self::FAILURE;
        }

        (new SubscriptionHealth())->dismiss($connection);
        $this->info(__('aFinaKoFi::global.silence_dismissed'));

        return self::SUCCESS;
    }
}
