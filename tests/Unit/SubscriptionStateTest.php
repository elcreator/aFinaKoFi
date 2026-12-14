<?php

use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Outbox\OutboxPublisher;
use Elcreator\aFinaKoFi\Connection\KofiConnector;
use Elcreator\aFinaKoFi\Console\LapseSubscriptionsCommand;
use Elcreator\aFinaKoFi\Privacy\KofiSubjectData;
use Elcreator\aFinaKoFi\Subscriptions\SubscriberKeys;
use Elcreator\aFinaKoFi\Subscriptions\SubscriptionHealth;
use Elcreator\aFinaKoFi\Subscriptions\SubscriptionStateHandler as State;
use Elcreator\aFinaKoFi\Webhooks\KofiEvent;
use Elcreator\aFinaKoFi\Webhooks\KofiEventStore;
use Illuminate\Support\Facades\DB;

const KOFI_DAY = 86400;
const KOFI_T0 = 1_800_000_000; // 2027-01-15 08:00 UTC

function kofiSub(array $override = []): KofiEvent
{
    static $n = 0;
    $n++;

    return KofiEvent::fromPayload(kofiFixture('first-monthly', $override + [
        'message_id' => 'sub-msg-' . $n, 'kofi_transaction_id' => 'sub-tx-' . $n, 'tier_name' => 'Gold',
    ]));
}

function kofiPaidAt(int $time, array $override = []): KofiEvent
{
    return kofiSub($override + ['timestamp' => gmdate('Y-m-d\TH:i:s\Z', $time)]);
}

beforeEach(function () {
    $this->app = kofiBoot();
    $this->repo = kofiRepository();
    $this->connection = kofiConnection($this->repo);
    $this->now = KOFI_T0;
    $this->keys = new SubscriberKeys($this->repo);
    $this->handler = fn (int $grace = 3) => new State($this->keys, new OutboxPublisher(new SubscriptionRegistry(), 'eu'), $grace, fn () => $this->now);
    $this->pay = function (KofiEvent $e, string $env = 'live', int $grace = 3) {
        ($this->handler)($grace)->handle($this->connection, $e, $env);
    };
    $this->row = fn () => DB::table('kofi_subscriptions')->first();
    $this->announced = fn () => DB::table('afina_events')->where('event_type', 'SupportStatusChanged')->orderBy('stream_seq')
        ->get()->map(fn ($r) => json_decode($r->payload, true))->all();
});

it('makes a subscriber active on the first payment and announces it once', function () {
    ($this->pay)(kofiPaidAt(KOFI_T0));
    ($this->pay)(kofiPaidAt(KOFI_T0)); // a resend under another message id

    $row = ($this->row)();
    $events = ($this->announced)();

    expect(DB::table('kofi_subscriptions')->count())->toBe(1)
        ->and($row->status)->toBe('active')->and($row->tier_name)->toBe('Gold')
        ->and((int) $row->first_payment_at)->toBe(KOFI_T0)
        ->and((int) $row->period_end)->toBe(KOFI_T0 + 31 * KOFI_DAY) // 15 Jan -> 15 Feb
        ->and($events)->toHaveCount(1)
        ->and($events[0]['data']['status'] ?? $events[0]['status'] ?? null)->toBe('active');
});

it('stores no email and keys the subscriber by an HMAC under the connection secret', function () {
    ($this->pay)(kofiPaidAt(KOFI_T0));
    $dump = json_encode(DB::table('kofi_subscriptions')->get()) . json_encode(DB::table('afina_events')->get());
    $secret = $this->repo->credentials($this->connection->id())[SubscriberKeys::SECRET];

    expect($dump)->not->toContain('jo.example')->and($dump)->not->toContain('Jo Example')
        ->and(($this->row)()->subscriber_key)->toBe(hash_hmac('sha256', 'jo.example@example.com', $secret))
        ->and(($this->row)()->subscriber_key)->not->toBe(hash('sha256', 'jo.example@example.com'))
        // the same person in another letter case is the same subscriber
        ->and($this->keys->forEmail($this->connection, ' JO.Example@Example.com '))->toBe(($this->row)()->subscriber_key)
        // the token still works beside the new secret
        ->and($this->repo->credentials($this->connection->id())['verification_token'])->toBe(KOFI_TEST_TOKEN);
});

