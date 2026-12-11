<?php

namespace Elcreator\aFinaKoFi;

use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Connectors\ConnectorRegistry;
use Elcreator\aFinaKoFi\Connection\KofiConnector;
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
        ));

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
    }

    public function boot(): void
    {
        $this->loadTranslationsFrom(dirname(__DIR__) . '/lang', self::NAME);
    }
}
