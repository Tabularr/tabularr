<?php

declare(strict_types=1);

use App\Core\Logging\BootError;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextExtractionQueueRunner;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextExtractionRunner;

require_once __DIR__ . '/_cli_bootstrap.php';

/**
 * Drains queued subtitle extractions in one reserved worker slot.
 * The entry's request.json names the video. Slot locks bound concurrent workers.
 */

$entry = (string) ($argv[1] ?? '');
if ($entry === '' || !ctype_digit($entry)) {
    BootError::log('Usage: php bin/embedded-text-extract.php <worker-slot>', 'embedded-text-extract', 'ERROR');
    exit(EmbeddedTextExtractionRunner::EXIT_USAGE);
}

[, $container] = cli_boot([
    'write-log-file' => true,
    'formatting' => false,
]);

/** @var EmbeddedTextExtractionQueueRunner $runner */
$runner = $container->get(EmbeddedTextExtractionQueueRunner::class);

exit($runner->run((int) $entry));
