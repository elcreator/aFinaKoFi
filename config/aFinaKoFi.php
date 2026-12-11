<?php

/**
 * aFinaKoFi configuration, merged under `cms.settings.aFinaKoFi`.
 *
 * Override any key from `core/custom/config/cms/settings/aFinaKoFi.php`.
 * The verification token never belongs here: it is stored encrypted with the connection.
 */
return [
    'enable' => (bool) env('AFINAKOFI_ENABLE', true),

    // Page button: the Ko-fi page name, label (empty = default) and colour. Snippet parameters override these.
    'button' => [
        'slug' => (string) env('AFINAKOFI_BUTTON_SLUG', ''),
        'text' => (string) env('AFINAKOFI_BUTTON_TEXT', ''),
        'color' => (string) env('AFINAKOFI_BUTTON_COLOR', '#00B9FE'),
    ],
];
