<?php

declare(strict_types=1);

/**
 * Mails one notice that messages arrived, when any did since the last one.
 *
 *   php bin/hourly.php
 *
 * A cron job of the host runs it every hour. It prints what it did.
 */

use FeedbackSite\Host\Hourly;

$root = dirname(__DIR__);
require $root . '/autoload.php';

exit(Hourly::run($root, time()));
