<?php

declare(strict_types=1);

namespace Tests\Unit\Scheduling;

use App\Tasks\System\DatabaseOptimizeSystemTask;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Tests\Support\Tasks\TaskKeys;

/**
 * Optimize Databases must not run after a library add/remove, a scan, a purge,
 * or a large ingest. `VACUUM` exclusive-locks the whole file, and those are the
 * moments the lock hurts most. The Plex pattern this install refuses.
 *
 * The weekly `database-optimize` schedule and the Settings to Database button
 * are the only launchers (plus the CLI twin). This test scans the source tree
 * so a new reference to the task or `$db->vacuum()` in a library-change path fails
 * the build instead of shipping as a "helpful" follow-on.
 *
 * The floors on scanned directories stop this gate from passing about a tree it
 * never opened: an empty scan would leave `$offenders` empty and report clean.
 */
final class DatabaseOptimizeLaunchSitesTest extends TestCase
{
    private const string REPO_ROOT = __DIR__ . '/../../..';

    /**
 * PHP trees that ship, with a floor each must yield.
 *
 * @var array<string, int>
 */
    private const array SCANNED_DIRS = ['src' => 500, 'bin' => 5, 'web' => 2, 'tools' => 5];

    /**
 * Files allowed to name the task in live code (not comments), by its class, its key or
 * its page role. The class itself, registration, the frozen maps of V133 and V235, the weekly
 * schedule, the role map, the Settings button (view and controller), and the backup's
 * conflict with it in the registry, which holds a backup in the queue and launches nothing.
 * Anything else that names it is a new launcher.
 *
 * @var list<string>
 */
    private const array TASK_ALLOWLIST = [
        'src/Core/Database/Migration/Steps/V133TaskKeys.php',
        'src/Core/Database/Migration/Steps/V235TaskLabels.php',
        'src/Core/Database/Migration/Steps/V348GeneratedNamesAndOptionVersions.php',
        'src/Scheduling/ScheduleSeeder.php',
        'src/Tasks/Execution/TaskRegistry.php',
        'src/Tasks/System/DatabaseOptimizeSystemTask.php',
        'src/Web/Controllers/SettingsBackupController.php',
        'src/Web/Presenters/TaskKeyRoles.php',
        'src/Web/Views/partials/settings/database/section-maintenance.php',
    ];

    /**
 * `$obj->vacuum(` call sites in src/ and tools/. Method definitions
 * (`function vacuum(`) are not matched; backups use `VACUUM INTO`, which is
 * a different statement and is not matched here either.
 *
 * @var list<string>
 */
    private const array VACUUM_CALL_ALLOWLIST = [
        'src/Tasks/System/DatabaseOptimizeSystemTask.php',
    ];

    public function testTheTaskKeyLivesOnlyAtTheSanctionedLaunchSites(): void
    {
        $offenders = [];
        foreach ($this->phpFiles() as $relative => $path) {
            $source = file_get_contents($path);
            if ($source === false || !$this->namesTheTaskOutsideComments($source)) {
                continue;
            }
            if (in_array($relative, self::TASK_ALLOWLIST, true)) {
                continue;
            }
            $offenders[] = $relative;
        }

        self::assertSame(
            [],
            $offenders,
            "Optimize Databases is launched only from the weekly schedule, "
            . "and Settings → Database. "
            . "Do not chain it off a library add/remove, a scan, or a purge.\nFound in:\n  "
            . implode("\n  ", $offenders),
        );
    }

    public function testVacuumIsCalledOnlyFromTheOptimizeTask(): void
    {
        $offenders = [];
        foreach ($this->phpFiles() as $relative => $path) {
            if (!str_starts_with($relative, 'src/') && !str_starts_with($relative, 'tools/')) {
                continue;
            }
            $source = file_get_contents($path);
            if ($source === false) {
                continue;
            }
            $lines = $this->vacuumCallLines($source);
            if ($lines === []) {
                continue;
            }
            if (in_array($relative, self::VACUUM_CALL_ALLOWLIST, true)) {
                continue;
            }
            foreach ($lines as $line) {
                $offenders[] = $relative . ':' . $line;
            }
        }

        self::assertSame(
            [],
            $offenders,
            "MainDatabase::vacuum() / RuntimeDatabase::vacuum() may only be called "
            . "from DatabaseOptimizeSystemTask. A library-change path that vacuums "
            . "is the Plex pattern this install refuses.\nFound:\n  "
            . implode("\n  ", $offenders),
        );
    }

    /**
 * The allowlists are the point of this test. An empty one, or one that no
 * longer matches a file on disk, would let the scans above pass about
 * nothing. Each listed path must exist and contain the thing it is listed for.
 */
    public function testAllowlistsNameFilesThatStillExistAndStillDoTheThing(): void
    {
        $root = realpath(self::REPO_ROOT);
        self::assertNotFalse($root);

        foreach (self::TASK_ALLOWLIST as $relative) {
            $path = $root . '/' . $relative;
            self::assertFileExists($path, $relative . ' is on the task allowlist but is not on disk.');
            self::assertTrue(
                $this->namesTheTaskOutsideComments((string) file_get_contents($path)),
                $relative . ' is on the task allowlist but no longer names the task outside a comment.',
            );
        }

        foreach (self::VACUUM_CALL_ALLOWLIST as $relative) {
            $path = $root . '/' . $relative;
            self::assertFileExists($path, $relative . ' is on the vacuum-call allowlist but is not on disk.');
            self::assertNotSame(
                [],
                $this->vacuumCallLines((string) file_get_contents($path)),
                $relative . ' is on the vacuum-call allowlist but has no ->vacuum( call.',
            );
        }
    }

