<?php

/**
 * aFinaKoFi configuration, merged under `cms.settings.aFinaKoFi`.
 *
 * Override any key from `core/custom/config/cms/settings/aFinaKoFi.php`.
 * The verification token never belongs here: it is stored encrypted with the connection.
 */
return [
    'enable' => (bool) env('AFINAKOFI_ENABLE', true),

    'events' => [
        // Failed handler runs before a stored event is quarantined instead of retried.
        'max_attempts' => 5,
        // Days after which a processed event loses the supporter's name, email, message, shipping
        // and Discord ids; the payment fields stay, so a redelivery is still recognised.
        'scrub_processed_after_days' => 30,
    ],
];
