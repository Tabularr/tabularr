<?php

declare(strict_types=1);

namespace Tests\Unit\Meta;

use App\Core\Database\Migration\RuntimeSteps\R56ScanActionHandles;
use App\Core\Database\Migration\RuntimeSteps\R59TaskHandles;
use App\Core\Database\Migration\RuntimeSteps\R64SevenTaskHandles;
use App\Core\Database\Migration\RuntimeSteps\R65TaskCatalogHandles;
use App\Core\Database\Migration\Steps\V133TaskKeys;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\TaskRegistry;
use PHPUnit\Framework\TestCase;

/**
 * The documents, the website, and the code name a task by a handle it has.
 *
 * A retired id or handle is any the migration steps rename, and no file a reader sees spells
 * one, in prose or in a comment. Every `run.php --run` names a handle a task has today. The
 * migration steps, the changelog, and the tests describe stored rows and are not read.
 */
final class TaskHandleReferencesTest extends TestCase
{
    private const string REPO_ROOT = __DIR__ . '/../../..';

    /** The folders read, each to the extensions read in it. */
    private const array TREES = [
        'api'           => ['json', 'yaml'],
        'bin'           => ['php'],
        'deploy'        => ['iss', 'ps1', 'py', 'sh', 'md'],
        'docs'          => ['md'],
        'examples'      => ['php', 'md'],
        'site/content'  => ['md'],
        'src'           => ['php'],
        'tools'         => ['php', 'mjs'],
        'web/assets/js' => ['js', 'ts'],
    ];

    /** The files at the root of the repository that are read. */
    private const array ROOT_FILES = ['README.md', 'CONTRIBUTING.md', 'AGENTS.md', 'CLAUDE.md'];

    /** Folders that hold stored names or released history. */
    private const array SKIPPED = ['src/Core/Database/Migration/', 'site/content/changelog/'];

    /** Lines that name a retired handle on purpose, by file, with the reason. The test fails on one that matches nothing. */
    private const array ALLOWED = [
        'src/Tasks/Execution/TaskRegistry.php' => ['handle' => 'rescan-in-media-servers', 'reason' => 'The name a retired key was issued for.'],
    ];

    /**
     * Retired handles that are also other names, which the trees spell for another reason: a
     * plain word and command, the Set Episode Order dialog's module, the Clean Up Tabularr Data
     * schedule's system key, and the provider refresh's scan preset.
     */
    private const array PLAIN_WORDS = ['find', 'set-episode-order', 'file-cleanup', 'refresh-metadata-providers'];

    /** The trees hold about 3,500 files, so a shorter list means the test is not reading them. */
    private const int FILE_FLOOR = 2000;

    public function testNoFileNamesARetiredHandle(): void
    {
        $pattern = self::retiredPattern();
        $offenders = [];
        $allowed = [];
        $read = 0;
        foreach (self::files() as $file) {
            $read++;
            foreach (self::lines($file) as $number => $line) {
                preg_match_all($pattern, $line, $found);
                foreach ($found[1] as $handle) {
                    if ((self::ALLOWED[$file]['handle'] ?? null) === $handle) {
                        $allowed[$file] = true;
                        continue;
                    }
                    $offenders[] = $file . ':' . $number . ' names ' . $handle;
                }
            }
        }

        self::assertGreaterThan(self::FILE_FLOOR, $read);
        self::assertSame(array_keys(self::ALLOWED), array_keys($allowed), 'Remove the allowance that matches nothing.');
        self::assertSame([], $offenders, "Name the task by the handle `php bin/run.php --list` prints:\n  " . implode("\n  ", $offenders));
    }

    public function testEveryRunCommandNamesAHandleATaskHas(): void
    {
        $handles = array_fill_keys(self::currentHandles(), true);
        $offenders = [];
        $commands = 0;
        foreach (self::files() as $file) {
            foreach (self::lines($file) as $number => $line) {
                preg_match_all('/run\.php --run ([a-z0-9][a-z0-9-]*)/', $line, $found);
                foreach ($found[1] as $handle) {
                    $commands++;
                    if (!isset($handles[$handle])) {
                        $offenders[] = $file . ':' . $number . ' runs ' . $handle;
                    }
                }
            }
        }

        self::assertGreaterThan(10, $commands);
        self::assertSame([], $offenders, "No task has this handle. `php bin/run.php --list` prints them:\n  " . implode("\n  ", $offenders));
    }

    /** The pattern finds a retired handle in prose and in a path, and no handle a task has. */
    public function testThePatternFindsARetiredHandleAndNoCurrentOne(): void
    {
        $pattern = self::retiredPattern();
        foreach (['`system-library-scan`', 'runs system-mediainfo-sync.', 'the rename-paths task', "'accept-staged'", '--run system-maintenance', 'record-trash-volumes.md'] as $planted) {
            self::assertSame(1, preg_match($pattern, $planted), $planted);
        }
        foreach ([...self::currentHandles(), 'logs/system-library-scan.log.20260101', 'system-library-scans', 'my-rename-paths'] as $current) {
            self::assertSame(0, preg_match($pattern, $current), $current);
        }
    }

    /** Every handle a migration step renames that no task has today. */
    private static function retiredPattern(): string
    {
        $renamed = [
            ...array_keys(V133TaskKeys::TASK_KEYS),
            ...array_keys(self::privateConstant(V133TaskKeys::class, 'RENAMED_IDS')),
            ...array_keys(self::privateConstant(R56ScanActionHandles::class, 'HANDLES')),
            ...array_keys(R59TaskHandles::HANDLES),
            ...array_keys(R64SevenTaskHandles::HANDLES),
            ...array_keys(R65TaskCatalogHandles::HANDLES),
        ];
        $retired = array_values(array_diff(array_unique($renamed), self::currentHandles(), self::PLAIN_WORDS));
        self::assertGreaterThan(50, count($retired));

        return '/(?<![\w\/.-])(' . implode('|', array_map(static fn(string $handle): string => preg_quote($handle, '/'), $retired)) . ')(?![\w-])/';
    }

    /** @return list<string> */
    private static function currentHandles(): array
    {
        return array_values(array_map(static fn(TaskDefinition $definition): string => $definition->handle(), (new TaskRegistry())->all()));
    }

    /**
     * @param class-string $class
     * @return array<string, string>
     */
    private static function privateConstant(string $class, string $name): array
    {
        /** @var array<string, string> $value */
        $value = (new \ReflectionClassConstant($class, $name))->getValue();

        return $value;
    }

    /** @return list<string> Paths from the repository root. */
    private static function files(): array
    {
        $files = self::ROOT_FILES;
        foreach (self::TREES as $tree => $extensions) {
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::REPO_ROOT . '/' . $tree, \FilesystemIterator::SKIP_DOTS));
            /** @var \SplFileInfo $entry */
            foreach ($iterator as $entry) {
                $path = $tree . '/' . str_replace('\\', '/', $iterator->getSubPathname());
                if (in_array(strtolower($entry->getExtension()), $extensions, true) && !self::skipped($path)) {
                    $files[] = $path;
                }
            }
        }
        sort($files);

        return $files;
    }

    private static function skipped(string $path): bool
    {
        foreach (self::SKIPPED as $prefix) {
            if (str_starts_with($path, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /** @return array<int, string> Each line of the file, by its number. */
    private static function lines(string $file): array
    {
        $lines = file(self::REPO_ROOT . '/' . $file, FILE_IGNORE_NEW_LINES) ?: [];

        return array_combine(range(1, max(1, count($lines))), $lines === [] ? [''] : $lines);
    }
}
