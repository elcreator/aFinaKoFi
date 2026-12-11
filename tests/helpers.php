<?php

use Elcreator\aFina\Connections\ConnectionChange;
use Elcreator\aFina\Connections\ConnectionRepository;
use Elcreator\aFina\Security\Crypt;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\Facade;

/** Shared setup for the suite. Helpers are prefixed `kofi`. */

const KOFI_TEST_TOKEN = 'kofi-demo-verification-token-0123456789';

function kofiPath(string $relative = ''): string
{
    return dirname(__DIR__) . ($relative === '' ? '' : '/' . ltrim($relative, '/'));
}

/** A fresh container with in-memory SQLite built by aFina's and the package's migrations. */
function kofiBoot(): Container
{
    $container = new Container();
    Container::setInstance($container);
    Facade::clearResolvedInstances();
    Facade::setFacadeApplication($container);

    $capsule = new Capsule();
    $capsule->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
    $capsule->setEventDispatcher(new Dispatcher(new Container()));
    $capsule->setAsGlobal();
    $capsule->bootEloquent();
    Model::setConnectionResolver($capsule->getDatabaseManager());

    $container->instance('db', $capsule->getDatabaseManager());
    $container->instance('db.schema', $capsule->schema());
    $container->instance('config', new Repository(['app' => ['fallback_locale' => 'en']]));

    KofiTestCore::$config = [];

    foreach ([AFINAKOFI_AFINA_PATH, kofiPath()] as $root) {
        $files = glob($root . '/database/migrations/*.php') ?: [];
        sort($files);

        foreach ($files as $file) {
            (require $file)->up();
        }
    }

    return $container;
}

/** A documented example (`kofi-docs/webhooks-page.txt`) carrying the suite's test token. */
function kofiFixture(string $name = 'single-tip', array $override = []): array
{
    $payload = json_decode((string) file_get_contents(kofiPath('tests/Fixtures/' . $name . '.json')), true);

    return array_replace($payload, $override);
}

function kofiRepository(): ConnectionRepository
{
    return new ConnectionRepository(new Crypt(Crypt::generateKey()));
}

/** A stored connection with the signing secret set. */
function kofiConnection(ConnectionRepository $repo, string $environment = 'live', bool $withSecret = true, string $status = 'active', string $account = 'demo-creator'): \Elcreator\aFina\Connections\Connection
{
    $connection = $repo->upsert(new ConnectionChange('kofi', 'notifications', $environment, $account, $status, ['label' => 'Demo page', 'page' => 'demopage']));

    return $withSecret ? $repo->replaceCredentials($connection->id(), 0, ['verification_token' => KOFI_TEST_TOKEN]) : $connection;
}

function kofiRemoveTree(string $path): void
{
    if (!is_dir($path)) {
        return;
    }

    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );

    foreach ($items as $item) {
        $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    }

    @rmdir($path);
}
