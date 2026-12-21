<?php

declare(strict_types=1);

namespace Tests\Unit\Config;

use App\Config\AppDataRoot;
use App\Core\Files\WaitingFolders;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\ReadsFolders;

/**
 * The list of the data root's names, {@see AppDataRoot::NAMES}, holds every name a writer gives a
 * file or a folder there, and every writer takes its name from it.
 *
 * Deleting the data deletes only the names the list holds, so a writer whose name is not in it
 * leaves its file behind. A writer that builds a path in the data root from a name of its own fails
 * here, and so does a name constant of AppDataRoot that the list leaves out.
 */
#[ReadsFolders('src', 'bin', 'web')]
final class DataRootNamesTest extends TestCase
{
    /**
     * The calls that answer a folder in the data root: the folder getters of AppDataRoot and of
     * Config, the tool folders, and the update staging folder. A process's scratch folder is
     * Tabularr's whole, so the names in it compose themselves.
     */
    private const string DATA_ROOT_FOLDERS = 'AppDataRoot::(?:resolve|runtimeDir|tasksDir|scriptsDir|supportExportDir|exportsDir|libraryListDir|watchHistoryDir)\(\)'
        . '|->get(?:DataDir|LogDir|DbDir|DbBackupDir|TempDir|TranscodeDir|TranscodeHlsDir)\(\)'
        . '|ManagedToolPaths::(?:root|stagingRoot|downloadsRoot)\(\)'
        . '|->stagingDirectory\(\)';

    /** The public constants of AppDataRoot that name no file or folder Tabularr writes in the data root. */
    private const array NOT_NAMES = ['ENV_VAR', 'FOLDER_NAME', 'MACOS_HOME_PATH'];

    public function testEveryNameConstantIsInTheList(): void
    {
        $missing = [];
        foreach ((new \ReflectionClass(AppDataRoot::class))->getReflectionConstants(\ReflectionClassConstant::IS_PUBLIC) as $constant) {
            $value = $constant->getValue();
            if (!is_string($value) || in_array($constant->getName(), self::NOT_NAMES, true)) {
                continue;
            }
            if (!$this->listHolds($value)) {
                $missing[] = $constant->getName() . ' (' . $value . ')';
            }
        }

        self::assertSame([], $missing, 'Add each name to the kind of the folder it is written in, in AppDataRoot::NAMES.');
    }

    /**
     * A path built from a data root folder of AppDataRoot takes the name it adds from the list, as a
     * constant of AppDataRoot or of a writer whose constant is one of AppDataRoot's.
     */
    /**
     * The Windows deletion script holds the list, with the names of the app's logs, as
     * php tools/data-root-names.php writes it, so a name the list gains is deleted. This test runs
     * on every change under src, which a change of the list or of the log names is.
     */
    public function testTheWindowsDeletionScriptHoldsTheList(): void
    {
        require_once dirname(__DIR__, 3) . '/tools/data-root-names-core.php';
        $script = (string) file_get_contents(dirname(__DIR__, 3) . '/deploy/windows/installer/delete-data-root.ps1');

        self::assertSame(\DataRootNamesTable::written($script), $script, 'Run php tools/data-root-names.php and commit the script.');
    }

    /**
     * The Linux deletion script, which the command a package names after its removal runs, holds the
     * same list, as php tools/data-root-names.php writes it.
     */
    public function testTheLinuxDeletionScriptHoldsTheList(): void
    {
        require_once dirname(__DIR__, 3) . '/tools/data-root-names-core.php';
        $script = (string) file_get_contents(dirname(__DIR__, 3) . '/deploy/delete-data-root.sh');

        self::assertNotNull(\LinuxDataRootNamesTable::written($script), 'The marker lines of the table are missing.');
        self::assertSame(\LinuxDataRootNamesTable::written($script), $script, 'Run php tools/data-root-names.php and commit the script.');
        // A pattern of the list reads the same in the script as in PHP.
        foreach (['config.json.1234.tmp', 'tabularr.db-wal', 'job-7.log.1', 'support-export_x.db.gz'] as $name) {
            self::assertSame(1, preg_match('~^(' . \LinuxDataRootNamesTable::regexOf('config.json[.lock|.{number}.tmp]|(tabularr.db|runtime.db)[-(wal|shm|journal)]|job-{number}.(log[.1]|watch)|support-(export|logs)_{name}.(db|log)[.gz]') . ')$~', $name), $name);
        }
        self::assertSame(0, preg_match('~^(' . \LinuxDataRootNamesTable::regexOf('config.json') . ')$~', 'configxjson'));
    }

