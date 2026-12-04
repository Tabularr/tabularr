<?php

declare(strict_types=1);

/**
 * Checks on the host that everything the accounts need is in place, and says what is not.
 *
 *   php bin/check-host.php [FOLDER]
 *
 * FOLDER holds `private/`, the tree's own folder when it is left out. The upload names the live
 * website's folder, so a tree checks the host before it goes live. It changes nothing and prints no
 * password, secret, or key. The exit code is 1 when a check fails.
 */

use PresetSite\Host\HostCheck;

$root = dirname(__DIR__);
require $root . '/autoload.php';

exit((new HostCheck(is_string($argv[1] ?? null) && $argv[1] !== '' ? rtrim($argv[1], '/') : $root, $root))->run());
