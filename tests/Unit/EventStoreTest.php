<?php

use Elcreator\aFina\Connections\Connection;
use Elcreator\aFina\Webhooks\UnprocessableWebhookException;
use Elcreator\aFinaKoFi\Webhooks\KofiEvent;
use Elcreator\aFinaKoFi\Webhooks\KofiEventHandler;
use Elcreator\aFinaKoFi\Webhooks\KofiEventStore;
use Illuminate\Support\Facades\DB;

/** Fails for the listed message ids, with $failure, and records the rest. */
function kofiPickyHandler(array $failing, ?Throwable $failure = null): KofiEventHandler
{
    return new class ($failing, $failure) implements KofiEventHandler {
        public array $done = [];

        public function __construct(private array $failing, private ?Throwable $failure)
        {
        }

        public function handle(Connection $connection, KofiEvent $event, string $environment): void
        {
            if (in_array($event->messageId, $this->failing, true)) {
                throw $this->failure ?? new RuntimeException('database is down: jo.example@example.com');
            }

            $this->done[] = $event->messageId;
        }
    };
}

beforeEach(function () {
    $this->app = kofiBoot();
    $this->repo = kofiRepository();
    $this->connection = kofiConnection($this->repo);
    $this->store = new KofiEventStore(3);

    foreach (['m-1', 'm-2', 'm-3'] as $i => $id) {
        $this->store->keep($this->connection, KofiEvent::fromPayload(kofiFixture('single-tip', ['message_id' => $id, 'kofi_transaction_id' => 'tx-' . $i])), 'live');
    }

    $this->row = fn (string $id) => DB::table('afina_kofi_events')->where('message_id', $id)->first();
});

it('drains past a failing row and counts the attempt with a code, not the error text', function () {
    $handler = kofiPickyHandler(['m-1']);

    expect($this->store->drain($handler, $this->repo))->toBe(2)
        ->and($handler->done)->toBe(['m-2', 'm-3'])
        ->and(($this->row)('m-1')->status)->toBe('pending')
        ->and((int) ($this->row)('m-1')->attempts)->toBe(1)
        ->and(($this->row)('m-1')->error)->toBe('handler_failed')
        ->and(($this->row)('m-2')->status)->toBe('processed');
});

it('bounds a drain by attempted rows, failing ones included', function () {
    $handler = kofiPickyHandler(['m-1', 'm-2', 'm-3']);

    expect($this->store->drain($handler, $this->repo, 2))->toBe(0)
        ->and((int) ($this->row)('m-1')->attempts)->toBe(1)
        ->and((int) ($this->row)('m-2')->attempts)->toBe(1)
        ->and((int) ($this->row)('m-3')->attempts)->toBe(0);
});

it('does not count events of a removed connection toward the drain limit', function () {
    foreach (['m-4', 'm-5'] as $i => $id) {
        $this->store->keep($this->connection, KofiEvent::fromPayload(kofiFixture('single-tip', ['message_id' => $id, 'kofi_transaction_id' => 'tx-x' . $i])), 'live');
    }

    DB::table('afina_kofi_events')->whereIn('message_id', ['m-1', 'm-2'])->update(['connection_id' => '00000000-0000-4000-8000-00000000dead']);
    $handler = kofiPickyHandler([]);

    expect($this->store->drain($handler, $this->repo, 2))->toBe(2)
        ->and($handler->done)->toBe(['m-3', 'm-4']);
});

it('quarantines a row after the configured number of failed attempts', function () {
    $handler = kofiPickyHandler(['m-1']);

    foreach ([1, 2, 3, 4] as $_) {
        $this->store->drain($handler, $this->repo);
        DB::table('afina_kofi_events')->update(['next_attempt_at' => null]);
    }

    expect(($this->row)('m-1')->status)->toBe('quarantined')
        ->and((int) ($this->row)('m-1')->attempts)->toBe(3);
});

