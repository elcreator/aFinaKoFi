<?php

use Elcreator\aFina\Events\Payments\PaymentContract;
use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Facts\DatabaseFactRegistry;
use Elcreator\aFina\Outbox\OutboxPublisher;
use Elcreator\aFina\Webhooks\UnprocessableWebhookException;
use Elcreator\aFinaKoFi\Payments\PaymentFactHandler;
use Elcreator\aFinaKoFi\Webhooks\KofiEvent;
use Elcreator\aFinaKoFi\Webhooks\KofiEventStore;
use Illuminate\Support\Facades\DB;

const KOFI_PAY_TX = '7d1e2f30-4a5b-4c6d-8e9f-0a1b2c3d4e5f';

/** A live payment event built from a documented example. */
function kofiPay(string $name = 'single-tip', array $override = []): KofiEvent
{
    return KofiEvent::fromPayload(kofiFixture($name, array_replace(['kofi_transaction_id' => KOFI_PAY_TX], $override)));
}

beforeEach(function () {
    $this->app = kofiBoot();
    $this->connection = kofiConnection(kofiRepository());
    $this->handler = new PaymentFactHandler(new DatabaseFactRegistry(), new OutboxPublisher(new SubscriptionRegistry(), 'eu'), fn () => 1_800_000_000);
    $this->feed = fn (KofiEvent $e, string $env = 'live') => $this->handler->handle($this->connection, $e, $env);
    $this->events = fn () => DB::table('afina_events')->orderBy('stream_seq')->get();
    $this->payload = fn (int $index = 0) => json_decode(($this->events)()->get($index)->payload, true);
});

it('records "3.00" USD as 300 minor units and announces a contract-valid capture', function () {
    ($this->feed)(kofiPay('single-tip', ['amount' => '3.00', 'currency' => 'USD']));

    $fact = DB::table('afina_facts')->first();
    $payload = ($this->payload)();

    expect(json_decode($fact->money, true))->toBe(['amount_minor' => 300, 'currency' => 'USD'])
        ->and($fact->provider)->toBe('kofi')
        ->and($fact->kind)->toBe('captured')
        ->and($fact->environment)->toBe('live')
        ->and($fact->receipt_id)->toBe('donation:' . KOFI_PAY_TX . ':captured')
        ->and(PaymentContract::errors('PaymentCaptured', $payload))->toBe([])
        ->and(($this->events)()->first()->event_type)->toBe('PaymentCaptured')
        ->and($payload['amount_minor'])->toBe(300)
        ->and($payload['currency'])->toBe('USD')
        ->and($payload['environment'])->toBe('live')
        ->and($payload['allocations'])->toBe([])
        ->and($payload['fees'])->toBe([])
        ->and($payload['ledger_kind'])->toBe('final')
        ->and($payload['fact_id'])->toBe($fact->fact_id)
        ->and($payload['extras'])->toBe(['family' => 'donation']);
});

it('parses a zero-decimal currency without a fraction', function () {
    ($this->feed)(kofiPay('single-tip', ['amount' => '500', 'currency' => 'JPY']));
    ($this->feed)(kofiPay('single-tip', ['amount' => '1500.00', 'currency' => 'JPY', 'kofi_transaction_id' => 'tx-2']));

    expect(DB::table('afina_facts')->orderBy('id')->pluck('money')->map(fn ($m) => json_decode($m, true)['amount_minor'])->all())->toBe([500, 1500]);
});

it('refuses amounts that are not a positive decimal string of the currency', function (mixed $amount, string $currency, string $reason) {
    expect(fn () => ($this->feed)(kofiPay('single-tip', ['amount' => $amount, 'currency' => $currency])))
        ->toThrow(UnprocessableWebhookException::class, $reason);

    expect(DB::table('afina_facts')->count())->toBe(0)->and(($this->events)()->count())->toBe(0);
})->with([
    'float' => [3.0, 'USD', 'invalid_amount'],
    'too many decimals' => ['3.001', 'USD', 'invalid_amount'],
    'yen fraction' => ['500.5', 'JPY', 'invalid_amount'],
    'zero' => ['0.00', 'USD', 'invalid_amount'],
    'negative' => ['-3.00', 'USD', 'invalid_amount'],
    'exponent' => ['3e2', 'USD', 'invalid_amount'],
    'trailing newline' => ["3.00\n", 'USD', 'invalid_amount'],
    'lowercase currency' => ['3.00', 'usd', 'ambiguous_currency'],
    'unknown currency' => ['3.00', 'XYZ', 'ambiguous_currency'],
]);

it('takes the same transaction under a new message id as the existing fact', function () {
    ($this->feed)(kofiPay());
    ($this->feed)(kofiPay('single-tip', ['message_id' => 'bbbbbbbb-0000-4000-8000-000000000009']));

    expect(DB::table('afina_facts')->count())->toBe(1)
        ->and(($this->events)()->count())->toBe(1);
});

