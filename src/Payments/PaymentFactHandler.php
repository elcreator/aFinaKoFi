<?php

namespace Elcreator\aFinaKoFi\Payments;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Events\CurrencyTable;
use Elcreator\aFina\Events\EventPublisher;
use Elcreator\aFina\Events\Money;
use Elcreator\aFina\Events\MoneyException;
use Elcreator\aFina\Events\Payments\PaymentEvents;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFina\Facts\CanonicalFactRegistry;
use Elcreator\aFina\Facts\CanonicalFactResult;
use Elcreator\aFina\Facts\FactCandidate;
use Elcreator\aFina\Webhooks\UnprocessableWebhookException;
use Elcreator\aFinaKoFi\Webhooks\KofiEvent;
use Elcreator\aFinaKoFi\Webhooks\KofiEventHandler;
use Illuminate\Support\Facades\DB;

/**
 * Turns a Ko-fi payment into a canonical fact and announces it. Amount and currency are exactly what
 * Ko-fi sent, never converted; Ko-fi states no fee. Ko-fi reports no refunds, so every fact is a
 * capture. Only an allowlist of the payload is kept: names, emails, messages, the URL, shipping and
 * Discord ids never reach a fact or an event.
 */
final class PaymentFactHandler implements KofiEventHandler
{
    public const PROVIDER = 'kofi';
    public const PRODUCER = 'afinakofi';
    public const CAPTURED = 'captured';
    public const LEDGER_KIND = 'final';

    /** KofiEvent family => fact family. */
    public const FAMILIES = [
        'donation' => 'donation',
        'subscription' => 'subscription_payment',
        'commission' => 'commission',
        'shop_order' => 'shop_order',
    ];

    /** `evidence_ref` of a fact first seen in an export, not in a webhook. */
    public const IMPORT_EVIDENCE = 'import';

    public const ALIAS = 'kofi_transaction_id';

    /** Most shop items kept per order; a longer list is cut, the amount stays the order's. */
    public const MAX_ITEMS = 100;

    /** @param \Closure(): int|null $clock unix time, injectable for tests */
    public function __construct(
        private CanonicalFactRegistry $facts,
        private EventPublisher $publisher,
        private ?\Closure $clock = null,
    ) {
    }

    /** The fact's receipt id: family and Ko-fi transaction id, so a resend under a new message id is the same fact. */
    public static function receipt(KofiEvent $event): string
    {
        $family = self::FAMILIES[(string) $event->family] ?? throw new UnprocessableWebhookException('unknown_type');
        $receipt = $family . ':' . $event->transactionId . ':' . self::CAPTURED;

        // Every dashboard test button sends the same transaction id: each test send is its own test fact.
        $receipt = $event->test ? $receipt . ':' . $event->messageId : $receipt;

        return strlen($receipt) <= 191 ? $receipt : throw new UnprocessableWebhookException('id_too_long');
    }

    public function handle(Connection $connection, KofiEvent $event, string $environment): void
    {
        // Thrown after the commit, so the kernel's conflict row stays; the stored event is quarantined
        // and shows in the connection's health instead of passing as processed.
        if ($this->store($connection, $event, $environment, '') === CanonicalFactResult::QUARANTINED) {
            throw new UnprocessableWebhookException('fact_conflict');
        }
    }

    /** Records a payment found in a Ko-fi export, with evidence `import`; returns the kernel's status (created, existing, quarantined). */
    public function import(Connection $connection, KofiEvent $event, string $environment): string
    {
        return $this->store($connection, $event, $environment, self::IMPORT_EVIDENCE);
    }

