<?php

declare(strict_types=1);

namespace Tests\Unit\Meta;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * No tool, script, visual suite file, or launch entry names a throwaway folder under the
 * checkout's `var/`, because temp files, scratch data roots, database copies, and benchmark
 * snapshots go under the system temp directory.
 *
 * A folder under `var/` is allowed only when a later run reads it back, as a cache or a record,
 * and {@see KEPT} says which run and why. A new tool that writes its scratch there fails here
 * until it writes under the system temp or is added with its reason. docs/DEVELOPER_GUIDE.md
 * "Temp files stay out of the checkout" has the rule.
 */
final class NoThrowawayFolderInTheCheckoutTest extends TestCase
{
    private const string REPO_ROOT = __DIR__ . '/../../..';

    /** The folders the scan reads every file of, and the single files it reads besides. */
    private const array FOLDERS = ['tools', 'bin', 'tests/Visual'];
    private const array FILES = [
        '.claude/launch.json', 'composer.json', 'package.json', 'phpunit.xml.dist', 'phpstan.neon',
        'playwright.config.mjs', 'vitest.config.js', '.php-cs-fixer.dist.php', 'eslint.config.mjs',
    ];
    private const array EXTENSIONS = ['php', 'mjs', 'js', 'cjs', 'json', 'json5', 'ps1', 'sh', 'py', 'neon', 'dist'];

    /** Folders under `tools/` that hold installed packages rather than code of this repository. */
    private const array SKIPPED = ['tools/lint/node_modules'];

    /**
     * The folders under `var/` that a later run reads back, each with that reason.
     *
     * @var array<string, string>
     */
    private const array KEPT = [
        'var/cache' => 'PHP CS Fixer keeps its result cache there, and the next run reads it.',
        'var/local' => 'The folder of the caches and records below, and the merge gate writes the output of its last dependency install there for a failed install to show.',
        'var/local/gate-dependencies.json' => 'The merge gate records what each dependency install was made for, and the next landing reads it.',
        'var/local/opcache' => 'The merge gate keeps compiled PHP there, which later test processes read, and empties it at the start of a landing or a check when it is over a week old or over 300 MB.',
        'var/local/eslint-cache' => 'ESLint keeps its cache there, and the next lint reads it.',
        'var/local/phpstan-tmp' => 'PHPStan keeps its result cache there, and the next analysis reads it.',
        'var/local/phpstan-landed' => 'The merge gate keeps the result cache of the last landed analysis there, to restore after a rejected branch.',
        'var/local/gate' => 'tools/mutate.php keeps its captures there, and a later --compare reads them.',
        'var/local/infection' => 'tools/mutate.php writes the last mutation run\'s reports there, which a person reads after the run and the next run replaces.',
        'var/local/subtitle-corpus' => 'An example in tools/subcleaner-score.php of input a person supplies, which the tool reads and never writes.',
        'var/local/edited.php' => 'An example in tools/subcleaner-score.php of input a person supplies, which the tool reads and never writes.',
        'var/visual-regression' => 'The visual suite\'s fixture data roots, which the media table photographs a file of, so its path is part of what the suite checks.',
        'var/visual-server' => 'The visual suite\'s server logs of the later slots, read after a failed run and replaced by the next run.',
        'var/visual-server.log' => 'The visual suite\'s server log of the first slot, read after a failed run and replaced by the next run.',
    ];

    /** The names after `/var/` in an absolute path of the operating system, which the scan passes by. */
    private const array SYSTEM = ['lib', 'log', 'www', 'run', 'tmp', 'spool', 'mail', 'opt', 'backups', 'empty', 'services', 'home', 'lock', 'folders', 'db'];

    public function testNoToolNamesAThrowawayFolderUnderTheCheckout(): void
    {
        $found = [];
        $files = $this->files();
        self::assertGreaterThan(100, count($files), 'The scan reads the tools.');
        foreach ($files as $relative => $path) {
            foreach (self::foldersNamedIn((string) file_get_contents($path)) as $folder) {
                if (!isset(self::KEPT[$folder])) {
                    $found[] = $relative . ' names ' . $folder;
                }
            }
        }

        self::assertSame([], array_values(array_unique($found)), 'Write temp files under the system temp directory, or add a folder a later run reads back to KEPT with its reason.');
    }

