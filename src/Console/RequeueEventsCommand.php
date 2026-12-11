<?php

namespace Elcreator\aFinaKoFi\Console;

use Elcreator\aFinaKoFi\Webhooks\KofiEventStore;
use Illuminate\Console\Command;

/** Returns quarantined events to pending so the drain retries them. */
class RequeueEventsCommand extends Command
{
    protected $signature = 'afinakofi:requeue {--id=* : Event row id} {--connection= : Connection id} {--all-quarantined : Every quarantined event} {--dry-run : Only count}';

    protected $description = 'Return quarantined Ko-fi events to pending with a fresh attempt count.';

    public function handle(): int
    {
        $ids = [];

        foreach ((array) $this->option('id') as $raw) {
            // Dropping a bad id would widen the requeue to the whole connection.
            if (!is_scalar($raw) || !preg_match('/^[1-9][0-9]*$/', trim((string) $raw))) {
                $this->error('[afinakofi:requeue] --id must be a positive integer.');

                return self::FAILURE;
            }

            $ids[] = (int) trim((string) $raw);
        }

        $connection = trim((string) $this->option('connection')) ?: null;
        $all = (bool) $this->option('all-quarantined');

        if ($ids === [] && $connection === null && !$all) {
            $this->error('[afinakofi:requeue] give --id, --connection or --all-quarantined.');

            return self::FAILURE;
        }

        $dry = (bool) $this->option('dry-run');
        $r = (new KofiEventStore())->requeue($ids, $connection, $all, $dry);
        $this->info(sprintf('[afinakofi:requeue] %s %d events.', $dry ? 'would requeue' : 'requeued', $r['requeued']));

        if ($r['skipped_erased'] > 0) {
            $this->warn(sprintf('[afinakofi:requeue] %d events not returned: their body was erased or scrubbed.', $r['skipped_erased']));
        }

        if ($r['skipped_test'] > 0) {
            $this->warn(sprintf('[afinakofi:requeue] %d test-environment events not returned.', $r['skipped_test']));
        }

        return self::SUCCESS;
    }
}
