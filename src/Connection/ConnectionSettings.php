<?php

namespace Elcreator\aFinaKoFi\Connection;

/** Validated settings of one connection: non-secret config, environment and the write-only token. */
final class ConnectionSettings
{
    public const ENVIRONMENTS = ['live', 'test'];
    private const LABEL_LIMIT = 100;
    private const TOKEN_LIMIT = 256;
    private const PAGE_LIMIT = 64;

    private function __construct(public readonly string $label, public readonly string $page)
    {
    }

    /** @param array<string, mixed> $config */
    public static function fromArray(array $config): self
    {
        $label = trim((string) ($config['label'] ?? ''));
        $page = trim((string) ($config['page'] ?? ''));

        // Accept a pasted page address and keep only the page name.
        $page = preg_replace('~^(?:https?://)?(?:www\.)?ko-fi\.com/~i', '', $page);
        $page = trim((string) $page, '/');

        if (mb_strlen($label) > self::LABEL_LIMIT
            || ($page !== '' && (strlen($page) > self::PAGE_LIMIT || preg_match('/^[A-Za-z0-9_.-]+$/', $page) !== 1))) {
            throw new KofiSettingsException('aFinaKoFi::global.error_settings_invalid');
        }

        return new self($label, $page);
    }

    public static function assertEnvironment(string $environment): void
    {
        if (!in_array($environment, self::ENVIRONMENTS, true)) {
            throw new KofiSettingsException('aFinaKoFi::global.error_settings_invalid');
        }
    }

    /** Returns the token as submitted; the exception never echoes it. */
    public static function assertVerificationToken(string $token): string
    {
        if ($token === '' || strlen($token) > self::TOKEN_LIMIT || preg_match('/\s|[[:cntrl:]]/', $token) === 1) {
            throw new KofiSettingsException('aFinaKoFi::global.error_token_invalid');
        }

        return $token;
    }
}
