<?php

namespace Elcreator\aFinaKoFi\Webhooks;

/**
 * A tolerantly parsed Ko-fi delivery: form-urlencoded, the `data` field holds the JSON payload.
 * Parsing never throws: an authentic payload that does not fit is quarantined later, not refused.
 */
final readonly class KofiEvent
{
    /** Ko-fi type => family. The page lists `Tip`, its "Single tip" example sends `Donation`. */
    public const TYPES = [
        'Tip' => 'donation',
        'Donation' => 'donation',
        'Subscription' => 'subscription',
        'Commission' => 'commission',
        'Shop Order' => 'shop_order',
    ];

    /** Every "Send … test" button of the Ko-fi dashboard uses this transaction id. */
    public const TEST_TRANSACTION_ID = '00000000-1111-2222-3333-444444444444';

    /**
     * @param array<string, mixed> $data the payload without `verification_token`
     * @param string|null $dedupKey null when the payload carries no usable id
     * @param string|null $problem why the payload cannot be processed, null when it can
     */
    private function __construct(
        public string $type,
        public ?string $family,
        public ?string $messageId,
        public ?string $transactionId,
        public bool $test,
        public array $data,
        public ?string $dedupKey,
        public ?string $problem,
    ) {
    }

    /** The decoded `data` JSON object, or null when the body has none. */
    public static function decode(string $rawBody): ?array
    {
        parse_str($rawBody, $form);
        $json = is_string($form['data'] ?? null) ? json_decode($form['data'], true) : null;

        return is_array($json) && !array_is_list($json) ? $json : null;
    }

    /** @param array<string, mixed> $payload */
    public static function fromPayload(array $payload): self
    {
        unset($payload['verification_token']);

        $type = is_string($payload['type'] ?? null) && preg_match('/^[A-Za-z ]{1,64}\z/', $payload['type']) === 1 ? $payload['type'] : '';
        $id = static fn (mixed $v): ?string => is_string($v) && preg_match('/^[A-Za-z0-9._-]{1,100}\z/', $v) === 1 ? $v : null;
        $messageId = $id($payload['message_id'] ?? null);
        $transactionId = $id($payload['kofi_transaction_id'] ?? null);
        $test = $transactionId === self::TEST_TRANSACTION_ID;

        // A retry keeps message_id and the transaction, so a live payment is keyed on its transaction
        // (also catching a resend under a new message_id). Test sends all share one transaction id.
        $key = match (true) {
            $transactionId !== null && !$test => 'tx:' . $transactionId,
            $messageId !== null => 'msg:' . $messageId,
            default => null,
        };

        $problem = match (true) {
            !isset(self::TYPES[$type]) => 'unknown_type',
            $transactionId === null => 'missing_transaction_id',
            $key === null => 'missing_message_id',
            default => null,
        };

        return new self($type, self::TYPES[$type] ?? null, $messageId, $transactionId, $test, $payload, $key, $problem);
    }

    public static function parse(string $rawBody): ?self
    {
        $payload = self::decode($rawBody);

        return $payload === null ? null : self::fromPayload($payload);
    }
}