it('keeps different subscribers and different connections apart', function () {
    $other = kofiConnection($this->repo, 'live', true, 'active', 'second-page');
    ($this->pay)(kofiPaidAt(KOFI_T0));
    ($this->pay)(kofiPaidAt(KOFI_T0, ['email' => 'al@example.com']));
    ($this->handler)()->handle($other, kofiPaidAt(KOFI_T0), 'live');

    $keys = DB::table('kofi_subscriptions')->pluck('subscriber_key');

    expect($keys)->toHaveCount(3)->and($keys->unique())->toHaveCount(3);
});

it('announces a renewal that moves the period end, and follows a tier change', function () {
    ($this->pay)(kofiPaidAt(KOFI_T0));
    $this->now = KOFI_T0 + 30 * KOFI_DAY;
    ($this->pay)(kofiPaidAt($this->now, ['is_first_subscription_payment' => false]));
    expect(($this->announced)())->toHaveCount(2)->and((int) ($this->row)()->last_payment_at)->toBe(KOFI_T0 + 30 * KOFI_DAY);

    $this->now += 30 * KOFI_DAY;
    ($this->pay)(kofiPaidAt($this->now, ['tier_name' => 'Platinum']));

    expect(($this->row)()->tier_name)->toBe('Platinum')->and(($this->announced)())->toHaveCount(3);
});

it('lapses after the period end plus grace and not before', function () {
    ($this->pay)(kofiPaidAt(KOFI_T0));
    $end = KOFI_T0 + 31 * KOFI_DAY;
    $lapse = function () {
        $app = Illuminate\Container\Container::getInstance();
        $app->instance(Elcreator\aFina\Events\EventPublisher::class, new OutboxPublisher(new SubscriptionRegistry(), 'eu'));
        DB::table('kofi_subscriptions')->get()->each(fn ($r) => ($this->handler)()->lapse($r));
    };

    $this->now = $end + 3 * KOFI_DAY; // exactly the end of grace
    $lapse();
    expect(($this->row)()->status)->toBe('active');

    $this->now = $end + 3 * KOFI_DAY + 1;
    $lapse();
    $events = ($this->announced)();

    expect(($this->row)()->status)->toBe('lapsed')->and($events)->toHaveCount(2);

    $lapse(); // again: nothing more to announce
    expect(($this->announced)())->toHaveCount(2);
});

it('makes a lapsed subscriber active again on a late payment', function () {
    ($this->pay)(kofiPaidAt(KOFI_T0));
    $this->now = KOFI_T0 + 60 * KOFI_DAY;
    DB::table('kofi_subscriptions')->get()->each(fn ($r) => ($this->handler)()->lapse($r));
    expect(($this->row)()->status)->toBe('lapsed');

    ($this->pay)(kofiPaidAt($this->now, ['is_first_subscription_payment' => false]));
    $events = ($this->announced)();

    expect(($this->row)()->status)->toBe('active')->and((int) ($this->row)()->first_payment_at)->toBe(KOFI_T0)
        ->and($events)->toHaveCount(3);
});

it('does not let an older delivery pull the dates back or change the tier', function () {
    ($this->pay)(kofiPaidAt(KOFI_T0 + 10 * KOFI_DAY, ['tier_name' => 'Platinum']));
    ($this->pay)(kofiPaidAt(KOFI_T0, ['tier_name' => 'Gold']));

    $row = ($this->row)();

    expect((int) $row->last_payment_at)->toBe(KOFI_T0 + 10 * KOFI_DAY)->and((int) $row->first_payment_at)->toBe(KOFI_T0)
        ->and($row->tier_name)->toBe('Platinum');
});

it('clamps the period end to the last day of a shorter month', function () {
    $jan31 = gmmktime(10, 0, 0, 1, 31, 2027);

    expect(gmdate('Y-m-d', State::periodEnd($jan31)))->toBe('2027-02-28')
        ->and(gmdate('Y-m-d', State::periodEnd(gmmktime(10, 0, 0, 12, 31, 2027))))->toBe('2028-01-31');
});

it('stores a first payment that is already past its period without announcing it', function () {
    ($this->pay)(kofiPaidAt(KOFI_T0 - 90 * KOFI_DAY));

    expect(($this->row)()->status)->toBe('lapsed')->and(($this->announced)())->toHaveCount(0);
});

