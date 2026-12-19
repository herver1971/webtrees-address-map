<?php

/**
 * External lookups are not possible now. The reason is one of the REASON_* constants.
 * Nothing is cached when this happens.
 *
 * @license GPL-3.0-or-later
 */

declare(strict_types=1);

namespace LopezRocchi\Webtrees\AddressMap;

use RuntimeException;

final class UnavailableException extends RuntimeException
{
    public const string REASON_SERVICE = 'service';   // the geocoding service failed or asked us to stop
    public const string REASON_LOCK    = 'lock';      // the lock file cannot be created in the data folder
    public const string REASON_QUOTA   = 'quota';     // the user has used up their lookups for now

    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }
}
