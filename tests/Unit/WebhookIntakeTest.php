<?php

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Privacy\SubjectData;
use Elcreator\aFina\Privacy\SubjectSelector;
use Elcreator\aFina\Webhooks\ConnectorWebhookIntake;
use Elcreator\aFina\Webhooks\SynchronousWebhookHandoff;
use Elcreator\aFina\Webhooks\WebhookReceipts;
use Elcreator\aFina\Webhooks\WebhookRegistry;
use Elcreator\aFina\Webhooks\WebhookRejectedException;
use Elcreator\aFina\Webhooks\WebhookRequest;
use Elcreator\aFinaKoFi\aFinaKoFiServiceProvider;
use Elcreator\aFinaKoFi\Webhooks\KofiEvent;
use Elcreator\aFinaKoFi\Webhooks\KofiEventHandler;
use Elcreator\aFinaKoFi\Webhooks\KofiEventStore;
use Elcreator\aFinaKoFi\Webhooks\KofiWebhookProcessor;
use Elcreator\aFinaKoFi\Webhooks\KofiWebhookVerifier;
use Illuminate\Support\Facades\DB;

const KOFI_LIVE_TX = '5c2a7f10-9d3e-4b8a-a1f2-3e4d5c6b7a81';

/** A live payment: the example with a real-looking transaction id. */
function kofiLive(string $name = 'single-tip', array $override = []): array
{
    return kofiFixture($name, array_replace(['kofi_transaction_id' => KOFI_LIVE_TX, 'url' => 'https://ko-fi.com/Home/CoffeeShop?txid=' . KOFI_LIVE_TX], $override));
}

/** Form-urlencoded like Ko-fi: the payload is the JSON string in `data`. */
function kofiRequest(array|string $payload): WebhookRequest
{
    return new WebhookRequest(http_build_query(['data' => is_string($payload) ? $payload : json_encode($payload)]), ['content-type' => 'application/x-www-form-urlencoded']);
}

beforeEach(function () {
    $this->app = kofiBoot();
    $this->repo = kofiRepository();
    $this->handled = [];
    $handled = &$this->handled;
    $handler = new class ($handled) implements KofiEventHandler {
        public function __construct(private array &$handled)
        {
        }

        public function handle(Connection $connection, KofiEvent $event, string $environment): void
        {
            $this->handled[] = [$event->family, $event->dedupKey, $environment];
        }
    };
    $this->registry = new WebhookRegistry();
    $this->registry->register('kofi', new KofiWebhookVerifier($this->repo), new KofiWebhookProcessor($handler));
    $receipts = new WebhookReceipts();
    $this->intake = new ConnectorWebhookIntake($this->repo, $this->registry, $receipts, new SynchronousWebhookHandoff($this->registry, $receipts));
    $this->connection = kofiConnection($this->repo);
    $this->send = fn (WebhookRequest $r, ?Connection $c = null) => $this->intake->handle(($c ?? $this->connection)->publicId(), $r);
    $this->receipts = fn () => DB::table('afina_webhook_receipts')->orderBy('received_at')->get();
});

it('accepts a delivery with the right token after a durable receipt', function () {
    $response = ($this->send)(kofiRequest(kofiLive()));
    $receipt = ($this->receipts)()->first();

    expect($response->status)->toBe(200)
        ->and($response->body)->toBe(['status' => 'accepted'])
        ->and($receipt->state)->toBe('processed')
        ->and($receipt->environment)->toBe('live')
        ->and($receipt->event_type)->toBe('Donation')
        ->and($this->handled)->toBe([['donation', 'msg:aaaaaaaa-0000-4000-8000-000000000001', 'live']]);
});

it('refuses a wrong, missing, empty or non-string token and a connection without a token, with no receipt', function () {
    $requests = [
        kofiRequest(kofiLive(override: ['verification_token' => 'another-token'])),
        kofiRequest(array_diff_key(kofiLive(), ['verification_token' => 1])),
        kofiRequest(kofiLive(override: ['verification_token' => ''])),
        kofiRequest(kofiLive(override: ['verification_token' => ['x']])),
    ];

    foreach ($requests as $request) {
        $response = ($this->send)($request);

        expect($response->status)->toBe(401)
            ->and($response->body)->toBe(['error' => 'invalid_signature']);
    }

    $bare = kofiConnection($this->repo, 'live', false, 'active', 'bare-page');

    expect(($this->send)(kofiRequest(kofiLive(override: ['verification_token' => ''])), $bare)->status)->toBe(401)
        ->and(($this->receipts)()->count())->toBe(0)
        ->and($this->handled)->toBe([]);
});

