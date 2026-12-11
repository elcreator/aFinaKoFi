<?php

namespace Elcreator\aFinaKoFi\Subscriptions;

use Elcreator\aFina\Connections\Connection;
use Illuminate\Support\Facades\DB;

/** Active (or recently lapsed) subscriptions with no webhook for a while: Ko-fi may have stopped delivering, or the token or address changed. */
final class SubscriptionHealth
{
    public const DEFAULT_SILENT_DAYS = 35;

    /** A subscription that lapsed after its last payment still counts, so the default silence is reachable. */
    private const LAPSED_WINDOW_DAYS = 31;

    /** @param \Closure(): int|null $clock unix time, injectable for tests */
    public function __construct(private int $silentDays = self::DEFAULT_SILENT_DAYS, private ?\Closure $clock = null)
    {
    }

    public function silent(Connection $connection): bool
    {
        $key = ['connection_id' => $connection->id(), 'environment' => $connection->environment()];

        if ($this->silentDays < 1 || !DB::table(SubscriptionStateHandler::TABLE)->where($key)->where(fn ($q) => $q->where('status', 'active')->orWhere('last_payment_at', '>=', $this->now() - ($this->silentDays + self::LAPSED_WINDOW_DAYS) * 86400))->exists()) {
            return false;
        }

        $last = DB::table(SubscriptionStateHandler::ACTIVITY_TABLE)->where($key)->max('last_event_at');
        $now = $this->now();

        return $last === null || $now - (int) $last > $this->silentDays * 86400;
    }

    private function now(): int
    {
        return $this->clock === null ? time() : ($this->clock)();
    }
}
