<?php

namespace Elcreator\aFinaKoFi\Console;

use Elcreator\aFina\Connections\ConnectionException;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFinaKoFi\Connection\KofiConnector;
use Illuminate\Console\Command;

/** Prints the address to paste into Ko-fi: the connections view does not show connector checks. */
class WebhookUrlCommand extends Command
{
    protected $signature = 'afinakofi:webhook-url {connection : Connection id}';

    protected $description = 'Print the Ko-fi webhook address of a connection.';

    public function handle(ConnectionRepository $connections, KofiConnector $connector): int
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

        $this->line($connector->webhookUrl($connection));

        return self::SUCCESS;
    }
}
