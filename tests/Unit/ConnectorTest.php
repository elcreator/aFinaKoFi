<?php

use Elcreator\aFina\Connections\ConnectionException;
use Elcreator\aFina\Connectors\ConnectorRegistry;
use Elcreator\aFina\Security\SecretMask;
use Elcreator\aFinaKoFi\aFinaKoFiServiceProvider;
use Elcreator\aFinaKoFi\Connection\ConnectionSettings;
use Elcreator\aFinaKoFi\Connection\KofiConnector;
use Elcreator\aFinaKoFi\Connection\KofiSettingsException;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Translation\FileLoader;
use Illuminate\Translation\Translator;

beforeEach(function () {
    $this->app = kofiBoot();
});

function kofiSources(): string
{
    $text = '';

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(kofiPath('src'), FilesystemIterator::SKIP_DOTS)) as $file) {
        $text .= file_get_contents($file->getPathname());
    }

    return $text;
}

it('boots on the kernel alone, without sCommerce, Finance, aDolibarr or aSync', function () {
    $optional = static fn () => array_values(array_filter(get_declared_classes(), static fn (string $c) =>
        str_starts_with($c, 'Elcreator\\aFina\\Finance\\') || str_starts_with($c, 'Seiger\\sCommerce\\')));
    $before = $optional();

    $provider = new aFinaKoFiServiceProvider($this->app);
    $provider->register();
    $this->app->instance('translator', new Translator(new FileLoader(new Filesystem(), kofiPath('lang')), 'en'));
    $provider->boot();
    $this->app->singleton(ConnectorRegistry::class);

    expect($this->app->make(ConnectorRegistry::class)->has('kofi'))->toBeTrue()
        ->and(array_values(array_diff($optional(), $before)))->toBe([]);

    $composer = json_decode((string) file_get_contents(kofiPath('composer.json')), true);
    $deps = [...array_keys($composer['require']), ...array_keys($composer['require-dev']), ...array_keys($composer['suggest'] ?? [])];

    expect($deps)->not->toContain('seiger/scommerce', 'elcreator/adolibarr', 'elcreator/async')
        ->and($composer['name'])->toBe('elcreator/afinakofi')
        ->and($composer['license'])->toBe('GPL-3.0-or-later')
        ->and($composer['require'])->toHaveKey('elcreator/afina');

    $sources = kofiSources();

    foreach (['sCommerce', 'aFina\\Finance', 'aDolibarr', 'aSync', 'Elcreator\\aZoho'] as $forbidden) {
        expect($sources)->not->toContain($forbidden);
    }
});

it('registers when the registry was resolved before the provider', function () {
    $registry = new ConnectorRegistry();
    $this->app->instance(ConnectorRegistry::class, $registry);

    (new aFinaKoFiServiceProvider($this->app))->register();
    $this->app->make(ConnectorRegistry::class);

    expect($registry->has('kofi'))->toBeTrue();
});

it('declares notifications only and no money operations', function () {
    $manifest = KofiConnector::manifest();

    expect($manifest->operations)->toBe([])
        ->and($manifest->type)->toBe('notifications')
        ->and($manifest->package)->toBe('elcreator/afinakofi')
        ->and($manifest->secretKeys())->toBe(['verification_token'])
        ->and($manifest->environments)->toBe(['live', 'test'])
        ->and($manifest->connectorClass)->toBe(KofiConnector::class);

    $connector = new KofiConnector(kofiRepository(), fn () => 'https://site.example.test');

    expect($connector->capabilities(kofiConnection(kofiRepository())))->toBe(['notifications']);
});

it('merges its config under cms.settings.aFinaKoFi', function () {
    (new aFinaKoFiServiceProvider($this->app))->register();

    expect($this->app['config']->get('cms.settings.aFinaKoFi.enable'))->toBeTrue();
});

it('builds the webhook URL from the public id and the page URL from the page name', function () {
    $repo = kofiRepository();
    $connection = kofiConnection($repo);
    $connector = new KofiConnector($repo, fn () => 'https://site.example.test/');

    $url = $connector->webhookUrl($connection);

    expect($url)->toBe('https://site.example.test/afina/webhooks/' . $connection->publicId())
        ->and($url)->not->toContain($connection->id())
        ->and($connector->pageUrl($connection))->toBe('https://ko-fi.com/demopage')
        ->and($connector->webhookUrl(kofiConnection($repo, 'test')))->not->toBe($url);
});

it('has no page URL without a page name', function () {
    $repo = kofiRepository();
    $connection = $repo->upsert(new \Elcreator\aFina\Connections\ConnectionChange('kofi', 'notifications', 'live', 'x', 'active', []));

    expect((new KofiConnector($repo, fn () => 'https://s.test'))->pageUrl($connection))->toBeNull();
});

