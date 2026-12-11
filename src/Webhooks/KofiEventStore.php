<?php

namespace Elcreator\aFinaKoFi\Webhooks;

use Carbon\Carbon;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionException;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Webhooks\UnprocessableWebhookException;
use Elcreator\aFinaKoFi\Privacy\KofiSubjectData;
use Elcreator\aFinaKoFi\Subscriptions\SubscriberKeys;
use Elcreator\aFinaKoFi\Subscriptions\SubscriptionStateHandler;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\DB;

/**
 * `afina_kofi_events`: every accepted event, token removed, `pending` until a handler has processed
 * it; an authentic one that cannot be processed is kept as `quarantined`. A row is marked processed only after the handler returns, so a crash leaves it pending; the
 * handler contract is idempotent. A row the handler refuses as unprocessable is quarantined at once;
 * one whose handler keeps failing is quarantined after `events.max_attempts`, so it never blocks the
 * rows behind it.
 */
final class KofiEventStore
{
    private const TABLE = 'afina_kofi_events';

    public const DEFAULT_MAX_ATTEMPTS = 5;

    public const DEFAULT_MAX_BACKOFF_MINUTES = 60;

    private int $maxAttempts;

    private int $maxBackoffMinutes;

    /** @param SubscriberKeys|null $keys lets the scrub keep the transaction-to-subscriber link of older rows */
    public function __construct(?int $maxAttempts = null, private ?SubscriberKeys $keys = null)
    {
        $config = Container::getInstance()->bound('config') ? Container::getInstance()->make('config') : null;
        $this->maxAttempts = max(1, $maxAttempts ?? (int) ($config?->get('cms.settings.aFinaKoFi.events.max_attempts', self::DEFAULT_MAX_ATTEMPTS) ?? self::DEFAULT_MAX_ATTEMPTS));
        $this->maxBackoffMinutes = max(1, (int) ($config?->get('cms.settings.aFinaKoFi.events.max_backoff_minutes', self::DEFAULT_MAX_BACKOFF_MINUTES) ?? self::DEFAULT_MAX_BACKOFF_MINUTES));
    }

    /** Keeps the event once per connection and message; a redelivery leaves the stored row as it is. */
    public function keep(Connection $connection, KofiEvent $event, string $environment): void
    {
        $this->insert($connection, $event, $environment, (string) $event->dedupKey, 'pending', null);
    }

    /**
     * Keeps an authentic event that cannot be processed, for recovery: Ko-fi got 200 and will not
     * resend it, and aFina stores no body by default. Keyed on the payload, so it never takes the
     * key of a valid event under the same message id.
     */
    public function quarantine(Connection $connection, KofiEvent $event, string $environment): void
    {
        $this->insert($connection, $event, $environment, 'q:' . hash('sha256', self::encode($event->data)), 'quarantined', $event->problem);
    }

