<?php

namespace Elcreator\aFinaKoFi\Subscriptions;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Connections\ConnectionException;
use Elcreator\aFina\Events\EventPublisher;
use Elcreator\aFina\Events\IntegrationEvent;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFinaKoFi\Webhooks\KofiEvent;
use Elcreator\aFinaKoFi\Webhooks\KofiEventHandler;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Ko-fi never reports a cancellation, so a subscription is active while payments keep arriving: until
 * the last payment plus one month plus `subscriptions.grace_days`. A later payment, even a late one,
 * makes it active again. State is an entitlement, never money. Only the opaque subscriber key, tier and
 * dates are stored. Idempotent: payment times only move forward (max), a redelivery changes nothing.
 */
final class SubscriptionStateHandler implements KofiEventHandler
{
    public const TABLE = 'kofi_subscriptions';
    public const ACTIVITY_TABLE = 'kofi_activity';
    public const APPLIED_TABLE = 'kofi_applied_transactions';
    public const ERASED_TABLE = 'kofi_erased_subscribers';
    public const EVENT_TYPE = 'SupportStatusChanged';
    public const DEFAULT_GRACE_DAYS = 3;

    /** @param \Closure(): int|null $clock unix time, injectable for tests */
    public function __construct(
        private SubscriberKeys $keys,
        private EventPublisher $publisher,
        private int $graceDays = self::DEFAULT_GRACE_DAYS,
        private ?\Closure $clock = null,
    ) {
    }

    /** One month on, clamped to the month's last day (31 Jan -> 28/29 Feb), in UTC. */
    public static function periodEnd(int $paidAt): int
    {
        $from = (new \DateTimeImmutable('@' . $paidAt));
        $day = (int) $from->format('j');
        $first = $from->modify('first day of next month');

        return $first->modify('+' . (min($day, (int) $first->format('t')) - 1) . ' days')->getTimestamp();
    }

    public static function lapsesAfter(int $periodEnd, int $graceDays): int
    {
        return $periodEnd + max(0, $graceDays) * 86400;
    }

    public function handle(Connection $connection, KofiEvent $event, string $environment): void
    {
        if ($event->problem !== null) {
            return; // the payment handler refuses it; nothing to track
        }

        // A dashboard test send shares one fake payer: it must not become a live subscriber.
        if ($event->test && $environment === 'live') {
            return;
        }

        DB::transaction(function () use ($connection, $event, $environment) {
            $this->touchActivity($connection->id(), $environment);

            $email = $event->data['email'] ?? null;

            if ($event->family === 'subscription' && ($event->data['is_subscription_payment'] ?? false) === true
                && is_string($email) && SubscriberKeys::normalise($email) !== '') {
                $subscriber = $this->keys->forEmail($connection, $email);

                if ($this->firstTime($connection->id(), $environment, $event, $subscriber)) {
                    $this->apply($connection, $environment, $subscriber, $event);
                }
            }
        });
    }

    /**
     * A transaction id counts once, whatever message id or email a redelivery carries. Test sends share one id.
     * The row keeps the subscriber key, so subject requests by transaction id outlive the event scrub.
     */
    private function firstTime(string $connectionId, string $environment, KofiEvent $event, string $subscriber): bool
    {
        if ($event->test || $event->transactionId === null) {
            return true;
        }

        return DB::table(self::APPLIED_TABLE)->insertOrIgnore([
            'connection_id' => $connectionId, 'environment' => $environment, 'transaction_id' => $event->transactionId,
            'subscriber_key' => $subscriber,
        ]) > 0;
    }

    private function now(): int
    {
        return $this->clock === null ? time() : ($this->clock)();
    }

    private function touchActivity(string $connectionId, string $environment): void
    {
        $key = ['connection_id' => $connectionId, 'environment' => $environment];
        $now = $this->now();

        if (DB::table(self::ACTIVITY_TABLE)->where($key)->exists()) {
            DB::table(self::ACTIVITY_TABLE)->where($key)->where('last_event_at', '<', $now)->update(['last_event_at' => $now]);
            // Any event re-arms a dismissed silence warning.
            DB::table(self::ACTIVITY_TABLE)->where($key)->whereNotNull('silence_dismissed_for')->update(['silence_dismissed_for' => null]);

            return;
        }

        try {
            DB::table(self::ACTIVITY_TABLE)->insert($key + ['last_event_at' => $now]);
        } catch (QueryException) {
            // A concurrent delivery created the row first.
        }
    }

