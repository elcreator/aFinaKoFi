<?php

/**
 * aFinaKoFi configuration, merged under `cms.settings.aFinaKoFi`.
 *
 * Override any key from `core/custom/config/cms/settings/aFinaKoFi.php`.
 * The verification token never belongs here: it is stored encrypted with the connection.
 */
return [
    'enable' => (bool) env('AFINAKOFI_ENABLE', true),
];
