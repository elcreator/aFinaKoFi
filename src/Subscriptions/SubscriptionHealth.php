<?php

namespace Elcreator\aFinaKoFi\Subscriptions;

use Elcreator\aFina\Connections\Connection;
use Illuminate\Support\Facades\DB;

/**
 * Subscriptions that were active (or recently lapsed) when the last webhook arrived, and no webhook since for a
 * while: Ko-fi may have stopped delivering, or the token or address changed. The warning holds until any event
 * arrives, however long the outage, even after the lapse job marked every subscription lapsed.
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
        $last = DB::table(SubscriptionStateHandler::ACTIVITY_TABLE)->where($key)->max('last_event_at');
        $now = $this->now();

        if ($last !== null && $now - (int) $last <= $this->silentDays * 86400) {
            return false;
        }

        // Active at the last event (period end plus grace not yet passed), not at now, so a long outage does not
        // age every subscription out of the check after the lapse job ran.
        $since = ($last === null ? $now : (int) $last) - max(0, $this->graceDays) * 86400;

        return DB::table(SubscriptionStateHandler::TABLE)->where($key)
            ->where(fn ($q) => $q->where('status', 'active')->orWhere('period_end', '>=', $since))->exists();
    }

    private function now(): int
    {
        return $this->clock === null ? time() : ($this->clock)();
    }
}
