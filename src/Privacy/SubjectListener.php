<?php

namespace Elcreator\aFinaKoFi\Privacy;

use Elcreator\aFina\Privacy\SharedSubject;

/**
 * aFinaKoFi's answer to `evo.SubjectData {action, subject: {email, user_id, external_ids}, dry_run}`,
 * which aFina's `afina:subject:*` commands fire: the stored Ko-fi events of the subject, as
 * `{package, locations, found, exported?, erased?}`, or null when there are none. Export and erase
 * are answered only while the owner switched on aFina's `privacy.shared_subject`.
 */
final class SubjectListener
{
    public const EVENT = 'evo.SubjectData';
    public const PACKAGE = 'aFinaKoFi';

    /** @param \Closure(): KofiSubjectData $data */
    public function __construct(private \Closure $data)
    {
    }

    /** @return array{package: string, locations: list<string>, found: int, exported?: list<array<string, mixed>>, erased?: int}|null */
    public function __invoke(mixed $payload = null): ?array
    {
        $action = is_array($payload) ? ($payload['action'] ?? null) : null;
        $subject = is_array($payload) && is_array($payload['subject'] ?? null) ? $payload['subject'] : [];
        $email = is_string($subject['email'] ?? null) ? KofiSubjectData::email($subject['email']) : null;
        $ids = is_array($subject['external_ids'] ?? null) ? array_values(array_filter($subject['external_ids'], 'is_string')) : [];

        if (!in_array($action, ['find', 'export', 'erase'], true) || ($email === null && $ids === []) || ($action !== 'find' && !SharedSubject::enabled())) {
            return null;
        }

        $data = ($this->data)();
        $found = $data->count($email, $ids);

        if ($found === 0) {
            return null;
        }

        $answer = ['package' => self::PACKAGE, 'locations' => KofiSubjectData::LOCATIONS, 'found' => $found];
        // Anything but an explicit false is a dry run: an erase never happens by omission.
        $dryRun = ($payload['dry_run'] ?? true) !== false;

        if ($action === 'export' && !$dryRun) {
            $answer['exported'] = $data->export($email, $ids);
        }

        if ($action === 'erase' && !$dryRun) {
            $erasureId = $payload['erasure_id'] ?? null;
            // Without an actor and a reason this throws; aFina then lists the package as failed.
            $answer['erased'] = $data->erase($email, $ids, is_string($payload['actor'] ?? null) ? $payload['actor'] : '',
                is_string($payload['reason'] ?? null) ? $payload['reason'] : '', is_scalar($erasureId) ? (string) $erasureId : null);
        }

        return $answer;
    }
}