it('reports local health, warns about a non-https site and never exposes the token', function () {
    $repo = kofiRepository();
    $secure = new KofiConnector($repo, fn () => 'https://site.example.test', fn () => true);
    $plain = new KofiConnector($repo, fn () => 'http://site.example.test', fn () => true);

    $ready = $secure->health(kofiConnection($repo, 'test'));
    $missing = $secure->health(kofiConnection($repo, 'live', false, 'active', 'other-one'));
    $warn = $plain->health(kofiConnection($repo, 'live', true, 'active', 'other-two'));

    expect($ready['ok'])->toBeTrue()
        ->and($ready['webhook_url'])->toContain('/afina/webhooks/')
        ->and($missing['ok'])->toBeFalse()
        ->and($warn['ok'])->toBeTrue()
        ->and($warn['checks']['https'])->toBe('warning')
        ->and($ready['checks'])->not->toHaveKey('https');

    foreach ([$ready, $missing, $warn] as $report) {
        expect(json_encode($report))->not->toContain(KOFI_TEST_TOKEN);
    }
});

it('does not show the verification token in toArray, masked output, logs or exceptions', function () {
    $repo = kofiRepository();
    $connection = kofiConnection($repo);
    $connector = new KofiConnector($repo, fn () => 'https://site.example.test');

    $outputs = [
        json_encode($connection->toArray()),
        json_encode($repo->get($connection->id())->toArray()),
        json_encode(SecretMask::fields(['label' => 'x', 'verification_token' => KOFI_TEST_TOKEN], ['verification_token'])),
        json_encode(SecretMask::tree(['verification_token' => KOFI_TEST_TOKEN, 'data' => ['verification_token' => KOFI_TEST_TOKEN]])),
        SecretMask::scrub('rejected with ' . KOFI_TEST_TOKEN, [KOFI_TEST_TOKEN]),
        json_encode($connector->health($connection)),
        serialize($connection),
    ];

    foreach ($outputs as $output) {
        expect($output)->not->toContain(KOFI_TEST_TOKEN);
    }

    $row = $this->app['db']->table('afina_connections')->first();
    expect(json_encode($row))->not->toContain(KOFI_TEST_TOKEN)
        ->and($repo->credentials($connection->id()))->toBe(['verification_token' => KOFI_TEST_TOKEN]);

    try {
        $repo->replaceCredentials($connection->id(), 99, ['verification_token' => KOFI_TEST_TOKEN . 'x']);
    } catch (ConnectionException $e) {
        expect($e->getMessage())->not->toContain(KOFI_TEST_TOKEN);
    }

    try {
        ConnectionSettings::assertVerificationToken(KOFI_TEST_TOKEN . ' with space');
    } catch (KofiSettingsException $e) {
        expect($e->getMessage())->not->toContain(KOFI_TEST_TOKEN)
            ->and($e->getTraceAsString())->not->toContain(KOFI_TEST_TOKEN);
    }
});

it('validates settings without echoing submitted values', function () {
    expect(ConnectionSettings::fromArray(['label' => '  My page '])->label)->toBe('My page')
        ->and(ConnectionSettings::fromArray(['page' => 'https://ko-fi.com/demo_page/'])->page)->toBe('demo_page')
        ->and(ConnectionSettings::fromArray([])->page)->toBe('')
        ->and(ConnectionSettings::assertVerificationToken(KOFI_TEST_TOKEN))->toBe(KOFI_TEST_TOKEN);

    ConnectionSettings::assertEnvironment('live');
    ConnectionSettings::assertEnvironment('test');

    expect(fn () => ConnectionSettings::assertEnvironment('sandbox'))->toThrow(KofiSettingsException::class)
        ->and(fn () => ConnectionSettings::fromArray(['label' => str_repeat('a', 101)]))->toThrow(KofiSettingsException::class)
        ->and(fn () => ConnectionSettings::fromArray(['page' => 'a b/c?x']))->toThrow(KofiSettingsException::class)
        ->and(fn () => ConnectionSettings::assertVerificationToken(''))->toThrow(KofiSettingsException::class)
        ->and(fn () => ConnectionSettings::assertVerificationToken(str_repeat('a', 257)))->toThrow(KofiSettingsException::class)
        ->and(fn () => ConnectionSettings::assertVerificationToken("ab\ncd"))->toThrow(KofiSettingsException::class);
});

