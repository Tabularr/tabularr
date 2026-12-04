<?php

declare(strict_types=1);

/**
 * Deletes what is kept no longer, counts the ratings again, lists their bursts, and dumps the database
 * above the web root.
 *
 *   php bin/nightly.php
 *
 * A cron job runs it once a day. It prints what it did. A night without a backup ends with exit code 1.
 */

use PresetSite\Host\Nightly;

$root = dirname(__DIR__);
require $root . '/autoload.php';

exit(Nightly::run($root, time()));