    private function insert(Connection $connection, KofiEvent $event, string $environment, string $dedupKey, string $status, ?string $error): void
    {
        $now = Carbon::now();

        DB::table(self::TABLE)->insertOrIgnore([
            'connection_id' => $connection->id(), 'dedup_key' => $dedupKey,
            'environment' => $environment, 'type' => $event->type,
            'message_id' => (string) $event->messageId, 'kofi_transaction_id' => (string) $event->transactionId,
            'payload' => self::encode($event->data),
            'status' => $status, 'error' => $error, 'received_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    private static function encode(array $data): string
    {
        return json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** Hands the stored event to the handler unless it was already processed. */
    public function process(Connection $connection, string $dedupKey, KofiEventHandler $handler): void
    {
        $row = DB::table(self::TABLE)->where('connection_id', $connection->id())->where('dedup_key', $dedupKey)->first();

        // A row waiting out its retry pause is left for drain.
        if ($row !== null && $row->status === 'pending'
            && ($row->next_attempt_at === null || Carbon::parse($row->next_attempt_at)->lte(Carbon::now()))) {
            $this->handle($row, $connection, $handler);
        }
    }

    /**
     * Hands pending events to the handler, oldest first, e.g. events accepted before a handler was
     * installed. Rows still waiting out their retry pause are skipped. At most $limit rows are attempted;
     * a failing row counts and is passed over. Returns
     * how many were processed.
     */
    public function drain(KofiEventHandler $handler, ConnectionRepository $connections, int $limit = 500): int
    {
        $attempted = 0;
        $done = 0;
        $last = 0;
        $found = [];
        $removed = [];
        $now = Carbon::now();

        // Pages by id; events of a removed connection are left out of later pages, so they never fill a batch.
        while ($attempted < $limit) {
            $rows = DB::table(self::TABLE)->where('status', 'pending')->where('id', '>', $last)
                ->where(fn ($q) => $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', $now))
                ->when($removed !== [], fn ($q) => $q->whereNotIn('connection_id', array_keys($removed)))
                ->orderBy('id')->limit($limit - $attempted)->get();

            if ($rows->isEmpty()) {
                break;
            }

            foreach ($rows as $row) {
                $last = $row->id;

                if (isset($removed[$row->connection_id])) {
                    continue;
                }

                try {
                    $connection = $found[$row->connection_id] ??= $connections->get($row->connection_id);
                } catch (ConnectionException) {
                    $removed[$row->connection_id] = true; // its events stay for erasure, not processing
                    continue;
                }

                $attempted++;

                try {
                    $this->handle($row, $connection, $handler);
                    $done++;
                } catch (\Throwable) {
                    // counted on the row; quarantined once it keeps failing
                }

                if ($attempted >= $limit) {
                    break 2;
                }
            }
        }

        return $done;
    }

    private function handle(object $row, Connection $connection, KofiEventHandler $handler): void
    {
        try {
            $handler->handle($connection, KofiEvent::fromPayload(json_decode($row->payload, true, 64, JSON_THROW_ON_ERROR)), $row->environment);
        } catch (UnprocessableWebhookException $e) {
            $this->fail($row, preg_match('/^[a-z_]{1,64}\z/', $e->getMessage()) === 1 ? $e->getMessage() : 'unprocessable', true);

            throw $e;
        } catch (\Throwable $e) {
            $this->fail($row, 'handler_failed', (int) ($row->attempts ?? 0) + 1 >= $this->maxAttempts);

            throw $e;
        }

        DB::table(self::TABLE)->where('id', $row->id)->where('status', 'pending')
            ->update(['status' => 'processed', 'processed_at' => Carbon::now(), 'updated_at' => Carbon::now()]);
    }

    private function fail(object $row, string $error, bool $quarantine): void
    {
        $now = Carbon::now();
        $attempts = (int) ($row->attempts ?? 0) + 1;
        // 1, 2, 4... minutes, capped.
        $pause = min($this->maxBackoffMinutes, 2 ** min($attempts - 1, 20));

        DB::table(self::TABLE)->where('id', $row->id)->where('status', 'pending')->update([
            'attempts' => DB::raw('attempts + 1'), 'error' => $error,
            'status' => $quarantine ? 'quarantined' : 'pending', 'updated_at' => $now,
            'next_attempt_at' => $quarantine ? null : $now->copy()->addMinutes($pause),
        ]);
    }

    /**
     * Returns quarantined events to pending with a fresh attempt count. Test-environment events and
     * rows whose body was erased or scrubbed are left alone and reported, as they cannot be replayed.
     * Filters combine: ids and/or one connection; $all takes every quarantined row.
     *
     * @param list<int> $ids
     * @return array{requeued: int, skipped_erased: int, skipped_test: int}
     */
    public function requeue(array $ids, ?string $connectionId, bool $all, bool $dryRun = false): array
    {
        if ($ids === [] && $connectionId === null && !$all) {
            throw new \InvalidArgumentException('requeue needs a filter.');
        }

        $query = fn () => DB::table(self::TABLE)->where('status', 'quarantined')
            ->when($ids !== [], fn ($q) => $q->whereIn('id', $ids))
            ->when($connectionId !== null, fn ($q) => $q->where('connection_id', $connectionId));
        $replayable = fn () => $query()->whereNull('erased_at')->whereNull('scrubbed_at');
        $target = fn () => $replayable()->where('environment', '!=', 'test');

        $result = [
            'requeued' => 0,
            'skipped_erased' => $query()->where(fn ($q) => $q->whereNotNull('erased_at')->orWhereNotNull('scrubbed_at'))->count(),
            'skipped_test' => $replayable()->where('environment', 'test')->count(),
        ];

        $result['requeued'] = $dryRun
            ? $target()->count()
            : $target()->update(['status' => 'pending', 'attempts' => 0, 'next_attempt_at' => null, 'error' => null, 'updated_at' => Carbon::now()]);

        return $result;
    }

    /**
     * Retention: minimises the payload of processed rows received before $before, keeping the row,
     * so it still deduplicates a redelivery. Quarantined and pending rows keep their only copy.
     * Returns how many rows were scrubbed in this batch.
     */
    public function scrubProcessed(\DateTimeInterface $before, int $limit = 500): int
    {
        $rows = DB::table(self::TABLE)->where('status', 'processed')->whereNull('scrubbed_at')->whereNull('erased_at')
            ->where('received_at', '<', $before)->orderBy('id')->limit(max(1, $limit))->get();
        $now = Carbon::now();
        $count = 0;

        foreach ($rows as $row) {
            $payload = json_decode($row->payload, true, 64, JSON_THROW_ON_ERROR);
            $this->linkSubscriber($row, $payload);

            $count += DB::table(self::TABLE)->where('id', $row->id)->whereNull('scrubbed_at')->update([
                'payload' => self::encode(KofiSubjectData::minimise($payload)),
                'scrubbed_at' => $now, 'updated_at' => $now,
            ]);
        }

        return $count;
    }

    /**
     * Fills the subscriber key of a counted transaction from before the key was stored, while the email is
     * still there to compute it, and only while that subscription state exists. Never creates a connection secret. Which delivery was counted is not recorded, so
     * the key is filled only when every delivery of the transaction carries the same email and none lost it already.
     *
     * @param array<string, mixed> $payload
     */
    private function linkSubscriber(object $row, array $payload): void
    {
        $email = is_string($payload['email'] ?? null) ? KofiSubjectData::email($payload['email']) : null;

        if ($this->keys === null || $email === null || $row->kofi_transaction_id === null || $row->kofi_transaction_id === '') {
            return;
        }

        $applied = fn () => DB::table(SubscriptionStateHandler::APPLIED_TABLE)->where([
            'connection_id' => $row->connection_id, 'environment' => $row->environment, 'transaction_id' => $row->kofi_transaction_id,
        ])->whereNull('subscriber_key');

        if (!$applied()->exists()) {
            return;
        }

        $deliveries = DB::table(self::TABLE)->where([
            'connection_id' => $row->connection_id, 'environment' => $row->environment, 'kofi_transaction_id' => $row->kofi_transaction_id,
        ])->where('id', '!=', $row->id)->get(['payload', 'scrubbed_at', 'erased_at']);

        foreach ($deliveries as $delivery) {
            $other = json_decode((string) $delivery->payload, true);
            $other = is_array($other) && is_string($other['email'] ?? null) ? KofiSubjectData::email($other['email']) : null;

            if ($delivery->scrubbed_at !== null || $delivery->erased_at !== null || ($other !== null && $other !== $email)) {
                return;
            }
        }

        try {
            $key = $this->keys->find($this->keys->connection((string) $row->connection_id), $email);
        } catch (ConnectionException) {
            return; // a deleted connection took its secret
        }

        if ($key === null) {
            return;
        }

        $scope = ['connection_id' => $row->connection_id, 'environment' => $row->environment];

        // An erasure deletes the subscription row before it clears links and stores the digest: locking that row
        // waits out an erasure in flight, and the digest is re-checked in the same statement that links.
        DB::transaction(function () use ($applied, $scope, $key): void {
            if (DB::table(SubscriptionStateHandler::TABLE)->where($scope + ['subscriber_key' => $key])->lockForUpdate()->value('id') === null) {
                return;
            }

            $applied()->whereNotExists(fn ($erased) => $erased->selectRaw('1')->from(SubscriptionStateHandler::ERASED_TABLE)
                ->where($scope + ['key_digest' => SubscriberKeys::digest($key)]))->update(['subscriber_key' => $key]);
        });
    }

    /** @return array{pending: int, retrying: int, quarantined: int} pending = due now; retrying = waiting out a pause */
    public function counts(string $connectionId): array
    {
        $counts = DB::table(self::TABLE)->where('connection_id', $connectionId)->whereIn('status', ['pending', 'quarantined'])
            ->groupBy('status')->selectRaw('status, count(*) as n')->pluck('n', 'status');
        $retrying = (int) DB::table(self::TABLE)->where('connection_id', $connectionId)->where('status', 'pending')->where('next_attempt_at', '>', Carbon::now())->count();

        return [
            'pending' => max(0, (int) ($counts['pending'] ?? 0) - $retrying), 'retrying' => $retrying,
            'quarantined' => (int) ($counts['quarantined'] ?? 0),
        ];
    }
}