it('exposes English messages and every used key exists', function () {
    $translator = new Translator(new FileLoader(new Filesystem(), kofiPath('lang')), 'en');
    $this->app->instance('translator', $translator);
    (new aFinaKoFiServiceProvider($this->app))->boot();

    expect($translator->get('aFinaKoFi::global.module_name'))->toBe('aFinaKoFi');

    $messages = require kofiPath('lang/en/global.php');
    preg_match_all('/aFinaKoFi::global\.([a-z0-9_]+)/', kofiSources(), $m);
    $manifest = KofiConnector::manifest();
    $dynamic = array_map(static fn ($f) => 'field_' . $f['key'], [...$manifest->publicSettings, ...$manifest->secretSettings]);

    expect(array_diff(array_unique([...array_filter($m[1], static fn ($k) => !str_ends_with($k, '_')), ...$dynamic]), array_keys($messages)))->toBe([]);
});

it('recovers from error status once the settings are fine and exposes the URLs in kernel checks', function () {
    $repo = kofiRepository();
    $connector = new KofiConnector($repo, fn () => 'https://site.example.test', fn () => true);
    $connection = kofiConnection($repo, 'live', true, 'error');
    $report = $connector->health($connection);

    expect($report['ok'])->toBeTrue()
        ->and($report['message'])->not->toContain('missing');

    // What the kernel keeps: string keys with scalar or null values.
    foreach ($report['checks'] as $key => $value) {
        expect(is_string($key) && (is_scalar($value) || $value === null))->toBeTrue();
    }

    expect($report['checks']['webhook_url'])->toBe($connector->webhookUrl($connection))
        ->and($report['checks']['page_url'])->toBe('https://ko-fi.com/demopage');
});

it('reports a failing health with a message that names the problem', function () {
    $repo = kofiRepository();
    $connector = new KofiConnector($repo, fn () => 'https://site.example.test');
    $report = $connector->health(kofiConnection($repo, 'live', false, 'active', 'no-token'));

    expect($report['ok'])->toBeFalse()
        ->and($report['message'])->toContain('token')
        ->and($report['checks']['token'])->toBe('missing');
});

it('normalizes a pasted Ko-fi URL where the page is read and flags an invalid page', function () {
    $repo = kofiRepository();
    $connector = new KofiConnector($repo, fn () => 'https://site.example.test');
    $pasted = $repo->upsert(new \Elcreator\aFina\Connections\ConnectionChange('kofi', 'notifications', 'live', 'pasted', 'active', ['page' => 'https://ko-fi.com/demopage/']));
    $bad = $repo->upsert(new \Elcreator\aFina\Connections\ConnectionChange('kofi', 'notifications', 'live', 'bad', 'active', ['page' => 'bad page!']));

    expect($connector->pageUrl($pasted))->toBe('https://ko-fi.com/demopage')
        ->and($connector->pageUrl($bad))->toBeNull()
        ->and($connector->health($bad)['checks']['page'])->toBe('invalid');
});

it('requires a real minimum aFina version', function () {
    $composer = json_decode((string) file_get_contents(kofiPath('composer.json')), true);

    expect($composer['require']['elcreator/afina'])->toBe('^0.1.20');
});

it('puts the webhook URL into the ready message', function () {
    $repo = kofiRepository();
    $connector = new KofiConnector($repo, fn () => 'https://site.example.test', fn () => true);
    $connection = kofiConnection($repo);
    $report = $connector->health($connection);

    expect($report['ok'])->toBeTrue()
        ->and($report['message'])->toContain($connector->webhookUrl($connection));
});

it('puts the webhook URL into a failing message too', function () {
    $repo = kofiRepository();
    $connector = new KofiConnector($repo, fn () => 'https://site.example.test');
    $connection = kofiConnection($repo);
    $report = $connector->health($connection);

    expect($report['ok'])->toBeFalse()
        ->and($report['message'])->toContain('health_intake_missing')
        ->and($report['message'])->toContain($connector->webhookUrl($connection));
});

it('is not ready while no kofi webhook verifier is registered, and turns ready once it is', function () {
    $repo = kofiRepository();
    $registry = new \Elcreator\aFina\Webhooks\WebhookRegistry();
    $connector = new KofiConnector($repo, fn () => 'https://site.example.test', fn () => $registry->verifier('kofi') !== null);
    $connection = kofiConnection($repo);
    $before = $connector->health($connection);

    expect($before['ok'])->toBeFalse()
        ->and($before['checks']['intake'])->toBe('missing')
        ->and($before['message'])->toContain('health_intake_missing');

    $registry->register('kofi', new class implements \Elcreator\aFina\Webhooks\ConnectorWebhookVerifierInterface {
        public function verify(\Elcreator\aFina\Webhooks\WebhookRequest $request, \Elcreator\aFina\Connections\Connection $connection): \Elcreator\aFina\Webhooks\VerifiedWebhook
        {
            throw new \LogicException('not called');
        }
    });

    expect($connector->health($connection)['ok'])->toBeTrue();
});

