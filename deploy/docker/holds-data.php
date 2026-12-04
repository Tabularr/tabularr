<?php

declare(strict_types=1);

/**
 * Says whether this container's install holds a library or a connection, by its exit code.
 *
 *   frankenphp php-cli deploy/docker/holds-data.php
 *
 * It exits 0 when the install holds one, 3 when it holds neither, and 1 when config.json cannot be
 * read, which `deploy/docker/entrypoint.sh` counts as holding data, because the steps that copy data
 * out lose nothing. It prints nothing and writes nothing. {@see \App\Core\Lifecycle\InstallContents}
 * decides.
 */

use App\Config\AppDataRoot;
use App\Core\Lifecycle\InstallContents;

require_once dirname(__DIR__, 2) . '/vendor/autoload.php';

exit(match (InstallContents::holdsData(AppDataRoot::configJsonPath())) {
    true => 0,
    false => 3,
    null => 1,
});