it('quarantines at once a row the handler refuses as unprocessable', function () {
    $this->store->drain(kofiPickyHandler(['m-2'], new UnprocessableWebhookException('invalid_amount')), $this->repo);

    expect(($this->row)('m-2')->status)->toBe('quarantined')
        ->and(($this->row)('m-2')->error)->toBe('invalid_amount')
        ->and((int) ($this->row)('m-2')->attempts)->toBe(1);
});

it('rethrows on the delivery path, so the kernel answers and retries as before', function () {
    $dedup = ($this->row)('m-1')->dedup_key;

    expect(fn () => $this->store->process($this->connection, $dedup, kofiPickyHandler(['m-1'])))->toThrow(RuntimeException::class)
        ->and((int) ($this->row)('m-1')->attempts)->toBe(1);
});

it('reads the attempt limit from config', function () {
    $this->app->make('config')->set('cms.settings.aFinaKoFi.events.max_attempts', 1);
    (new KofiEventStore())->drain(kofiPickyHandler(['m-3']), $this->repo);

    expect(($this->row)('m-3')->status)->toBe('quarantined');
});

it('records why an incomplete delivery was quarantined', function () {
    $this->store->quarantine($this->connection, KofiEvent::fromPayload(kofiFixture('single-tip', ['type' => 'Refund'])), 'live');

    expect(DB::table('afina_kofi_events')->where('status', 'quarantined')->value('error'))->toBe('unknown_type');
});

it('pauses a failed row 1, 2, 4 minutes and caps the pause', function () {
    $this->app->make('config')->set('cms.settings.aFinaKoFi.events.max_backoff_minutes', 3);
    $store = new KofiEventStore(10);
    $handler = kofiPickyHandler(['m-1']);
    $minutes = [];

    foreach ([1, 2, 3, 4] as $_) {
        $store->drain($handler, $this->repo);
        $minutes[] = (int) round(Carbon\Carbon::parse(($this->row)('m-1')->next_attempt_at)->diffInSeconds(Carbon\Carbon::now(), true) / 60);
        DB::table('afina_kofi_events')->update(['next_attempt_at' => Carbon\Carbon::now()->subSecond()]);
    }

    expect($minutes)->toBe([1, 2, 3, 3]);
});

it('skips rows that are not due and attempts them once due', function () {
    $handler = kofiPickyHandler(['m-1']);
    $this->store->drain($handler, $this->repo);
    $handler->done = [];

    expect($this->store->drain($handler, $this->repo))->toBe(0)
        ->and((int) ($this->row)('m-1')->attempts)->toBe(1);

    DB::table('afina_kofi_events')->where('message_id', 'm-1')->update(['next_attempt_at' => Carbon\Carbon::now()->subMinute()]);
    $this->store->drain($handler, $this->repo);

    expect((int) ($this->row)('m-1')->attempts)->toBe(2);
});

it('still bounds the drain by attempts when other rows wait for their pause', function () {
    DB::table('afina_kofi_events')->where('message_id', 'm-1')->update(['next_attempt_at' => Carbon\Carbon::now()->addHour()]);
    $handler = kofiPickyHandler(['m-2', 'm-3']);

    expect($this->store->drain($handler, $this->repo, 1))->toBe(0)
        ->and((int) ($this->row)('m-2')->attempts)->toBe(1)
        ->and((int) ($this->row)('m-3')->attempts)->toBe(0);
});

it('counts rows waiting for a retry apart from due ones', function () {
    $this->store->drain(kofiPickyHandler(['m-1']), $this->repo);

    expect($this->store->counts($this->connection->id()))->toBe(['pending' => 0, 'retrying' => 1, 'quarantined' => 0]);
});

it('refuses to requeue without a filter', function () {
    expect(fn () => $this->store->requeue([], null, false))->toThrow(InvalidArgumentException::class);
});

