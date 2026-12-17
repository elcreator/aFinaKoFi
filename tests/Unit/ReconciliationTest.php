<?php

use Elcreator\aFina\Events\SubscriptionRegistry;
use Elcreator\aFina\Facts\DatabaseFactRegistry;
use Elcreator\aFina\Outbox\OutboxPublisher;
use Elcreator\aFinaKoFi\Connection\KofiConnector;
use Elcreator\aFinaKoFi\Payments\PaymentFactHandler;
use Elcreator\aFinaKoFi\Reconciliation\ExportReader;
use Elcreator\aFinaKoFi\Reconciliation\Reconciler;
use Elcreator\aFinaKoFi\Webhooks\KofiEvent;
use Illuminate\Support\Facades\DB;

const KOFI_CSV_TX1 = 'aaaa0001-0000-4000-8000-000000000001';

beforeEach(function () {
    $this->app = kofiBoot();
    $this->repo = kofiRepository();
    $this->connection = kofiConnection($this->repo);
    $this->handler = new PaymentFactHandler(new DatabaseFactRegistry(), new OutboxPublisher(new SubscriptionRegistry(), 'eu'), fn () => 1_800_000_000);
    $this->reconciler = new Reconciler($this->handler, fn () => 1_800_000_000);
    $this->export = (new ExportReader())->read(kofiPath('tests/Fixtures/export.csv'));
    $this->run = fn (?array $export = null, bool $dry = false) => $this->reconciler->run($this->connection, 'live', $export ?? $this->export, $dry);
});

it('reads the export, skipping test sends and unknown types, and keeps no personal columns', function () {
    expect($this->export['error'])->toBeNull()
        ->and(array_column($this->export['rows'], 'family'))->toBe(['donation', 'subscription', 'shop_order'])
        ->and($this->export['skipped'])->toBe(['test_transaction' => 1, 'unknown_type' => 1])
        ->and(array_keys($this->export['rows'][0]))->toBe(['txid', 'family', 'amount', 'currency', 'time']);
});

it('reads the type names Ko-fi shows in its own pages', function () {
    $file = sys_get_temp_dir() . '/kofi-types-' . uniqid() . '.csv';
    file_put_contents($file, "TransactionId,TransactionType,Amount,Currency\n"
        . "aaaa0002-0000-4000-8000-000000000001,Shop item,5.00,EUR\n"
        . "aaaa0002-0000-4000-8000-000000000002,Membership,3.00,EUR\n"
        . "aaaa0002-0000-4000-8000-000000000003,Commission,9.00,EUR\n");

    expect(array_column((new ExportReader())->read($file)['rows'], 'family'))->toBe(['shop_order', 'subscription', 'commission']);
    unlink($file);
});

it('refuses an export without the needed columns', function () {
    $file = sys_get_temp_dir() . '/kofi-bad-' . uniqid() . '.csv';
    file_put_contents($file, "Foo,Bar\n1,2\n");

    expect((new ExportReader())->read($file)['error'])->toBe('missing_column_txid')
        ->and((new ExportReader())->read($file . '.none')['error'])->toBe('unreadable');
    unlink($file);
});

it('reads the same rows whatever the column order', function () {
    $file = sys_get_temp_dir() . '/kofi-order-' . uniqid() . '.csv';
    $out = fopen($file, 'wb');

    foreach (file(kofiPath('tests/Fixtures/export.csv'), FILE_IGNORE_NEW_LINES) as $line) {
        fputcsv($out, array_reverse(str_getcsv($line, ',', '"', '')), ',', '"', '');
    }

    fclose($out);

    expect((new ExportReader())->read($file))->toBe($this->export);
    unlink($file);
});

it('refuses an export where two columns match one field instead of picking one by position', function (string $header, string $error) {
    $file = sys_get_temp_dir() . '/kofi-ambiguous-' . uniqid() . '.csv';
    file_put_contents($file, $header . "\n");
    $export = (new ExportReader())->read($file);

    expect($export['error'])->toBe($error)->and($export['rows'])->toBe([]);
    unlink($file);
})->with([
    'net before gross' => ['TransactionId,Type,Currency,Received,Total', 'ambiguous_column_amount'],
    'gross before net' => ['TransactionId,Type,Currency,Total,Received', 'ambiguous_column_amount'],
    'repeated header' => ['TransactionId,Type,Currency,Amount,Currency', 'ambiguous_column_currency'],
    'two times' => ['TransactionId,Type,Currency,Amount,Date,Timestamp', 'ambiguous_column_time'],
]);

