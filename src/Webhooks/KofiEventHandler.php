<?php

namespace Elcreator\aFinaKoFi\Webhooks;

use Elcreator\aFina\Connections\Connection;

/** Seam between validated intake and fact building (the next cards). Must be idempotent. */
interface KofiEventHandler
{
    public function handle(Connection $connection, KofiEvent $event, string $environment): void;
}
