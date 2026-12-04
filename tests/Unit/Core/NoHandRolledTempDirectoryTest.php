<?php

declare(strict_types=1);

namespace Tests\Unit\Core;

use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Temporary directories in `tests/` come from {@see CreatesTemporaryDirectories} and nowhere
 * else.
 *
 * A test that builds its own path from `sys_get_temp_dir()` writes its own teardown, and the
 * teardown is the half that goes wrong. It unlinks the filenames its author expected, so a
 * subdirectory the subject created, a `-wal` sidecar SQLite wrote, or a file the subject
 * renamed survives it, the `rmdir` that follows fails on a directory that is not empty, and
 * the `@` in front of both hides it. That is not hypothetical: 740 directories survived one
 * full run of this suite, and Infection runs the suite once per mutant.
 *
 * The check is the pairing rather than the call. Handing `sys_get_temp_dir()` to a mock or
 * asserting against it creates nothing and leaks nothing, so it stays allowed. What this
 * refuses is deriving a path from it and then creating something there.
 */
final class NoHandRolledTempDirectoryTest extends TestCase
{
    private const string REPO_ROOT = __DIR__ . '/../../..';

    /**
     * The floor of `.php` files the scan must yield.
     *
     * {@see phpFilesIn()} returns `[]` for a path it cannot resolve, so a renamed directory
     * would empty the scan and leave this gate reporting clean about a tree it never opened.
     * Set well under the real count, which is about 1,500.
     */
    private const int FILE_FLOOR = 500;

    /**
     * Files allowed to build a temporary path by hand, with the reason each is here.
     *
     * Keep this list shrinking. An entry is a known gap rather than a permission.
     */
    private const array EXEMPT_FILES = [
        // Has to spell the banned shape out in order to ban it.
        'tests/Unit/Core/NoHandRolledTempDirectoryTest.php',
        // Pins TABULARR_DATA_DIR for a spawned child, and removes the root quietly on purpose,
        // because a handle the child still holds is not a reason to fail the parent.
        'tests/Support/DataRoot/PinsATemporaryDataRoot.php',
    ];

    /**
     * The one implementation, which every other file is required to call.
     *
     * The whole directory rather than the one class, because the trait's docblock names
     * `tempnam()` in order to say what it replaces.
     */
    private const array EXEMPT_DIRS = ['tests/Support/Temp/'];

    public function testNoTestBuildsItsOwnTemporaryDirectory(): void
    {
        $root = realpath(self::REPO_ROOT);
        self::assertNotFalse($root, 'repo root not resolvable');

        $files = $this->phpFilesIn(self::REPO_ROOT . '/tests');

        self::assertGreaterThanOrEqual(
            self::FILE_FLOOR,
            count($files),
            sprintf(
                'Only %d .php file(s) found under tests/, expected at least %d. The scan has '
                . 'collapsed, so this gate no longer reads the tree it polices.',
                count($files),
                self::FILE_FLOOR,
            ),
        );

        $offenders = [];
        foreach ($files as $path) {
            $relative = str_replace(DIRECTORY_SEPARATOR, '/', substr($path, strlen($root) + 1));
            if (in_array($relative, self::EXEMPT_FILES, true) || $this->isExemptDirectory($relative)) {
                continue;
            }

            $source = file_get_contents($path);
            if ($source === false || !str_contains($source, 'sys_get_temp_dir')) {
                continue;
            }

            foreach ($this->creationLines($source) as $line) {
                $offenders[] = $relative . ':' . $line;
            }
        }

        self::assertSame(
            [],
            $offenders,
            "A test built a temporary path from sys_get_temp_dir() and created something there.\n"
            . "Use the helper, which removes the tree recursively and fails the test when\n"
            . "anything survives:\n\n"
            . "    use Tests\\Support\\Temp\\CreatesTemporaryDirectories;\n\n"
            . "    \$this->tempDir = \$this->createTemporaryDirectory('my-subject');\n\n"
            . "For a path that must not exist yet, name it inside a managed directory:\n\n"
            . "    \$this->dbPath = \$this->createTemporaryDirectory('my-subject') . '/library.db';\n\n"
            . "Offenders:\n  " . implode("\n  ", $offenders),
        );
    }

    private function isExemptDirectory(string $relative): bool
    {
        foreach (self::EXEMPT_DIRS as $directory) {
            if (str_starts_with($relative, $directory)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Lines that derive a path from `sys_get_temp_dir()` and create something at it.
     *
     * Two shapes. A path assigned to a variable that the same file later passes to `mkdir()`,
     * and `tempnam()`, which creates the file itself.
     *
     * @return list<int> 1-based line numbers
     */
    private function creationLines(string $source): array
    {
        $lines = explode("\n", $source);
        $found = [];

        foreach ($lines as $index => $line) {
            if (!str_contains($line, 'sys_get_temp_dir')) {
                continue;
            }

            if (preg_match('/tempnam\(\s*sys_get_temp_dir\(\)/', $line) === 1) {
                $found[] = $index + 1;

                continue;
            }

            if (preg_match('/^\s*(\$this->\w+|\$\w+)\s*=.*sys_get_temp_dir\(\)/', $line, $m) !== 1) {
                continue;
            }

            $target = preg_quote($m[1], '/');
            if (preg_match('/mkdir\(\s*(?:dirname\(\s*)?' . $target . '\b/', $source) === 1) {
                $found[] = $index + 1;
            }
        }

        return $found;
    }

    /** @return list<string> */
    private function phpFilesIn(string $directory): array
    {
        $resolved = realpath($directory);
        if ($resolved === false) {
            return [];
        }

        $files = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($resolved, \FilesystemIterator::SKIP_DOTS),
        );
        foreach ($iterator as $entry) {
            if ($entry instanceof \SplFileInfo && $entry->isFile() && $entry->getExtension() === 'php') {
                $files[] = $entry->getPathname();
            }
        }
        sort($files);

        return $files;
    }
}
