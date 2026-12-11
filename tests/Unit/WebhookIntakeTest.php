<?php

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Webhooks\ConnectorWebhookIntake;
use Elcreator\aFina\Webhooks\SynchronousWebhookHandoff;
use Elcreator\aFina\Webhooks\WebhookReceipts;
use Elcreator\aFina\Webhooks\WebhookRegistry;
use Elcreator\aFina\Webhooks\WebhookRejectedException;
use Elcreator\aFina\Webhooks\WebhookRequest;
use Elcreator\aFinaKoFi\aFinaKoFiServiceProvider;
use Elcreator\aFinaKoFi\Webhooks\KofiEvent;
use Elcreator\aFinaKoFi\Webhooks\KofiEventHandler;
use Elcreator\aFinaKoFi\Webhooks\KofiWebhookProcessor;
use Elcreator\aFinaKoFi\Webhooks\KofiWebhookVerifier;
use Illuminate\Support\Facades\DB;

const KOFI_LIVE_TX = '5c2a7f10-9d3e-4b8a-a1f2-3e4d5c6b7a81';

/** A documented example (`kofi-docs/webhooks-page.txt`) carrying the suite's test token. */
function kofiFixture(string $name = 'single-tip', array $override = []): array
{
    $payload = json_decode((string) file_get_contents(kofiPath('tests/Fixtures/' . $name . '.json')), true);

    return array_replace($payload, $override);
}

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
    $disabled['config']->set('cms.settings.aFinaKoFi.enable', false);
    $disabled->singleton(WebhookRegistry::class);

    (new aFinaKoFiServiceProvider($disabled))->register();

    expect($disabled->make(WebhookRegistry::class)->verifier('kofi'))->toBeNull();
});
