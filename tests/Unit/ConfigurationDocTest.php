<?php

/** Keeps docs/configuration.md complete: every config key and environment variable must be listed. */

function kofiFlattenKeys(array $array, string $prefix = ''): array
{
    $keys = [];

    foreach ($array as $key => $value) {
        $path = $prefix . $key;
        $keys = array_merge($keys, is_array($value) ? kofiFlattenKeys($value, $path . '.') : [$path]);
    }

    return $keys;
}

function kofiConfigurationDoc(): string
{
    $path = dirname(__DIR__, 2) . '/docs/configuration.md';

    return is_file($path) ? (string) file_get_contents($path) : '';
}

it('lists every key of config/aFinaKoFi.php in docs/configuration.md', function () {
    $doc = kofiConfigurationDoc();
    $config = require dirname(__DIR__, 2) . '/config/aFinaKoFi.php';

    foreach (kofiFlattenKeys($config) as $key) {
        expect($doc)->toContain('`' . $key . '`');
    }
});

it('lists every environment variable read in src and config', function () {
    $doc = kofiConfigurationDoc();
    $names = [];

    foreach ([dirname(__DIR__, 2) . '/src', dirname(__DIR__, 2) . '/config'] as $dir) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() === 'php') {
                preg_match_all('/\b(?:env|getenv)\(\s*[\'"]([A-Z0-9_]+)[\'"]/', (string) file_get_contents($file->getPathname()), $m);
                $names = array_merge($names, $m[1]);
            }
        }
    }

    expect($names)->not->toBeEmpty();

    foreach (array_unique($names) as $name) {
        expect($doc)->toContain('`' . $name . '`');
    }
});
