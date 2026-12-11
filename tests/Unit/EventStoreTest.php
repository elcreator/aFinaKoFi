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