it('refuses a body without a readable data field, since the token cannot be checked', function () {
    $requests = [
        new WebhookRequest('', []),
        new WebhookRequest(http_build_query(['payload' => json_encode(kofiLive())]), []),
        new WebhookRequest(json_encode(kofiLive()), ['content-type' => 'application/json']),
        kofiRequest('{not json'),
        kofiRequest('[1,2]'),
        new WebhookRequest(http_build_query(['data' => ['verification_token' => KOFI_TEST_TOKEN]]), []),
    ];

    foreach ($requests as $request) {
        expect(($this->send)($request)->status)->toBe(401);
    }

    expect(($this->receipts)()->count())->toBe(0);
});

it('binds a dashboard test send to the test environment, never live', function () {
    $test = kofiRequest(kofiFixture());

    expect(($this->send)($test)->status)->toBe(401)
        ->and(($this->receipts)()->count())->toBe(0);

    $sandbox = kofiConnection($this->repo, 'test');

    expect(($this->send)($test, $sandbox)->status)->toBe(200)
        ->and(($this->send)(kofiRequest(kofiLive()), $sandbox)->status)->toBe(401)
        ->and(($this->receipts)()->pluck('environment')->all())->toBe(['test'])
        ->and($this->handled)->toBe([['donation', 'msg:aaaaaaaa-0000-4000-8000-000000000001', 'test']]);
});

it('accepts every test button separately although they share one transaction id', function () {
    $sandbox = kofiConnection($this->repo, 'test');

    foreach (['single-tip', 'first-monthly', 'membership-tier', 'shop-order'] as $name) {
        expect(($this->send)(kofiRequest(kofiFixture($name)), $sandbox)->body)->toBe(['status' => 'accepted']);
    }

    expect(array_column($this->handled, 0))->toBe(['donation', 'subscription', 'subscription', 'shop_order'])
        ->and(($this->receipts)()->count())->toBe(4);
});

it('maps Tip and Donation to donation and accepts Commission', function () {
    foreach (['Tip' => 'a', 'Donation' => 'b', 'Commission' => 'c'] as $type => $suffix) {
        $tx = '5c2a7f10-9d3e-4b8a-a1f2-3e4d5c6b7a8' . $suffix;

        expect(($this->send)(kofiRequest(kofiLive(override: ['type' => $type, 'kofi_transaction_id' => $tx, 'message_id' => 'm-' . $suffix])))->status)->toBe(200);
    }

    expect(array_column($this->handled, 0))->toBe(['donation', 'donation', 'commission']);
});

it('takes a repeat of the same message once, keyed on message_id rather than the transaction', function () {
    $first = ($this->send)(kofiRequest(kofiLive()));
    $repeat = ($this->send)(kofiRequest(kofiLive()));
    $retried = ($this->send)(kofiRequest(kofiLive(override: ['kofi_transaction_id' => '5c2a7f10-9d3e-4b8a-a1f2-3e4d5c6b7a99'])));
    $newMessage = ($this->send)(kofiRequest(kofiLive(override: ['message_id' => 'aaaaaaaa-0000-4000-8000-000000000099', 'timestamp' => '2026-12-11T02:07:00Z'])));

    expect($first->body)->toBe(['status' => 'accepted'])
        ->and($repeat->status)->toBe(200)
        ->and($repeat->body)->toBe(['status' => 'duplicate'])
        ->and($retried->body)->toBe(['status' => 'duplicate'])
        ->and($newMessage->body)->toBe(['status' => 'accepted'])
        ->and(($this->receipts)()->count())->toBe(2)
        ->and(array_column($this->handled, 1))->toBe(['msg:aaaaaaaa-0000-4000-8000-000000000001', 'msg:aaaaaaaa-0000-4000-8000-000000000099']);
});