    private function store(Connection $connection, KofiEvent $event, string $environment, string $evidenceRef): string
    {
        if ($event->problem !== null) {
            throw new UnprocessableWebhookException($event->problem);
        }

        $receipt = self::receipt($event);
        $family = self::FAMILIES[(string) $event->family];
        $data = $event->data;
        $money = $this->money($data['amount'] ?? null, $data['currency'] ?? null);
        $occurred = $this->occurredAt($data['timestamp'] ?? null);
        $extras = $this->extras($family, $data);

        return DB::transaction(function () use ($connection, $event, $environment, $evidenceRef, $receipt, $money, $occurred, $extras) {
            $result = $this->facts->record(new FactCandidate(
                self::CAPTURED, self::PRODUCER, self::PROVIDER, $connection->accountKey(), $environment, $receipt, $money, $occurred,
                evidenceRef: $evidenceRef,
                aliases: $event->test ? [] : [self::ALIAS => (string) $event->transactionId],
                context: $extras,
            ));

            // A replay is `existing`, a conflicting one `quarantined` by the kernel: neither is announced again.
            if ($result->status === CanonicalFactResult::CREATED) {
                $this->publisher->publish(PaymentEvents::captured(
                    source: self::PROVIDER,
                    entityId: $receipt,
                    occurredAt: $occurred,
                    money: $money,
                    ledgerKind: self::LEDGER_KIND,
                    provider: self::PROVIDER,
                    providerRef: $receipt,
                    environment: $environment,
                    allocations: [], // a Ko-fi payment pays no site order
                    fees: [],        // Ko-fi states no fee
                    factId: $result->factId,
                    extras: $extras,
                    connectionId: $connection->id(),
                    eventId: $result->eventId,
                    recordedAt: max($occurred, Timestamp::format((new \DateTimeImmutable())->setTimestamp($this->now()))),
                ));
            }

            return $result->status;
        });
    }

    /** Decimal string parsed by the currency's exponent, never through a float. */
    public static function money(mixed $amount, mixed $currency): Money
    {
        if (!is_string($currency) || preg_match('/^[A-Z]{3}\z/', $currency) !== 1 || CurrencyTable::exponent($currency) === null) {
            throw new UnprocessableWebhookException('ambiguous_currency');
        }

        try {
            $money = is_string($amount) && preg_match('/^\d{1,16}(\.\d{1,8})?\z/', $amount) === 1
                ? Money::fromDecimalString($amount, $currency) : null;
        } catch (MoneyException) {
            $money = null;
        }

        if ($money === null || $money->amount_minor <= 0) {
            throw new UnprocessableWebhookException('invalid_amount');
        }

        return $money;
    }

    private function occurredAt(mixed $value): string
    {
        $time = is_string($value) && $value !== '' && strlen($value) <= 64 ? strtotime($value) : false;

        return Timestamp::format((new \DateTimeImmutable())->setTimestamp($time === false || $time <= 0 ? $this->now() : $time));
    }

    private function now(): int
    {
        return $this->clock === null ? time() : ($this->clock)();
    }

    /**
     * The allowlisted, non-personal snapshot kept on the fact and sent in the event's `extras`.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function extras(string $family, array $data): array
    {
        $extras = ['family' => $family];

        if ($family === 'subscription_payment') {
            $extras['first_payment'] = ($data['is_first_subscription_payment'] ?? false) === true;
            $tier = self::opaque($data['tier_name'] ?? null);

            if ($tier !== null) {
                $extras['tier_name'] = $tier;
            }
        }

        if ($family === 'shop_order') {
            $items = [];

            foreach (array_slice(is_array($data['shop_items'] ?? null) ? array_values($data['shop_items']) : [], 0, self::MAX_ITEMS) as $item) {
                if (is_array($item) && ($code = self::opaque($item['direct_link_code'] ?? null)) !== null) {
                    $items[] = [
                        'direct_link_code' => $code,
                        'variation_name' => (string) self::opaque($item['variation_name'] ?? null),
                        'quantity' => (string) self::opaque($item['quantity'] ?? null),
                    ];
                }
            }

            if ($items !== []) {
                $extras['items'] = $items;
            }
        }

        return $extras;
    }

    private static function opaque(mixed $value): ?string
    {
        return (is_int($value) || is_string($value)) && (string) $value !== '' && strlen((string) $value) <= 191 ? (string) $value : null;
    }
}
