<?php

declare(strict_types=1);

/**
 * Exports every public preset a person made, with its author and its license.
 *
 *   php bin/weekly.php
 *
 * A cron job runs it once a week. It prints what it did and changes nothing in the database.
 */

use PresetSite\Host\Weekly;

$root = dirname(__DIR__);
require $root . '/autoload.php';

exit(Weekly::run($root, time()));
