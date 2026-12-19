<?php

declare(strict_types=1);

/**
 * Reads the waveform of one audio track of a video for the pages of Edit Subtitles that wait for it.
 *
 *     php bin/waveform-read.php <media file id> <audio track>
 *
 * {@see \App\MediaProcessing\Subtitles\Waveform\WaveformReadLauncher} starts it, detached, so the
 * request that asked answers at once. It reads while a page waits, keeps the waveform, and tells
 * the pages through Mercure. See {@see \App\MediaProcessing\Subtitles\Waveform\WaveformReadJob}.
 *
 * Exit codes: 0 = the read ended, was stopped, or runs in another process, 1 = the read failed,
 * 2 = bad arguments.
 */

use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Waveform\WaveformReadJob;

require_once __DIR__ . '/_cli_bootstrap.php';

// FrankenPHP's php-cli puts its own name before the script in some versions, so the arguments
// are the ones after the script's own path.
$arguments = $GLOBALS['argv'] ?? [];
$arguments = is_array($arguments) ? array_values($arguments) : [];
$scriptAt = 0;
foreach ($arguments as $index => $argument) {
    if (is_string($argument) && basename($argument) === basename(__FILE__)) {
        $scriptAt = $index;
        break;
    }
}
$arguments = array_values(array_filter(array_slice($arguments, $scriptAt + 1), is_string(...)));

$mediaFileId = $arguments[0] ?? '';
$audioStream = $arguments[1] ?? '';
if (!ctype_digit($mediaFileId) || (int) $mediaFileId < 1 || !ctype_digit($audioStream)) {
    fwrite(STDERR, "Usage: php bin/waveform-read.php <media file id> <audio track>\n");
    exit(2);
}

[, $container] = cli_boot();
/** @var ResultHandler $resultHandler */
$resultHandler = $container->get(ResultHandler::class);
/** @var WaveformReadJob $job */
$job = $container->get(WaveformReadJob::class);

$read = $job->run((int) $mediaFileId, (int) $audioStream)->log($resultHandler, 'waveform-read');
fwrite(STDOUT, $read->getMessage() . PHP_EOL);
exit($read->isFailure() ? 1 : 0);
