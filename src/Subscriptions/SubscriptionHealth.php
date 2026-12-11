<?php

namespace Elcreator\aFinaKoFi\Subscriptions;

use Elcreator\aFina\Connections\Connection;
use Illuminate\Support\Facades\DB;

/**
 * Subscriptions that were active (within their period end plus grace) when the last webhook arrived, and no webhook since for a
 * while: Ko-fi may have stopped delivering, or the token or address changed. The warning holds until any event
 * arrives, however long the outage, even after the lapse job marked every subscription lapsed, or until an operator
 * dismisses it; the next event re-arms it.
 */
final class SubscriptionHealth
{
    public const DEFAULT_SILENT_DAYS = 35;

    /** @param \Closure(): int|null $clock unix time, injectable for tests */
    public function __construct(
        private int $silentDays = self::DEFAULT_SILENT_DAYS,
        private ?\Closure $clock = null,
        private int $graceDays = SubscriptionStateHandler::DEFAULT_GRACE_DAYS,
    ) {
    }

    public function silent(Connection $connection): bool
    {
        if ($this->silentDays < 1) {
            return false;
        }

        $key = ['connection_id' => $connection->id(), 'environment' => $connection->environment()];
        $activity = DB::table(SubscriptionStateHandler::ACTIVITY_TABLE)->where($key)->first();
        // 0 is the placeholder a dismissal stores when no event was ever recorded.
        $last = $activity === null || (int) $activity->last_event_at === 0 ? null : (int) $activity->last_event_at;
        $now = $this->now();

        if ($activity !== null && $activity->silence_dismissed_for !== null
            && (int) $activity->silence_dismissed_for === (int) $activity->last_event_at) {
            return false;
        }

        if ($last !== null && $now - (int) $last <= $this->silentDays * 86400) {
            return false;
        }

        // Active at the last event (period end plus grace not yet passed), not at now, so a long outage does not
        // age every subscription out of the check after the lapse job ran.
        $since = ($last === null ? $now : (int) $last) - max(0, $this->graceDays) * 86400;

        return DB::table(SubscriptionStateHandler::TABLE)->where($key)
            ->where(fn ($q) => $q->where('status', 'active')->orWhere('period_end', '>=', $since))->exists();
    }

    /** Hides the warning until the connection's next event, which moves `last_event_at` and clears the dismissal. */
    public function dismiss(Connection $connection): void
    {
        $key = ['connection_id' => $connection->id(), 'environment' => $connection->environment()];
        $last = DB::table(SubscriptionStateHandler::ACTIVITY_TABLE)->where($key)->value('last_event_at');

        if ($last !== null) {
            DB::table(SubscriptionStateHandler::ACTIVITY_TABLE)->where($key)->update(['silence_dismissed_for' => (int) $last]);

            return;
        }

        DB::table(SubscriptionStateHandler::ACTIVITY_TABLE)->insertOrIgnore($key + ['last_event_at' => 0, 'silence_dismissed_for' => 0]);
    }

    private function now(): int
    {
        return $this->clock === null ? time() : ($this->clock)();
    }
}
