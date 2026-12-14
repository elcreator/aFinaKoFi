<?php

namespace Elcreator\aFinaKoFi\Reconciliation;

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Events\Timestamp;
use Elcreator\aFina\Facts\CanonicalFactResult;
use Elcreator\aFinaKoFi\Payments\PaymentFactHandler;
use Elcreator\aFinaKoFi\Webhooks\KofiEvent;
use Elcreator\aFinaKoFi\Webhooks\KofiEventStore;
use Illuminate\Support\Facades\DB;

/**
 * Compares exported payments with the recorded facts. A payment the export has and no fact has becomes a fact
 * with evidence `import`; one already recorded stays as it is, so a repeated import and a late webhook add
 * nothing. Differences (amount or currency, or a fact inside the export's period that the export lacks) are
 * only reported, never corrected. The report holds transaction ids and counts, no personal data.
 */
final class Reconciler
{
    public const TABLE = 'kofi_reconciliations';

    public function __construct(private PaymentFactHandler $facts, private ?\Closure $clock = null)
    {
    }

    /**
     * @param array{rows: list<array<string, mixed>>, skipped: array<string, int>} $export from ExportReader
     * @return array<string, mixed> the stored report
     */
    public function run(Connection $connection, string $environment, array $export, bool $dryRun = false): array
    {
        $report = ['rows' => count($export['rows']), 'created' => 0, 'existing' => 0, 'skipped' => array_sum($export['skipped']), 'skipped_reasons' => $export['skipped'], 'mismatched' => [], 'missing_in_export' => [], 'dry_run' => $dryRun];
        $seen = [];
        $times = [];

        foreach ($export['rows'] as $row) {
            $seen[$row['txid']] = true;
            $row['time'] === null || $times[] = $row['time'];
            $money = $this->money($row);

            if ($money === null) {
                $report['skipped']++;
                $report['skipped_reasons']['invalid_amount'] = ($report['skipped_reasons']['invalid_amount'] ?? 0) + 1;

                continue;
            }

            $fact = DB::table('afina_event_aliases as a')->join('afina_facts as f', 'f.fact_id', '=', 'a.fact_id')
                ->where('a.provider', PaymentFactHandler::PROVIDER)->where('a.environment', $environment)->where('a.kind', PaymentFactHandler::CAPTURED)
                ->where('a.alias_type', PaymentFactHandler::ALIAS)->where('a.alias_value', $row['txid'])
                ->where('f.account_key', $connection->accountKey())->where('f.state', 'verified')->select('f.money')->first();

            if ($fact !== null) {
                $stored = json_decode($fact->money, true);

                if (($stored['amount_minor'] ?? null) === $money->amount_minor && ($stored['currency'] ?? null) === $money->currency) {
                    $report['existing']++;
                } else {
                    $report['mismatched'][] = $row['txid'];
                }

                continue;
            }

            if ($dryRun) {
                $report['created']++;

                continue;
            }

            $event = KofiEvent::fromPayload(['type' => $this->type($row['family']), 'message_id' => 'import-' . $row['txid'], 'kofi_transaction_id' => $row['txid'],
                'amount' => $row['amount'], 'currency' => $row['currency']] + ($row['time'] === null ? [] : ['timestamp' => gmdate('Y-m-d\TH:i:s\Z', $row['time'])]));
            $status = $this->facts->import($connection, $event, $environment);

            if ($status === CanonicalFactResult::CREATED) {
                $report['created']++;
            } elseif ($status === CanonicalFactResult::EXISTING) {
                $report['existing']++;
            } else {
                $report['mismatched'][] = $row['txid'];
            }
        }

        // Only inside the period the export covers: older or newer facts say nothing about its completeness.
        if (count($times) === count($export['rows']) && $times !== []) {
            $from = Timestamp::format((new \DateTimeImmutable())->setTimestamp(min($times)));
            $to = Timestamp::format((new \DateTimeImmutable())->setTimestamp(max($times) + 1));

            $recorded = DB::table('afina_event_aliases as a')->join('afina_facts as f', 'f.fact_id', '=', 'a.fact_id')
                ->where('a.provider', PaymentFactHandler::PROVIDER)->where('a.environment', $environment)->where('a.kind', PaymentFactHandler::CAPTURED)
                ->where('a.alias_type', PaymentFactHandler::ALIAS)->where('f.account_key', $connection->accountKey())->where('f.state', 'verified')
                ->where('f.occurred_at', '>=', Timestamp::parse($from)?->format('Y-m-d H:i:s.v'))->where('f.occurred_at', '<', Timestamp::parse($to)?->format('Y-m-d H:i:s.v'))
                ->pluck('a.alias_value');

            foreach ($recorded as $txid) {
                isset($seen[$txid]) || $report['missing_in_export'][] = (string) $txid;
            }
        }

        $report['mismatched'] = array_slice($report['mismatched'], 0, 200);
        $report['missing_in_export'] = array_slice($report['missing_in_export'], 0, 200);

        if (!$dryRun) {
            DB::table(self::TABLE)->updateOrInsert(
                ['connection_id' => $connection->id(), 'environment' => $environment],
                ['ran_at' => $this->now(), 'created' => $report['created'], 'existing' => $report['existing'], 'skipped' => $report['skipped'],
                    'mismatched' => count($report['mismatched']), 'missing' => count($report['missing_in_export']), 'details' => json_encode($report)],
            );
        }

        return $report;
    }

    /** The last stored report of a connection: counts, or null when no import ran. */
    public static function last(Connection $connection): ?object
    {
        return DB::table(self::TABLE)->where(['connection_id' => $connection->id(), 'environment' => $connection->environment()])->first();
    }

    /** @param array<string, mixed> $row */
    private function money(array $row): ?\Elcreator\aFina\Events\Money
    {
        try {
            return PaymentFactHandler::money($row['amount'], $row['currency']);
        } catch (\Elcreator\aFina\Webhooks\UnprocessableWebhookException) {
            return null;
        }
    }

    private function type(string $family): string
    {
        return (string) array_search($family, ['Tip' => 'donation', 'Subscription' => 'subscription', 'Commission' => 'commission', 'Shop Order' => 'shop_order'], true);
    }

    private function now(): int
    {
        return $this->clock === null ? time() : ($this->clock)();
    }
}