it('ignores donations, a missing email, and live test sends; keeps test-environment state unannounced', function () {
    ($this->pay)(KofiEvent::fromPayload(kofiFixture('single-tip', ['kofi_transaction_id' => 'tip-1'])));
    ($this->pay)(kofiSub(['email' => '']));
    ($this->pay)(kofiSub(['is_subscription_payment' => false]));
    ($this->pay)(KofiEvent::fromPayload(kofiFixture('first-monthly')));
    expect(DB::table('kofi_subscriptions')->count())->toBe(0);

    ($this->pay)(KofiEvent::fromPayload(kofiFixture('first-monthly', ['timestamp' => gmdate('Y-m-d\TH:i:s\Z', KOFI_T0)])), 'test');

    expect(DB::table('kofi_subscriptions')->where('environment', 'test')->count())->toBe(1)
        ->and(($this->announced)())->toHaveCount(0);
});

it('warns when active subscriptions see no webhook for the silent period', function () {
    $this->now = KOFI_T0;
    ($this->pay)(kofiPaidAt(KOFI_T0));
    $health = fn (int $now) => (new SubscriptionHealth(35, fn () => $now))->silent($this->connection);

    expect($health(KOFI_T0 + 34 * KOFI_DAY))->toBeFalse()->and($health(KOFI_T0 + 36 * KOFI_DAY))->toBeTrue();

    $connector = new KofiConnector($this->repo, fn () => 'https://s.test', fn () => true, null, new SubscriptionHealth(35, fn () => KOFI_T0 + 40 * KOFI_DAY));
    $report = $connector->health($this->connection);

    expect($report['checks']['silent'])->toBe('warning')->and($report['ok'])->toBeTrue();
    expect((new SubscriptionHealth(35, fn () => KOFI_T0 + 400 * KOFI_DAY))->silent(kofiConnection($this->repo, 'live', true, 'active', 'empty-page')))->toBeFalse();
});

it('finds, exports and erases subscription state by transaction id after the retention scrub', function () {
    $jo = kofiPaidAt(KOFI_T0);
    $joRenewal = kofiPaidAt(KOFI_T0 + 31 * KOFI_DAY);
    $al = kofiPaidAt(KOFI_T0, ['email' => 'al@example.com']);
    $store = new KofiEventStore(null, $this->keys);

    foreach ([$jo, $joRenewal, $al] as $event) {
        ($this->pay)($event);
        $store->keep($this->connection, $event, 'live');
    }

    DB::table('afina_kofi_events')->update(['status' => 'processed']);
    expect($store->scrubProcessed(new DateTimeImmutable('+1 day')))->toBe(3)
        ->and(DB::table('afina_kofi_events')->where('payload', 'like', '%@example.com%')->count())->toBe(0);

    $data = new KofiSubjectData($this->keys);
    $tx = [$jo->data['kofi_transaction_id']];
    $exported = $data->export(null, $tx);

    // The scrubbed events match by transaction id: the named one directly, the renewal and the subscription through the link.
    expect($data->count(null, $tx))->toBe(3)
        ->and(array_column($exported, 'type'))->toBe(['Subscription', 'Subscription', 'subscription_state'])
        ->and($data->erase(null, $tx, 'admin', 'request'))->toBe(3)
        ->and($data->count(null, $tx))->toBe(0)
        ->and($data->count(null, [$joRenewal->data['kofi_transaction_id']]))->toBe(0)
        ->and(DB::table('kofi_applied_transactions')->count())->toBe(3)
        ->and(DB::table('kofi_applied_transactions')->whereNotNull('subscriber_key')->pluck('transaction_id')->all())->toBe([$al->data['kofi_transaction_id']])
        ->and($data->count('al@example.com', []))->toBe(2) // the subscription by key, its scrubbed event through the link
        ->and($data->count(null, [$al->data['kofi_transaction_id']]))->toBe(2);

    ($this->pay)($jo); // the applied row still guards against a replay
    expect(DB::table('kofi_subscriptions')->count())->toBe(1);
});

it('fills the subscriber link of a transaction counted before the link existed when its event is scrubbed', function () {
    $jo = kofiPaidAt(KOFI_T0);
    $store = new KofiEventStore(null, $this->keys);
    ($this->pay)($jo);
    $store->keep($this->connection, $jo, 'live');
    DB::table('kofi_applied_transactions')->update(['subscriber_key' => null]);
    DB::table('afina_kofi_events')->update(['status' => 'processed']);

    $store->scrubProcessed(new DateTimeImmutable('+1 day'));
    $data = new KofiSubjectData($this->keys);
    $tx = [$jo->data['kofi_transaction_id']];

    expect(DB::table('kofi_applied_transactions')->value('subscriber_key'))->toBe(($this->row)()->subscriber_key)
        ->and($data->count(null, $tx))->toBe(2)
        ->and($data->erase(null, $tx, 'admin', 'request'))->toBe(2)
        ->and(DB::table('kofi_subscriptions')->count())->toBe(0);
});