it('takes a repeated test send once', function () {
    $sandbox = kofiConnection($this->repo, 'test');

    ($this->send)(kofiRequest(kofiFixture()), $sandbox);

    expect(($this->send)(kofiRequest(kofiFixture()), $sandbox)->body)->toBe(['status' => 'duplicate'])
        ->and($this->handled)->toHaveCount(1);
});

it('answers 200 and quarantines an authentic but unknown or incomplete event', function () {
    $cases = [
        'unknown_type' => kofiLive(override: ['type' => 'Gift Card', 'message_id' => 'q-1']),
        'missing_transaction_id' => kofiLive(override: ['kofi_transaction_id' => null, 'message_id' => 'q-2']),
        'missing_message_id' => kofiLive(override: ['message_id' => null]),
    ];
    expect(($this->send)(kofiRequest($cases['unknown_type']))->status)->toBe(200)
        ->and(($this->send)(kofiRequest($cases['missing_transaction_id']))->status)->toBe(200)
        ->and(($this->send)(kofiRequest($cases['missing_message_id']))->status)->toBe(200);

    $rows = ($this->receipts)();

    expect($rows->pluck('state')->unique()->all())->toBe(['quarantined'])
        ->and($rows->pluck('reason')->all())->toBe(array_keys($cases))
        ->and($rows->first()->event_type)->toBe('Gift Card')
        ->and($this->handled)->toBe([]);
});

it('tolerates extra and missing fields and never passes the token on', function () {
    $event = KofiEvent::fromPayload(['verification_token' => KOFI_TEST_TOKEN, 'type' => 'Tip', 'kofi_transaction_id' => KOFI_LIVE_TX, 'message_id' => 'm-1', 'surprise' => 1]);
    $noMessage = KofiEvent::fromPayload(['type' => 'Tip', 'kofi_transaction_id' => KOFI_LIVE_TX]);

    expect($event->problem)->toBeNull()
        ->and($event->family)->toBe('donation')
        ->and($event->dedupKey)->toBe('msg:m-1')
        ->and($event->transactionId)->toBe(KOFI_LIVE_TX)
        ->and($noMessage->dedupKey)->toBeNull()
        ->and($noMessage->problem)->toBe('missing_message_id')
        ->and($event->test)->toBeFalse()
        ->and($event->data)->not->toHaveKey('verification_token')
        ->and($event->data['surprise'])->toBe(1);
});

it('rejects ids that are not short printable strings', function () {
    $event = KofiEvent::fromPayload(['type' => 'Tip', 'kofi_transaction_id' => str_repeat('a', 300), 'message_id' => "a\nb"]);

    expect($event->transactionId)->toBeNull()
        ->and($event->messageId)->toBeNull()
        ->and($event->dedupKey)->toBeNull()
        ->and($event->problem)->toBe('missing_transaction_id');

    $trailing = KofiEvent::fromPayload(['type' => "Tip\n", 'kofi_transaction_id' => KofiEvent::TEST_TRANSACTION_ID . "\n", 'message_id' => 'm-1']);

    expect($trailing->transactionId)->toBeNull()
        ->and($trailing->test)->toBeFalse()
        ->and($trailing->type)->toBe('')
        ->and($trailing->problem)->toBe('unknown_type');
});

it('never keeps or reveals the token', function () {
    ($this->send)(kofiRequest(kofiLive()));
    ($this->send)(kofiRequest(kofiLive(override: ['type' => 'Gift Card', 'kofi_transaction_id' => 'other-tx', 'message_id' => 'other-msg'])));

    $verifier = new KofiWebhookVerifier($this->repo);

    try {
        $verifier->verify(kofiRequest(kofiLive(override: ['verification_token' => 'guess'])), $this->connection);
        $message = '';
    } catch (WebhookRejectedException $e) {
        $message = $e->getMessage();
    }

    expect(json_encode(($this->receipts)()->all()))->not->toContain(KOFI_TEST_TOKEN)
        ->and($message)->not->toBe('')
        ->and($message)->not->toContain('guess')
        ->and($message)->not->toContain(KOFI_TEST_TOKEN);
});