    private function apply(Connection $connection, string $environment, string $subscriber, KofiEvent $event, bool $retried = false): void
    {
        $time = is_string($event->data['timestamp'] ?? null) ? strtotime($event->data['timestamp']) : false;
        $paidAt = $time === false || $time <= 0 ? $this->now() : $time;
        $tier = $this->tier($event->data['tier_name'] ?? null);
        $key = ['connection_id' => $connection->id(), 'environment' => $environment, 'subscriber_key' => $subscriber];
        $row = DB::table(self::TABLE)->where($key)->lockForUpdate()->first();

        if ($row === null) {
            $state = $this->state($paidAt);
            $new = $key + [
                'subscription_id' => IntegrationEvent::newId(), 'tier_name' => $tier, 'first_payment_at' => $paidAt,
                'last_payment_at' => $paidAt, 'period_end' => $state['period_end'], 'status' => $state['status'],
                'revision' => 1, 'created_at' => now(), 'updated_at' => now(),
            ];

            try {
                DB::table(self::TABLE)->insert($new);
            } catch (UniqueConstraintViolationException $e) {
                if ($retried) {
                    throw $e;
                }

                $this->apply($connection, $environment, $subscriber, $event, true);

                return;
            }

            // A first payment already past its period is stored, but nothing was ever active to announce.
            if ($state['status'] === 'active') {
                $this->publish($connection, $environment, (object) $new, null, $paidAt);
            }

            return;
        }

        $last = max((int) $row->last_payment_at, $paidAt);
        $newest = $paidAt >= (int) $row->last_payment_at;
        $state = $this->state($last);
        $tierNow = $newest && $tier !== null ? $tier : $row->tier_name;
        $changed = $state['status'] !== $row->status || $tierNow !== $row->tier_name || $state['period_end'] !== (int) $row->period_end;
        $revision = (int) $row->revision + ($changed ? 1 : 0);

        DB::table(self::TABLE)->where($key)->update([
            'tier_name' => $tierNow, 'first_payment_at' => min((int) $row->first_payment_at, $paidAt), 'last_payment_at' => $last,
            'period_end' => $state['period_end'], 'status' => $state['status'], 'revision' => $revision, 'updated_at' => now(),
        ]);

        if ($changed) {
            $this->publish($connection, $environment, (object) ['subscription_id' => $row->subscription_id, 'tier_name' => $tierNow,
                'status' => $state['status'], 'period_end' => $state['period_end'], 'revision' => $revision], $row->status, $paidAt);
        }
    }

    /** @return array{status: string, period_end: int} */
    private function state(int $lastPaymentAt): array
    {
        $end = self::periodEnd($lastPaymentAt);

        return ['period_end' => $end, 'status' => self::lapsesAfter($end, $this->graceDays) >= $this->now() ? 'active' : 'lapsed'];
    }

    private function tier(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? mb_substr(trim($value), 0, 191) : null;
    }

    /** Moves an active row past its grace to lapsed; used by the scheduled command. */
    public function lapse(object $row): bool
    {
        return DB::transaction(function () use ($row): bool {
            $fresh = DB::table(self::TABLE)->where('id', $row->id)->lockForUpdate()->first();

            if ($fresh === null || $fresh->status !== 'active' || self::lapsesAfter((int) $fresh->period_end, $this->graceDays) >= $this->now()) {
                return false;
            }

            $revision = (int) $fresh->revision + 1;
            DB::table(self::TABLE)->where('id', $fresh->id)->update(['status' => 'lapsed', 'revision' => $revision, 'updated_at' => now()]);
            $fresh->status = 'lapsed';
            $fresh->revision = $revision;
            $this->announce($fresh, 'active', $this->now());

            return true;
        });
    }

    private function announce(object $row, ?string $previous, int $occurredAt): void
    {
        try {
            $connection = $this->keys->connection($row->connection_id);
        } catch (ConnectionException) {
            return; // the connection is gone: nobody to tell
        }

        $this->publish($connection, (string) $row->environment, $row, $previous, $occurredAt);
    }

    private function publish(Connection $connection, string $environment, object $state, ?string $previous, int $occurredAt): void
    {
        // A test-environment connection keeps its state apart and never announces it.
        if ($environment !== 'live') {
            return;
        }

        $occurred = Timestamp::format((new \DateTimeImmutable())->setTimestamp($occurredAt));
        $payload = array_filter([
            'subscription_id' => $state->subscription_id,
            'kind' => 'membership',
            'status' => $state->status,
            'previous_status' => $previous,
            'level_name' => $state->tier_name,
            'duration_type' => 'month',
            'current_period_end' => Timestamp::format((new \DateTimeImmutable())->setTimestamp((int) $state->period_end)),
            'revision' => (int) $state->revision,
        ], static fn ($v) => $v !== null);

        $this->publisher->publish(new IntegrationEvent(
            IntegrationEvent::newId(),
            self::EVENT_TYPE,
            1,
            'kofi',
            'subscription',
            $connection->id() . ':' . $state->subscription_id,
            $connection->id(),
            $occurred,
            max($occurred, Timestamp::format((new \DateTimeImmutable())->setTimestamp($this->now()))),
            IntegrationEvent::newId(),
            null,
            $payload,
        ));
    }
}
