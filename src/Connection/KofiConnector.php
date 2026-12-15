<?php

namespace Elcreator\aFinaKoFi\Connection;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionInterface;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Connectors\ConnectorInterface;
use Elcreator\aFina\Connectors\ConnectorManifest;
use Elcreator\aFinaKoFi\Reconciliation\Reconciler;
use Elcreator\aFinaKoFi\Subscriptions\SubscriptionHealth;
use Elcreator\aFinaKoFi\Webhooks\KofiEventStore;
use Elcreator\aFinaKoFi\aFinaKoFiServiceProvider;
use Illuminate\Container\Container;

/**
 * Ko-fi: notifications only. Ko-fi has no read API; the site receives webhooks,
 * so the manifest declares no operations.
 */
final class KofiConnector implements ConnectorInterface
{
    public const ID = 'kofi';
    /** The owner's short name for the connection. */
    public const ACCOUNT_PATTERN = '[A-Za-z0-9][A-Za-z0-9_.\-]{0,63}';
    /** A page name, or the page's address pasted whole (ConnectionSettings keeps the name). */
    private const PAGE_PATTERN = '(?:(?:[Hh][Tt][Tt][Pp][Ss]?://)?(?:[Ww]{3}\.)?[Kk][Oo]-[Ff][Ii]\.[Cc][Oo][Mm]/)?/*[A-Za-z0-9_.\-]{1,64}/*';

    /**
     * @param \Closure(): string    $siteUrl     public base URL of the site
     * @param \Closure(): bool|null $intakeReady whether a `kofi` webhook verifier is registered; null means not
     */
    public function __construct(
        private ConnectionRepository $connections,
        private \Closure $siteUrl,
        private ?\Closure $intakeReady = null,
        private ?KofiEventStore $events = null,
        private ?SubscriptionHealth $subscriptions = null,
    ) {
    }

    public static function manifest(): ConnectorManifest
    {
        $field = static fn (string $key, string $type, bool $required = false, array $more = []): array => $more + [
            'key' => $key, 'type' => $type, 'label' => 'aFinaKoFi::global.field_' . $key, 'required' => $required,
        ];

        return new ConnectorManifest(
            // aFina before 0.1.72 takes no account form.
            ...(property_exists(ConnectorManifest::class, 'accountPattern')
                ? ['accountPattern' => self::ACCOUNT_PATTERN, 'accountHelp' => 'aFinaKoFi::global.field_account_help'] : []),
            id: self::ID,
            labelKey: 'aFinaKoFi::global.connector_kofi',
            package: 'elcreator/afinakofi',
            version: aFinaKoFiServiceProvider::VERSION,
            type: 'notifications',
            domains: ['support', 'membership'],
            publicSettings: [$field('label', 'string'), $field('page', 'string', false, ['pattern' => self::PAGE_PATTERN, 'help' => 'aFinaKoFi::global.field_page_help'])],
            secretSettings: [$field('verification_token', 'string', true, ['pattern' => '\S{1,256}', 'help' => 'aFinaKoFi::global.field_verification_token_help'])],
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

        // Advice, not a failure: quarantined events need a look, pending ones wait for the drain.
        $notes = '';

        if ($this->events !== null) {
            $counts = $this->events->counts($connection->id());

            // Shown in the message too: the connections page shows only the message.
            foreach (['quarantined', 'retrying', 'pending'] as $state) {
                if ($counts[$state] > 0) {
                    $notes .= ' ' . self::translate('aFinaKoFi::global.health_events_' . $state, ['count' => $counts[$state]]);
                }
            }

            $checks['events'] = $counts['quarantined'] > 0 ? 'warning' : 'ok';
            $checks['events_pending'] = $counts['pending'];
            $checks['events_retrying'] = $counts['retrying'];
            $checks['events_quarantined'] = $counts['quarantined'];
        }

        if ($this->subscriptions?->silent($connection)) {
            $checks['silent'] = 'warning';
            $notes .= ' ' . self::translate('aFinaKoFi::global.health_silent_message', ['connection' => $connection->id()]);
        }

        // Advice only: differences found by the last export import wait for the operator.
        $last = \Illuminate\Support\Facades\Schema::hasTable(Reconciler::TABLE) ? Reconciler::last($connection) : null;

        if ($last !== null) {
            $found = (int) $last->mismatched + (int) $last->missing;
            $checks['reconciliation'] = $found > 0 ? 'warning' : 'ok';
            $found > 0 && $notes .= ' ' . self::translate('aFinaKoFi::global.health_reconciliation', ['mismatched' => $last->mismatched, 'missing' => $last->missing]);
        }

        $checks['webhook_url'] = $webhookUrl;
        $checks['page_url'] = $pageUrl;

        // The URL goes into every message: the connections page shows only the message, and the
        // address is needed to finish setup even while a check still fails.
        return [
            'ok' => $failures === [],
            'message' => self::translate($failures === [] ? 'aFinaKoFi::global.health_ok' : $failures[0]) . $notes
                . ' ' . self::translate('aFinaKoFi::global.webhook_url_help') . ' ' . $webhookUrl,
            'webhook_url' => $webhookUrl,
            'page_url' => $pageUrl,
            'checks' => $checks,
        ];
    }

    private static function translate(string $key, array $replace = []): string
    {
        $app = Container::getInstance();

        return $app->bound('translator') ? (string) $app->make('translator')->get($key, $replace) : $key;
    }
}
