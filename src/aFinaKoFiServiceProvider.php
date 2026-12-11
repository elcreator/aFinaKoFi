<?php

namespace Elcreator\aFinaKoFi;

use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Connectors\ConnectorRegistry;
use Elcreator\aFina\Webhooks\WebhookRegistry;
use Elcreator\aFinaKoFi\Connection\KofiConnector;
use Elcreator\aFinaKoFi\Console\WebhookUrlCommand;
use Elcreator\aFinaKoFi\Widget\ButtonRenderer;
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
        ));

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
    }

    public function boot(): void
    {
        $this->loadTranslationsFrom(dirname(__DIR__) . '/lang', self::NAME);

        $this->commands([WebhookUrlCommand::class]);
        $this->registerSnippets();
    }

    /**
     * `[[kofiButton]]` or `[[kofiButton? &slug=`name` &text=`Support me` &color=`#00B9FE`]]`.
     * Needs no aFina connection: it is a link until the visitor clicks it.
     */
    protected function registerSnippets(): void
    {
        evo()->addSnippet('kofiButton', static function ($params = []): string {
            $params = is_array($params) ? $params : [];
            $defaults = (array) config('cms.settings.' . self::NAME . '.button', []);

            foreach (['slug', 'text', 'color'] as $key) {
                if (!isset($params[$key]) || $params[$key] === '') {
                    $params[$key] = $defaults[$key] ?? '';
                }
            }

            return ButtonRenderer::render($params, (string) __(self::NAME . '::global.button_text'));
        }, '');
    }
}