it('never relinks an erased subscriber when the retention scrub reaches their other transactions', function (bool $legacy) {
    $jo = kofiPaidAt(KOFI_T0);
    $joRenewal = kofiPaidAt(KOFI_T0 + 31 * KOFI_DAY);
    $store = new KofiEventStore(null, $this->keys);

    foreach ([$jo, $joRenewal] as $event) {
        ($this->pay)($event);
        $store->keep($this->connection, $event, 'live');
    }

    if ($legacy) {
        DB::table('kofi_applied_transactions')->update(['subscriber_key' => null]); // counted before the link existed
    }

    $data = new KofiSubjectData($this->keys);
    $renewalTx = [$joRenewal->data['kofi_transaction_id']];
    $key = ($this->row)()->subscriber_key;
    expect($data->erase(null, [$jo->data['kofi_transaction_id']], 'admin', 'request'))->toBe(3); // the renewal event too

    DB::table('afina_kofi_events')->update(['status' => 'processed']);
    $store->scrubProcessed(new DateTimeImmutable('+1 day'));

    expect(DB::table('kofi_applied_transactions')->whereNotNull('subscriber_key')->count())->toBe(0)
        ->and(DB::table('kofi_erased_subscribers')->count())->toBe(1)
        ->and(DB::table('kofi_erased_subscribers')->value('key_digest'))->toBe(hash('sha256', $key))->not->toBe($key);

    $this->now = KOFI_T0 + 200 * KOFI_DAY;
    ($this->pay)(kofiPaidAt($this->now)); // the same email subscribes again later

    expect(DB::table('kofi_subscriptions')->count())->toBe(1)
        ->and($data->count(null, $renewalTx))->toBe(0); // the renewal event is erased, never tied to the new subscription
})->with(['linked' => false, 'legacy' => true]);

it('erases the email of the subscriber\'s other events so they never reach a later subscription', function () {
    $jo = kofiPaidAt(KOFI_T0);
    $joRenewal = kofiPaidAt(KOFI_T0 + 31 * KOFI_DAY, ['email' => ' JO.example@example.com']);
    $al = kofiPaidAt(KOFI_T0, ['email' => 'al@example.com']);
    $store = new KofiEventStore(null, $this->keys);

    foreach ([$jo, $joRenewal, $al] as $event) {
        ($this->pay)($event);
        $store->keep($this->connection, $event, 'live');
    }

    $data = new KofiSubjectData($this->keys);
    $renewalTx = [$joRenewal->data['kofi_transaction_id']];
    expect($data->erase(null, [$jo->data['kofi_transaction_id']], 'admin', 'request', 'er-1'))->toBe(3)
        ->and(DB::table('afina_kofi_events')->where('payload', 'like', '%jo.example%')->count())->toBe(0)
        ->and(DB::table('afina_kofi_events')->where('erasure_id', 'er-1')->count())->toBe(2)
        ->and($data->count('al@example.com', []))->toBe(2);

    $this->now = KOFI_T0 + 200 * KOFI_DAY;
    ($this->pay)(kofiPaidAt($this->now)); // the same email subscribes again later

    expect(DB::table('kofi_subscriptions')->count())->toBe(2)
        ->and($data->count(null, $renewalTx))->toBe(0)
        ->and($data->erase(null, $renewalTx, 'admin', 'request'))->toBe(0)
        ->and(DB::table('kofi_subscriptions')->count())->toBe(2);
});

it('counts and exports the subscriber\'s other events that the same erasure scrubs', function () {
    $jo = kofiPaidAt(KOFI_T0);
    $joRenewal = kofiPaidAt(KOFI_T0 + 31 * KOFI_DAY);
    $store = new KofiEventStore(null, $this->keys);

    foreach ([$jo, $joRenewal, kofiPaidAt(KOFI_T0, ['email' => 'al@example.com'])] as $event) {
        ($this->pay)($event);
        $store->keep($this->connection, $event, 'live');
    }

    $data = new KofiSubjectData($this->keys);
    $tx = [$jo->data['kofi_transaction_id']];
    $exported = $data->export(null, $tx);

    expect($data->count(null, $tx))->toBe(3)
        ->and(array_column(array_column($exported, 'payload'), 'kofi_transaction_id'))
        ->toBe([$jo->data['kofi_transaction_id'], $joRenewal->data['kofi_transaction_id']])
        ->and($data->erase(null, $tx, 'admin', 'request'))->toBe(3);
});

