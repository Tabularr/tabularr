<?php

declare(strict_types=1);

namespace Tests\Unit\Config;

use App\Config\Cli\RunEnvironment;
use App\Config\Config;
use PHPUnit\Framework\TestCase;
use Tests\Support\DataRoot\PinsATemporaryDataRoot;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * How a process decides what to call itself.
 *
 * `Config::getScriptName()` names the per-process log file
 * (`LogPaths::processLogFile()`), so it is what an operator greps for when a task
 * misbehaves. It is resolved once, in the constructor, from three sources in order: the
 * `TASK_HANDLE` a task run carries, the `TASK_SCRIPT_NAME` override, and finally
 * `argv[0]` or `SCRIPT_NAME`. Getting it wrong is not a crash: it is a job whose output
 * lands in another job's log.
 */
final class ConfigScriptNameTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use PinsATemporaryDataRoot;

    private string $tempRoot;
    private string $configPath;
    /** @var list<string> */
    private array $originalArgv = [];
    /** @var array<string, string|false> */
    private array $originalEnv = [];

    protected function setUp(): void
    {
        $this->pinTemporaryDataRoot();
        $this->tempRoot = $this->createTemporaryDirectory('scriptname') . '/scriptname';
        mkdir($this->tempRoot . '/logs', 0777, true);
        mkdir($this->tempRoot . '/db', 0777, true);

        $this->configPath = $this->tempRoot . '/config.json';
        file_put_contents($this->configPath, (string) json_encode([
            'schema_version' => 2,
            'global_config'  => [
                'log_dir' => $this->tempRoot . '/logs',
                'db_dir'  => $this->tempRoot . '/db',
            ],
            'connections' => [],
        ]));

        /** @var list<string> $argv */
        $argv = $GLOBALS['argv'] ?? [];
        $this->originalArgv = $argv;

        foreach (['TASK_ID', 'TASK_HANDLE', 'TASK_SCRIPT_NAME', RunEnvironment::WRITES_LOG_FILE] as $name) {
            $this->originalEnv[$name] = getenv($name);
            putenv($name);
        }
    }

    protected function tearDown(): void
    {
        $this->unpinTemporaryDataRoot();
        $GLOBALS['argv'] = $this->originalArgv;
        foreach ($this->originalEnv as $name => $value) {
            if ($value === false) {
                putenv($name);
                continue;
            }
            putenv($name . '=' . $value);
        }

        @rmdir($this->tempRoot . '/logs');
        @rmdir($this->tempRoot . '/db');
    }

    /** @param list<string> $argv */
    private function scriptNameFor(array $argv): string
    {
        $GLOBALS['argv'] = $argv;

        return (new Config([], $this->configPath))->getScriptName();
    }

    /**
     * A task run names its process by the task's handle in `TASK_HANDLE`, and `--run` on the
     * command line no longer does: the CLI runner resolves the task and moves its own log.
     */
    public function testTheTaskHandleNamesTheProcessAndTheRunFlagDoesNot(): void
    {
        putenv('TASK_HANDLE=fix-subtitle-files');
        self::assertSame('fix-subtitle-files', $this->scriptNameFor(['bin/run.php', '--run', 'fix-subtitle-files']));

        putenv('TASK_HANDLE');
        self::assertSame('run', $this->scriptNameFor(['bin/run.php', '--run', 'fix-subtitle-files']));
    }

    /**
     * A scan's lane child, like every process a run starts, writes no log file when the run's
     * Write to Log File option is off, and a process no run started writes its own.
     */
    public function testAProcessOfARunWithoutALogFileWritesNoLogFile(): void
    {
        $GLOBALS['argv'] = ['bin/library-scan.php'];
        self::assertTrue((new Config([], $this->configPath))->runOptions()->logsToFile(), 'no run started it');

        putenv('TASK_HANDLE=library-scan');
        putenv(RunEnvironment::WRITES_LOG_FILE . '=1');
        self::assertTrue((new Config([], $this->configPath))->runOptions()->logsToFile(), 'the run writes its log file');

        putenv(RunEnvironment::WRITES_LOG_FILE . '=0');
        self::assertFalse((new Config([], $this->configPath))->runOptions()->logsToFile(), 'the run writes none');

        putenv(RunEnvironment::WRITES_LOG_FILE . '=');
        self::assertTrue((new Config([], $this->configPath))->runOptions()->logsToFile(), 'a blank variable is no run');
    }

    // sanitizeScriptName()

    /**
 * The slug becomes a filename, so anything that is not `[A-Za-z0-9._-]` becomes a
 * dash and the leading/trailing dashes and dots come back off. Kills
 * `910:Identical` and `911:ReturnRemoval` (the empty-name short circuit) and pins
 * that a path separator cannot escape the log directory.
 */
    public function testATaskNameIsSanitizedIntoSomethingSafeToPutInAFilename(): void
    {
        putenv('TASK_HANDLE=../../etc/pa ss wd');

        $name = $this->scriptNameFor(['bin/run.php']);

        self::assertMatchesRegularExpression('/^[A-Za-z0-9._-]+$/', $name);
        self::assertStringNotContainsString('/', $name);
        self::assertStringNotContainsString('..', $name);
    }

    /**
 * A name that sanitizes away to nothing is not used. Kills `909:UnwrapTrim` and
 * `184:NotIdentical`: whitespace-only is empty, so the resolution falls through to
 * the next source rather than naming every log file after a blank.
 */
    public function testAWhitespaceOnlyTaskHandleIsIgnoredRatherThanUsed(): void
    {
        putenv('TASK_HANDLE=   ');

        self::assertSame('run', $this->scriptNameFor(['bin/run.php']));
    }

    // The precedence between the three sources

    /** A task key in `TASK_ID` is not a name; only the handle names the process. */
    public function testTheTaskKeyDoesNotNameTheProcess(): void
    {
        putenv('TASK_ID=a1b2c3d4');

        self::assertSame('run', $this->scriptNameFor(['bin/run.php']));
    }

    /**
 * `TASK_SCRIPT_NAME` is the next source down, used only when no task handle named the
 * process.
 */
    public function testTaskScriptNameIsUsedOnlyWhenNothingAboveItNamedTheProcess(): void
    {
        putenv('TASK_SCRIPT_NAME=background-runner');
        self::assertSame('background-runner', $this->scriptNameFor(['bin/run.php']));

        // …and it yields to an actual task.
        putenv('TASK_HANDLE=library-scan');
        self::assertSame('library-scan', $this->scriptNameFor(['bin/run.php']));
    }

    /** A whitespace-only override is no override. Kills `187:UnwrapTrim` from the other side. */
    public function testAWhitespaceOnlyScriptNameOverrideIsIgnored(): void
    {
        putenv('TASK_SCRIPT_NAME=   ');

        self::assertSame('run', $this->scriptNameFor(['bin/run.php']));
    }

    /**
 * The last resort is argv[0] with its directory and `.php` removed. Kills
 * `191:Ternary` and `194`'s basename handling.
 */
    public function testWithNoOtherSourceTheScriptFilenameIsUsed(): void
    {
        self::assertSame('task-worker', $this->scriptNameFor(['bin/task-worker.php']));
        self::assertSame('mediainfo-sync', $this->scriptNameFor(['/opt/app/bin/mediainfo-sync.php']));
    }
}
