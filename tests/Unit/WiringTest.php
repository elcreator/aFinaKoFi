<?php

use Carbon\Carbon;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Events\EventPublisher;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Facts\CanonicalFactRegistry;
use Elcreator\aFina\Facts\DatabaseFactRegistry;
use Elcreator\aFina\Outbox\OutboxPublisher;
use Elcreator\aFina\Webhooks\ConnectorWebhookIntake;
use Elcreator\aFina\Webhooks\SynchronousWebhookHandoff;
use Elcreator\aFina\Webhooks\WebhookReceipts;
use Elcreator\aFina\Webhooks\WebhookRegistry;
use Elcreator\aFina\Webhooks\WebhookRequest;
use Elcreator\aFinaKoFi\aFinaKoFiServiceProvider;
use Elcreator\aFinaKoFi\Connection\KofiConnector;
use Elcreator\aFinaKoFi\Console\DismissSilenceCommand;
use Elcreator\aFinaKoFi\Console\DrainEventsCommand;
use Elcreator\aFinaKoFi\Console\RequeueEventsCommand;
use Elcreator\aFinaKoFi\Console\ScrubEventsCommand;
use Elcreator\aFinaKoFi\Payments\PaymentFactHandler;
use Elcreator\aFinaKoFi\Webhooks\KofiEvent;
use Elcreator\aFinaKoFi\Webhooks\KofiEventHandler;
use Elcreator\aFinaKoFi\Webhooks\KofiEventStore;
use Illuminate\Console\Command;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

function kofiRun(Command $command, array $input = []): string
{
    // The test container is no Application, so the command is driven like Command::run() would.
    $app = Illuminate\Container\Container::getInstance();
    $command->setLaravel($app);
    $in = new ArrayInput($input, $command->getDefinition());
    $output = new BufferedOutput();
    $command->setInput($in);
    $command->setOutput(new Illuminate\Console\OutputStyle($in, $output));
    $app->call([$command, 'handle']);

    return $output->fetch();
}

function kofiKeep(Elcreator\aFina\Connections\Connection $connection, string $messageId, string $tx): void
{
    (new KofiEventStore())->keep($connection, KofiEvent::fromPayload(kofiFixture('shop-order', ['message_id' => $messageId, 'kofi_transaction_id' => $tx])), 'live');
}

beforeEach(function () {
    $this->app = kofiBoot();
    $this->repo = kofiRepository();
    $this->app->instance(ConnectionRepository::class, $this->repo);
    $this->app->singleton(CanonicalFactRegistry::class, DatabaseFactRegistry::class);
    $this->app->singleton(EventPublisher::class, fn () => new OutboxPublisher(new SubscriptionRegistry(), 'eu'));
    $this->connection = kofiConnection($this->repo);
});

it('installs the payment fact handler at boot, and a site handler bound first wins', function () {
    $provider = new aFinaKoFiServiceProvider($this->app);
    $provider->register();
    $provider->boot();

    expect($this->app->make(KofiEventHandler::class))->toBeInstanceOf(Elcreator\aFinaKoFi\Webhooks\ChainedEventHandler::class);

    $own = new class implements KofiEventHandler {
        public function handle(Elcreator\aFina\Connections\Connection $connection, KofiEvent $event, string $environment): void
        {
        }
    };
    $app = kofiBoot();
    $app->instance(KofiEventHandler::class, $own);
    $app->singleton(CanonicalFactRegistry::class, DatabaseFactRegistry::class);
    $app->singleton(EventPublisher::class, fn () => new OutboxPublisher(new SubscriptionRegistry(), 'eu'));
    $provider = new aFinaKoFiServiceProvider($app);
    $provider->register();
    $provider->boot();

    expect($app->make(KofiEventHandler::class))->toBe($own);
});

it('installs no handler without the kernel fact registry and publisher', function () {
    $app = kofiBoot();
    $provider = new aFinaKoFiServiceProvider($app);
    $provider->register();
    $provider->boot();

    expect($app->bound(KofiEventHandler::class))->toBeFalse();
});

it('installs no handler while the package is disabled', function () {
    $this->app->make('config')->set('cms.settings.aFinaKoFi.enabled', false);
    $provider = new aFinaKoFiServiceProvider($this->app);
    $provider->register();
    $provider->boot();

    expect($this->app->bound(KofiEventHandler::class))->toBeFalse();
});