it('rolls a failed erasure back so a retry by transaction id still finds the subscription', function () {
    $jo = kofiPaidAt(KOFI_T0);
    $joRenewal = kofiPaidAt(KOFI_T0 + 31 * KOFI_DAY);
    $store = new KofiEventStore(null, $this->keys);

    foreach ([$jo, $joRenewal] as $event) {
        ($this->pay)($event);
        $store->keep($this->connection, $event, 'live');
    }

    $data = new KofiSubjectData($this->keys);
    $tx = [$jo->data['kofi_transaction_id']];
    $fail = true;
    DB::listen(function ($query) use (&$fail) {
        if ($fail && str_contains($query->sql, 'update') && str_contains($query->sql, 'afina_kofi_events')) {
            throw new RuntimeException('database went away');
        }
    });

    expect(fn () => $data->erase(null, $tx, 'admin', 'request'))->toThrow(RuntimeException::class)
        ->and(DB::table('kofi_subscriptions')->count())->toBe(1)
        ->and(DB::table('kofi_erased_subscribers')->count())->toBe(0)
        ->and(DB::table('kofi_applied_transactions')->whereNotNull('subscriber_key')->count())->toBe(2);

    $fail = false;

    expect($data->erase(null, $tx, 'admin', 'request'))->toBe(3)
        ->and(DB::table('kofi_subscriptions')->count())->toBe(0)
        ->and(DB::table('afina_kofi_events')->where('payload', 'like', '%jo.example%')->count())->toBe(0);
});

it('does not relink a subscriber erased right after the retention scrub looked for the erasure', function () {
    $jo = kofiPaidAt(KOFI_T0);
    $joRenewal = kofiPaidAt(KOFI_T0 + 31 * KOFI_DAY);
    $store = new KofiEventStore(null, $this->keys);

    foreach ([$jo, $joRenewal] as $event) {
        ($this->pay)($event);
        $store->keep($this->connection, $event, 'live');
    }

    DB::table('kofi_applied_transactions')->update(['subscriber_key' => null]); // counted before the link existed
    DB::table('afina_kofi_events')->where('message_id', $joRenewal->data['message_id'])->update(['status' => 'processed']);
    $erased = false;

    // The erasure lands right after the scrub's first look at the subscription or the erased digests.
    DB::listen(function ($query) use (&$erased, $jo) {
        if (!$erased && (str_contains($query->sql, 'kofi_erased_subscribers') || str_contains($query->sql, 'kofi_subscriptions'))) {
            $erased = true;
            (new KofiSubjectData($this->keys))->erase(null, [$jo->data['kofi_transaction_id']], 'admin', 'request');
        }
    });

    $store->scrubProcessed(new DateTimeImmutable('+1 day'));

    expect($erased)->toBeTrue()
        ->and(DB::table('kofi_subscriptions')->count())->toBe(0)
        ->and(DB::table('kofi_applied_transactions')->whereNotNull('subscriber_key')->count())->toBe(0);
});

it('leaves an older transaction unlinked when its deliveries carry different emails', function () {
    $first = kofiPaidAt(KOFI_T0, ['message_id' => 'tx-msg-a', 'kofi_transaction_id' => 'tx-shared']);
    $second = kofiPaidAt(KOFI_T0, ['message_id' => 'tx-msg-b', 'kofi_transaction_id' => 'tx-shared', 'email' => 'al@example.com']);
    $store = new KofiEventStore(null, $this->keys);
    $store->keep($this->connection, $first, 'live');
    $store->keep($this->connection, $second, 'live');
    ($this->pay)($second); // the later delivery was the one counted
    ($this->pay)($first);
    DB::table('kofi_applied_transactions')->update(['subscriber_key' => null]);
    DB::table('afina_kofi_events')->update(['status' => 'processed']);

    expect(DB::table('kofi_subscriptions')->count())->toBe(1)
        ->and($store->scrubProcessed(new DateTimeImmutable('+1 day')))->toBe(2)
        ->and(DB::table('kofi_applied_transactions')->value('subscriber_key'))->toBeNull();
});