it('reports not ready for a connector built without an intake check', function () {
    $repo = kofiRepository();
    $connector = new KofiConnector($repo, fn () => 'https://site.example.test');

    expect($connector->health(kofiConnection($repo))['ok'])->toBeFalse();
});

it('does not register the connector when disabled in settings', function () {
    $this->app['config']->set('cms.settings.aFinaKoFi.enable', false);
    $this->app->singleton(ConnectorRegistry::class);

    (new aFinaKoFiServiceProvider($this->app))->register();

    expect($this->app->make(ConnectorRegistry::class)->has('kofi'))->toBeFalse();
});

it('prints the webhook URL with the console command and refuses other providers', function () {
    $repo = kofiRepository();
    $this->app->instance(\Elcreator\aFina\Connections\ConnectionRepository::class, $repo);
    $connector = new KofiConnector($repo, fn () => 'https://site.example.test');
    $connection = kofiConnection($repo);
    $other = $repo->upsert(new \Elcreator\aFina\Connections\ConnectionChange('other', 'notifications', 'live', 'o', 'active', []));
    $command = new \Elcreator\aFinaKoFi\Console\WebhookUrlCommand();
    $run = static function (string $id) use ($command, $repo, $connector): array {
        $out = new \Symfony\Component\Console\Output\BufferedOutput();
        $command->setInput(new \Symfony\Component\Console\Input\ArrayInput(['connection' => $id], $command->getDefinition()));
        $command->setOutput(new \Illuminate\Console\OutputStyle(new \Symfony\Component\Console\Input\ArrayInput([]), $out));
        $code = $command->handle($repo, $connector);

        return [$code, trim($out->fetch())];
    };
    $command->setLaravel($this->app);
    $this->app->instance(KofiConnector::class, $connector);
    $this->app->instance('translator', new Translator(new FileLoader(new Filesystem(), kofiPath('lang')), 'en'));

    [$code, $text] = $run($connection->id());
    [$bad] = $run($other->id());
    [$missing] = $run('nope');

    expect($code)->toBe(0)
        ->and($text)->toBe($connector->webhookUrl($connection))
        ->and($bad)->toBe(1)
        ->and($missing)->toBe(1);
});

it('turns degraded with a loud warning while aFina stores raw webhook bodies, which carry the token', function () {
    $repo = kofiRepository();
    $stored = true;
    $connector = new KofiConnector($repo, fn () => 'https://site.example.test', fn () => true, function () use (&$stored) {
        return $stored;
    });
    $connection = kofiConnection($repo);
    $report = $connector->health($connection);

    // Degraded keeps the connection receiving: refusing would make Ko-fi drop real payments.
    expect($report['status'])->toBe('degraded')
        ->and($report['ok'])->toBeFalse()
        ->and($report['checks']['body_storage'])->toBe('warning')
        ->and($report['message'])->toContain('health_body_stored')
        ->and($report['message'])->toContain($connector->webhookUrl($connection));

    $source = new \Elcreator\aFina\Connections\ConnectorConnectionSource(tap(new ConnectorRegistry(), fn ($r) => $r->register(KofiConnector::manifest())));
    $this->app->instance(KofiConnector::class, $connector);

    expect($source->check($connection, null)->status)->toBe('degraded');

    // A real failure still wins and is named first.
    $bare = kofiConnection($repo, 'live', false, 'active', 'no-token');

    expect($connector->health($bare))->not->toHaveKey('status')
        ->and($connector->health($bare)['message'])->toContain('health_token_missing');

    $stored = false;

    expect($connector->health($connection))->not->toHaveKey('status')
        ->and($connector->health($connection)['ok'])->toBeTrue()
        ->and($connector->health($connection)['checks'])->not->toHaveKey('body_storage');
});

it('treats store_body and the queued handoff of aFina as storing bodies', function () {
    $config = new \Illuminate\Config\Repository();

    expect(aFinaKoFiServiceProvider::kernelStoresBodies($config))->toBeFalse();

    $config->set('cms.settings.aFina.webhooks.handoff', 'queued');
    expect(aFinaKoFiServiceProvider::kernelStoresBodies($config))->toBeTrue();

    $config->set('cms.settings.aFina.webhooks', ['handoff' => 'inline', 'store_body' => true]);
    expect(aFinaKoFiServiceProvider::kernelStoresBodies($config))->toBeTrue();
});
