<?php

declare(strict_types=1);

namespace Tests\Support\Backup;

use App\Backup\Recovery\BackgroundRestore;
use App\Backup\Recovery\BackgroundRestoreLauncher;
use App\Backup\Recovery\BackgroundRestoreSnapshot;
use PHPUnit\Framework\Assert;

/**
 * Waits for the restore a gate page started in its own process, so a test through the real
 * kernel reads what the restore did, as the page does once its progress ends.
 */
final class BackgroundRestoreWait
{
    private const int MOST_SECONDS = 90;

    /**
     * Waits until no restore runs, then until the process that ran it ended, so the test's folder
     * can be removed.
     *
     * @return BackgroundRestoreSnapshot|null The failed restore, or null when the backup is in place.
     */
    public static function untilItEnds(string $runtimeDir): ?BackgroundRestoreSnapshot
    {
        $record = BackgroundRestore::in($runtimeDir);
        $until = microtime(true) + self::MOST_SECONDS;
        while ($record->running() !== null) {
            Assert::assertLessThan($until, microtime(true), 'The restore in the background did not end in ' . self::MOST_SECONDS . ' seconds.');
            usleep(100_000);
        }
        self::untilTheProcessLetGoOfItsOutput($runtimeDir . '/' . BackgroundRestoreLauncher::LOG_FILE_NAME, $until);

        return $record->read();
    }

    /**
     * Waits until no process holds the restore's output file, which the launcher hands the restore
     * process as its output and the process holds until it ends, together with every other file it
     * opened. The process clears its record before it ends, so on a busy machine it can still hold
     * them when the test is over, and Windows keeps a deleted file that a process holds in its
     * folder until the process lets go of it, so the test's folder could not be removed.
     *
     * A rename tells nothing, because Windows lets one process rename a file that another holds
     * open as PHP opens it. A deleted file's name stays in its folder while any process holds it,
     * so the output is read, deleted, and written again once its name has left the folder. On Linux
     * and macOS the name leaves at once.
     */
    private static function untilTheProcessLetGoOfItsOutput(string $output, float $until): void
    {
        if (!is_file($output)) {
            return;
        }
        $text = (string) file_get_contents($output);
        unlink($output);
        while (in_array(basename($output), scandir(dirname($output)) ?: [], true)) {
            Assert::assertLessThan($until, microtime(true), 'The restore process did not end in ' . self::MOST_SECONDS . ' seconds.');
            usleep(100_000);
        }
        file_put_contents($output, $text);
    }
}
