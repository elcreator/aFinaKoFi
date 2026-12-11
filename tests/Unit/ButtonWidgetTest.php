<?php

use Elcreator\aFinaKoFi\aFinaKoFiServiceProvider;
use Elcreator\aFinaKoFi\Widget\ButtonRenderer;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Translation\FileLoader;
use Illuminate\Translation\Translator;

function kofiButton(array $options = ['slug' => 'demo-creator']): string
{
    return ButtonRenderer::render($options);
}

/** The inline loader script body of rendered HTML. */
function kofiLoaderScript(string $html): string
{
    preg_match('#<script[^>]*>(.*)</script>#s', $html, $m);

    return $m[1] ?? '';
}

it('renders only a plain link to the page before any click', function () {
    $html = kofiButton(['slug' => 'demo-creator', 'text' => 'Support me', 'color' => '#ff0000']);
    $markup = preg_replace('#<script\b.*?</script>#s', '', $html);

    expect($markup)->toContain('<a class="kofi-button" href="https://ko-fi.com/demo-creator"')
        ->and($markup)->toContain('>Support me</a>')
        ->and($markup)->toContain('background:#FF0000')
        ->and(preg_match('#<(img|iframe|link|script|video|audio|source|embed|object)\b#i', $markup))->toBe(0)
        ->and(substr_count($markup, '<a '))->toBe(1);

    // The only ko-fi.com URL outside the script is the link itself.
    preg_match_all('#https?://[^"\'\s<]*ko-fi\.com[^"\'\s<]*#i', $markup, $urls);
    expect($urls[0])->toBe(['https://ko-fi.com/demo-creator']);
});

it('has no external script, frame, image or stylesheet element at all', function () {
    $html = kofiButton();

    expect(preg_match('#<script[^>]*\bsrc\s*=#i', $html))->toBe(0)
        ->and(preg_match('#<(iframe|img|link)\b#i', $html))->toBe(0)
        ->and(strtolower($html))->not->toContain('set-cookie')
        ->and($html)->not->toContain('document.cookie');
});

it('references the widget URL only inside the click and consent loader', function () {
    $html = kofiButton();
    $script = kofiLoaderScript($html);

    expect(substr_count($html, ButtonRenderer::WIDGET_URL))->toBe(1);

    $url = strpos($script, ButtonRenderer::WIDGET_URL);
    $loadStart = strpos($script, 'function load(');
    $firstListener = strpos($script, 'addEventListener');

    expect($loadStart)->not->toBeFalse()
        ->and($url)->toBeGreaterThan($loadStart)
        ->and($url)->toBeLessThan($firstListener)
        ->and($script)->toContain("addEventListener('click'")
        ->and($script)->toContain("addEventListener('kofi:consent'")
        // load() is called only from the two handlers.
        ->and(substr_count($script, 'load('))->toBe(3);
});

it('is compatible with a CSP that allows only the nonce-protected inline loader', function () {
    $html = kofiButton(['slug' => 'demo', 'nonce' => 'abcdEFGH12345==']);
    $csp = "default-src 'self'; script-src 'nonce-abcdEFGH12345=='; style-src 'unsafe-inline'";

    // One inline script, carrying the nonce; nothing else the policy would have to allow.
    preg_match_all('#<script\b([^>]*)>#i', $html, $tags);

    expect($tags[1])->toBe([' nonce="abcdEFGH12345=="'])
        ->and($csp)->not->toContain('ko-fi.com')
        // Before a click nothing outside the page's own origin is referenced by an attribute that loads.
        ->and(preg_match('#\b(src|srcset|data|poster|action)\s*=\s*"https?://#i', $html))->toBe(0)
        ->and(preg_match('#url\(#i', $html))->toBe(0)
        ->and(preg_match('#@import#i', $html))->toBe(0);
});

it('accepts only valid page names', function (mixed $slug) {
    expect(ButtonRenderer::slug($slug))->toBeNull()
        ->and(kofiButton(['slug' => $slug]))->toBe('');
})->with([
    'empty' => '',
    'quote injection' => 'x"><script>alert(1)</script>',
    'attribute' => 'x" onclick="alert(1)',
    'path' => '../admin',
    'slash' => 'a/b',
    'space' => 'a b',
    'scheme' => 'javascript:alert(1)',
    'too long' => str_repeat('a', 65),
    'newline' => "a\nb",
    'array' => [['a']],
]);