it('links an older transaction whose deliveries all carry the same email', function () {
    $jo = kofiPaidAt(KOFI_T0, ['message_id' => 'tx-msg-a', 'kofi_transaction_id' => 'tx-same']);
    $store = new KofiEventStore(null, $this->keys);
    $store->keep($this->connection, $jo, 'live');
    $store->keep($this->connection, kofiPaidAt(KOFI_T0, ['message_id' => 'tx-msg-b', 'kofi_transaction_id' => 'tx-same', 'email' => ' JO.example@example.com']), 'live');
    ($this->pay)($jo);
    DB::table('kofi_applied_transactions')->update(['subscriber_key' => null]);
    DB::table('afina_kofi_events')->update(['status' => 'processed']);
    $store->scrubProcessed(new DateTimeImmutable('+1 day'));

    expect(DB::table('kofi_applied_transactions')->value('subscriber_key'))->toBe(($this->row)()->subscriber_key);
});

it('scrubs without a link when the store has no subscriber keys', function () {
    $jo = kofiPaidAt(KOFI_T0);
    ($this->pay)($jo);
    (new KofiEventStore())->keep($this->connection, $jo, 'live');
    DB::table('kofi_applied_transactions')->update(['subscriber_key' => null]);
    DB::table('afina_kofi_events')->update(['status' => 'processed']);

    expect((new KofiEventStore())->scrubProcessed(new DateTimeImmutable('+1 day')))->toBe(1)
        ->and(DB::table('kofi_applied_transactions')->value('subscriber_key'))->toBeNull();
});

it('finds and erases a subscriber by recomputing the key from the email', function () {
    ($this->pay)($jo = kofiPaidAt(KOFI_T0));
    ($this->pay)($al = kofiPaidAt(KOFI_T0, ['email' => 'al@example.com']));
    $link = fn (KofiEvent $e) => DB::table('kofi_applied_transactions')->where('transaction_id', $e->data['kofi_transaction_id'])->value('subscriber_key');
    $data = new KofiSubjectData($this->keys);

    expect($data->count('Jo.Example@example.com', []))->toBe(1)
        ->and($data->export('jo.example@example.com', [])[0])->toHaveKeys(['tier_name', 'last_payment_at'])
        ->and($data->erase('jo.example@example.com', [], 'admin', 'request'))->toBe(1)
        ->and(DB::table('kofi_subscriptions')->count())->toBe(1)
        ->and($data->count('jo.example@example.com', []))->toBe(0)
        ->and($data->count(null, []))->toBe(0)
        ->and($link($jo))->toBeNull()
        ->and($link($al))->toBe(DB::table('kofi_subscriptions')->value('subscriber_key'));
});

it('finds, exports and erases subscription state for a request that names only a transaction id', function () {
    $jo = kofiPaidAt(KOFI_T0);
    $al = kofiPaidAt(KOFI_T0, ['email' => 'al@example.com']);
    ($this->pay)($jo);
    ($this->pay)($al);
    $store = new KofiEventStore();
    $store->keep($this->connection, $jo, 'live');
    $store->keep($this->connection, $al, 'live');
    $data = new KofiSubjectData($this->keys);
    $tx = [$jo->data['kofi_transaction_id']];

    $exported = $data->export(null, $tx);

    expect($data->count(null, $tx))->toBe(2)
        ->and(array_column($exported, 'type'))->toContain('subscription_state')
        ->and($data->erase(null, $tx, 'admin', 'request'))->toBe(2)
        ->and(DB::table('kofi_subscriptions')->count())->toBe(1)
        ->and($data->count('al@example.com', []))->toBe(2)
        ->and($data->count('jo.example@example.com', []))->toBe(0);
});

