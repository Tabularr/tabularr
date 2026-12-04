<?php

declare(strict_types=1);

namespace Tests\Support\DataRoot;

use App\Config\AppDataRoot;

/**
 * Points {@see AppDataRoot} at a disposable directory for the length of one test, including any
 * process the subject spawns.
 *
 * A test needs this when its subject boots the application or spawns a child that does. With no
 * `TABULARR_DATA_DIR` in the environment, {@see AppDataRoot} resolves to `<checkout>/data`, so the boot
 * scaffolds `config.json`, `databases/`, `logs/`, `runtime/`, `backups/`, `temp/` and
 * `transcode/` inside the working tree. That is the stray root
 * {@see StrayDataRootGuardExtension} exists to catch, and the one that makes a preview server
 * started from this checkout serve an empty library (docs/DATA_DIRECTORY.md).
 *
 * A mutant can reach a boot the unmutated tree never reaches. The guard's `exit()` then removes
 * PHPUnit's summary, and Infection scores the run as a kill (trap 24). Pinning the root is what
 * makes those runs gradable.
 *
 * The pin is `putenv()` rather than `$_ENV`. `proc_open()` is called with a null environment so a
 * child inherits the parent's, and `putenv()` is what changes the block a spawn inherits. Setting
 * only `$_ENV` and `$_SERVER` would fix `AppDataRoot` in this process and leave the child still
 * writing into the checkout.
 *
 * `resetForTests()` on both sides matters as much. `resolve()` memoizes for the process
 * lifetime, so an earlier test in the same process has usually resolved already and a bare
 * `putenv()` would never take.
 */
trait PinsATemporaryDataRoot
{
    private ?string $pinnedDataRoot = null;

    /** Call from `setUp()`, before the subject is built. */
    protected function pinTemporaryDataRoot(): void
    {
        $this->pinnedDataRoot = sys_get_temp_dir()
            . DIRECTORY_SEPARATOR . 'scripts-data-root-' . bin2hex(random_bytes(6));

        putenv(AppDataRoot::ENV_VAR . '=' . $this->pinnedDataRoot);
        AppDataRoot::resetForTests();
    }

    /** Call from `tearDown()`. Removes whatever the run, or a spawned child, put there. */
    protected function unpinTemporaryDataRoot(): void
    {
        putenv(AppDataRoot::ENV_VAR);
        AppDataRoot::resetForTests();

        $root                 = $this->pinnedDataRoot;
        $this->pinnedDataRoot = null;

        if ($root !== null && is_dir($root)) {
            self::removeTemporaryTree($root);
        }
    }

    /**
     * Depth-first and quiet. A SQLite handle the spawned child still holds blocks deletion on
     * Windows, and a temp directory that outlives one test is not a reason to fail it. The guard
     * that matters watches the checkout rather than this.
     */
    private static function removeTemporaryTree(string $directory): void
    {
        foreach (array_diff(scandir($directory) ?: [], ['.', '..']) as $name) {
            $entry = $directory . DIRECTORY_SEPARATOR . $name;

            if (is_dir($entry) && !is_link($entry)) {
                self::removeTemporaryTree($entry);

                continue;
            }

            @unlink($entry);
        }

        @rmdir($directory);
    }
}
