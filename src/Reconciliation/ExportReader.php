<?php

namespace Elcreator\aFinaKoFi\Reconciliation;

use Elcreator\aFinaKoFi\Webhooks\KofiEvent;

/**
 * Reads a Ko-fi transaction export (CSV). Ko-fi's public documentation does not describe the export,
 * so every column name and value below is UNVERIFIED: headers are matched by name, case and punctuation
 * ignored, against the aliases in COLUMNS, and a row that does not fit is skipped and counted, never guessed.
 * Ko-fi support confirmed (2026-12-16) that the format is not fixed: columns may be added or reordered.
 * Only the columns listed there are read; names, emails, messages and addresses in the file are never looked at.
 */
final class ExportReader
{
    /** Normalised header (lowercase letters and digits) => field. UNVERIFIED guesses of Ko-fi's headers. */
    public const COLUMNS = [
        'transactionid' => 'txid', 'kofitransactionid' => 'txid', 'txid' => 'txid',
        'transactiontype' => 'type', 'type' => 'type',
        'received' => 'amount', 'amount' => 'amount', 'total' => 'amount',
        'currency' => 'currency',
        'datetimeutc' => 'time', 'datetime' => 'time', 'date' => 'time', 'timestamp' => 'time',
    ];

    /** Type text (UNVERIFIED, lowercase) => Ko-fi family; the webhook's own type names are accepted too. */
    public const TYPES = [
        'donation' => 'donation', 'tip' => 'donation', 'subscription' => 'subscription', 'membership' => 'subscription',
        'commission' => 'commission', 'shop order' => 'shop_order', 'shop' => 'shop_order', 'shoporder' => 'shop_order',
        // Ko-fi's stream alert feed names a shop sale 'Shop item'.
        'shop item' => 'shop_order', 'shopitem' => 'shop_order',
    ];

    /**
     * @return array{rows: list<array{txid: string, family: string, amount: string, currency: string, time: ?int}>, skipped: array<string, int>, error: ?string}
     */
    public function read(string $path): array
    {
        $out = ['rows' => [], 'skipped' => [], 'error' => null];
        $handle = is_file($path) ? @fopen($path, 'rb') : false;

        if ($handle === false) {
            $out['error'] = 'unreadable';

            return $out;
        }

        $first = fgets($handle);
        $first = $first === false ? '' : preg_replace('/^\xEF\xBB\xBF/', '', $first);
        $delimiter = substr_count($first, ';') > substr_count($first, ',') ? ';' : ',';
        $header = str_getcsv(rtrim($first, "\r\n"), $delimiter, '"', '');
        $map = [];

        foreach ($header as $index => $name) {
            $field = self::COLUMNS[preg_replace('/[^a-z0-9]/', '', strtolower((string) $name))] ?? null;

            if ($field === null) {
                continue;
            }

            // Ko-fi may add or reorder columns, so position must never decide which of two amounts is booked.
            if (isset($map[$field])) {
                $out['error'] = 'ambiguous_column_' . $field;
                fclose($handle);

                return $out;
            }

            $map[$field] = $index;
        }

        foreach (['txid', 'type', 'amount', 'currency'] as $required) {
            if (!isset($map[$required])) {
                $out['error'] = 'missing_column_' . $required;
                fclose($handle);

                return $out;
            }
        }

        while (($line = fgetcsv($handle, 0, $delimiter, '"', '')) !== false) {
            if ($line === [null]) {
                continue;
            }

            $get = static fn (string $f): string => isset($map[$f]) ? trim((string) ($line[$map[$f]] ?? '')) : '';
            $family = self::TYPES[strtolower($get('type'))] ?? KofiEvent::TYPES[$get('type')] ?? null;
            $time = $get('time') === '' ? false : strtotime($get('time') . (preg_match('/(Z|[+-]\d\d:?\d\d)$/i', $get('time')) === 1 ? '' : ' UTC'));
            $txid = $get('txid');

            $reason = match (true) {
                preg_match('/^[A-Za-z0-9._-]{1,100}\z/', $txid) !== 1 => 'bad_transaction_id',
                $family === null => 'unknown_type',
                default => null,
            };

            if ($reason === null && $txid === KofiEvent::TEST_TRANSACTION_ID) {
                $reason = 'test_transaction';
            }

            if ($reason !== null) {
                $out['skipped'][$reason] = ($out['skipped'][$reason] ?? 0) + 1;

                continue;
            }

            $out['rows'][] = ['txid' => $txid, 'family' => (string) $family, 'amount' => $get('amount'), 'currency' => strtoupper($get('currency')), 'time' => $time === false ? null : $time];
        }

        fclose($handle);

        return $out;
    }
}