it('turns an accepted delivery into a fact through the registered intake', function () {
    $provider = new aFinaKoFiServiceProvider($this->app);
    $provider->register();
    $provider->boot();
    $registry = $this->app->make(WebhookRegistry::class);
    $receipts = new WebhookReceipts();
    $intake = new ConnectorWebhookIntake($this->repo, $registry, $receipts, new SynchronousWebhookHandoff($registry, $receipts));
    $payload = kofiFixture('single-tip', ['kofi_transaction_id' => 'e2e-1']);

    $status = $intake->handle($this->connection->publicId(), new WebhookRequest(http_build_query(['data' => json_encode($payload)]), ['content-type' => 'application/x-www-form-urlencoded']))->status;

    expect($status)->toBe(200)
        ->and(DB::table('afina_facts')->value('receipt_id'))->toBe('donation:e2e-1:captured')
        ->and(DB::table('afina_kofi_events')->value('status'))->toBe('processed');
});

it('drains the backlog from the command and schedules it with the scrub', function () {
    kofiKeep($this->connection, 'd-1', 'tx-d1');
    kofiKeep($this->connection, 'd-2', 'tx-d2');
    // The scheduler's overlap guard needs a cache store.
    $this->app->instance(Illuminate\Contracts\Cache\Factory::class, new class implements Illuminate\Contracts\Cache\Factory {
        public function store($name = null)
        {
            return new Illuminate\Cache\Repository(new Illuminate\Cache\ArrayStore());
        }
    });
    $provider = new aFinaKoFiServiceProvider($this->app);
    $provider->register();
    $provider->boot();

    expect(kofiRun(new DrainEventsCommand()))->toContain('processed 2 events')
        ->and(DB::table('afina_facts')->count())->toBe(2)
        ->and(array_map(fn ($e) => $e->description, $this->app->make(Schedule::class)->events()))
        ->toContain('afinakofi:drain', 'afinakofi:scrub-events');
});

it('takes a resend under a new message id as the same fact on the delivery path', function () {
    $provider = new aFinaKoFiServiceProvider($this->app);
    $provider->register();
    $provider->boot();
    $registry = $this->app->make(WebhookRegistry::class);
    $receipts = new WebhookReceipts();
    $intake = new ConnectorWebhookIntake($this->repo, $registry, $receipts, new SynchronousWebhookHandoff($registry, $receipts));
    $send = fn (array $override) => $intake->handle($this->connection->publicId(), new WebhookRequest(
        http_build_query(['data' => json_encode(kofiFixture('single-tip', ['kofi_transaction_id' => 'e2e-2'] + $override))]),
        ['content-type' => 'application/x-www-form-urlencoded'],
    ))->status;

    expect($send(['message_id' => 'r-1']))->toBe(200)
        ->and($send(['message_id' => 'r-2']))->toBe(200)
        // Same transaction under another type and the same amount: the alias finds the fact.
        ->and($send(['message_id' => 'r-3', 'type' => 'Commission']))->toBe(200)
        ->and(DB::table('afina_facts')->count())->toBe(1)
        ->and(DB::table('afina_events')->count())->toBe(1)
        ->and(DB::table('afina_event_aliases')->where('alias_type', PaymentFactHandler::ALIAS)->value('alias_value'))->toBe('e2e-2')
        ->and(DB::table('afina_kofi_events')->pluck('status')->unique()->values()->all())->toBe(['processed']);
});

it('drains nothing without a handler', function () {
    kofiKeep($this->connection, 'd-1', 'tx-d1');

    expect(kofiRun(new DrainEventsCommand()))->toContain('no event handler')
        ->and(DB::table('afina_kofi_events')->value('status'))->toBe('pending');
});

it('scrubs supporter details from processed events after the retention period only', function () {
    kofiKeep($this->connection, 'old', 'tx-old');
    kofiKeep($this->connection, 'new', 'tx-new');
    kofiKeep($this->connection, 'stuck', 'tx-stuck');
    kofiKeep($this->connection, 'bad', 'tx-bad');
    DB::table('afina_kofi_events')->whereIn('message_id', ['old', 'new'])->update(['status' => 'processed']);
    DB::table('afina_kofi_events')->where('message_id', 'bad')->update(['status' => 'quarantined']);
    DB::table('afina_kofi_events')->where('message_id', '!=', 'new')->update(['received_at' => Carbon::now()->subDays(31)]);
    $this->app->make('config')->set('cms.settings.aFinaKoFi.events.scrub_processed_after_days', 30);

    expect(kofiRun(new ScrubEventsCommand()))->toContain('scrubbed 1 events');

    $payload = fn (string $id) => DB::table('afina_kofi_events')->where('message_id', $id)->value('payload');
    $old = json_decode($payload('old'), true);

    expect($payload('old'))->not->toContain('jo.example@example.com')->not->toContain('Jo Example')->not->toContain('Mail Room')->not->toContain('Jo#4105')
        ->and($old['amount'])->toBe('27.95')
        ->and($old['shop_items'][0]['direct_link_code'])->toBe('1a2b3c4d5e')
        ->and(DB::table('afina_kofi_events')->where('message_id', 'old')->value('scrubbed_at'))->not->toBeNull()
        ->and($payload('new'))->toContain('jo.example@example.com')
        ->and($payload('stuck'))->toContain('jo.example@example.com')
        ->and($payload('bad'))->toContain('jo.example@example.com');
});

