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
        return count($this->rows($email, $externalIds)) + count($this->subscriptions($email));
    }

    /**
     * @param list<string> $externalIds
     * @return list<array<string, mixed>>
     */
    public function export(?string $email, array $externalIds): array
    {
        $subscriptions = array_map(static fn (object $row): array => [
            'connection_id' => $row->connection_id, 'environment' => $row->environment, 'type' => 'subscription_state',
            'status' => $row->status, 'tier_name' => $row->tier_name,
            'first_payment_at' => (int) $row->first_payment_at, 'last_payment_at' => (int) $row->last_payment_at,
        ], $this->subscriptions($email));

        return array_merge(array_map(static fn (object $row): array => [
            'connection_id' => $row->connection_id, 'environment' => $row->environment, 'type' => $row->type,
            'status' => $row->status, 'received_at' => (string) $row->received_at,
            'payload' => json_decode($row->payload, true, 64, JSON_THROW_ON_ERROR),
        ], $this->rows($email, $externalIds)), $subscriptions);
    }

    /** @param list<string> $externalIds */
    public function erase(?string $email, array $externalIds, string $actor, string $reason, ?string $erasureId = null): int
    {
        if (trim($actor) === '' || trim($reason) === '') {
            throw new \InvalidArgumentException('Erasure needs an actor and a reason.');
        }

        $count = 0;
        $now = Carbon::now();

        // Subscriber keys are HMACs of the email: found by recomputing them per connection, then deleted.
        foreach ($this->subscriptions($email) as $row) {
            $count += DB::table(SubscriptionStateHandler::TABLE)->where('id', $row->id)->delete();
        }

        foreach ($this->rows($email, $externalIds) as $row) {
            $payload = self::minimise(json_decode($row->payload, true, 64, JSON_THROW_ON_ERROR));

            $count += DB::table(self::TABLE)->where('id', $row->id)->whereNull('erased_at')->update([
                'payload' => json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'erased_at' => $now, 'erasure_id' => $erasureId === null || $erasureId === '' ? null : mb_substr($erasureId, 0, 64),
                'updated_at' => $now,
            ]);
        }

        return $count;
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
     * The subject's subscription state rows. Only a connection that has a subscriber secret can have any.
     *
     * @return list<object>
     */
    private function subscriptions(?string $email): array
    {
        $email = self::email($email);

        if ($email === null || $this->keys === null || !DB::getSchemaBuilder()->hasTable(SubscriptionStateHandler::TABLE)) {
            return [];
        }

        $found = [];

        foreach (DB::table(SubscriptionStateHandler::TABLE)->distinct()->pluck('connection_id') as $connectionId) {
            try {
                $key = $this->keys->find($this->keys->connection((string) $connectionId), $email);
            } catch (\Elcreator\aFina\Connections\ConnectionException) {
                continue; // a deleted connection took its secret: those rows cannot be tied to anyone
            }

            if ($key !== null) {
                array_push($found, ...DB::table(SubscriptionStateHandler::TABLE)->where('connection_id', $connectionId)->where('subscriber_key', $key)->get()->all());
            }
        }

        return $found;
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
                $payload = json_decode($row->payload, true);
                $rowEmail = is_array($payload) && is_string($payload['email'] ?? null) ? self::email($payload['email']) : null;

                if (($email !== null && $rowEmail === $email) || isset($ids[$row->kofi_transaction_id])) {
                    $found[] = $row;
                }
            }
        });

        return $found;
    }
}
