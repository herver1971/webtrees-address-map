<?php

/**
 * Address map for webtrees — shows the addresses of events on a map, using historical data.
 *
 * @license GPL-3.0-or-later
 */

declare(strict_types=1);

namespace LopezRocchi\Webtrees\AddressMap;

use Fisharebest\Webtrees\Registry;

require_once __DIR__ . '/src/BusyException.php';
require_once __DIR__ . '/src/UnavailableException.php';
require_once __DIR__ . '/src/Geocoder.php';
require_once __DIR__ . '/src/Sites.php';
require_once __DIR__ . '/src/Wiki.php';
require_once __DIR__ . '/src/AutoState.php';
require_once __DIR__ . '/src/AddressMapModule.php';

return Registry::container()->get(AddressMapModule::class);