it('keeps the subscriber link of an older counted transaction when the scheduled scrub runs', function () {
    kofiKeep($this->connection, 'link', 'tx-link');
    $key = (new Elcreator\aFinaKoFi\Subscriptions\SubscriberKeys($this->repo))->forEmail($this->connection, 'jo.example@example.com');
    DB::table('kofi_applied_transactions')->insert(['connection_id' => $this->connection->id(), 'environment' => 'live', 'transaction_id' => 'tx-link']);
    DB::table('kofi_subscriptions')->insert([
        'connection_id' => $this->connection->id(), 'environment' => 'live', 'subscriber_key' => $key, 'subscription_id' => 'sub-link',
        'first_payment_at' => 1, 'last_payment_at' => 1, 'period_end' => 2, 'status' => 'active',
    ]);
    DB::table('afina_kofi_events')->update(['status' => 'processed', 'received_at' => Carbon::now()->subDays(31)]);

    expect(kofiRun(new ScrubEventsCommand()))->toContain('scrubbed 1 events')
        ->and(DB::table('kofi_applied_transactions')->value('subscriber_key'))->toBe($key);
});

it('passes the configured grace days to the silence warning', function (int $grace, bool $warns) {
    $this->app->instance('translator', new Illuminate\Translation\Translator(new Illuminate\Translation\FileLoader(new Illuminate\Filesystem\Filesystem(), kofiPath('lang')), 'en'));
    $this->app->make('config')->set('cms.settings.aFinaKoFi.subscriptions.grace_days', $grace);
    (new aFinaKoFiServiceProvider($this->app))->register();
    $day = 86400;
    $key = ['connection_id' => $this->connection->id(), 'environment' => 'live'];
    DB::table('kofi_activity')->insert($key + ['last_event_at' => time() - 40 * $day]);
    // Its period ended a day before the last event: active then only through the grace.
    DB::table('kofi_subscriptions')->insert($key + [
        'subscriber_key' => str_repeat('a', 64), 'subscription_id' => 'sub-1', 'tier_name' => null, 'status' => 'lapsed',
        'first_payment_at' => time() - 72 * $day, 'last_payment_at' => time() - 72 * $day, 'period_end' => time() - 41 * $day, 'revision' => 2,
    ]);

    expect(isset($this->app->make(KofiConnector::class)->health($this->connection)['checks']['silent']))->toBe($warns);
})->with(['no grace' => [0, false], 'default grace' => [3, true]]);

it('turns the silence warning off everywhere with subscriptions.silence_warning and names the dismiss command', function (bool $on) {
    $this->app->instance('translator', new Illuminate\Translation\Translator(new Illuminate\Translation\FileLoader(new Illuminate\Filesystem\Filesystem(), kofiPath('lang')), 'en'));
    $this->app->make('config')->set('cms.settings.aFinaKoFi.subscriptions.silence_warning', $on);
    (new aFinaKoFiServiceProvider($this->app))->register();
    (new aFinaKoFiServiceProvider($this->app))->boot();
    $key = ['connection_id' => $this->connection->id(), 'environment' => 'live'];
    DB::table('kofi_activity')->insert($key + ['last_event_at' => time() - 40 * 86400]);
    DB::table('kofi_subscriptions')->insert($key + [
        'subscriber_key' => str_repeat('a', 64), 'subscription_id' => 'sub-1', 'tier_name' => null, 'status' => 'active',
        'first_payment_at' => time() - 41 * 86400, 'last_payment_at' => time() - 41 * 86400, 'period_end' => time() - 10 * 86400, 'revision' => 1,
    ]);
    $report = $this->app->make(KofiConnector::class)->health($this->connection);
    $command = 'php artisan afinakofi:dismiss-silence ' . $this->connection->id() . '`';

    expect(isset($report['checks']['silent']))->toBe($on)
        ->and(str_contains(json_encode($report, JSON_UNESCAPED_SLASHES), $command))->toBe($on);
})->with(['on' => [true], 'off' => [false]]);

