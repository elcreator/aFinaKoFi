<?php

/**
 * English source messages. The only locale edited by hand; other locales are
 * produced from it by a translator.
 */
return [
    'module_name' => 'aFinaKoFi',
    'connector_kofi' => 'Ko-fi',

    'field_label' => 'Display name',
    'field_page' => 'Ko-fi page name',
    'field_verification_token' => 'Verification token',

    'webhook_url_help' => 'Paste this address into Ko-fi under Settings, API, Webhooks.',

    'health_ok' => 'The connection is ready to receive notifications.',
    'health_intake_missing' => 'Ko-fi notifications cannot be received yet: the webhook intake is not installed.',
    'health_body_stored' => 'aFina is set to store raw webhook bodies (webhooks.store_body or the queued handoff). Ko-fi sends the verification token inside the body, so it would be stored in plain text. Turn body storage off for this site.',
    'health_token' => 'Verification token',
    'health_token_missing' => 'The verification token is not set. Copy it from Settings, API, Webhooks in your Ko-fi account.',
    'health_status' => 'Connection status',
    'health_test_mode' => 'Test connection: use it with the test notification from Ko-fi, not with real payments.',
    'health_https' => 'Secure address',
    'health_https_message' => 'Ko-fi delivers webhooks only to https:// addresses. The site address is not https.',

    'error_not_kofi' => 'This is not a Ko-fi connection.',
    'error_settings_invalid' => 'The connection settings are invalid.',
    'error_token_invalid' => 'The verification token is empty, too long or contains spaces.',
];