it('hands the kernel a token-free body to store, which the processor still reads', function () {
    $request = kofiRequest(kofiLive());
    $verified = (new KofiWebhookVerifier($this->repo))->verify($request, $this->connection);

    expect($verified->storedBody)->not->toBeNull()
        ->and($verified->storedBody)->not->toContain(KOFI_TEST_TOKEN)
        ->and(KofiEvent::decodeStored((string) $verified->storedBody))->toBe(KofiEvent::parse($request->rawBody)->data);

    $receipt = (new WebhookReceipts())->record($this->connection->id(), 'kofi', $verified, $request->rawBody, true);
    $row = DB::table('afina_webhook_receipts')->where('id', $receipt['id'])->first();

    expect($row->body)->toBe($verified->storedBody)
        ->and($row->body_hash)->toBe('sha256:' . hash('sha256', $request->rawBody));

    (new KofiWebhookProcessor())->process($this->connection, $verified, (string) $row->body);

    expect(DB::table('afina_kofi_events')->value('kofi_transaction_id'))->toBe(KOFI_LIVE_TX);
});

it('stores a receipt body that the kernel\'s subject search finds and erases by plain email', function () {
    $request = kofiRequest(kofiLive('shop-order'));
    $verified = (new KofiWebhookVerifier($this->repo))->verify($request, $this->connection);
    $receipt = (new WebhookReceipts())->record($this->connection->id(), 'kofi', $verified, $request->rawBody, true);
    $email = KofiEvent::parse($request->rawBody)->data['email'];

    expect($verified->storedBody)->toContain(json_encode($email));

    $subject = new SubjectSelector([], [$email]);
    expect(array_column((new SubjectData())->find($subject)['rows']['webhook_receipts'], 'id'))->toBe([$receipt['id']]);

    (new SubjectData())->erase($subject, 'admin', 'request');

    expect(DB::table('afina_webhook_receipts')->where('id', $receipt['id'])->value('body'))->toBeNull();
});

it('still reads a form-encoded stored body and never form-parses a JSON one', function () {
    $legacy = http_build_query(['data' => json_encode(kofiLive())]);
    $forged = http_build_query(['data' => json_encode(kofiLive(override: ['amount' => '999.00']))]);
    $json = json_encode(kofiLive(override: ['message' => 'hi&' . $forged]));

    expect(KofiEvent::decodeStored($legacy)['amount'])->toBe('3.00')
        ->and(KofiEvent::decodeStored($json)['amount'])->toBe('3.00')
        ->and(KofiEvent::decodeStored($json)['message'])->toBe('hi&' . $forged);
});

it('never stores the token in a receipt body while body storage is on, also for a failed or quarantined delivery', function () {
    $handler = new class implements KofiEventHandler {
        public function handle(Connection $connection, KofiEvent $event, string $environment): void
        {
            throw new RuntimeException('down');
        }
    };
    $registry = new WebhookRegistry();
    $registry->register('kofi', new KofiWebhookVerifier($this->repo), new KofiWebhookProcessor($handler));
    $receipts = new WebhookReceipts();
    $intake = new ConnectorWebhookIntake($this->repo, $registry, $receipts, new SynchronousWebhookHandoff($registry, $receipts), storeBody: true);
    $publicId = $this->connection->publicId();

    expect($intake->handle($publicId, kofiRequest(kofiLive()))->status)->toBe(503)
        ->and($intake->handle($publicId, kofiRequest(kofiLive(override: ['type' => 'Gift Card', 'message_id' => 'q-1'])))->status)->toBe(200);

    $rows = ($this->receipts)();
    $failed = $rows->firstWhere('state', 'failed');

    expect($rows->pluck('state')->sort()->values()->all())->toBe(['failed', 'quarantined'])
        ->and($failed->body)->toContain(KOFI_LIVE_TX)
        ->and(json_encode($rows->all()))->not->toContain(KOFI_TEST_TOKEN)
        ->and(DB::table('afina_kofi_events')->pluck('payload')->implode(''))->not->toContain(KOFI_TEST_TOKEN);
});

/** An intake whose Ko-fi processor has the given handler (or none). */
function kofiIntakeWith(Elcreator\aFina\Connections\ConnectionRepository $repo, KofiEventHandler|Closure|null $handler): ConnectorWebhookIntake
{
    $registry = new WebhookRegistry();
    $registry->register('kofi', new KofiWebhookVerifier($repo), new KofiWebhookProcessor($handler));
    $receipts = new WebhookReceipts();

    return new ConnectorWebhookIntake($repo, $registry, $receipts, new SynchronousWebhookHandoff($registry, $receipts));
}

