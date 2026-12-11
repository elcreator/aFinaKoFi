<?php

namespace Elcreator\aFinaKoFi\Connection;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionInterface;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Connectors\ConnectorInterface;
use Elcreator\aFina\Connectors\ConnectorManifest;
use Elcreator\aFinaKoFi\aFinaKoFiServiceProvider;

/**
 * Ko-fi: notifications only. Ko-fi has no read API; the site receives webhooks,
 * so the manifest declares no operations.
 */
final class KofiConnector implements ConnectorInterface
{
    public const ID = 'kofi';

    /** @param \Closure(): string $siteUrl public base URL of the site */
    public function __construct(private ConnectionRepository $connections, private \Closure $siteUrl)
    {
    }

    public static function manifest(): ConnectorManifest
    {
        $field = static fn (string $key, string $type, bool $required = false): array => [
            'key' => $key, 'type' => $type, 'label' => 'aFinaKoFi::global.field_' . $key, 'required' => $required,
        ];

        return new ConnectorManifest(
            id: self::ID,
            labelKey: 'aFinaKoFi::global.connector_kofi',
            package: 'elcreator/afinakofi',
            version: aFinaKoFiServiceProvider::VERSION,
            type: 'notifications',
            domains: ['support', 'membership'],
            publicSettings: [$field('label', 'string'), $field('page', 'string')],
            secretSettings: [$field('verification_token', 'string', true)],
            operations: [],
            environments: ConnectionSettings::ENVIRONMENTS,
            connectorClass: self::class,
        );
    }

    /** The address to paste into Ko-fi (Settings, API, Webhooks). */
    public function webhookUrl(ConnectionInterface $connection): string
    {
        if (!$connection instanceof Connection) {
            $connection = $this->connections->get($connection->id());
        }

        return rtrim(($this->siteUrl)(), '/') . '/afina/webhooks/' . $connection->publicId();
    }

    /** Public Ko-fi page of the creator, or null when no page name is set. */
    public function pageUrl(ConnectionInterface $connection): ?string
    {
        $connection = $this->connections->get($connection->id());
        $page = (string) ($connection->config()['page'] ?? '');

        return $page === '' ? null : 'https://ko-fi.com/' . rawurlencode($page);
    }

    public function capabilities(ConnectionInterface $connection): array
    {
        return ['notifications'];
    }

    /**
     * Local checks only: nothing can be probed on the Ko-fi side.
     *
     * @return array<string, mixed>
     */
    public function health(ConnectionInterface $connection): array
    {
        $connection = $this->connections->get($connection->id());
        $checks = [
            ['name' => 'aFinaKoFi::global.health_token', 'ok' => $connection->hasCredentials(),
                'message' => $connection->hasCredentials() ? null : 'aFinaKoFi::global.health_token_missing'],
            ['name' => 'aFinaKoFi::global.health_status', 'ok' => $connection->status() === 'active', 'message' => null],
        ];

        if ($connection->environment() === 'test') {
            $checks[] = ['name' => 'aFinaKoFi::global.health_test_mode', 'ok' => true, 'message' => null];
        }

        if (!str_starts_with(($this->siteUrl)(), 'https://')) {
            $checks[] = ['name' => 'aFinaKoFi::global.health_https', 'ok' => false, 'level' => 'warning',
                'message' => 'aFinaKoFi::global.health_https_message'];
        }

        return [
            'ok' => !in_array(false, array_column(array_filter($checks, static fn ($c) => ($c['level'] ?? '') !== 'warning'), 'ok'), true),
            'message' => 'aFinaKoFi::global.health_ok',
            'webhook_url' => $this->webhookUrl($connection),
            'page_url' => $this->pageUrl($connection),
            'checks' => $checks,
        ];
    }
}
