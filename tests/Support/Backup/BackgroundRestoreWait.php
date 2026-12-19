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
     * Waits until no restore runs, then until the process let go of its output file, which on
     * Windows it holds open until it ends, so the test's folder can be removed.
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
        $output = $runtimeDir . '/' . BackgroundRestoreLauncher::LOG_FILE_NAME;
        while (is_file($output) && !@rename($output, $output . '.read')) {
            Assert::assertLessThan($until, microtime(true), 'The restore process did not end in ' . self::MOST_SECONDS . ' seconds.');
            usleep(100_000);
        }
        if (is_file($output . '.read')) {
            rename($output . '.read', $output);
        }

        return $record->read();
    }
}