it('accepts normal page names', function () {
    expect(ButtonRenderer::slug(' my_Page-1 '))->toBe('my_Page-1');
});

it('escapes the label and rejects bad colours and nonces', function () {
    $html = kofiButton(['slug' => 'demo', 'text' => '<b>"x"</b> & <img src=x onerror=1>', 'color' => 'red;}</style><script>1</script>', 'nonce' => 'a"b']);

    expect($html)->not->toContain('<img')
        ->and($html)->not->toContain('onerror=1>')
        ->and($html)->toContain('background:' . ButtonRenderer::DEFAULT_COLOR)
        ->and($html)->not->toContain('nonce=')
        ->and($html)->toContain('&quot;x&quot; &amp;');
});

it('registers the snippet and renders without any aFina connection configured', function () {
    $app = kofiBoot();
    $app->instance('translator', new Translator(new FileLoader(new Filesystem(), kofiPath('lang')), 'en'));
    $app->make('config')->set('cms.settings.aFinaKoFi.button', ['slug' => 'from-config', 'text' => '', 'color' => '#abc']);
    KofiTestCore::$snippets = [];

    $provider = new aFinaKoFiServiceProvider($app);
    $provider->register();
    $provider->boot();

    expect(KofiTestCore::$snippets)->toHaveKey('kofiButton')
        ->and($app->make('db')->table('afina_connections')->count())->toBe(0);

    $html = (KofiTestCore::$snippets['kofiButton'])([]);

    expect($html)->toContain('href="https://ko-fi.com/from-config"')
        ->and($html)->toContain('background:#ABC')
        ->and($html)->toContain('>Support me on Ko-fi</a>');

    $override = (KofiTestCore::$snippets['kofiButton'])(['slug' => 'other', 'text' => 'Tip']);

    expect($override)->toContain('ko-fi.com/other')->and($override)->toContain('>Tip</a>');
});

it('keeps the button label in the English locale', function () {
    expect((require kofiPath('lang/en/global.php')))->toHaveKey('button_text');
});

it('never cancels the click and has no async window.open fallback', function () {
    $script = kofiLoaderScript(kofiButton());

    expect($script)->not->toContain('preventDefault')
        ->and($script)->not->toContain('window.open')
        ->and($script)->toContain("addEventListener('click'");
});

it('switches the floating widget to the page of the clicked button', function () {
    $node = trim((string) shell_exec('node -v 2>&1'));
    if (!str_starts_with($node, 'v')) {
        $this->markTestSkipped('node is not available');
    }

    $dir = sys_get_temp_dir();
    $file = $dir . DIRECTORY_SEPARATOR . 'kofi-loader-' . uniqid() . '.js';
    $harness = <<<'JS'
var handlers = {}, drawn = [], removed = 0, scripts = [];
function btn(slug) { return { getAttribute: function (n) { return n === 'data-kofi-slug' ? slug : 'x'; } }; }
global.window = global;
global.document = {
  addEventListener: function (t, f) { handlers[t] = f; },
  createElement: function () { var s = {}; scripts.push(s); return s; },
  head: { appendChild: function () {} },
  querySelectorAll: function () { return window.kofiWidgetOverlay ? [{ parentNode: { removeChild: function () { removed++; } } }] : []; }
};
%s
function click(slug) { var b = btn(slug); handlers.click({ target: { closest: function () { return b; } } }); }
click('a'); click('b');
window.kofiWidgetOverlay = { draw: function (slug) { drawn.push(slug); } };
scripts[0].onload();
click('b'); click('a');
console.log(JSON.stringify({ scripts: scripts.length, drawn: drawn, removed: removed }));
JS;
    file_put_contents($file, sprintf($harness, kofiLoaderScript(kofiButton())));
    $out = json_decode((string) shell_exec('node ' . escapeshellarg($file) . ' 2>&1'), true);
    @unlink($file);

    // One script request; the pending click (b) wins, then a is redrawn after b without a second script; each draw clears the old overlay.
    expect($out)->toBe(['scripts' => 1, 'drawn' => ['b', 'a'], 'removed' => 2]);
});