    /**
 * A comment that names the task is documentation, not a launcher. Code that names its
 * class, its key or its page role is. Without this, skipping comments would be untested
 * and a LibraryDataPurger docblock that says "must not launch X" would look like a new
 * launch site.
 */
    public function testTheTaskDetectorIgnoresCommentsAndSeesEachSpelling(): void
    {
        $commentOnly = <<<'PHP'
        <?php
        /** must not launch {@see DatabaseOptimizeSystemTask}. */
        // DatabaseOptimizeSystemTask, databaseOptimize
        PHP;

        self::assertFalse($this->namesTheTaskOutsideComments($commentOnly));
        self::assertTrue($this->namesTheTaskOutsideComments('<?php $key = $registry->keyFor(DatabaseOptimizeSystemTask::class);'));
        self::assertTrue($this->namesTheTaskOutsideComments('<?php $key = $registry->keyFor(\\App\\Tasks\\System\\DatabaseOptimizeSystemTask::class);'));
        self::assertTrue($this->namesTheTaskOutsideComments("<?php \$key = '" . TaskKeys::of(DatabaseOptimizeSystemTask::class) . "';"));
        self::assertTrue($this->namesTheTaskOutsideComments("<?php \$key = \$roles->key('databaseOptimize');"));
    }

    /**
 * A detector that silently stopped matching would look identical to a clean
 * tree. This fixture is the thing the vacuum scan is looking for.
 */
    public function testTheVacuumDetectorRecognizesACallAndIgnoresLookalikes(): void
    {
        $source = <<<'PHP'
        <?php
        // $db->vacuum() in a comment is documentation, not a call.
        $note = '$this->mainDatabase->vacuum()';
        public function vacuum(): Result {}
        $this->mainDatabase->vacuum();
        $this->runtimeDatabase->vacuum($main);
        $this->mainDatabase->vacuumNow();
        PHP;

        self::assertSame(
            [5, 6],
            $this->vacuumCallLines($source),
            'Only the ->vacuum( calls on lines 5 and 6 are the banned ones.',
        );
    }

    /**
 * True when live code names the task: its class, its key, or its `databaseOptimize` page
 * role, and not only a comment or docblock. Those are how a launch site is spelled; a
 * comment that names the task to forbid it is the opposite.
 */
    private function namesTheTaskOutsideComments(string $source): bool
    {
        $class = substr(strrchr(DatabaseOptimizeSystemTask::class, '\\') ?: '', 1);
        $key = TaskKeys::of(DatabaseOptimizeSystemTask::class);
        foreach (token_get_all($source) as $token) {
            if (!is_array($token) || in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $text = $token[1];
            $namesClass = in_array($token[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)
                && ($text === $class || str_ends_with($text, '\\' . $class));
            if ($namesClass || str_contains($text, $key) || str_contains($text, "'databaseOptimize'")) {
                return true;
            }
        }

        return false;
    }

    /**
 * Line numbers of `$obj->vacuum(` / `$obj?->vacuum(` calls.
 *
 * Tokenised rather than grepped, so a comment, a string, a method named
 * `vacuumNow`, and the `function vacuum(` definition are not hits.
 *
 * @return list<int>
 */
    private function vacuumCallLines(string $source): array
    {
        $tokens = token_get_all($source);
        $lines = [];

        foreach ($tokens as $index => $token) {
            if (!is_array($token) || $token[0] !== T_STRING || $token[1] !== 'vacuum') {
                continue;
            }

            $previous = $this->significantToken($tokens, $index, -1);
            if (!is_array($previous)
                || !in_array($previous[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR], true)
            ) {
                continue;
            }

            if ($this->significantToken($tokens, $index, 1) === '(') {
                $lines[] = $token[2];
            }
        }

        return $lines;
    }

    /**
 * @param list<array{0: int, 1: string, 2: int}|string> $tokens
 * @return array{0: int, 1: string, 2: int}|string|null
 */
    private function significantToken(array $tokens, int $from, int $direction): array|string|null
    {
        for ($i = $from + $direction; isset($tokens[$i]); $i += $direction) {
            $token = $tokens[$i];
            if (is_array($token) && in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            return $token;
        }

        return null;
    }

    /**
 * @return array<string, string> relative path => absolute path
 */
    private function phpFiles(): array
    {
        $root = realpath(self::REPO_ROOT);
        self::assertNotFalse($root);

        $files = [];
        foreach (self::SCANNED_DIRS as $dir => $floor) {
            $resolved = realpath(self::REPO_ROOT . '/' . $dir);
            self::assertNotFalse($resolved, $dir . '/ is not resolvable');

            $found = [];
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($resolved, \FilesystemIterator::SKIP_DOTS),
            );
            foreach ($iterator as $file) {
                if (!$file instanceof SplFileInfo || $file->getExtension() !== 'php') {
                    continue;
                }
                $absolute = $file->getPathname();
                $relative = str_replace('\\', '/', substr($absolute, strlen($root) + 1));
                $found[$relative] = $absolute;
            }

            self::assertGreaterThanOrEqual(
                $floor,
                count($found),
                sprintf(
                    'Only %d .php file(s) found under %s/ — expected at least %d. The scan has '
                    . 'collapsed, so this gate is no longer reading the tree it claims to police.',
                    count($found),
                    $dir,
                    $floor,
                ),
            );

            $files += $found;
        }

        ksort($files);

        return $files;
    }
}