it('quarantines a resend of the transaction with another amount without announcing it', function () {
    ($this->feed)(kofiPay());
    expect(fn () => ($this->feed)(kofiPay('single-tip', ['message_id' => 'bbbbbbbb-0000-4000-8000-000000000009', 'amount' => '4.00'])))
        ->toThrow(UnprocessableWebhookException::class, 'fact_conflict');

    expect(DB::table('afina_facts')->where('quarantine_key', '')->count())->toBe(1)
        ->and(DB::table('afina_facts')->where('quarantine_key', '!=', '')->count())->toBe(1)
        ->and(($this->events)()->count())->toBe(1);
});

it('quarantines the stored event of a conflicting resend, so health counts it', function () {
    $store = new KofiEventStore();
    $conflict = kofiPay('single-tip', ['message_id' => 'bbbbbbbb-0000-4000-8000-000000000009', 'amount' => '4.00']);

    foreach ([kofiPay(), $conflict] as $event) {
        $store->keep($this->connection, $event, 'live');
    }

    expect($store->drain($this->handler, kofiRepository(), 10))->toBe(1);

    $row = DB::table('afina_kofi_events')->where('message_id', $conflict->messageId)->first();

    expect($row->status)->toBe('quarantined')
        ->and($row->error)->toBe('fact_conflict')
        ->and(($this->events)()->count())->toBe(1);
});

it('keeps no personal data in facts, aliases or events', function (string $fixture) {
    ($this->feed)(kofiPay($fixture));

    $dump = json_encode([DB::table('afina_facts')->get(), DB::table('afina_event_aliases')->get(), ($this->events)()], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

    expect(DB::table('afina_facts')->count())->toBe(1);

    foreach (['Jo Example', 'jo.example@example.com', 'Good luck', 'ko-fi.com', 'Jo#4105', '012345678901234567', 'Mail Room', 'Old Exchange', '456-7890', 'Bigville', 'kofi-demo-verification-token'] as $personal) {
        expect($dump)->not->toContain($personal);
    }
})->with(['single-tip', 'first-monthly', 'membership-tier', 'shop-order']);

it('keeps only the opaque shop item snapshot', function () {
    ($this->feed)(kofiPay('shop-order'));

    // The outbox stores canonical JSON, so keys come back sorted.
    expect(($this->payload)()['extras'])->toEqual([
        'family' => 'shop_order',
        'items' => [
            ['direct_link_code' => '1a2b3c4d5e', 'variation_name' => 'Blue', 'quantity' => '1'],
            ['direct_link_code' => 'a1b2c3d4e5', 'variation_name' => 'Large', 'quantity' => '5'],
        ],
    ])->and(json_decode(DB::table('afina_facts')->value('context'), true)['items'][1]['quantity'])->toBe('5');
});

it('names the subscription payment family, its tier and the first payment', function () {
    ($this->feed)(kofiPay('first-monthly'));
    $tier = kofiFixture('membership-tier')['tier_name'];
    ($this->feed)(kofiPay('membership-tier', ['kofi_transaction_id' => 'tx-tier']));

    expect(($this->payload)(0)['extras'])->toBe(['family' => 'subscription_payment', 'first_payment' => true])
        ->and(($this->payload)(1)['extras']['tier_name'])->toBe($tier)
        ->and(DB::table('afina_facts')->orderBy('id')->value('receipt_id'))->toBe('subscription_payment:' . KOFI_PAY_TX . ':captured');
});

it('records each dashboard test send as its own test fact, announced only to the test environment', function () {
    $test = fn (string $msg) => KofiEvent::fromPayload(kofiFixture('single-tip', ['message_id' => $msg]));

    ($this->feed)($test('cccccccc-0000-4000-8000-000000000001'), 'test');
    ($this->feed)($test('cccccccc-0000-4000-8000-000000000002'), 'test');
    ($this->feed)($test('cccccccc-0000-4000-8000-000000000002'), 'test');

    expect(DB::table('afina_facts')->where('environment', 'test')->count())->toBe(2)
        ->and(DB::table('afina_facts')->where('environment', 'live')->count())->toBe(0)
        ->and(DB::table('afina_event_aliases')->where('alias_type', PaymentFactHandler::ALIAS)->count())->toBe(0)
        ->and(($this->events)()->count())->toBe(2)
        ->and(($this->payload)()['environment'])->toBe('test');
});

it('takes the Ko-fi time, in UTC with milliseconds', function () {
    ($this->feed)(kofiPay('single-tip', ['timestamp' => '2026-12-11T03:06:06+01:00']));

    expect(($this->events)()->first()->occurred_at)->toStartWith('2026-12-11 02:06:06')
        ->and(($this->payload)()['captured_at'] ?? '2026-12-11T02:06:06.000Z')->toBe('2026-12-11T02:06:06.000Z');
});
