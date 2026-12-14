<?php

namespace Elcreator\aFinaKoFi\Console;

use Elcreator\aFina\Connections\ConnectionException;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFinaKoFi\Connection\KofiConnector;
use Elcreator\aFinaKoFi\Payments\PaymentFactHandler;
use Elcreator\aFinaKoFi\Reconciliation\ExportReader;
use Elcreator\aFinaKoFi\Reconciliation\Reconciler;
use Illuminate\Console\Command;

/** Reconciles a Ko-fi transaction export (CSV) with the recorded facts; see docs/reconciliation.md. */
class ImportExportCommand extends Command
{
    protected $signature = 'afinakofi:import {connection : Connection id} {file : CSV export downloaded from Ko-fi} {--dry-run : Report only, record nothing}';

    protected $description = 'Record payments missing from the webhooks using a Ko-fi CSV export, and report differences.';

    public function handle(ConnectionRepository $connections, PaymentFactHandler $facts): int
    {
        try {
            $connection = $connections->get((string) $this->argument('connection'));
        } catch (ConnectionException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if ($connection->provider() !== KofiConnector::ID) {
            $this->error(__('aFinaKoFi::global.error_not_kofi'));

            return self::FAILURE;
        }

        $export = (new ExportReader())->read((string) $this->argument('file'));

        if ($export['error'] !== null) {
            $this->error(__('aFinaKoFi::global.import_failed', ['reason' => $export['error']]));

            return self::FAILURE;
        }

        $report = (new Reconciler($facts))->run($connection, $connection->environment(), $export, (bool) $this->option('dry-run'));
        $this->info(__('aFinaKoFi::global.import_done', ['rows' => $report['rows'], 'created' => $report['created'], 'existing' => $report['existing'], 'skipped' => $report['skipped']]));

        foreach (['mismatched', 'missing_in_export'] as $kind) {
            foreach ($report[$kind] as $txid) {
                $this->warn('[afinakofi:import] ' . $kind . ' ' . $txid);
            }
        }

        return self::SUCCESS;
    }
}
