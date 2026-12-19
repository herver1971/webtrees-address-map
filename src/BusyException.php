<?php

/**
 * Another lookup holds the turn for external requests: try again in a few seconds.
 *
 * @license GPL-3.0-or-later
 */

declare(strict_types=1);

namespace LopezRocchi\Webtrees\AddressMap;

use RuntimeException;

final class BusyException extends RuntimeException
{
}