it('records a payment whose webhook was missed once, with evidence import', function () {
    $report = ($this->run)();

    expect($report['created'])->toBe(3)->and($report['skipped'])->toBe(2)
        ->and(DB::table('afina_facts')->count())->toBe(3)
        ->and(DB::table('afina_facts')->where('evidence_ref', 'import')->count())->toBe(3)
        ->and(DB::table('afina_events')->count())->toBe(3)
        ->and(DB::table('afina_facts')->orderBy('id')->first()->receipt_id)->toBe('donation:' . KOFI_CSV_TX1 . ':captured');
});

it('repeats as existing, and a late webhook adds no second fact', function () {
    ($this->run)();
    $again = ($this->run)();
    $this->handler->handle($this->connection, KofiEvent::fromPayload(kofiFixture('single-tip', ['kofi_transaction_id' => KOFI_CSV_TX1, 'amount' => '3.00', 'currency' => 'USD'])), 'live');

    expect($again['created'])->toBe(0)->and($again['existing'])->toBe(3)
        ->and(DB::table('afina_facts')->count())->toBe(3)
        ->and(DB::table('afina_events')->count())->toBe(3);
});

it('keeps an export row for a payment a webhook already recorded as existing', function () {
    $this->handler->handle($this->connection, KofiEvent::fromPayload(kofiFixture('single-tip', ['kofi_transaction_id' => KOFI_CSV_TX1, 'amount' => '3.00', 'currency' => 'USD'])), 'live');
    $report = ($this->run)();

    expect($report['created'])->toBe(2)->and($report['existing'])->toBe(1)
        ->and(DB::table('afina_facts')->where('receipt_id', 'like', '%' . KOFI_CSV_TX1 . '%')->value('evidence_ref'))->toBe('');
});

it('reports amount differences and facts missing from the export without correcting anything', function () {
    $this->handler->handle($this->connection, KofiEvent::fromPayload(kofiFixture('single-tip', ['kofi_transaction_id' => KOFI_CSV_TX1, 'amount' => '4.00', 'currency' => 'USD'])), 'live');
    $this->handler->handle($this->connection, KofiEvent::fromPayload(kofiFixture('single-tip', ['kofi_transaction_id' => 'only-webhook', 'amount' => '2.00', 'currency' => 'USD', 'timestamp' => '2026-12-02T12:00:00Z'])), 'live');
    $before = DB::table('afina_facts')->count();
    $report = ($this->run)();

    expect($report['mismatched'])->toBe([KOFI_CSV_TX1])
        ->and($report['missing_in_export'])->toBe(['only-webhook'])
        ->and(DB::table('afina_facts')->count())->toBe($before + 2)
        ->and(DB::table('afina_facts')->where('state', 'quarantined')->count())->toBe(0)
        ->and(json_decode(DB::table('afina_facts')->where('receipt_id', 'like', '%' . KOFI_CSV_TX1 . '%')->value('money'), true)['amount_minor'])->toBe(400);
});

it('records nothing on a dry run', function () {
    expect(($this->run)(null, true)['created'])->toBe(3)->and(DB::table('afina_facts')->count())->toBe(0)
        ->and(Reconciler::last($this->connection))->toBeNull();
});

it('shows differences as a health warning that does not fail the connection', function () {
    $connector = new KofiConnector($this->repo, fn () => 'https://s.test', fn () => true);
    expect($connector->health($this->connection)['checks'])->not->toHaveKey('reconciliation');

    $this->handler->handle($this->connection, KofiEvent::fromPayload(kofiFixture('single-tip', ['kofi_transaction_id' => 'only-webhook', 'amount' => '2.00', 'currency' => 'USD', 'timestamp' => '2026-12-02T12:00:00Z'])), 'live');
    ($this->run)();
    $report = $connector->health($this->connection);

    expect($report['checks']['reconciliation'])->toBe('warning')->and($report['ok'])->toBeTrue();
});

it('stores counts and ids only', function () {
    ($this->run)();
    $row = Reconciler::last($this->connection);

    expect($row->created)->toBe(3)->and($row->missing)->toBe(0)
        ->and($row->details)->not->toContain('Jo Example')->not->toContain('Thanks');
});
