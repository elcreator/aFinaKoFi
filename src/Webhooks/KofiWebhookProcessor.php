<?php

namespace Elcreator\aFinaKoFi\Webhooks;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Webhooks\ConnectorWebhookProcessorInterface;
use Elcreator\aFina\Webhooks\UnprocessableWebhookException;
use Elcreator\aFina\Webhooks\VerifiedWebhook;

/**
 * Keeps an authentic delivery (token removed) and hands it to the event handler when one is
 * installed; without one it stays pending for KofiEventStore::drain(). One that cannot be used is
 * kept and quarantined (answered 200), because Ko-fi keeps retrying anything else.
 */
final class KofiWebhookProcessor implements ConnectorWebhookProcessorInterface
{
    private KofiEventStore $store;

    /** @param KofiEventHandler|\Closure(): ?KofiEventHandler|null $handler a closure is resolved per delivery */
    public function __construct(private KofiEventHandler|\Closure|null $handler = null, ?KofiEventStore $store = null)
    {
        $this->store = $store ?? new KofiEventStore();
    }

    public function process(Connection $connection, VerifiedWebhook $webhook, string $rawBody): void
    {
        $event = KofiEvent::parse($rawBody);

        if ($event === null) {
            throw new UnprocessableWebhookException('malformed_body');
        }

        if ($event->problem !== null) {
            $this->store->quarantine($connection, $event, $webhook->environment);

            throw new UnprocessableWebhookException($event->problem);
        }

        $this->store->keep($connection, $event, $webhook->environment);

        $handler = $this->handler instanceof \Closure ? ($this->handler)() : $this->handler;

        if ($handler !== null) {
            $this->store->process($connection, (string) $event->dedupKey, $handler);
        }
    }
}
