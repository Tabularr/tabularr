<?php

declare(strict_types=1);

use App\MediaInfo\Services\MediaInfoSyncRunner;

require_once __DIR__ . '/_cli_bootstrap.php';

[, $container] = cli_boot();

/** @var MediaInfoSyncRunner $task */
$task = $container->get(MediaInfoSyncRunner::class);
$task->run();
