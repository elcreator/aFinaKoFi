<?php

namespace Elcreator\aFinaKoFi\Privacy;

use Carbon\Carbon;
use Elcreator\aFinaKoFi\Subscriptions\SubscriberKeys;
use Elcreator\aFinaKoFi\Subscriptions\SubscriptionStateHandler;
use Illuminate\Support\Facades\DB;

/**
 * The data subject's rows in `afina_kofi_events`: those whose payload email matches, or whose Ko-fi
 * transaction id is one of the subject's external ids. Erasure scrubs the payload in place down to
 * the payment fields, so the row still deduplicates a redelivery (which cannot restore the data) and
 * a pending event still reaches its handler.
 */
final class KofiSubjectData
{
    public const TABLE = 'afina_kofi_events';

    /** Where a subject's data can be: events, subscription state, and the transaction-to-subscriber link. */
    public const LOCATIONS = [self::TABLE, SubscriptionStateHandler::TABLE, SubscriptionStateHandler::APPLIED_TABLE];

    /** Payload fields that hold no personal data; everything else, unknown fields included, is erased. */
    public const KEPT_FIELDS = [
        'type', 'message_id', 'timestamp', 'is_public', 'amount', 'currency', 'kofi_transaction_id', 'url',
        'is_subscription_payment', 'is_first_subscription_payment', 'tier_name', 'shop_items',
    ];

    /** Item fields kept inside `shop_items`; unknown item fields are erased like top-level ones. */
    public const KEPT_ITEM_FIELDS = ['direct_link_code', 'variation_name', 'quantity'];

    public function __construct(private ?SubscriberKeys $keys = null)
    {
    }

    /** @param list<string> $externalIds */
    public function count(?string $email, array $externalIds): int
    {
        [$events, $subscriptions] = $this->resolve($email, $externalIds);

        return count($events) + count($subscriptions);
    }

    /**
     * @param list<string> $externalIds
     * @return list<array<string, mixed>>
     */
    public function export(?string $email, array $externalIds): array
    {
        [$rows, $subscriptions] = $this->resolve($email, $externalIds);
        $subscriptions = array_map(static fn (object $row): array => [
            'connection_id' => $row->connection_id, 'environment' => $row->environment, 'type' => 'subscription_state',
            'status' => $row->status, 'tier_name' => $row->tier_name,
            'first_payment_at' => (int) $row->first_payment_at, 'last_payment_at' => (int) $row->last_payment_at,
        ], $subscriptions);

        return array_merge(array_map(static fn (object $row): array => [
            'connection_id' => $row->connection_id, 'environment' => $row->environment, 'type' => $row->type,
            'status' => $row->status, 'received_at' => (string) $row->received_at,
            'payload' => json_decode($row->payload, true, 64, JSON_THROW_ON_ERROR),
        ], $rows), $subscriptions);
    }

    /** @param list<string> $externalIds */
    public function erase(?string $email, array $externalIds, string $actor, string $reason, ?string $erasureId = null): int
    {
        if (trim($actor) === '' || trim($reason) === '') {
            throw new \InvalidArgumentException('Erasure needs an actor and a reason.');
        }

        // One transaction: a failed step leaves the subscription in place, so a retry by transaction id still resolves it.
        // The subscription row is deleted (locked) first, the order the retention backfill locks in.
        return DB::transaction(function () use ($email, $externalIds, $erasureId): int {
            $count = 0;
            $now = Carbon::now();

            [$events, $subscriptions] = $this->resolve($email, $externalIds);

            foreach ($subscriptions as $row) {
                $count += DB::table(SubscriptionStateHandler::TABLE)->where('id', $row->id)->delete();

                // The applied rows stay as the replay guard; only their tie to the subscriber goes.
                DB::table(SubscriptionStateHandler::APPLIED_TABLE)->where('connection_id', $row->connection_id)
                    ->where('environment', $row->environment)->where('subscriber_key', $row->subscriber_key)->update(['subscriber_key' => null]);

                // The scrub must not tie the subscriber's other transactions to them again.
                DB::table(SubscriptionStateHandler::ERASED_TABLE)->insertOrIgnore([
                    'connection_id' => $row->connection_id, 'environment' => $row->environment,
                    'key_digest' => SubscriberKeys::digest((string) $row->subscriber_key),
                ]);
            }

            foreach ($events as $row) {
                $payload = self::minimise(json_decode($row->payload, true, 64, JSON_THROW_ON_ERROR));

                $count += DB::table(self::TABLE)->where('id', $row->id)->whereNull('erased_at')->update([
                    'payload' => json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    'erased_at' => $now, 'erasure_id' => $erasureId === null || $erasureId === '' ? null : mb_substr($erasureId, 0, 64),
                    'updated_at' => $now,
                ]);
            }

            return $count;
        });
    }

