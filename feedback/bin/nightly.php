<?php

declare(strict_types=1);

/**
 * Deletes each message 12 months after it arrived.
 *
 *   php bin/nightly.php
 *
 * A cron job of the host runs it every night. It prints what it did.
 */

use FeedbackSite\Host\Nightly;

$root = dirname(__DIR__);
require $root . '/autoload.php';

exit(Nightly::run($root, time()));
