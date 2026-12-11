<?php

namespace Elcreator\aFinaKoFi\Connection;

/** Carries a translation key and never a submitted value. */
final class KofiSettingsException extends \InvalidArgumentException
{
    public function __construct(public readonly string $messageKey)
    {
        parent::__construct($messageKey);
    }
}