it('keeps an accepted event without a handler, token-free, and hands it over later exactly once', function () {
    $intake = kofiIntakeWith($this->repo, null);
    $publicId = $this->connection->publicId();

    expect($intake->handle($publicId, kofiRequest(kofiLive()))->body)->toBe(['status' => 'accepted']);

    $row = DB::table('afina_kofi_events')->first();

    expect($row->status)->toBe('pending')
        ->and($row->dedup_key)->toBe('msg:aaaaaaaa-0000-4000-8000-000000000001')
        ->and($row->kofi_transaction_id)->toBe(KOFI_LIVE_TX)
        ->and($row->environment)->toBe('live')
        ->and($row->payload)->not->toContain(KOFI_TEST_TOKEN)
        ->and(json_decode($row->payload, true)['amount'])->toBe(kofiLive()['amount']);

    // A late handler takes the backlog; neither a second drain nor a redelivery repeats it.
    $handler = new class implements KofiEventHandler {
        public array $seen = [];

        public function handle(Connection $connection, KofiEvent $event, string $environment): void
        {
            $this->seen[] = [$connection->id(), $event->dedupKey, $event->transactionId, $environment];
        }
    };
    $store = new KofiEventStore();

    expect($store->drain($handler, $this->repo))->toBe(1)
        ->and($store->drain($handler, $this->repo))->toBe(0)
        ->and(kofiIntakeWith($this->repo, $handler)->handle($publicId, kofiRequest(kofiLive()))->body)->toBe(['status' => 'duplicate'])
        ->and($handler->seen)->toBe([[$this->connection->id(), 'msg:aaaaaaaa-0000-4000-8000-000000000001', KOFI_LIVE_TX, 'live']])
        ->and(DB::table('afina_kofi_events')->value('status'))->toBe('processed');
});

it('keeps the event pending when the handler fails and processes it once on the retry', function () {
    $handler = new class implements KofiEventHandler {
        public int $calls = 0;

        public int $done = 0;

        public function handle(Connection $connection, KofiEvent $event, string $environment): void
        {
            if (++$this->calls === 1) {
                throw new RuntimeException('down');
            }

            $this->done++;
        }
    };
    $intake = kofiIntakeWith($this->repo, $handler);
    $publicId = $this->connection->publicId();

    expect($intake->handle($publicId, kofiRequest(kofiLive()))->status)->toBe(503)
        ->and(DB::table('afina_kofi_events')->value('status'))->toBe('pending')
        ->and($intake->handle($publicId, kofiRequest(kofiLive()))->status)->toBe(200)
        ->and($handler->done)->toBe(0);

    DB::table('afina_kofi_events')->update(['next_attempt_at' => \Carbon\Carbon::now()->subSecond()]);

    // The kernel receipt is done, so the held event is finished by drain once due.
    (new \Elcreator\aFinaKoFi\Webhooks\KofiEventStore())->drain($handler, $this->repo);

    expect($handler->done)->toBe(1)
        ->and(DB::table('afina_kofi_events')->count())->toBe(1)
        ->and(DB::table('afina_kofi_events')->value('status'))->toBe('processed');
});

it('passes deliveries to a handler bound after the provider registered', function () {
    $this->app->singleton(WebhookRegistry::class);
    $this->app->instance(\Elcreator\aFina\Connections\ConnectionRepository::class, $this->repo);

    (new aFinaKoFiServiceProvider($this->app))->register();
    $processor = $this->app->make(WebhookRegistry::class)->processor('kofi');
    $verified = new \Elcreator\aFina\Webhooks\VerifiedWebhook('live', 'Donation', 'msg:x', null, true);
    $body = kofiRequest(kofiLive())->rawBody;

    $processor->process($this->connection, $verified, $body);
    expect(DB::table('afina_kofi_events')->value('status'))->toBe('pending');

    $handler = new class implements KofiEventHandler {
        public int $calls = 0;

        public function handle(Connection $connection, KofiEvent $event, string $environment): void
        {
            $this->calls++;
        }
    };
    $this->app->instance(KofiEventHandler::class, $handler);
    $processor->process($this->connection, $verified, $body);

    expect($handler->calls)->toBe(1)
        ->and(DB::table('afina_kofi_events')->value('status'))->toBe('processed');
});

