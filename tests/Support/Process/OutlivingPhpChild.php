<?php

declare(strict_types=1);

namespace Tests\Support\Process;

/**
 * A PHP child that would outlive any deadline under test, and that says so itself if a deadline
 * fails to end it.
 *
 * The child stamps its start, prints `started`, and writes a late marker once it has lived
 * {@see LATE_SECONDS}, which is long after every deadline a test ends it by and before every later
 * limit a test sets beside it. A deadline that ended the child is proved by the child being gone
 * with no marker. The child holds a lock for as long as it lives, so a test learns that it is gone
 * from the lock, at once, and waits out no time to be sure. A busy computer took over 4 seconds to
 * end a child whose limit was 1 second, so the marker comes far later than that.
 *
 * It ends by itself once {@see end()} drops its stop file, so a test whose deadline failed
 * still leaves no running child and no held file behind.
 */
final class OutlivingPhpChild
{
    /** How long the child lives before it writes its late marker. */
    public const float LATE_SECONDS = 20.0;

    /** How long the child lives at most, which a deadline that failed would have waited for. */
    public const float LIFE_SECONDS = 60.0;

    /** How long {@see end()} waits for the child's files to be released. */
    private const float RELEASE_SECONDS = 60.0;

    private readonly string $started;

    private readonly string $late;

    private readonly string $stop;

    /** The file the child keeps locked while it lives. */
    private readonly string $alive;

    /** @param string $directory A directory of the test's own, outside the runner's temp folder. */
    public function __construct(string $directory)
    {
        $this->started = $directory . '/started';
        $this->late = $directory . '/late';
        $this->stop = $directory . '/stop';
        $this->alive = $directory . '/alive';
    }

    /** The file the child creates once it runs, for {@see \Tests\Support\Clock\ClockHeldUntilFile}. */
    public function startedFile(): string
    {
        return $this->started;
    }

    /** The child's code, for `php -r`. It prints `finished` only if it lives its whole life. */
    public function code(): string
    {
        return '$alive = fopen(' . var_export($this->alive, true) . ', "c"); flock($alive, LOCK_EX);'
            . ' echo "started"; file_put_contents(' . var_export($this->started, true) . ', (string) (hrtime(true) / 1e9));'
            . ' $t0 = hrtime(true);'
            . ' while (!is_file(' . var_export($this->stop, true) . ')) {'
            . ' $lived = (hrtime(true) - $t0) / 1e9;'
            . ' if ($lived >= ' . self::LATE_SECONDS . ' && !is_file(' . var_export($this->late, true) . ')) {'
            . ' file_put_contents(' . var_export($this->late, true) . ', (string) $lived); }'
            . ' if ($lived >= ' . self::LIFE_SECONDS . ') { echo "finished"; break; }'
            . ' usleep(50000); }';
    }

    /** When the child started, on the `hrtime()` clock in seconds. */
    public function startedAt(): float
    {
        return (float) file_get_contents($this->started);
    }

    /**
     * Whether the child lived {@see LATE_SECONDS}. It first waits until the child is gone or has
     * written its marker, so a child that a deadline did not end has had the time to say so.
     */
    public function outlivedItsDeadline(): bool
    {
        // A child ended while PHP was still starting never made the file.
        $handle = is_file($this->alive) ? fopen($this->alive, 'r+') : false;
        while ($handle !== false && !is_file($this->late) && !flock($handle, LOCK_EX | LOCK_NB)) {
            usleep(20_000);
            clearstatcache();
        }
        if ($handle !== false) {
            fclose($handle);
        }

        return is_file($this->late);
    }

    /** Tells a child still running to end, then waits as {@see awaitRelease()} does. */
    public function end(string $heldDirectory): void
    {
        if (is_dir(dirname($this->stop))) {
            @file_put_contents($this->stop, 'stop');
        }
        self::awaitRelease($heldDirectory);
    }

    /**
     * Waits until no name is listed under `$heldDirectory`, removing each file it can. A Windows
     * child that was killed holds its redirect files until it has exited, which took more than
     * 4 s with processes starting and ending beside it. A held file the runner already deleted
     * stays listed until then, so the wait counts names, not files it failed to delete.
     */
    public static function awaitRelease(string $heldDirectory): void
    {
        $giveUpAt = hrtime(true) / 1e9 + self::RELEASE_SECONDS;
        while (self::removeFilesUnder($heldDirectory) > 0 && hrtime(true) / 1e9 < $giveUpAt) {
            usleep(50_000);
        }
    }

    /**
     * Waits until `$file` exists, for a file another process writes once it has let go.
     * Returns at the same bound as {@see awaitRelease()}, and the caller asserts on the file.
     */
    public static function awaitFile(string $file): void
    {
        $giveUpAt = hrtime(true) / 1e9 + self::RELEASE_SECONDS;
        while (!is_file($file) && hrtime(true) / 1e9 < $giveUpAt) {
            usleep(50_000);
        }
    }

    /** Removes what it can under `$directory`, and returns how many files are still listed. */
    private static function removeFilesUnder(string $directory): int
    {
        if (!is_dir($directory)) {
            return 0;
        }
        $listed = 0;
        foreach (self::namesIn($directory) as $name) {
            $path = $directory . '/' . $name;
            if (is_dir($path)) {
                $listed += self::removeFilesUnder($path);
                continue;
            }
            @unlink($path);
        }
        foreach (self::namesIn($directory) as $name) {
            if (!is_dir($directory . '/' . $name)) {
                $listed++;
            }
        }

        return $listed;
    }

    /** @return list<string> */
    private static function namesIn(string $directory): array
    {
        $names = @scandir($directory);

        return $names === false ? [] : array_values(array_diff($names, ['.', '..']));
    }
}
