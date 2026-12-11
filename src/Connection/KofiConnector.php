<?php

namespace Elcreator\aFinaKoFi\Connection;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionInterface;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Connectors\ConnectorInterface;
use Elcreator\aFina\Connectors\ConnectorManifest;
use Elcreator\aFinaKoFi\aFinaKoFiServiceProvider;
use Illuminate\Container\Container;

/**
 * Ko-fi: notifications only. Ko-fi has no read API; the site receives webhooks,
 * so the manifest declares no operations.
 */
final class KofiConnector implements ConnectorInterface
{
    public const ID = 'kofi';

    /**
     * @param \Closure(): string    $siteUrl     public base URL of the site
     * @param \Closure(): bool|null $intakeReady whether a `kofi` webhook verifier is registered; null means not
     * @param \Closure(): bool|null $bodyStored  whether aFina stores raw webhook bodies; null means not
     */
    public function __construct(
        private ConnectionRepository $connections,
        private \Closure $siteUrl,
        private ?\Closure $intakeReady = null,
        private ?\Closure $bodyStored = null,
    ) {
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

    /** Public Ko-fi page of the creator, or null when no page name is set or it is invalid. */
    public function pageUrl(ConnectionInterface $connection): ?string
    {
        $connection = $this->connections->get($connection->id());

        try {
            $page = ConnectionSettings::fromArray($connection->config())->page;
        } catch (KofiSettingsException) {
            return null;
        }

        return $page === '' ? null : 'https://ko-fi.com/' . rawurlencode($page);
    }

    public function capabilities(ConnectionInterface $connection): array
    {
        return ['notifications'];
    }

    /**
     * Local checks only: nothing can be probed on the Ko-fi side. Health follows the stored
     * settings, not the status of the previous check, so a corrected connection recovers.
     * aFina keeps only scalar `checks` by string key, so the addresses to copy travel there too.
     *
     * @return array<string, mixed>
     */
    public function health(ConnectionInterface $connection): array
    {
        $connection = $this->connections->get($connection->id());
        $failures = [];
        $checks = [];

        $token = 'ok';

        if (!$connection->hasCredentials()) {
            $token = 'missing';
            $failures[] = 'aFinaKoFi::global.health_token_missing';
        } else {
            try {
                ConnectionSettings::assertVerificationToken((string) ($this->connections->credentials($connection->id())['verification_token'] ?? ''));
            } catch (KofiSettingsException) {
                $token = 'invalid';
                $failures[] = 'aFinaKoFi::global.error_token_invalid';
            }
        }

        $checks['token'] = $token;

        try {
            ConnectionSettings::fromArray($connection->config());
            $checks['page'] = 'ok';
        } catch (KofiSettingsException) {
            $checks['page'] = 'invalid';
            $failures[] = 'aFinaKoFi::global.error_settings_invalid';
        }

        if ($connection->environment() === 'test') {
            $checks['test_mode'] = 'ok';
        }

        // A warning is advice, not a failure: it does not turn the connection unhealthy.
        if (!str_starts_with(($this->siteUrl)(), 'https://')) {
            $checks['https'] = 'warning';
        }

        $webhookUrl = $this->webhookUrl($connection);
        $pageUrl = $this->pageUrl($connection);
        $intake = $this->intakeReady !== null && ($this->intakeReady)();
        $checks['intake'] = $intake ? 'ok' : 'missing';

        // Not ready while the address would answer 404: settings problems are named first.
        if (!$intake) {
            $failures[] = 'aFinaKoFi::global.health_intake_missing';
        }

        // The raw body carries the token in plain text and aFina has no per-connector redaction, so
        // stored bodies leak it. Degraded, not error: deliveries keep being accepted.
        $bodyStored = $this->bodyStored !== null && ($this->bodyStored)();
        $status = null;

        if ($bodyStored) {
            $checks['body_storage'] = 'warning';

            if ($failures === []) {
                $failures[] = 'aFinaKoFi::global.health_body_stored';
                $status = 'degraded';
            }
        }

        $checks['webhook_url'] = $webhookUrl;
        $checks['page_url'] = $pageUrl;

        // The URL goes into every message: the connections page shows only the message, and the
        // address is needed to finish setup even while a check still fails.
        $report = [
            'ok' => $failures === [],
            'message' => self::translate($failures === [] ? 'aFinaKoFi::global.health_ok' : $failures[0])
                . ' ' . self::translate('aFinaKoFi::global.webhook_url_help') . ' ' . $webhookUrl,
            'webhook_url' => $webhookUrl,
            'page_url' => $pageUrl,
            'checks' => $checks,
        ];

        return $status === null ? $report : ['status' => $status] + $report;
    }

    private static function translate(string $key): string
    {
        $app = Container::getInstance();

        return $app->bound('translator') ? (string) $app->make('translator')->get($key) : $key;
    }
}
