<?php

namespace Elcreator\aFinaKoFi\Webhooks;

use Carbon\Carbon;
use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionException;
use Elcreator\aFina\Connections\ConnectionRepository;
use Illuminate\Support\Facades\DB;

/**
 * `afina_kofi_events`: every accepted event, token removed, `pending` until a handler has processed
 * it; an authentic one that cannot be processed is kept as `quarantined`. A row is marked processed only after the handler returns, so a crash leaves it pending; the
 * handler contract is idempotent.
 */
final class KofiEventStore
{
    private const TABLE = 'afina_kofi_events';

    /** Keeps the event once per connection and message; a redelivery leaves the stored row as it is. */
    public function keep(Connection $connection, KofiEvent $event, string $environment): void
    {
        $this->insert($connection, $event, $environment, (string) $event->dedupKey, 'pending');
    }

    /**
     * Keeps an authentic event that cannot be processed, for recovery: Ko-fi got 200 and will not
     * resend it, and aFina stores no body by default. Keyed on the payload, so it never takes the
     * key of a valid event under the same message id.
     */
    public function quarantine(Connection $connection, KofiEvent $event, string $environment): void
    {
        $this->insert($connection, $event, $environment, 'q:' . hash('sha256', self::encode($event->data)), 'quarantined');
    }

    private function insert(Connection $connection, KofiEvent $event, string $environment, string $dedupKey, string $status): void
    {
        $now = Carbon::now();

        DB::table(self::TABLE)->insertOrIgnore([
            'connection_id' => $connection->id(), 'dedup_key' => $dedupKey,
            'environment' => $environment, 'type' => $event->type,
            'message_id' => (string) $event->messageId, 'kofi_transaction_id' => (string) $event->transactionId,
            'payload' => self::encode($event->data),
            'status' => $status, 'received_at' => $now, 'created_at' => $now, 'updated_at' => $now,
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
     * was installed. Returns how many were processed.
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

                $this->handle($row, $connection, $handler);

                if (++$done >= $limit) {
                    break 2;
                }
            }
        }

        return $done;
    }

    private function handle(object $row, Connection $connection, KofiEventHandler $handler): void
    {
        $handler->handle($connection, KofiEvent::fromPayload(json_decode($row->payload, true, 64, JSON_THROW_ON_ERROR)), $row->environment);

        DB::table(self::TABLE)->where('id', $row->id)->where('status', 'pending')
            ->update(['status' => 'processed', 'processed_at' => Carbon::now(), 'updated_at' => Carbon::now()]);
    }
}
