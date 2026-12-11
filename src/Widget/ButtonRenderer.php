<?php

namespace Elcreator\aFinaKoFi\Widget;

/**
 * Renders the Ko-fi button as a plain link that works without JavaScript.
 * The Ko-fi widget script is requested only after a visitor click or an
 * explicit consent event, so the page itself contacts no ko-fi.com host and
 * sets no cookie.
 */
final class ButtonRenderer
{
    public const PAGE_URL = 'https://ko-fi.com/';
    public const WIDGET_URL = 'https://storage.ko-fi.com/cdn/scripts/overlay-widget.js';
    public const DEFAULT_COLOR = '#00B9FE';

    private const SLUG_PATTERN = '/^[A-Za-z0-9_-]{1,64}$/';
    private const COLOR_PATTERN = '/^#(?:[0-9A-Fa-f]{3}|[0-9A-Fa-f]{6})$/';
    private const NONCE_PATTERN = '/^[A-Za-z0-9+\/=_-]{8,128}$/';
    private const MAX_TEXT = 60;

    /** The page name, or null when it is empty or not a valid Ko-fi page name. */
    public static function slug(mixed $slug): ?string
    {
        $slug = trim((string) (is_scalar($slug) ? $slug : ''));

        return preg_match(self::SLUG_PATTERN, $slug) === 1 ? $slug : null;
    }

    public static function color(mixed $color): string
    {
        $color = trim((string) (is_scalar($color) ? $color : ''));

        return preg_match(self::COLOR_PATTERN, $color) === 1 ? strtoupper($color) : self::DEFAULT_COLOR;
    }

    /**
     * @param array{slug?: mixed, text?: mixed, color?: mixed, nonce?: mixed} $options
     * @return string HTML, or an empty string when the page name is missing or invalid
     */
    public static function render(array $options, string $defaultText = 'Support me on Ko-fi'): string
    {
        $slug = self::slug($options['slug'] ?? '');

        if ($slug === null) {
            return '';
        }

        $text = trim(strip_tags((string) (is_scalar($options['text'] ?? null) ? $options['text'] : '')));
        $text = mb_substr($text === '' ? $defaultText : $text, 0, self::MAX_TEXT);
        $color = self::color($options['color'] ?? '');
        $nonce = is_scalar($options['nonce'] ?? null) && preg_match(self::NONCE_PATTERN, (string) $options['nonce']) === 1
            ? ' nonce="' . $options['nonce'] . '"'
            : '';

        $link = sprintf(
            '<a class="kofi-button" href="%s%s" target="_blank" rel="noopener noreferrer" data-kofi-slug="%s" data-kofi-color="%s" data-kofi-text="%s" style="display:inline-block;padding:10px 18px;border-radius:6px;background:%s;color:#fff;text-decoration:none;font-weight:600">%s</a>',
            self::PAGE_URL,
            $slug,
            $slug,
            $color,
            self::e($text),
            $color,
            self::e($text)
        );

        return $link . '<script' . $nonce . '>' . self::loader() . '</script>';
    }

    /** Small inline loader; no third-party code is bundled. */
    public static function loader(): string
    {
        // The click is never cancelled: the link always opens the Ko-fi page itself
        // (works when the script is blocked or fails); the click only starts the widget.
        // One floating widget serves one page name: a click on a button of another
        // account replaces the overlay instead of keeping the first account's.
        return "(function(){if(window.kofiLoader){return;}window.kofiLoader=1;var cur=null,pend=null,busy=0;"
            . "function paint(a){try{var o=document.querySelectorAll('.floatingchat-container-wrap,.floatingchat-container-wrap-mobi');"
            . "for(var i=0;i<o.length;i++){o[i].parentNode.removeChild(o[i]);}"
            . "kofiWidgetOverlay.draw(a.getAttribute('data-kofi-slug'),{'type':'floating-chat',"
            . "'floating-chat.donateButton.text':a.getAttribute('data-kofi-text'),"
            . "'floating-chat.donateButton.background-color':a.getAttribute('data-kofi-color'),"
            . "'floating-chat.donateButton.text-color':'#fff'});}catch(e){}}"
            . "function load(a){var k=a.getAttribute('data-kofi-slug');if(k===cur){return;}cur=k;"
            . "if(window.kofiWidgetOverlay){paint(a);return;}pend=a;if(busy){return;}busy=1;"
            . "var s=document.createElement('script');s.src='" . self::WIDGET_URL . "';s.async=true;"
            . "s.onload=function(){busy=0;paint(pend);};"
            . "s.onerror=function(){busy=0;cur=null;};"
            . "document.head.appendChild(s);}"
            . "document.addEventListener('click',function(e){var a=e.target.closest&&e.target.closest('a.kofi-button');"
            . "if(a){load(a);}});"
            . "document.addEventListener('kofi:consent',function(){var a=document.querySelector('a.kofi-button');if(a){load(a);}});"
            . "})();";
    }

    private static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
