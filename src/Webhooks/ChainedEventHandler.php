<?php

namespace Elcreator\aFinaKoFi\Webhooks;

use Elcreator\aFina\Connections\Connection;

/** Runs handlers in order; a failure stops the chain and the stored event is retried as a whole, so each must be idempotent. */
final class ChainedEventHandler implements KofiEventHandler
{
    /** @param list<KofiEventHandler> $handlers */
    public function __construct(private array $handlers)
    {
    }

    public function handle(Connection $connection, KofiEvent $event, string $environment): void
    {
        foreach ($this->handlers as $handler) {
            $handler->handle($connection, $event, $environment);
        }
    }
}
