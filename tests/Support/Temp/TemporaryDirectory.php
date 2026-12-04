<?php

declare(strict_types=1);

namespace Tests\Support\Temp;

/**
 * Creates the temporary directories tests work in, and removes them again.
 *
 * Creation is one implementation rather than a line rewritten per test, because the removal
 * that pairs with it is the part every test got wrong. A hand-rolled teardown unlinks a list
 * of filenames it expects, so a file the subject renamed, a `-wal` sidecar SQLite wrote, or a
 * subdirectory a task created all survive it, and the `rmdir` that follows fails on a
 * directory that is not empty.
 *
 * Every directory sits under one per-process parent, so a process killed before it can clean
 * up, which is what Infection does to a timed-out mutant, leaves one named tree instead of
 * loose entries in a directory shared with the rest of the machine.
 */
final class TemporaryDirectory
{
    /** Per-process parent, created on first use. */
    private static ?string $parent = null;

    /** @var list<string> directories handed out by create() and not yet removed */
    private static array $outstanding = [];

    /**
     * An empty directory of its own, under the parent for this process.
     *
     * @param string $prefix names the directory for whoever reads a leak report. It carries no
     *        uniqueness of its own, so a fixed word is the right argument.
     */
    public static function create(string $prefix): string
    {
        $directory = self::createFresh(self::parent() . '/' . $prefix . '-', static fn(): string => bin2hex(random_bytes(4)));

        self::$outstanding[] = $directory;

        return $directory;
    }

    /**
     * Removes a tree and reports what is left of it.
     *
     * The return value is the diagnosis rather than a boolean, because the surviving entries
     * name the cause. A database file still there means a connection is still open, which on
     * Windows refuses the unlink.
     *
     * @return list<string> surviving paths, deepest first. Empty means the tree is gone.
     */
    public static function remove(string $directory): array
    {
        self::$outstanding = array_values(array_filter(
            self::$outstanding,
            static fn(string $known): bool => $known !== $directory,
        ));

        if (!is_dir($directory)) {
            return [];
        }

        // Before the removal rather than after a failure, so the removal itself has one
        // outcome and a warning from it always means a real problem. A test hands its
        // database to a service, the two reference each other, and the cycle keeps the
        // SQLite3 object alive past the test that owns it with nothing referencing it.
        // Collecting the cycle closes the handle, and on Windows only a closed handle can be
        // unlinked. Measured on JellyfinFamilySyncServiceTest: 58 leaked directories per run
        // without this call, 0 with it.
        gc_collect_cycles();

        self::removeTree($directory);

        $survivors = self::survivorsOf($directory);
        if ($survivors !== []) {
            // Back on the list, so the sweep at the end of the process gets what this
            // moment could not. A handle held now is usually gone by then.
            self::$outstanding[] = $directory;
        }

        return $survivors;
    }

    /**
     * Directories create() handed out that nothing has removed yet.
     *
     * @return list<string>
     */
    public static function outstanding(): array
    {
        return self::$outstanding;
    }

    /** The parent this process creates under, or null when it never created one. */
    public static function parentDirectory(): ?string
    {
        return self::$parent;
    }

    private static function parent(): string
    {
        if (self::$parent !== null) {
            return self::$parent;
        }

        // Forward slashes, matching `PathNormalizer`, because a test compares these paths
        // against paths the app produced and the app normalizes every one of them.
        $base = rtrim(str_replace(DIRECTORY_SEPARATOR, '/', sys_get_temp_dir()), '/');

        // Short on purpose. Everything a test builds is nested inside this, and MAX_PATH is
        // 260 characters for the Windows APIs PHP calls.
        $parent = self::createFresh($base . '/scripts-t-' . getmypid() . '-', static fn(): string => bin2hex(random_bytes(4)));

        // The parent outlives every test, so something has to take it away at the end. This
        // sweep is best effort and says nothing, because at shutdown there is no test left to
        // fail and no way to move the exit code. The strict check is per test, in
        // {@see CreatesTemporaryDirectories::removeTemporaryDirectories()}.
        //
        // It also covers a directory created outside a test, which {@see \Tests\Support\ToolPaths}
        // does, because the config.json it writes has to outlive the test that read it.
        register_shutdown_function(static function (): void {
            foreach (self::$outstanding as $directory) {
                self::removeQuietly($directory);
            }
            self::$outstanding = [];

            if (self::$parent !== null) {
                self::removeQuietly(self::$parent);
            }
        });

        return self::$parent = $parent;
    }

