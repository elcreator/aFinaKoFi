<?php

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Privacy\SharedSubject;
use Elcreator\aFinaKoFi\aFinaKoFiServiceProvider;
use Elcreator\aFinaKoFi\Webhooks\KofiEvent;
use Elcreator\aFinaKoFi\Webhooks\KofiEventHandler;
use Elcreator\aFinaKoFi\Webhooks\KofiEventStore;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\DB;

const KOFI_SUBJECT_EMAIL = 'jo.example@example.com';

beforeEach(function () {
    $this->app = kofiBoot();
    $this->app->instance('events', new Dispatcher($this->app));
    $this->app['config']->set(SharedSubject::SETTING, true);
    $this->app['config']->set('cms.settings.aFinaKoFi.enabled', false);
    (new aFinaKoFiServiceProvider($this->app))->register();

    $this->repo = kofiRepository();
    $this->connection = kofiConnection($this->repo);
    $this->store = new KofiEventStore();
    $event = fn (string $fixture, array $override) => KofiEvent::fromPayload(kofiFixture($fixture, $override + ['kofi_transaction_id' => 'tx-' . $override['message_id']]));

    $this->store->keep($this->connection, $event('shop-order', ['message_id' => 's-1']), 'live');
    $this->store->keep($this->connection, $event('single-tip', ['message_id' => 's-2', 'email' => 'other@example.com']), 'live');
    $this->store->quarantine($this->connection, $event('membership-tier', ['message_id' => 's-3', 'type' => 'Gift Card', 'email' => ' JO.Example@Example.com ']), 'live');
    $this->ask = fn (string $action, bool $dryRun, array $extra = [], array $ids = []) => (new SharedSubject())
        ->ask($action, SharedSubject::subject(KOFI_SUBJECT_EMAIL, null, $ids), $dryRun, $extra);
});

it('finds and exports the subject\'s stored events, quarantined ones included', function () {
    expect(($this->ask)('find', true))->toBe([['package' => 'aFinaKoFi', 'locations' => ['afina_kofi_events', 'kofi_subscriptions', 'kofi_applied_transactions'], 'found' => 2]]);

    $exported = ($this->ask)('export', false)[0]['exported'];

    expect(array_column($exported, 'status'))->toBe(['pending', 'quarantined'])
        ->and($exported[0]['payload']['shipping']['city'])->toBe('Bigville')
        ->and(json_encode($exported))->not->toContain(KOFI_TEST_TOKEN)->not->toContain('other@example.com');
});

it('matches the subject by a Ko-fi transaction id among the external ids', function () {
    $answer = (new SharedSubject())->ask('find', SharedSubject::subject(null, null, ['tx-s-2']), true);

    expect($answer[0]['found'])->toBe(1);
});

it('erases only with force, scrubs personal fields in place and keeps the payment event processable', function () {
    expect(($this->ask)('erase', true)[0])->not->toHaveKey('erased')
        ->and(DB::table('afina_kofi_events')->whereNotNull('erased_at')->count())->toBe(0);

    $answer = ($this->ask)('erase', false, ['actor' => 'admin', 'reason' => 'request', 'erasure_id' => '42']);

    expect($answer[0]['erased'])->toBe(2);

    $rows = DB::table('afina_kofi_events')->orderBy('id')->get()->keyBy('message_id');
    $scrubbed = json_decode($rows['s-1']->payload, true);

    expect($rows['s-1']->erasure_id)->toBe('42')
        ->and($rows['s-3']->erased_at)->not->toBeNull()
        ->and($rows['s-2']->erased_at)->toBeNull()
        ->and($rows['s-1']->payload . $rows['s-3']->payload)->not->toContain('xample.com')->not->toContain('Jo Example')
            ->not->toContain('Bigville')->not->toContain('Jo#4105')
        ->and($scrubbed['amount'])->toBe('27.95')
        ->and($scrubbed['shop_items'])->toHaveCount(2)
        ->and(($this->ask)('find', true))->toBe([]);

    // A redelivery cannot restore the data, and the pending event still reaches a handler.
    $this->store->keep($this->connection, KofiEvent::fromPayload(kofiFixture('shop-order', ['message_id' => 's-1', 'kofi_transaction_id' => 'tx-s-1'])), 'live');
    $handler = new class implements KofiEventHandler {
        public array $seen = [];

        public function handle(Connection $connection, KofiEvent $event, string $environment): void
        {
            $this->seen[$event->messageId] = $event->data['email'] ?? null;
        }
    };

    expect($this->store->drain($handler, $this->repo))->toBe(2)
        ->and($handler->seen)->toBe(['s-1' => null, 's-2' => 'other@example.com']);
});

it('scrubs unknown fields inside retained shop items', function () {
    $event = KofiEvent::fromPayload(kofiFixture('shop-order', [
        'message_id' => 's-9', 'kofi_transaction_id' => 'tx-s-9',
        'shop_items' => [['direct_link_code' => 'abc', 'quantity' => 2, 'buyer_note' => 'Secret Person', 'extra' => ['name' => 'Nested Name']]],
    ]));
    $this->store->keep($this->connection, $event, 'live');

    ($this->ask)('erase', false, ['actor' => 'admin', 'reason' => 'request']);

    $payload = DB::table('afina_kofi_events')->where('message_id', 's-9')->value('payload');

    expect($payload)->not->toContain('Secret Person')->not->toContain('Nested Name')
        ->and(json_decode($payload, true)['shop_items'])->toBe([['direct_link_code' => 'abc', 'quantity' => 2]]);
});

it('refuses an erase without actor and reason, and shares export and erase only when the owner allows it', function () {
    expect(($this->ask)('erase', false)[0])->toMatchArray(['error' => 'listener_failed', 'exception' => InvalidArgumentException::class]);

    $this->app['config']->set(SharedSubject::SETTING, false);

    expect(($this->ask)('find', true)[0]['found'])->toBe(2)
        ->and(($this->ask)('export', false))->toBe([])
        ->and(DB::table('afina_kofi_events')->whereNotNull('erased_at')->count())->toBe(0);
});
