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
    'field_account_help' => 'A short name for this connection, such as main: letters, digits, dots, dashes or underscores. It cannot be changed later.',
    'field_verification_token_help' => 'From Ko-fi: Settings, API, Webhooks (Advanced). No spaces.',
    'field_page_help' => 'The name at the end of your page address (ko-fi.com/yourname).',

    'webhook_url_help' => 'Paste this address into Ko-fi under Settings, API, Webhooks.',

    'health_ok' => 'The connection is ready to receive notifications.',
    'health_intake_missing' => 'Ko-fi notifications cannot be received yet: the webhook intake is not installed.',
    'health_events_quarantined' => ':count Ko-fi event(s) could not be processed and were set aside for review.',
    'health_events_retrying' => ':count Ko-fi event(s) failed and wait for a later retry.',
    'health_events_pending' => ':count Ko-fi event(s) are waiting to be processed (afinakofi:drain runs every minute).',
    'health_silent_message' => 'Subscriptions were active when the last Ko-fi webhook arrived, and none has arrived for a long time since. Check the webhook address and verification token in your Ko-fi settings. If everyone has really left, hide this warning with `php artisan afinakofi:dismiss-silence :connection`; the next Ko-fi event brings it back.',
    'silence_dismissed' => 'The silence warning is hidden until the next Ko-fi event arrives.',
    'health_reconciliation' => 'Last Ko-fi export check: :mismatched payment(s) differ from the recorded facts and :missing recorded payment(s) are missing from the export. Nothing was corrected.',
    'import_done' => 'Export read: :rows row(s), :created recorded, :existing already known, :skipped skipped.',
    'import_failed' => 'The export cannot be used: :reason.',
    'health_token' => 'Verification token',
    'health_token_missing' => 'The verification token is not set. Copy it from Settings, API, Webhooks in your Ko-fi account.',
    'health_status' => 'Connection status',
    'health_test_mode' => 'Test connection: use it with the test notification from Ko-fi, not with real payments.',
    'health_https' => 'Secure address',
    'health_https_message' => 'Ko-fi delivers webhooks only to https:// addresses. The site address is not https.',

    'button_text' => 'Support me on Ko-fi',

    'error_not_kofi' => 'This is not a Ko-fi connection.',
    'error_settings_invalid' => 'The connection settings are invalid.',
    'error_token_invalid' => 'The verification token is empty, too long or contains spaces.',
];
