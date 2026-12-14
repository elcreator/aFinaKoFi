<?php

namespace Elcreator\aFinaKoFi;

use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Connectors\ConnectorRegistry;
use Elcreator\aFina\Console\Schedules;
use Elcreator\aFina\Events\EventPublisher;
use Elcreator\aFina\Facts\CanonicalFactRegistry;
use Elcreator\aFina\Webhooks\WebhookRegistry;
use Elcreator\aFinaKoFi\Connection\KofiConnector;
use Elcreator\aFinaKoFi\Console\DismissSilenceCommand;
use Elcreator\aFinaKoFi\Console\DrainEventsCommand;
use Elcreator\aFinaKoFi\Console\ImportExportCommand;
use Elcreator\aFinaKoFi\Console\LapseSubscriptionsCommand;
use Elcreator\aFinaKoFi\Console\RequeueEventsCommand;
use Elcreator\aFinaKoFi\Console\ScrubEventsCommand;
use Elcreator\aFinaKoFi\Console\WebhookUrlCommand;
use Elcreator\aFinaKoFi\Payments\PaymentFactHandler;
use Elcreator\aFinaKoFi\Privacy\KofiSubjectData;
use Elcreator\aFinaKoFi\Privacy\SubjectListener;
use Elcreator\aFinaKoFi\Subscriptions\SubscriberKeys;
use Elcreator\aFinaKoFi\Subscriptions\SubscriptionHealth;
use Elcreator\aFinaKoFi\Subscriptions\SubscriptionStateHandler;
use Elcreator\aFinaKoFi\Webhooks\ChainedEventHandler;
use Elcreator\aFinaKoFi\Webhooks\KofiEventHandler;
use Elcreator\aFinaKoFi\Webhooks\KofiEventStore;
use Elcreator\aFinaKoFi\Webhooks\KofiWebhookProcessor;
use Elcreator\aFinaKoFi\Webhooks\KofiWebhookVerifier;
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
            new KofiEventStore(),
            (bool) config('cms.settings.' . self::NAME . '.subscriptions.silence_warning', true) ? new SubscriptionHealth(
                (int) config('cms.settings.' . self::NAME . '.subscriptions.silent_days', SubscriptionHealth::DEFAULT_SILENT_DAYS),
                null,
                (int) config('cms.settings.' . self::NAME . '.subscriptions.grace_days', SubscriptionStateHandler::DEFAULT_GRACE_DAYS),
            ) : null,
        ));

        // Stored events stay subject to erasure even while the package is disabled.
        if ($this->app->bound('events')) {
            $this->app->make('events')->listen(SubjectListener::EVENT, new SubjectListener(fn (): KofiSubjectData => new KofiSubjectData($this->app->bound(ConnectionRepository::class) ? new SubscriberKeys($this->app->make(ConnectionRepository::class)) : null)));
        }

        if (!$this->enabled()) {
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

    public function boot(): void
    {
        $this->loadTranslationsFrom(dirname(__DIR__) . '/lang', self::NAME);
        $this->loadMigrationsFrom(dirname(__DIR__) . '/database/migrations');

        // Everything below is switched off with the package; the subject listener stays (see register()).
        if (!$this->enabled()) {
            return;
        }

        $this->commands([WebhookUrlCommand::class, DrainEventsCommand::class, ScrubEventsCommand::class, LapseSubscriptionsCommand::class, RequeueEventsCommand::class, DismissSilenceCommand::class, ImportExportCommand::class]);
        $this->registerSnippets();

        // Payment facts, once every provider has registered; a handler a site bound itself wins.
        if (!$this->app->bound(PaymentFactHandler::class) && $this->app->bound(CanonicalFactRegistry::class) && $this->app->bound(EventPublisher::class)) {
            $this->app->singleton(PaymentFactHandler::class, static fn ($app) => new PaymentFactHandler($app->make(CanonicalFactRegistry::class), $app->make(EventPublisher::class)));
        }

        if (!$this->app->bound(KofiEventHandler::class) && $this->app->bound(CanonicalFactRegistry::class) && $this->app->bound(EventPublisher::class)) {
            $this->app->singleton(KofiEventHandler::class, static fn ($app) => new ChainedEventHandler([
                $app->make(PaymentFactHandler::class),
                new SubscriptionStateHandler(
                    new SubscriberKeys($app->make(ConnectionRepository::class)),
                    $app->make(EventPublisher::class),
                    (int) config('cms.settings.' . self::NAME . '.subscriptions.grace_days', SubscriptionStateHandler::DEFAULT_GRACE_DAYS),
                ),
            ]));
        }

        Schedules::everyMinute($this->app, 'afinakofi:drain');
        Schedules::every($this->app, 'afinakofi:scrub-events', 60);
        Schedules::every($this->app, 'afinakofi:lapse-subscriptions', 60);
    }

    private function enabled(): bool
    {
        return (bool) $this->app->make('config')->get('cms.settings.' . self::NAME . '.enabled', true);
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
