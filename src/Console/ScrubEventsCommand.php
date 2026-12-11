<?php

namespace Elcreator\aFinaKoFi\Console;

use Carbon\Carbon;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFinaKoFi\Subscriptions\SubscriberKeys;
use Elcreator\aFinaKoFi\Webhooks\KofiEventStore;
use Illuminate\Console\Command;

/** Removes the personal fields of processed events after the retention period; scheduled hourly. */
class ScrubEventsCommand extends Command
{
    public const DEFAULT_DAYS = 30;

    protected $signature = 'afinakofi:scrub-events {--limit=500 : Most events to scrub per batch}';

    protected $description = 'Remove supporter details from processed Ko-fi events older than events.scrub_processed_after_days.';

    public function handle(): int
    {
        $days = max(1, (int) $this->laravel['config']->get('cms.settings.aFinaKoFi.events.scrub_processed_after_days', self::DEFAULT_DAYS));
        $limit = max(1, (int) $this->option('limit'));
        $store = new KofiEventStore(null, $this->laravel->bound(ConnectionRepository::class) ? new SubscriberKeys($this->laravel->make(ConnectionRepository::class)) : null);
        $before = Carbon::now()->subDays($days);
        $total = 0;

        do {
            $scrubbed = $store->scrubProcessed($before, $limit);
            $total += $scrubbed;
        } while ($scrubbed === $limit);

        $this->info(sprintf('[afinakofi:scrub-events] scrubbed %d events older than %d days.', $total, $days));

        return self::SUCCESS;
    }
}