    /**
     * The folder an upload waits in, `.tmp` in a folder of received subtitle files, gets the mark
     * FileTransfer gives every folder a file waits in, so the list holds the mark where that folder
     * is, and both deletions delete it with the upload.
     */
    public function testTheMarkOfAFolderAFileWaitsInIsInTheList(): void
    {
        self::assertTrue(WaitingFolders::isWaitingFolder('/data/runtime/subtitle-received/' . str_repeat('a1', 16) . '/.tmp'));
        self::assertSame('uploads', AppDataRoot::kind('receivedfiles')['folders']['.tmp'] ?? null);
        self::assertContains(WaitingFolders::IGNORE_FILE, AppDataRoot::kind('uploads')['files']);
    }

    public function testEveryWriterTakesItsNameFromTheList(): void
    {
        $root = dirname(__DIR__, 3);
        $wrong = [];
        foreach (['src', 'bin', 'web'] as $folder) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/' . $folder, \FilesystemIterator::SKIP_DOTS)) as $file) {
                if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                    continue;
                }
                $relative = $folder . '/' . str_replace('\\', '/', substr($file->getPathname(), strlen($root . '/' . $folder) + 1));
                $source = (string) file_get_contents($file->getPathname());
                if ($relative !== 'src/Config/AppDataRoot.php') {
                    foreach (self::namesAdded($source) as $name) {
                        $wrong[] = $relative . ': ' . $name;
                    }
                }
            }
        }

        self::assertSame([], $wrong, 'Take the name from a constant of AppDataRoot, and add it to AppDataRoot::NAMES.');
    }

    /** @return iterable<string, array{string, string}> */
    public static function filledNames(): iterable
    {
        yield 'a counted lock' => [AppDataRoot::FOLDER_COUNT_LOCK, 'folder-count-7.lock'];
        yield 'two hashes' => [AppDataRoot::WATCH_HISTORY_WRITTEN, 'written-0123456789abcdef-fedcba9876543210.jsonl'];
        yield 'a name without parts' => [AppDataRoot::POWER_INTENT, 'power-intent'];
    }

    #[DataProvider('filledNames')]
    public function testANameFillsThePartsInBracesInTurn(string $pattern, string $expected): void
    {
        $parts = match ($pattern) {
            AppDataRoot::FOLDER_COUNT_LOCK => [7],
            AppDataRoot::WATCH_HISTORY_WRITTEN => ['0123456789abcdef', 'fedcba9876543210'],
            default => [],
        };

        self::assertSame($expected, AppDataRoot::name($pattern, ...$parts));
        self::assertMatchesRegularExpression('~^' . AppDataRoot::regexOf($pattern) . '$~', $expected);
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function patterns(): iterable
    {
        yield 'an optional part left out' => ['config.json[.lock|.{number}.tmp]', 'config.json', true];
        yield 'an optional part taken' => ['config.json[.lock|.{number}.tmp]', 'config.json.4120.tmp', true];
        yield 'another ending' => ['config.json[.lock|.{number}.tmp]', 'config.json.mine', false];
        yield 'a count of digits' => ['{number:1-12}.{hex:32}', '1796275918.' . str_repeat('ab', 16), true];
        yield 'too many digits' => ['{number:1-12}.{hex:32}', '1234567890123.' . str_repeat('ab', 16), false];
        yield 'a plain square bracket' => ['.{any}_[audio_]track{number}_\[{any}\].{alnum}', '.Show - S01E01_track2_[eng].srt', true];
        yield 'a dot is a dot' => ['tabularr.db', 'tabularrxdb', false];
    }

    #[DataProvider('patterns')]
    public function testAPatternMatchesWhatItNames(string $pattern, string $name, bool $matches): void
    {
        self::assertSame($matches, preg_match('~^' . AppDataRoot::regexOf($pattern) . '$~', $name) === 1);
    }

    /**
     * Whether the list names a name, or a pattern given as one, as a file or a folder of a kind, a
     * sibling a writer adds, or the file that makes a folder Tabularr's. The list must spell it,
     * because a pattern such as a tool folder's `{any}` matches every name.
     */
    private function listHolds(string $name): bool
    {
        if (str_starts_with(AppDataRoot::WRITE_PROBE, $name)) {
            return true;
        }
        foreach (array_keys(AppDataRoot::NAMES) as $kind) {
            $rule = AppDataRoot::kind($kind);
            $names = [...$rule['files'], ...$rule['siblings'], ...array_keys($rule['folders']), $rule['record'], $rule['needs']];
            foreach ($names as $pattern) {
                if ($pattern !== '' && str_contains($pattern, $name)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The names a file adds to a data root folder of AppDataRoot as text of its own, which no
     * constant of AppDataRoot holds.
     *
     * @return list<string>
     */
    private static function namesAdded(string $source): array
    {
        preg_match_all(
            "~(?:" . self::DATA_ROOT_FOLDERS . ")(?:\s*,\s*'/\\\\\\\\'\))?\s*\.\s*(?:(?:DIRECTORY_SEPARATOR|'/')\s*\.\s*)?(?:'/?([A-Za-z0-9._-][^']*)'|((?:\\\\?[A-Za-z_][A-Za-z0-9_\\\\]*|self|static)::[A-Z][A-Z0-9_]*))~",
            $source,
            $matches,
            PREG_SET_ORDER,
        );
        $names = [];
        foreach ($matches as $match) {
            if (($match[1] ?? '') !== '') {
                $names[] = "'" . $match[1] . "'";
            } elseif (isset($match[2]) && !str_starts_with($match[2], 'AppDataRoot::') && !self::takenFromTheList($source, $match[2])) {
                $names[] = $match[2];
            }
        }

        return $names;
    }

    /** Whether a constant a file names is declared, in that file, from a constant of AppDataRoot. */
    private static function takenFromTheList(string $source, string $constant): bool
    {
        $name = substr($constant, (int) strrpos($constant, ':') + 1);

        return preg_match('~const string ' . $name . ' = AppDataRoot::[A-Z][A-Z0-9_]*;~', $source) === 1
            || (!str_starts_with($constant, 'self::') && !str_starts_with($constant, 'static::') && self::declaredFromTheList(self::fullName($source, $constant)));
    }

    /** A constant's class by its full name, through the file's own `use` lines. */
    private static function fullName(string $source, string $constant): string
    {
        $constant = ltrim($constant, '\\');
        $short = strstr($constant, '::', true);
        if ($short === false || str_contains($short, '\\')) {
            return $constant;
        }
        if (preg_match('~^use ([A-Za-z0-9_\\\\]+\\\\' . $short . ');$~m', $source, $use) === 1) {
            return $use[1] . substr($constant, strlen($short));
        }
        preg_match('~^namespace ([A-Za-z0-9_\\\\]+);$~m', $source, $namespace);

        return ($namespace[1] ?? '') . '\\' . $constant;
    }

    /** Whether a constant of another class is declared from a constant of AppDataRoot. */
    private static function declaredFromTheList(string $constant): bool
    {
        [$class, $name] = explode('::', ltrim($constant, '\\'), 2);
        if (!str_contains($class, '\\')) {
            return false;
        }
        $file = dirname(__DIR__, 3) . '/src/' . str_replace('\\', '/', substr($class, strlen('App\\'))) . '.php';

        return is_file($file) && preg_match('~const string ' . $name . ' = AppDataRoot::[A-Z][A-Z0-9_]*;~', (string) file_get_contents($file)) === 1;
    }
}