it('requeues quarantined rows by id, connection or all, resetting attempts', function () {
    $quarantine = fn (string $id) => DB::table('afina_kofi_events')->where('message_id', $id)
        ->update(['status' => 'quarantined', 'attempts' => 3, 'error' => 'handler_failed', 'next_attempt_at' => null]);
    $quarantine('m-1');
    $quarantine('m-2');

    expect($this->store->requeue([($this->row)('m-1')->id], null, false)['requeued'])->toBe(1)
        ->and(($this->row)('m-1')->status)->toBe('pending')
        ->and((int) ($this->row)('m-1')->attempts)->toBe(0)
        ->and(($this->row)('m-1')->error)->toBeNull()
        ->and(($this->row)('m-2')->status)->toBe('quarantined')
        ->and($this->store->requeue([], '00000000-0000-4000-8000-00000000dead', false)['requeued'])->toBe(0)
        ->and($this->store->requeue([], $this->connection->id(), false)['requeued'])->toBe(1)
        ->and(($this->row)('m-2')->status)->toBe('pending');

    $quarantine('m-3');

    expect($this->store->requeue([], null, true)['requeued'])->toBe(1);
});

it('changes nothing on a requeue dry run', function () {
    DB::table('afina_kofi_events')->where('message_id', 'm-1')->update(['status' => 'quarantined']);

    expect($this->store->requeue([], null, true, true)['requeued'])->toBe(1)
        ->and(($this->row)('m-1')->status)->toBe('quarantined');
});

it('does not requeue erased, scrubbed or test events, and reports them', function () {
    DB::table('afina_kofi_events')->where('message_id', 'm-1')->update(['status' => 'quarantined', 'erased_at' => Carbon\Carbon::now()]);
    DB::table('afina_kofi_events')->where('message_id', 'm-2')->update(['status' => 'quarantined', 'scrubbed_at' => Carbon\Carbon::now()]);
    DB::table('afina_kofi_events')->where('message_id', 'm-3')->update(['status' => 'quarantined', 'environment' => 'test']);

    expect($this->store->requeue([], null, true))->toBe(['requeued' => 0, 'skipped_erased' => 2, 'skipped_test' => 1])
        ->and(($this->row)('m-1')->status)->toBe('quarantined');
});

it('leaves a row waiting out its pause alone on a redelivery', function () {
    $dedup = ($this->row)('m-1')->dedup_key;
    expect(fn () => $this->store->process($this->connection, $dedup, kofiPickyHandler(['m-1'])))->toThrow(RuntimeException::class);

    $handler = kofiPickyHandler([]);
    $this->store->process($this->connection, $dedup, $handler);

    expect($handler->done)->toBe([])
        ->and((int) ($this->row)('m-1')->attempts)->toBe(1);

    DB::table('afina_kofi_events')->where('message_id', 'm-1')->update(['next_attempt_at' => Carbon\Carbon::now()->subSecond()]);
    $this->store->process($this->connection, $dedup, $handler);

    expect($handler->done)->toBe(['m-1']);
});

it('rejects an invalid requeue id instead of widening to the connection', function (array $args) {
    DB::table('afina_kofi_events')->where('message_id', 'm-1')->update(['status' => 'quarantined']);
    $command = new Elcreator\aFinaKoFi\Console\RequeueEventsCommand();
    $command->setLaravel(new class () extends Illuminate\Container\Container {
        public function runningUnitTests(): bool
        {
            return true;
        }
    });
    $args['--connection'] ??= $this->connection->id();
    $code = $command->run(new Symfony\Component\Console\Input\ArrayInput($args), new Symfony\Component\Console\Output\BufferedOutput());

    expect($code)->toBe(1)
        ->and(($this->row)('m-1')->status)->toBe('quarantined');
})->with([
    'zero with connection' => [['--id' => ['0']]],
    'non numeric with connection' => [['--id' => ['abc']]],
    'negative id only' => [['--id' => ['-3'], '--connection' => '']],
]);