    /**
     * A new directory named by the stem and a suffix, never one that was there before. A name that is
     * taken draws the next suffix, because Windows reuses process ids and the shared temp directory
     * holds the parents of killed processes, so a new process can draw a parent's name that is
     * already there, and `mkdir` on it warns, which fails the test that asked.
     *
     * @param \Closure(): string $suffix
     */
    public static function createFresh(string $stem, \Closure $suffix): string
    {
        for ($attempt = 0; $attempt < 100; $attempt++) {
            $directory = $stem . $suffix();
            if (!file_exists($directory)) {
                if (!mkdir($directory, 0777, true)) {
                    throw new \RuntimeException('Could not create the temporary directory ' . $directory . '.');
                }

                return $directory;
            }
        }

        throw new \RuntimeException('Every name drawn under ' . $stem . ' was taken.');
    }

    /**
     * Depth first, so a directory is removed after the entries inside it.
     *
     * Nothing here is suppressed. A failure has to reach the caller, and hiding the warning is
     * what let two teardowns miss their target for months.
     */
    private static function removeTree(string $directory): void
    {
        foreach (array_diff(scandir($directory) ?: [], ['.', '..']) as $name) {
            $entry = $directory . '/' . $name;

            // A link is removed, never followed, so what it points at is left alone.
            //
            // Windows refuses `unlink` on a symlink to a directory and `rmdir` on a symlink
            // to a file, and `is_dir` follows the link, so a link whose target this walk has
            // already removed reads as neither. That case takes the directory call first and
            // keeps the other in reserve, which is the only suppressed call here: its failure
            // is the answer to which kind of link it is.
            if (is_link($entry)) {
                if (is_file($entry)) {
                    unlink($entry);
                } elseif (!@rmdir($entry)) {
                    unlink($entry);
                }

                continue;
            }

            if (is_dir($entry)) {
                self::removeTree($entry);

                continue;
            }

            unlink($entry);
        }

        rmdir($directory);
    }

    /**
     * Removes a tree without reporting, for the shutdown sweep.
     *
     * Suppressed here and nowhere else. A handle still open at shutdown belongs to a process
     * that is ending anyway, and a warning printed after the last test would land in the
     * output Infection grades without a test to attribute it to.
     */
    private static function removeQuietly(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        foreach (array_diff(scandir($directory) ?: [], ['.', '..']) as $name) {
            $entry = $directory . '/' . $name;

            if (is_dir($entry) && !is_link($entry)) {
                self::removeQuietly($entry);

                continue;
            }

            is_link($entry) && is_dir($entry) ? @rmdir($entry) : @unlink($entry);
        }

        @rmdir($directory);
    }

    /**
     * What is still on disk under a path, deepest first.
     *
     * Public because it is the diagnosis {@see remove()} hands back, and a stuck handle cannot
     * be staged portably. Windows refuses to unlink an open file and Linux does not, so the
     * listing is proved directly rather than through a leak one machine can produce.
     *
     * @return list<string>
     */
    public static function survivorsOf(string $directory): array
    {
        if (!is_dir($directory)) {
            return [];
        }

        $found = [];
        foreach (array_diff(scandir($directory) ?: [], ['.', '..']) as $name) {
            $entry = $directory . '/' . $name;
            $found = array_merge($found, is_dir($entry) && !is_link($entry) ? self::survivorsOf($entry) : [$entry]);
        }
        $found[] = $directory;

        return $found;
    }
}