    public function testEveryLaunchEntryKeepsItsDataRootOutOfTheCheckout(): void
    {
        $launch = (string) file_get_contents(self::REPO_ROOT . '/.claude/launch.json');
        preg_match_all('/"--data-root=([^"]*)"/', $launch, $roots);

        self::assertNotSame([], $roots[1], 'The private entry names a data root.');
        foreach ($roots[1] as $root) {
            self::assertStringStartsWith('{temp}/', $root, 'A scratch data root goes under the system temp directory.');
        }
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function lines(): iterable
    {
        yield 'a launch entry\'s data root' => ['"--data-root=var/local/preview-data",', ['var/local/preview-data']];
        yield 'a folder joined in JavaScript' => ['path.join(mainCheckoutDir, "var", "visual-chrome-temp")', ['var/visual-chrome-temp']];
        yield 'a folder per slot' => ['path.join(rootDir, "var", `visual-regression${slotSuffix(slot)}`)', ['var/visual-regression']];
        yield 'a folder in PHP' => ['$work = $tree . \'/var/local/gate-check\';', ['var/local/gate-check']];
        yield 'a file in a folder' => ['"text": "../var/local/infection/escaped.log",', ['var/local/infection']];
        yield 'a folder built from parts' => ['$output = $this->path . \'/var/local/\' . $command[0];', ['var/local']];
        yield 'a path of the operating system' => ['TABULARR_DATA_DIR=/var/lib/tabularr and /var/log/syslog', []];
        yield 'a kept cache' => ['$temp = $this->tree . \'/var/local/phpstan-tmp\';', ['var/local/phpstan-tmp']];
    }

    /** @param list<string> $expected */
    #[DataProvider('lines')]
    public function testTheScanReadsEveryWayAToolNamesAFolder(string $line, array $expected): void
    {
        self::assertSame($expected, self::foldersNamedIn($line));
    }

    /**
     * The folders under the checkout's `var/` that a text names, as `var/<name>`, or as
     * `var/local/<name>` one level further down.
     *
     * @return list<string>
     */
    public static function foldersNamedIn(string $contents): array
    {
        $found = [];
        preg_match_all('~(?<![\w.-])(/?)var/([\w.{}$`-]*)(?:/([\w.{}$`-]*))?~', $contents, $slashed, PREG_SET_ORDER);
        foreach ($slashed as $match) {
            if ($match[1] === '/' && in_array($match[2], self::SYSTEM, true)) {
                continue;
            }
            $parts = [self::folderName($match[2])];
            if ($parts[0] === 'local' && ($match[3] ?? '') !== '') {
                $parts[] = self::folderName($match[3]);
            }
            $found[] = 'var/' . implode('/', array_filter($parts, static fn(string $part): bool => $part !== ''));
        }
        preg_match_all('~["\']var["\']\s*,\s*["\'`]([^"\'`]+)~', $contents, $joined);
        foreach ($joined[1] as $name) {
            $found[] = 'var/' . self::folderName($name);
        }

        return array_values(array_unique(array_filter($found, static fn(string $folder): bool => $folder !== 'var/')));
    }

    /** A folder name without the slot or variable part a tool appends, as `visual-regression${slot}`. */
    private static function folderName(string $part): string
    {
        return rtrim((string) preg_replace('/[{$`].*$/', '', $part), '-.');
    }

    /** @return array<string, string> each file's path from the repository root, and its full path */
    private function files(): array
    {
        $root = realpath(self::REPO_ROOT) ?: self::REPO_ROOT;
        $files = [];
        foreach (self::FOLDERS as $folder) {
            $entries = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/' . $folder, \FilesystemIterator::SKIP_DOTS));
            foreach ($entries as $entry) {
                /** @var \SplFileInfo $entry */
                $relative = str_replace('\\', '/', substr($entry->getPathname(), strlen($root) + 1));
                $skipped = array_filter(self::SKIPPED, static fn(string $prefix): bool => str_starts_with($relative, $prefix . '/'));
                if ($entry->isFile() && $skipped === [] && in_array($entry->getExtension(), self::EXTENSIONS, true)) {
                    $files[$relative] = $entry->getPathname();
                }
            }
        }
        foreach (self::FILES as $file) {
            if (is_file($root . '/' . $file)) {
                $files[$file] = $root . '/' . $file;
            }
        }

        return $files;
    }
}
