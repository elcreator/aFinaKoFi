<?php

namespace Elcreator\aFinaKoFi;

use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Connectors\ConnectorRegistry;
use Elcreator\aFina\Webhooks\WebhookRegistry;
use Elcreator\aFinaKoFi\Connection\KofiConnector;
use Elcreator\aFinaKoFi\Console\WebhookUrlCommand;
use Elcreator\aFinaKoFi\Privacy\KofiSubjectData;
use Elcreator\aFinaKoFi\Privacy\SubjectListener;
use Elcreator\aFinaKoFi\Webhooks\KofiEventHandler;
use Elcreator\aFinaKoFi\Webhooks\KofiWebhookProcessor;
use Elcreator\aFinaKoFi\Webhooks\KofiWebhookVerifier;
use EvolutionCMS\ServiceProvider;

/** Registers the Ko-fi connector with the aFina kernel. The package depends on the kernel only. */
class aFinaKoFiServiceProvider extends ServiceProvider
{
    /** Translation namespace, and the config key under `cms.settings`. */
    public const NAME = 'aFinaKoFi';
    public const VERSION = '0.1.0';

    public function register(): void
    {
        $this->mergeConfigFrom(dirname(__DIR__) . '/config/aFinaKoFi.php', 'cms.settings.' . self::NAME);

        $this->app->singleton(KofiConnector::class, fn ($app) => new KofiConnector(
            $app->make(ConnectionRepository::class),
            static fn (): string => (string) evo()->getConfig('site_url', ''),
            fn (): bool => $this->app->bound(WebhookRegistry::class)
                && $this->app->make(WebhookRegistry::class)->verifier(KofiConnector::ID) !== null,
            fn (): bool => self::kernelStoresBodies($this->app->make('config')),
        ));

        // Stored events stay subject to erasure even while the package is disabled.
        if ($this->app->bound('events')) {
            $this->app->make('events')->listen(SubjectListener::EVENT, new SubjectListener(static fn (): KofiSubjectData => new KofiSubjectData()));
        }

        if (!$this->app->make('config')->get('cms.settings.' . self::NAME . '.enable', true)) {
            return;
        }

        // The manifest is trusted code, registered once whenever the kernel registry appears.
        $register = static function (ConnectorRegistry $registry): void {
            if (!$registry->has(KofiConnector::ID)) {
                $registry->register(KofiConnector::manifest());
            }
        };

        if ($this->app->resolved(ConnectorRegistry::class)) {
            $register($this->app->make(ConnectorRegistry::class));
        } else {
            $this->app->afterResolving(ConnectorRegistry::class, $register);
        }

        // The kernel answers after a durable receipt and hands the processing off.
        $webhooks = function (WebhookRegistry $registry): void {
            if ($registry->verifier(KofiConnector::ID) === null) {
                $registry->register(
                    KofiConnector::ID,
                    new KofiWebhookVerifier($this->app->make(ConnectionRepository::class)),
                    // Resolved per delivery, so a handler bound by a later package is picked up.
                    new KofiWebhookProcessor(fn (): ?KofiEventHandler => $this->app->bound(KofiEventHandler::class)
                        ? $this->app->make(KofiEventHandler::class) : null),
                );
            }
        };

        if ($this->app->resolved(WebhookRegistry::class)) {
            $webhooks($this->app->make(WebhookRegistry::class));
        } else {
            $this->app->afterResolving(WebhookRegistry::class, $webhooks);
        }
    }

    /** aFina keeps raw bodies when `webhooks.store_body` is on; the queued handoff requires it. */
    public static function kernelStoresBodies($config): bool
    {
        return (bool) $config->get('cms.settings.aFina.webhooks.store_body', false)
            || $config->get('cms.settings.aFina.webhooks.handoff') === 'queued';
    }

    public function boot(): void
    {
        $this->loadTranslationsFrom(dirname(__DIR__) . '/lang', self::NAME);
        $this->loadMigrationsFrom(dirname(__DIR__) . '/database/migrations');

        $this->commands([WebhookUrlCommand::class]);
    }
}
