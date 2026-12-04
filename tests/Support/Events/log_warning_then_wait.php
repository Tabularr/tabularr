<?php

declare(strict_types=1);

/**
 * Logs one warning, writes the marker file named by its argument, then waits to be killed,
 * for {@see \Tests\Integration\Core\Events\KilledProcessKeepsItsWarningTest}.
 */

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;

require_once dirname(__DIR__, 3) . '/bin/_cli_bootstrap.php';

[, $container] = cli_boot([
    'write-log-file' => true,
    'formatting' => false,
]);

/** @var LoggerInterface $logger */
$logger = $container->get(LoggerInterface::class);
$logger->warning('MediaInfo could not read /music/Zz Broken Artist/Track 1.wav', LogCategory::forClass(LoggerInterface::class));

$marker = $argv[1] ?? '';
if ($marker !== '') {
    file_put_contents($marker, 'logged');
}
sleep(60);
