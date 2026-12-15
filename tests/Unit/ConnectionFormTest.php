<?php

use Elcreator\aFina\Connections\ConnectorConnectionSource;
use Elcreator\aFina\Connectors\ConnectorManifest;
use Elcreator\aFinaKoFi\Connection\ConnectionSettings;
use Elcreator\aFinaKoFi\Connection\KofiConnector;

/** The connection form of Ko-fi: what it takes, and what it refuses before anything is stored. */
beforeEach(function () {
    $this->schema = ConnectorConnectionSource::schemaOf(KofiConnector::manifest());
    $this->accepts = fn (string $key, array $values) => array_map($this->schema->field($key)->accepts(...), $values);
});

it('asks for a short account name', function () {
    expect(array_map($this->schema->acceptsAccount(...), ['main', 'Shop_1.eu-2', '', 'my shop', '-x', str_repeat('a', 65)]))
        ->toBe([true, true, false, false, false, false])
        ->and($this->schema->accountHelp)->toBe('aFinaKoFi::global.field_account_help');
})->skip(!property_exists(ConnectorManifest::class, 'accountPattern'), 'Needs aFina 0.1.72.');

it('takes every page and token the package itself accepts, and refuses the rest', function () {
    $pages = ['yourname', 'https://ko-fi.com/yourname', 'Ko-Fi.com/your.name/', 'http://www.ko-fi.com/your-name_1'];

    foreach ($pages as $page) {
        ConnectionSettings::fromArray(['page' => $page]);
    }

    expect(($this->accepts)('page', $pages))->toBe([true, true, true, true])
        ->and(($this->accepts)('page', ['your name', 'https://example.test/yourname', 'a/b']))->toBe([false, false, false])
        ->and(($this->accepts)('verification_token', ['11111111-2222-3333-4444-555555555555', 'two words', '', str_repeat('a', 257)]))->toBe([true, false, false, false]);
})->skip(!property_exists(ConnectorManifest::class, 'accountPattern'), 'Needs aFina 0.1.72.');

it('requires the token, which Ko-fi shows before the connection exists', function () {
    expect($this->schema->requiredSecretKeys())->toBe(['verification_token'])
        ->and($this->schema->field('verification_token')->entersAfterCreate())->toBeFalse();
})->skip(!property_exists(ConnectorManifest::class, 'accountPattern'), 'Needs aFina 0.1.72.');

it('has an English text for every field and its help', function () {
    $lang = require dirname(__DIR__, 2) . '/lang/en/global.php';

    foreach ([$this->schema->accountHelp, ...array_column(array_map(static fn ($f) => $f->toArray(), $this->schema->fields), 'help')] as $key) {
        if ($key !== '') {
            expect($lang)->toHaveKey(str_replace('aFinaKoFi::global.', '', $key));
        }
    }
});
