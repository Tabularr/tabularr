<?php

declare(strict_types=1);

/**
 * Mails that presets wait for approval, and has the presets people made drawn by a new release.
 *
 *   php bin/hourly.php
 *
 * A cron job runs it every hour. It prints what it did.
 */

use PresetSite\Host\Hourly;

$root = dirname(__DIR__);
require $root . '/autoload.php';

exit(Hourly::run($root, time()));
