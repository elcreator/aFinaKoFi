<?php

/**
 * aFinaKoFi configuration, merged under `cms.settings.aFinaKoFi`.
 *
 * Override any key from `core/custom/config/cms/settings/aFinaKoFi.php`.
 * The verification token never belongs here: it is stored encrypted with the connection.
 */
return [
    'enabled' => (bool) env('AFINAKOFI_ENABLED', true),

    'events' => [
        // Failed handler runs before a stored event is quarantined instead of retried.
        'max_attempts' => 5,
        // A failed event is retried after 1, 2, 4... minutes, up to this many.
        'max_backoff_minutes' => 60,
        // Days after which a processed event loses the supporter's name, email, message, shipping
        // and Discord ids; the payment fields stay, so a redelivery is still recognised.
        'scrub_processed_after_days' => 30,
    ],

    'subscriptions' => [
        // Days a subscription stays active after its monthly period ended without a new payment.
        'grace_days' => 3,
        // Days without any webhook, while subscriptions are active, before health warns.
        // `afinakofi:dismiss-silence {connection}` hides it for one connection until its next Ko-fi event.
        'silent_days' => 35,
        // false turns the silence warning off for every connection.
        'silence_warning' => true,
    ],

    // Page button: the Ko-fi page name, label (empty = default) and colour. Snippet parameters override these.
    'button' => [
        'slug' => (string) env('AFINAKOFI_BUTTON_SLUG', ''),
        'text' => (string) env('AFINAKOFI_BUTTON_TEXT', ''),
        'color' => (string) env('AFINAKOFI_BUTTON_COLOR', '#00B9FE'),
    ],
];