it('dismisses the silence warning from the console and refuses an unknown connection', function () {
    $this->app->instance('translator', new Illuminate\Translation\Translator(new Illuminate\Translation\FileLoader(new Illuminate\Filesystem\Filesystem(), kofiPath('lang')), 'en'));
    (new aFinaKoFiServiceProvider($this->app))->boot();
    $key = ['connection_id' => $this->connection->id(), 'environment' => 'live'];
    DB::table('kofi_activity')->insert($key + ['last_event_at' => time() - 40 * 86400]);
    DB::table('kofi_subscriptions')->insert($key + [
        'subscriber_key' => str_repeat('a', 64), 'subscription_id' => 'sub-1', 'tier_name' => null, 'status' => 'active',
        'first_payment_at' => time() - 41 * 86400, 'last_payment_at' => time() - 41 * 86400, 'period_end' => time() - 10 * 86400, 'revision' => 1,
    ]);
    $health = new Elcreator\aFinaKoFi\Subscriptions\SubscriptionHealth();

    expect($health->silent($this->connection))->toBeTrue()
        ->and(kofiRun(new DismissSilenceCommand(), ['connection' => $this->connection->id()]))->toContain('hidden until the next Ko-fi event')
        ->and($health->silent($this->connection))->toBeFalse()
        ->and(kofiRun(new DismissSilenceCommand(), ['connection' => 'missing']))->not->toContain('hidden');
});

it('shows pending and quarantined events in health as advice', function () {
    kofiKeep($this->connection, 'h-1', 'tx-h1');
    kofiKeep($this->connection, 'h-2', 'tx-h2');
    DB::table('afina_kofi_events')->where('message_id', 'h-2')->update(['status' => 'quarantined']);
    $this->app->instance('translator', new Illuminate\Translation\Translator(new Illuminate\Translation\FileLoader(new Illuminate\Filesystem\Filesystem(), kofiPath('lang')), 'en'));
    (new aFinaKoFiServiceProvider($this->app))->boot();
    $connector = new KofiConnector($this->repo, static fn () => 'https://shop.example', static fn () => true, new KofiEventStore());

    $report = $connector->health($this->connection);

    expect($report['ok'])->toBeTrue()
        ->and($report['checks']['events'])->toBe('warning')
        ->and($report['checks']['events_pending'])->toBe(1)
        ->and($report['checks']['events_quarantined'])->toBe(1)
        ->and($report['message'])->toContain('1 Ko-fi event(s) could not be processed')
        ->and($report['message'])->toContain('1 Ko-fi event(s) are waiting');
});

it('registers nothing but the subject listener while disabled, and everything while enabled', function () {
    $run = function (bool $enabled): array {
        $app = kofiBoot();
        $app->instance('events', new Illuminate\Events\Dispatcher($app));
        $app->make('config')->set('cms.settings.aFinaKoFi.enabled', $enabled);
        KofiTestCore::$snippets = [];
        $provider = new aFinaKoFiServiceProvider($app);
        $provider->register();
        $provider->boot();

        return [
            'listeners' => $app->make('events')->hasListeners(\Elcreator\aFinaKoFi\Privacy\SubjectListener::EVENT),
            'snippets' => array_keys(KofiTestCore::$snippets),
        ];
    };

    $off = $run(false);
    $on = $run(true);

    expect($off['listeners'])->toBeTrue()
        ->and($off['snippets'])->toBe([])
        ->and($on['snippets'])->toBe(['kofiButton']);
});

it('requeue command refuses to run without a filter and requeues with one', function () {
    kofiKeep($this->connection, 'rq-1', 'tx-rq1');
    DB::table('afina_kofi_events')->where('message_id', 'rq-1')->update(['status' => 'quarantined']);

    expect(kofiRun(new RequeueEventsCommand()))->toContain('give --id')
        ->and(DB::table('afina_kofi_events')->where('message_id', 'rq-1')->value('status'))->toBe('quarantined')
        ->and(kofiRun(new RequeueEventsCommand(), ['--all-quarantined' => true, '--dry-run' => true]))->toContain('would requeue 1 events')
        ->and(kofiRun(new RequeueEventsCommand(), ['--all-quarantined' => true]))->toContain('requeued 1 events')
        ->and(DB::table('afina_kofi_events')->where('message_id', 'rq-1')->value('status'))->toBe('pending');
});