it('finds, exports and erases every event of the subscriber by transaction id after the connection was deleted', function () {
    $jo = kofiPaidAt(KOFI_T0);
    $joRenewal = kofiPaidAt(KOFI_T0 + 31 * KOFI_DAY);
    $al = kofiPaidAt(KOFI_T0, ['email' => 'al@example.com']);
    $joTip = KofiEvent::fromPayload(kofiFixture('single-tip', ['message_id' => 'tip-jo', 'kofi_transaction_id' => 'tip-tx-jo', 'email' => 'Jo.Example@example.com']));
    $store = new KofiEventStore(null, $this->keys);

    foreach ([$jo, $joRenewal, $al] as $event) {
        ($this->pay)($event);
        $store->keep($this->connection, $event, 'live');
    }

    $store->keep($this->connection, $joTip, 'live');
    $this->repo->delete($this->connection->id(), $this->repo->get($this->connection->id())->configRevision());

    $data = new KofiSubjectData($this->keys);
    $tx = [$jo->data['kofi_transaction_id']];
    $exported = $data->export(null, $tx);

    expect($data->count(null, $tx))->toBe(4)
        ->and(array_column(array_column($exported, 'payload'), 'kofi_transaction_id'))
        ->toBe([$jo->data['kofi_transaction_id'], $joRenewal->data['kofi_transaction_id'], 'tip-tx-jo'])
        ->and($data->erase(null, $tx, 'admin', 'request'))->toBe(4)
        ->and(DB::table('afina_kofi_events')->where('payload', 'like', '%example.com%')->pluck('kofi_transaction_id')->all())
        ->toBe([$al->data['kofi_transaction_id']])
        ->and(DB::table('kofi_subscriptions')->count())->toBe(1)
        ->and($data->count(null, $tx))->toBe(0)
        ->and($data->count(null, [$joRenewal->data['kofi_transaction_id']]))->toBe(0)
        ->and($data->erase(null, $tx, 'admin', 'request'))->toBe(0)
        ->and($data->count(null, [$al->data['kofi_transaction_id']]))->toBe(2);
});

it('does not follow a replay under another email to that person\'s events after the connection was deleted', function () {
    $jo = kofiPaidAt(KOFI_T0);
    $replay = KofiEvent::fromPayload(['message_id' => 'replay-al', 'email' => 'al@example.com'] + $jo->data);
    $alTip = KofiEvent::fromPayload(kofiFixture('single-tip', ['message_id' => 'tip-al', 'kofi_transaction_id' => 'tip-tx-al', 'email' => 'al@example.com']));
    $store = new KofiEventStore(null, $this->keys);
    ($this->pay)($jo);

    foreach ([$jo, $replay, $alTip] as $event) {
        $store->keep($this->connection, $event, 'live');
    }

    $this->repo->delete($this->connection->id(), $this->repo->get($this->connection->id())->configRevision());
    $data = new KofiSubjectData($this->keys);

    // Both deliveries of the named transaction go; the other person's tip stays.
    expect($data->erase(null, [$jo->data['kofi_transaction_id']], 'admin', 'request'))->toBe(3)
        ->and(DB::table('afina_kofi_events')->whereNull('erased_at')->pluck('kofi_transaction_id')->all())->toBe(['tip-tx-al']);
});

it('lapses through the scheduled command and registers it', function () {
    $this->now = time() - 80 * KOFI_DAY;
    ($this->pay)(kofiPaidAt($this->now));
    $app = $this->app;
    $app->instance(Elcreator\aFina\Connections\ConnectionRepository::class, $this->repo);
    $app->instance(Elcreator\aFina\Events\EventPublisher::class, new OutboxPublisher(new SubscriptionRegistry(), 'eu'));
    $app->make('config')->set('cms.settings.aFinaKoFi.subscriptions.grace_days', 3);

    $out = kofiRun(new LapseSubscriptionsCommand());

    expect($out)->toContain('1 subscriptions lapsed')->and(($this->row)()->status)->toBe('lapsed');
});

it('keeps a secret stored by a concurrent first payment instead of overwriting it', function () {
    $other = 'concurrent-secret';
    $fired = false;
    DB::listen(function ($query) use (&$fired, $other) {
        if ($fired || !str_contains($query->sql, 'select "credentials" from "afina_connections"')) {
            return;
        }

        $fired = true;
        $this->repo->replaceCredentials($this->connection->id(), $this->repo->get($this->connection->id())->credentialsRevision(), [SubscriberKeys::SECRET => $other]);
    });

    $key = $this->keys->forEmail($this->connection, 'Race@Example.com');

    expect($this->repo->credentials($this->connection->id())[SubscriberKeys::SECRET])->toBe($other)
        ->and($key)->toBe(hash_hmac('sha256', 'race@example.com', $other));
});

it('announces a renewal that only moves the period end', function () {
    ($this->pay)(kofiPaidAt(KOFI_T0));
    ($this->pay)(kofiPaidAt(KOFI_T0 + 31 * KOFI_DAY));

    expect(($this->announced)())->toHaveCount(2)->and((int) ($this->row)()->revision)->toBe(2);
});

