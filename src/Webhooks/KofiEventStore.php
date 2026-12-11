<?php

namespace Elcreator\aFinaKoFi\Webhooks;

use Carbon\Carbon;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionException;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Webhooks\UnprocessableWebhookException;
use Elcreator\aFinaKoFi\Privacy\KofiSubjectData;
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

    private int $maxAttempts;

    public function __construct(?int $maxAttempts = null)
    {
        $config = Container::getInstance()->bound('config') ? Container::getInstance()->make('config') : null;
        $this->maxAttempts = max(1, $maxAttempts ?? (int) ($config?->get('cms.settings.aFinaKoFi.events.max_attempts', self::DEFAULT_MAX_ATTEMPTS) ?? self::DEFAULT_MAX_ATTEMPTS));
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

        if ($row !== null && $row->status === 'pending') {
            $this->handle($row, $connection, $handler);
        }
    }

    /**
     * Hands every pending event to the handler, oldest first, e.g. events accepted before a handler
     * was installed. A failing row is counted and passed over. Returns how many were processed.
     */
    public function drain(KofiEventHandler $handler, ConnectionRepository $connections, int $limit = 500): int
    {
        $done = 0;
        $last = 0;

        // Pages by id, so events of removed connections are passed over instead of filling every batch.
        while ($done < $limit) {
            $rows = DB::table(self::TABLE)->where('status', 'pending')->where('id', '>', $last)->orderBy('id')->limit($limit)->get();

            if ($rows->isEmpty()) {
                break;
            }

            foreach ($rows as $row) {
                $last = $row->id;

                try {
                    $connection = $connections->get($row->connection_id);
                } catch (ConnectionException) {
                    continue; // the connection was removed; its events stay for erasure, not processing
                }

                try {
                    $this->handle($row, $connection, $handler);
                } catch (\Throwable) {
                    continue; // counted on the row; quarantined once it keeps failing
                }

                if (++$done >= $limit) {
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
        DB::table(self::TABLE)->where('id', $row->id)->where('status', 'pending')->update([
            'attempts' => DB::raw('attempts + 1'), 'error' => $error,
            'status' => $quarantine ? 'quarantined' : 'pending', 'updated_at' => Carbon::now(),
        ]);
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
            $count += DB::table(self::TABLE)->where('id', $row->id)->whereNull('scrubbed_at')->update([
                'payload' => self::encode(KofiSubjectData::minimise(json_decode($row->payload, true, 64, JSON_THROW_ON_ERROR))),
                'scrubbed_at' => $now, 'updated_at' => $now,
            ]);
        }

        return $count;
    }

    /** @return array{pending: int, quarantined: int} */
    public function counts(string $connectionId): array
    {
        $counts = DB::table(self::TABLE)->where('connection_id', $connectionId)->whereIn('status', ['pending', 'quarantined'])
            ->groupBy('status')->selectRaw('status, count(*) as n')->pluck('n', 'status');

        return ['pending' => (int) ($counts['pending'] ?? 0), 'quarantined' => (int) ($counts['quarantined'] ?? 0)];
    }
}