    /**
     * The payload down to the payment fields, as erasure and the retention scrub keep it.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public static function minimise(array $payload): array
    {
        $payload = array_intersect_key($payload, array_flip(self::KEPT_FIELDS));

        if (isset($payload['shop_items'])) {
            $payload['shop_items'] = is_array($payload['shop_items']) ? array_values(array_map(
                static fn ($item) => is_array($item) ? array_intersect_key($item, array_flip(self::KEPT_ITEM_FIELDS)) : null,
                $payload['shop_items'],
            )) : null;
        }

        return $payload;
    }

    public static function email(?string $email): ?string
    {
        $email = $email === null ? '' : strtolower(trim($email));

        return $email === '' ? null : $email;
    }

    /**
     * What a request covers, the same for count, export and erase: the subject's events plus the other events of
     * its subscribers, and those subscriptions. Subscriber keys are HMACs of the email, found by recomputing them
     * per connection or through the transaction link, so they are resolved before an erasure scrubs any email.
     *
     * @param list<string> $externalIds
     * @return array{0: list<object>, 1: list<object>} events, subscriptions
     */
    private function resolve(?string $email, array $externalIds): array
    {
        $rows = $this->rows($email, $externalIds);
        $subscriptions = $this->subscriptions($email, $externalIds, $rows);
        $keys = [];

        foreach ($subscriptions as $subscription) {
            $keys[$subscription->connection_id][$subscription->subscriber_key] = true;
        }

        return [$this->eventsOf($keys, $rows), $subscriptions];
    }

    /**
     * The subject's subscription state rows, keyed by the given email, by the emails in the subject's matched
     * events, and by the subscriber keys stored with the subject's transaction ids (which outlive the event scrub).
     * Recomputing a key needs the connection's subscriber secret; the stored link does not.
     *
     * @param list<string> $externalIds
     * @param list<object> $rows the subject's not yet erased events
     * @return list<object>
     */
    private function subscriptions(?string $email, array $externalIds, array $rows): array
    {
        if (!DB::getSchemaBuilder()->hasTable(SubscriptionStateHandler::TABLE)) {
            return [];
        }

        $found = [];
        $add = static function (iterable $subscriptions) use (&$found): void {
            foreach ($subscriptions as $subscription) {
                $found[$subscription->id] = $subscription;
            }
        };

        $ids = array_values(array_filter($externalIds, static fn ($id) => is_string($id) && $id !== ''));

        if ($ids !== []) {
            foreach (DB::table(SubscriptionStateHandler::APPLIED_TABLE)->whereIn('transaction_id', $ids)->whereNotNull('subscriber_key')->get() as $link) {
                $add(DB::table(SubscriptionStateHandler::TABLE)->where([
                    'connection_id' => $link->connection_id, 'environment' => $link->environment, 'subscriber_key' => $link->subscriber_key,
                ])->get());
            }
        }

        $emails = [];

        foreach ([$email, ...array_map(static fn (object $row) => self::payloadEmail($row->payload), $rows)] as $candidate) {
            if (($candidate = self::email($candidate)) !== null) {
                $emails[$candidate] = true;
            }
        }

        if ($emails !== [] && $this->keys !== null) {
            foreach (DB::table(SubscriptionStateHandler::TABLE)->distinct()->pluck('connection_id') as $connectionId) {
                try {
                    $connection = $this->keys->connection((string) $connectionId);
                } catch (\Elcreator\aFina\Connections\ConnectionException) {
                    continue; // a deleted connection took its secret: only the transaction link can tie those rows
                }

                $keys = [];

                foreach (array_keys($emails) as $candidate) {
                    if (($key = $this->keys->find($connection, $candidate)) !== null) {
                        $keys[$key] = true;
                    }
                }

                if ($keys !== []) {
                    $add(DB::table(SubscriptionStateHandler::TABLE)->where('connection_id', $connectionId)
                        ->whereIn('subscriber_key', array_keys($keys))->get());
                }
            }
        }

        ksort($found);

        return array_values($found);
    }

