<?php

namespace Elcreator\aFinaKoFi\Webhooks;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Webhooks\ConnectorWebhookProcessorInterface;
use Elcreator\aFina\Webhooks\UnprocessableWebhookException;
use Elcreator\aFina\Webhooks\VerifiedWebhook;

/**
 * Hands an authentic delivery to the event handler. One that cannot be used is quarantined
 * (answered 200), because Ko-fi keeps retrying anything else.
 */
final class KofiWebhookProcessor implements ConnectorWebhookProcessorInterface
{
    public function __construct(private ?KofiEventHandler $handler = null)
    {
    }

    public function process(Connection $connection, VerifiedWebhook $webhook, string $rawBody): void
    {
        $event = KofiEvent::parse($rawBody);

        if ($event === null || $event->problem !== null) {
            throw new UnprocessableWebhookException($event?->problem ?? 'malformed_body');
        }

        $this->handler?->handle($connection, $event, $webhook->environment);
    }
}
