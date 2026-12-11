<?php

namespace Elcreator\aFinaKoFi\Console;

use Elcreator\aFinaKoFi\Subscriptions\SubscriberKeys;
use Elcreator\aFinaKoFi\Subscriptions\SubscriptionStateHandler;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Events\EventPublisher;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Marks subscriptions lapsed once no renewal payment arrived within the grace period; scheduled hourly. */
class LapseSubscriptionsCommand extends Command
{
    protected $signature = 'afinakofi:lapse-subscriptions';

    protected $description = 'Mark Ko-fi subscriptions lapsed when no payment arrived within subscriptions.grace_days after the period end.';

    public function handle(): int
    {
        $grace = max(0, (int) $this->laravel['config']->get('cms.settings.aFinaKoFi.subscriptions.grace_days', SubscriptionStateHandler::DEFAULT_GRACE_DAYS));
        $handler = new SubscriptionStateHandler(new SubscriberKeys($this->laravel->make(ConnectionRepository::class)), $this->laravel->make(EventPublisher::class), $grace);
        $lapsed = 0;

        DB::table(SubscriptionStateHandler::TABLE)->where('status', 'active')->where('period_end', '<', time() - $grace * 86400)
            ->orderBy('id')->chunkById(200, function ($rows) use ($handler, &$lapsed): void {
                foreach ($rows as $row) {
                    $lapsed += $handler->lapse($row) ? 1 : 0;
                }
            });

        $this->info(sprintf('[afinakofi:lapse-subscriptions] %d subscriptions lapsed.', $lapsed));

        return self::SUCCESS;
    }
}
