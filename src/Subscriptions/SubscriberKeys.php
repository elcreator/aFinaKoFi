<?php

namespace Elcreator\aFinaKoFi\Subscriptions;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionException;
use Elcreator\aFina\Connections\ConnectionRepository;

/**
 * Ko-fi gives no subscriber id, so a subscriber is HMAC-SHA256(normalised email, per-connection secret).
 * The secret is random, kept encrypted with the connection's credentials, and unlike a salt it is never
 * stored beside the keys: a leaked table cannot be brute-forced against guessed emails. Erasure recomputes
 * the key per connection from the subject's email; a connection without a secret has no keys.
 */
final class SubscriberKeys
{
    public const SECRET = 'subscriber_secret';

    public function __construct(private ConnectionRepository $connections)
    {
    }

    /** The key for an email, creating the connection's secret on first use. */
    public function forEmail(Connection $connection, string $email): string
    {
        return self::hash($email, $this->secret($connection, true));
    }

    /** The key for an email, or null when the connection never had a secret. */
    public function find(Connection $connection, string $email): ?string
    {
        $secret = $this->secret($connection, false);

        return $secret === null ? null : self::hash($email, $secret);
    }

    /** @throws ConnectionException when the connection no longer exists */
    public function connection(string $id): Connection
    {
        return $this->connections->get($id);
    }

    public static function normalise(string $email): string
    {
        return strtolower(trim($email));
    }

    private static function hash(string $email, string $secret): string
    {
        return hash_hmac('sha256', self::normalise($email), $secret);
    }

    private function secret(Connection $connection, bool $create): ?string
    {
        $stored = (string) ($this->connections->credentials($connection->id())[self::SECRET] ?? '');

        if ($stored !== '' || !$create) {
            return $stored === '' ? null : $stored;
        }

        try {
            $this->connections->replaceCredentials($connection->id(), $this->connections->get($connection->id())->credentialsRevision(), [self::SECRET => bin2hex(random_bytes(32))]);
        } catch (ConnectionException) {
            // A concurrent save changed the credentials: use the secret that may be there now.
        }

        $stored = (string) ($this->connections->credentials($connection->id())[self::SECRET] ?? '');

        return $stored !== '' ? $stored : throw new \RuntimeException('The subscriber secret could not be stored.');
    }
}
