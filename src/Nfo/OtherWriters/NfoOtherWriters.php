<?php

declare(strict_types=1);

namespace App\Nfo\OtherWriters;

use App\Connections\Registry\ConnectionPortRegistry;

/**
 * The services that may write NFO files, collected from the connection modules.
 *
 * @extends ConnectionPortRegistry<NfoOtherWriter>
 */
final class NfoOtherWriters extends ConnectionPortRegistry {}
