<?php

namespace Elcreator\aFinaKoFi\Webhooks;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Webhooks\ConnectorWebhookVerifierInterface;
use Elcreator\aFina\Webhooks\VerifiedWebhook;
use Elcreator\aFina\Webhooks\WebhookRejectedException;
use Elcreator\aFina\Webhooks\WebhookRequest;

/**
 * Ko-fi has no signature: a static `verification_token` travels inside the JSON. A body without a
 * readable payload therefore cannot be authenticated and is refused, not quarantined.
 */
final class KofiWebhookVerifier implements ConnectorWebhookVerifierInterface
{
    public function __construct(private ConnectionRepository $connections)
    {
    }

    public function verify(WebhookRequest $request, Connection $connection): VerifiedWebhook
    {
        $payload = KofiEvent::decode($request->rawBody);
        $token = $payload['verification_token'] ?? null;
        $stored = (string) ($this->connections->credentials($connection->id())['verification_token'] ?? '');

        if (!is_string($token) || $token === '' || $stored === '' || !hash_equals($stored, $token)) {
            throw new WebhookRejectedException('Verification failed.');
        }

        $event = KofiEvent::fromPayload($payload);

        // Dashboard test sends are bound to the test environment; the kernel then refuses them on a
        // live connection, so a test can never create live data. Without a transaction id the
        // delivery stays on the connection's environment and is quarantined by the processor.
        $environment = match (true) {
            $event->transactionId === null => $connection->environment(),
            $event->test => 'test',
            default => 'live',
        };

        // The kernel stores and processes this copy, so the token never reaches a receipt body. Bare JSON
        // (not form-encoded) keeps an email as `"a@b"`, which the kernel's subject search matches.
        $storedBody = json_encode($event->data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);

        return new VerifiedWebhook($environment, $event->type, $event->dedupKey, null, $event->dedupKey !== null, $storedBody);
    }
}