it('registers the webhook intake when the kernel registry was resolved before the provider', function () {
    $this->app->singleton(WebhookRegistry::class);
    $this->app->instance(\Elcreator\aFina\Connections\ConnectionRepository::class, $this->repo);
    $registry = $this->app->make(WebhookRegistry::class);

    (new aFinaKoFiServiceProvider($this->app))->register();

    expect($registry->verifier('kofi'))->toBeInstanceOf(KofiWebhookVerifier::class);
});

it('registers the webhook intake with the kernel, and not when disabled', function () {
    $this->app->singleton(WebhookRegistry::class);
    $this->app->instance(\Elcreator\aFina\Connections\ConnectionRepository::class, $this->repo);

    (new aFinaKoFiServiceProvider($this->app))->register();

    expect($this->app->make(WebhookRegistry::class)->verifier('kofi'))->toBeInstanceOf(KofiWebhookVerifier::class)
        ->and($this->app->make(WebhookRegistry::class)->processor('kofi'))->toBeInstanceOf(KofiWebhookProcessor::class);

    $disabled = kofiBoot();
    $disabled['config']->set('cms.settings.aFinaKoFi.enabled', false);
    $disabled->singleton(WebhookRegistry::class);

    (new aFinaKoFiServiceProvider($disabled))->register();

    expect($disabled->make(WebhookRegistry::class)->verifier('kofi'))->toBeNull();
});

it('drains past pending events of removed connections instead of stalling on them', function () {
    $intake = kofiIntakeWith($this->repo, null);
    $publicId = $this->connection->publicId();

    foreach (['o-1', 'o-2', 'o-3'] as $id) {
        $intake->handle($publicId, kofiRequest(kofiLive(override: ['message_id' => $id])));
    }

    DB::table('afina_kofi_events')->update(['connection_id' => '00000000-0000-4000-8000-00000000dead']);
    $intake->handle($publicId, kofiRequest(kofiLive(override: ['message_id' => 'v-1'])));

    $handler = new class implements KofiEventHandler {
        public array $seen = [];

        public function handle(Connection $connection, KofiEvent $event, string $environment): void
        {
            $this->seen[] = $event->messageId;
        }
    };

    expect((new KofiEventStore())->drain($handler, $this->repo, 2))->toBe(1)
        ->and($handler->seen)->toBe(['v-1'])
        ->and(DB::table('afina_kofi_events')->where('status', 'pending')->count())->toBe(3);
});

it('keeps a token-free copy of a quarantined event that a drain leaves alone and that does not shadow a valid one', function () {
    $intake = kofiIntakeWith($this->repo, null);
    $publicId = $this->connection->publicId();
    $unknown = kofiLive(override: ['type' => 'Gift Card', 'message_id' => 'q-1']);

    expect($intake->handle($publicId, kofiRequest($unknown))->status)->toBe(200)
        ->and($intake->handle($publicId, kofiRequest(kofiLive(override: ['message_id' => null])))->status)->toBe(200)
        ->and($intake->handle($publicId, kofiRequest($unknown))->status)->toBe(200);

    $rows = DB::table('afina_kofi_events')->orderBy('id')->get();

    expect($rows)->toHaveCount(2)
        ->and($rows->pluck('status')->unique()->all())->toBe(['quarantined'])
        ->and($rows->pluck('payload')->implode(''))->not->toContain(KOFI_TEST_TOKEN)
        ->and(json_decode($rows[0]->payload, true)['type'])->toBe('Gift Card')
        ->and($rows[0]->message_id)->toBe('q-1')
        ->and($rows[1]->message_id)->toBe('');

    // A valid event under the same message id is still kept and processed (the kernel dedups such a delivery first).
    $handler = new class implements KofiEventHandler {
        public array $seen = [];

        public function handle(Connection $connection, KofiEvent $event, string $environment): void
        {
            $this->seen[] = $event->messageId;
        }
    };
    (new KofiEventStore())->keep($this->connection, KofiEvent::fromPayload(kofiLive(override: ['message_id' => 'q-1'])), 'live');

    expect((new KofiEventStore())->drain($handler, $this->repo))->toBe(1)
        ->and($handler->seen)->toBe(['q-1'])
        ->and(DB::table('afina_kofi_events')->where('status', 'quarantined')->count())->toBe(2);
});