    /**
     * The subject's events plus the not yet erased events of its subscribers: an email left on one
     * would recompute the same key and reach a later subscription of that person. Events of the subscriber's
     * linked transactions are found without the connection's secret, and so, for a deleted connection, are other
     * events with their emails, so those are not left behind once the erasure clears the links.
     *
     * @param array<string, array<string, true>> $subscriberKeys subscriber keys by connection id
     * @param list<object> $rows
     * @return list<object>
     */
    private function eventsOf(array $subscriberKeys, array $rows): array
    {
        $found = [];

        foreach ($rows as $row) {
            $found[$row->id] = $row;
        }

        foreach ($subscriberKeys as $connectionId => $keys) {
            $byTransaction = [];
            $linked = DB::table(SubscriptionStateHandler::APPLIED_TABLE)->where('connection_id', $connectionId)
                ->whereIn('subscriber_key', array_map('strval', array_keys($keys)))->pluck('transaction_id')->all();

            foreach (array_chunk($linked, 500) as $chunk) {
                foreach (DB::table(self::TABLE)->where('connection_id', $connectionId)->whereNull('erased_at')->whereIn('kofi_transaction_id', $chunk)->get() as $event) {
                    $found[$event->id] = $event;

                    if (($email = self::payloadEmail($event->payload)) !== null) {
                        $byTransaction[$event->kofi_transaction_id][$email] = true;
                    }
                }
            }

            try {
                $connection = $this->keys?->connection((string) $connectionId);
            } catch (\Elcreator\aFina\Connections\ConnectionException) {
                $connection = null;
            }

            // Without the secret (deleted connection) the linked events' emails stand in for the key, but only from a
            // transaction whose deliveries all carry one email: a replay under another email may be someone else.
            $emails = [];

            if ($connection === null) {
                foreach ($byTransaction as $candidates) {
                    if (count($candidates) === 1) {
                        $emails += $candidates;
                    }
                }

                if ($emails === []) {
                    continue;
                }
            }

            $byEmail = [];

            DB::table(self::TABLE)->where('connection_id', $connectionId)->whereNull('erased_at')->orderBy('id')
                ->chunkById(500, function ($events) use ($connection, $keys, $emails, &$byEmail, &$found): void {
                    foreach ($events as $event) {
                        if (($email = self::payloadEmail($event->payload)) === null) {
                            continue;
                        }

                        if ($connection === null ? isset($emails[$email])
                            : isset($keys[$byEmail[$email] ??= (string) $this->keys->find($connection, $email)])) {
                            $found[$event->id] = $event;
                        }
                    }
                });
        }

        ksort($found);

        return array_values($found);
    }

    /**
     * Not yet erased rows of the subject. The email lives inside the JSON payload, so rows are
     * matched in PHP rather than by a collation-dependent LIKE.
     *
     * @param list<string> $externalIds
     * @return list<object>
     */
    private function rows(?string $email, array $externalIds): array
    {
        $email = self::email($email);
        $ids = array_flip(array_filter($externalIds, static fn ($id) => is_string($id) && $id !== ''));

        if ($email === null && $ids === []) {
            return [];
        }

        $found = [];

        DB::table(self::TABLE)->whereNull('erased_at')->orderBy('id')->chunkById(500, function ($rows) use ($email, $ids, &$found): void {
            foreach ($rows as $row) {
                $rowEmail = self::payloadEmail($row->payload);

                if (($email !== null && $rowEmail === $email) || isset($ids[$row->kofi_transaction_id])) {
                    $found[] = $row;
                }
            }
        });

        return $found;
    }

    private static function payloadEmail(mixed $json): ?string
    {
        $payload = is_string($json) ? json_decode($json, true) : null;

        return is_array($payload) && is_string($payload['email'] ?? null) ? self::email($payload['email']) : null;
    }
}