it('warns about silence with the default settings after the lapse job ran', function () {
    ($this->pay)(kofiPaidAt(KOFI_T0));
    $this->now = KOFI_T0 + 36 * KOFI_DAY;
    ($this->handler)()->lapse(($this->row)());

    expect(($this->row)()->status)->toBe('lapsed')
        ->and((new SubscriptionHealth(SubscriptionHealth::DEFAULT_SILENT_DAYS, fn () => $this->now))->silent($this->connection))->toBeTrue()
        ->and((new SubscriptionHealth(SubscriptionHealth::DEFAULT_SILENT_DAYS, fn () => KOFI_T0 + 400 * KOFI_DAY))->silent($this->connection))->toBeTrue();
});

it('keeps the silence warning through a long outage until any event arrives', function () {
    ($this->pay)(kofiPaidAt(KOFI_T0));
    $this->now = KOFI_T0 + 70 * KOFI_DAY;
    ($this->handler)()->lapse(($this->row)());
    $health = fn () => (new SubscriptionHealth(SubscriptionHealth::DEFAULT_SILENT_DAYS, fn () => $this->now))->silent($this->connection);

    expect(($this->row)()->status)->toBe('lapsed')->and($health())->toBeTrue();

    ($this->pay)(KofiEvent::fromPayload(kofiFixture('single-tip', ['kofi_transaction_id' => 'tip-after-outage'])));

    expect($health())->toBeFalse();

    $this->now += 36 * KOFI_DAY;

    expect($health())->toBeFalse(); // the subscription lapsed long before the last event: nothing to expect
});

it('keeps the silence warning for a subscription that was active at the last event only through its grace', function () {
    ($this->pay)(kofiPaidAt(KOFI_T0)); // period ends on day 31, grace until day 34
    $this->now = KOFI_T0 + 32 * KOFI_DAY;
    ($this->pay)(KofiEvent::fromPayload(kofiFixture('single-tip', ['kofi_transaction_id' => 'tip-in-grace'])));
    $this->now = KOFI_T0 + 40 * KOFI_DAY;
    ($this->handler)()->lapse(($this->row)());
    $this->now = KOFI_T0 + 70 * KOFI_DAY;

    expect(($this->row)()->status)->toBe('lapsed')
        ->and((new SubscriptionHealth(SubscriptionHealth::DEFAULT_SILENT_DAYS, fn () => $this->now, 3))->silent($this->connection))->toBeTrue()
        ->and((new SubscriptionHealth(SubscriptionHealth::DEFAULT_SILENT_DAYS, fn () => $this->now, 0))->silent($this->connection))->toBeFalse();
});

it('hides the silence warning on dismissal until the next event arrives', function () {
    ($this->pay)(kofiPaidAt(KOFI_T0));
    $this->now = KOFI_T0 + 70 * KOFI_DAY;
    $health = new SubscriptionHealth(SubscriptionHealth::DEFAULT_SILENT_DAYS, fn () => $this->now);

    expect($health->silent($this->connection))->toBeTrue();

    $health->dismiss($this->connection);

    expect($health->silent($this->connection))->toBeFalse();

    ($this->pay)(kofiPaidAt($this->now)); // any event re-arms it

    expect(DB::table('kofi_activity')->value('silence_dismissed_for'))->toBeNull()
        ->and($health->silent($this->connection))->toBeFalse();

    $this->now += 70 * KOFI_DAY;

    expect($health->silent($this->connection))->toBeTrue();
});

it('dismisses the silence warning of a connection that has no recorded event yet', function () {
    ($this->pay)(kofiPaidAt(KOFI_T0));
    DB::table('kofi_activity')->delete(); // state from before the activity table
    $health = new SubscriptionHealth(SubscriptionHealth::DEFAULT_SILENT_DAYS, fn () => $this->now);

    expect($health->silent($this->connection))->toBeTrue();

    $health->dismiss($this->connection);

    expect($health->silent($this->connection))->toBeFalse();

    ($this->pay)(kofiPaidAt(KOFI_T0 + 31 * KOFI_DAY));
    $this->now += 70 * KOFI_DAY;

    expect($health->silent($this->connection))->toBeTrue();
});

it('counts a Ko-fi transaction once even when a replay carries another message id and email', function () {
    $first = kofiPaidAt(KOFI_T0, ['kofi_transaction_id' => 'same-tx']);
    $replay = kofiPaidAt(KOFI_T0, ['kofi_transaction_id' => 'same-tx', 'email' => 'other@example.com']);
    ($this->pay)($first);
    ($this->pay)($replay);

    expect(DB::table('kofi_subscriptions')->count())->toBe(1)
        ->and(($this->announced)())->toHaveCount(1)
        ->and(json_encode(DB::table('kofi_applied_transactions')->get()))->not->toContain('example.com');
});
