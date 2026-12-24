<?php

declare(strict_types=1);

namespace Tests\Integration\Tasks\Scripts;

use App\Config\AppDataRoot;
use App\Core\DataFolder\HandFilledFolder;
use App\Core\Logging\LoggerInterface;
use App\Core\Process\CommandRunner;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\SystemMonotonicClock;
use App\Tasks\Scripts\ScriptTaskProbe;
use App\Tasks\Scripts\ScriptTaskProbeAnswer;
use App\Tasks\Scripts\ScriptTaskProbeLauncher;
use App\Tasks\Scripts\ScriptTaskProbeRun;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\DataRoot\PinsATemporaryDataRoot;
use Tests\Support\Process\NoCommandDeadline;
use Tests\Support\Process\OutlivingPhpChild;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\TempPathProviderFactory;
use Tests\Support\ToolAvailabilityFactory;

/**
 * The probe on real files in a temporary data root, each in a child process of its own: the
 * example's definition read back, every fixture refused with its reason, a fatal file, a slow
 * child, and the run that records the answers.
 */
final class ScriptTaskProbeTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use PinsATemporaryDataRoot;

    private const string FIXTURES = __DIR__ . '/../../../Fixtures/script-tasks';
    private const string EXAMPLE = __DIR__ . '/../../../../examples/script-tasks/FindSampleFiles.php';

    private HandFilledFolder $folder;

    /** Where the runner of the last probe keeps what its child writes. */
    private string $runnerTemp = '';

    protected function setUp(): void
    {
        $this->pinTemporaryDataRoot();
        $tasks = AppDataRoot::tasksDir();
        mkdir($tasks, 0777, true);
        file_put_contents(AppDataRoot::configJsonPath(), '{"global_config":{"script_tasks_enabled":true}}');
        $this->folder = new HandFilledFolder($tasks);
    }

    /** On Windows a child that was ended holds the files it wrote to for a moment longer. */
    protected function tearDown(): void
    {
        OutlivingPhpChild::awaitRelease($this->runnerTemp);
        $this->unpinTemporaryDataRoot();
    }

    /** Every form of the probe's command refuses while script tasks are off, and no file loads. */
    public function testEveryFormOfTheCommandRefusesWhileOff(): void
    {
        file_put_contents(AppDataRoot::configJsonPath(), '{"global_config":{"script_tasks_enabled":false}}');
        $sentinel = AppDataRoot::resolve() . '/loaded';
        file_put_contents(AppDataRoot::tasksDir() . '/Sentinel.php', '<?php file_put_contents(' . var_export($sentinel, true) . ', "x");');

        foreach ([['Sentinel.php'], ScriptTaskProbeLauncher::UNANSWERED_FILES, ScriptTaskProbeLauncher::EVERY_FILE] as $arguments) {
            $process = proc_open([PHP_BINARY, ScriptTaskProbe::SCRIPT, ...$arguments], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            self::assertIsResource($process);
            stream_get_contents($pipes[1]);
            $stderr = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);

            self::assertSame(1, proc_close($process), implode(' ', $arguments));
            self::assertStringContainsString('Script tasks are off', $stderr);
        }
        self::assertFileDoesNotExist($sentinel);
    }

    private function probe(string $script = ScriptTaskProbe::SCRIPT, int $timeoutSeconds = 30, int $startSeconds = 120, ?MonotonicClock $clock = null): ScriptTaskProbe
    {
        $logger = self::createStub(LoggerInterface::class);
        $runner = new CommandRunner(
            new SystemMonotonicClock(),
            $logger,
            ToolAvailabilityFactory::configured(),
            TempPathProviderFactory::under($this->runnerTemp = $this->createTemporaryDirectory('script-probe-temp')),
            new NoCommandDeadline(),
        );

        return new ScriptTaskProbe($runner, $logger, $clock ?? new SystemMonotonicClock(), $script, $timeoutSeconds, $startSeconds);
    }

    /** The probe's answer about a file of the tasks folder. */
    private function answer(ScriptTaskProbe $probe, string $fileName): ScriptTaskProbeAnswer
    {
        $result = $probe->probe($this->folder, $fileName);
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return $result->getValue();
    }

    /** A child of the test's own, whose code may use the probe's started mark as `$mark`. */
    private function child(string $code): string
    {
        $script = $this->createTemporaryDirectory('script-probe-child') . '/child.php';
        file_put_contents($script, "<?php\n\$mark = " . var_export(ScriptTaskProbe::STARTED . "\n", true) . ";\n" . $code . "\n");

        return $script;
    }

    private function place(string $source, string $name): void
    {
        copy($source, AppDataRoot::tasksDir() . '/' . $name);
    }

    public function testTheProbeAnswersTheExamplesDefinition(): void
    {
        $this->place(self::EXAMPLE, 'FindSampleFiles.php');

        $answer = $this->answer($this->probe(), 'FindSampleFiles.php');

        self::assertNull($answer->error);
        self::assertSame(hash_file('sha256', self::EXAMPLE), $answer->sha256);
        self::assertNotNull($answer->declaration);
        $definition = $answer->declaration->definition();
        self::assertSame('Tabularr\ScriptTasks\FindSampleFiles', $definition->getClassName());
        self::assertSame('5d117bce', $definition->getKey());
        self::assertSame('Find Sample Files', $definition->getLabel());
        self::assertSame('find', $definition->getCategory());
        self::assertFalse($definition->writesFiles());
        self::assertSame(300, $definition->getDefaultOptions()['max_size_mb']);
        self::assertSame(['max_size_mb'], array_column($definition->getOptionsSchema(), 'key'));
    }

    /** A script that hands its new version to FileInstaller has it wait as a built-in task does. */
    public function testAScriptTaskMayHaveItsOutputWait(): void
    {
        $this->place(self::FIXTURES . '/StagesOutput.php', 'StagesOutput.php');

        $answer = $this->answer($this->probe(), 'StagesOutput.php');

        self::assertNull($answer->error);
        $definition = $answer->declaration?->definition();
        self::assertTrue($definition?->stagesOutput());
        self::assertContains('finished_output', array_column($definition->getMasterOptionsSchema(), 'key'));
    }

    /** @return iterable<string, array{string, string}> */
    public static function refusedFixtures(): iterable
    {
        yield 'another namespace' => ['WrongNamespace', 'declares a namespace other than Tabularr\ScriptTasks'];
        yield 'a statement after the class' => ['TopLevelStatement', 'holds a statement after the class'];
        yield 'a function' => ['DeclaresFunction', 'declares a function'];
        yield 'a require' => ['RequiresAFile', 'holds a require'];
        yield 'an eval' => ['Evaluates', 'holds an eval'];
        yield 'text outside the tags' => ['PrintsText', 'holds text outside the PHP tags'];
        yield 'an internal class' => ['NamesAnInternalClass', 'names App\Core\Utils\RowCast'];
        yield 'a vendor class' => ['NamesAVendorClass', 'names PhpParser\Node\Name'];
        yield 'a vendor function' => ['CallsAVendorFunction', 'calls the function DI\autowire'];
        yield 'a class named apart from its file' => ['NamedWrongly', 'declares the class SomethingElse'];
        yield 'another base class' => ['NotABatchTask', 'does not extend App\Tasks\Batch\Processors\AbstractBatchProcessor'];
        yield 'a second class' => ['TwoClasses', 'declares a second type'];
        yield 'invalid PHP' => ['NotValidPhp', 'is not valid PHP'];
        yield 'a schema provider' => ['ProvidesItsSchema', 'names App\Tasks\Contracts\TaskOptionSchemaProvider'];
        yield 'a key outside the pattern' => ['BadKey', 'has the key "NOT-A-KEY"'];
        yield 'the system scope' => ['SystemScope', 'declares the scope "system"'];
        yield 'an unknown category' => ['UnknownCategory', 'declares the category "general"'];
        yield 'a plan' => ['DeclaresAPlan', 'declares a plan'];
        yield 'built-in presets' => ['DeclaresBuiltInPresets', 'declares built-in presets'];
        yield 'staged output of a task that changes no file' => ['StagesWithoutChanging', 'declares stagesOutput without mutatesFiles'];
        yield 'new in its attribute' => ['BuildsInItsAttribute', 'builds an object with new in an attribute'];
        yield 'no attribute' => ['NoTaskAttribute', 'carries no #[Task] attribute'];
        yield 'an attribute that cannot be built' => ['MissingWritesFiles', 'cannot be read'];
        yield 'options that break the rules' => ['BreaksTheOptionRules', 'keep_small: has no entry in defaults'];
        yield 'a fatal error while loading' => ['FatalAtLoad', 'FatalAtLoad.php stopped the check with exit code'];
    }

    #[DataProvider('refusedFixtures')]
    public function testTheProbeRefusesAFixtureWithItsReason(string $name, string $reason): void
    {
        $this->place(self::FIXTURES . '/' . $name . '.php', $name . '.php');

        $answer = $this->answer($this->probe(), $name . '.php');

        self::assertNull($answer->declaration);
        self::assertStringContainsString($reason, (string) $answer->error);
        self::assertSame(hash_file('sha256', self::FIXTURES . '/' . $name . '.php'), $answer->sha256);
    }

    /** The check refuses code in `#[Task]` before anything builds the attribute, so the file is never written. */
    public function testCodeInTheAttributeNeverRuns(): void
    {
        $this->place(self::FIXTURES . '/BuildsInItsAttribute.php', 'BuildsInItsAttribute.php');

        $answer = $this->answer($this->probe(), 'BuildsInItsAttribute.php');

        self::assertNotNull($answer->error);
        self::assertFileDoesNotExist(AppDataRoot::tasksDir() . '/written-by-the-attribute.txt');
    }

    /** A fatal error is answered with PHP's own line, and the probe's stack trace stays out. */
    public function testAFatalErrorCarriesPhpsOwnLine(): void
    {
        $this->place(self::FIXTURES . '/FatalAtLoad.php', 'FatalAtLoad.php');

        $answer = $this->answer($this->probe(), 'FatalAtLoad.php');

        $lines = explode("\n", (string) $answer->error);
        self::assertCount(2, $lines, (string) $answer->error);
        self::assertMatchesRegularExpression('/^FatalAtLoad\.php stopped the check with exit code \d+\.$/', $lines[0]);
        self::assertStringStartsWith('Fatal error: Declaration of Tabularr\ScriptTasks\FatalAtLoad::processItem', $lines[1]);
        self::assertMatchesRegularExpression('/FatalAtLoad\.php on line 31$/', $lines[1]);
    }

    public function testAChildThatRunsPastTheTimeLimitIsTheFilesError(): void
    {
        $this->place(self::FIXTURES . '/GoodTask.php', 'GoodTask.php');

        $answer = $this->answer($this->probe($this->child('echo $mark; sleep(20);'), 1), 'GoodTask.php');

        self::assertNull($answer->declaration);
        self::assertStringStartsWith('GoodTask.php did not answer within 1 s.', (string) $answer->error);
    }

    public function testAChildThatEndsWithoutAnAnswerIsTheFilesError(): void
    {
        $this->place(self::FIXTURES . '/GoodTask.php', 'GoodTask.php');

        $answer = $this->answer($this->probe($this->child('echo $mark, "loading\n";')), 'GoodTask.php');

        self::assertSame("GoodTask.php ended the check without an answer.\nloading", $answer->error);
    }

    /**
     * A start that takes longer than the file may is no part of the file's time. The clock stands
     * still from the child's mark on, so only a limit counted from the spawn could end it.
     */
    public function testASlowStartIsNotTheFilesTime(): void
    {
        $this->place(self::FIXTURES . '/GoodTask.php', 'GoodTask.php');
        $marked = $this->createTemporaryDirectory('script-probe-marked') . '/marked';
        $refused = ScriptTaskProbeAnswer::refused('GoodTask.php', null, 'the child answered')->toJson();
        $script = $this->child('sleep(3); touch(' . var_export($marked, true) . '); echo $mark, ' . var_export($refused, true) . ';');
        $clock = new class ($marked) implements MonotonicClock {
            private float $held = 0.0;

            public function __construct(private readonly string $marked) {}

            #[\Override]
            public function now(): float
            {
                clearstatcache(true, $this->marked);
                if (!is_file($this->marked) || $this->held === 0.0) {
                    $this->held = hrtime(true) / 1e9;
                }

                return $this->held;
            }
        };

        $answer = $this->answer($this->probe($script, 1, clock: $clock), 'GoodTask.php');

        self::assertSame('the child answered', $answer->error);
    }

    /** @return iterable<string, array{string, string}> */
    public static function childrenThatNeverRead(): iterable
    {
        yield 'a start that hangs' => ['sleep(20);', 'Tabularr did not start within 1 s.'];
        yield 'a start that fails' => ['fwrite(STDERR, "The database is locked."); exit(1);', 'The database is locked.'];
        yield 'a start that ends early' => ['exit(0);', 'Tabularr ended before it read the file.'];
    }

    /** A child in which the app never started says nothing about the file, so there is no answer to record. */
    #[DataProvider('childrenThatNeverRead')]
    public function testAChildThatNeverReadTheFileAnswersNothing(string $code, string $reason): void
    {
        $this->place(self::FIXTURES . '/GoodTask.php', 'GoodTask.php');
        // A limit of 1 s belongs to the hang alone. The others end by themselves.
        $hangs = str_starts_with($code, 'sleep');

        $result = $this->probe($this->child($code), 1, $hangs ? 0 : 120)->probe($this->folder, 'GoodTask.php');

        self::assertTrue($result->isFailure());
        self::assertStringStartsWith('Could not check GoodTask.php: ', $result->getMessage());
        self::assertStringContainsString($reason, $result->getMessage());
    }

    /**
     * The run records each file once, probes again only a file whose fingerprint changed,
     * marks a removed file Missing, and leaves a file that is not PHP alone.
     */
    public function testTheRunRecordsEachUnansweredFile(): void
    {
        $this->place(self::EXAMPLE, 'FindSampleFiles.php');
        $this->place(self::FIXTURES . '/Evaluates.php', 'Evaluates.php');
        file_put_contents(AppDataRoot::tasksDir() . '/README.txt', 'notes');

        self::assertStringContainsString('Checked 2 script task files', $this->runAll());
        self::assertSame(['Evaluates.php' => 'failed', 'FindSampleFiles.php' => 'new'], $this->states());

        self::assertStringContainsString('Checked 0 script task files', $this->runAll());

        unlink(AppDataRoot::tasksDir() . '/Evaluates.php');
        file_put_contents(AppDataRoot::tasksDir() . '/FindSampleFiles.php', "\n", FILE_APPEND);
        self::assertStringContainsString('Checked 1 script task files', $this->runAll());
        self::assertSame(['Evaluates.php' => 'missing', 'FindSampleFiles.php' => 'new'], $this->states());
    }

    /** A run that finds the lock held leaves its request, which the next run answers. */
    public function testARunThatFindsTheLockHeldLeavesItsRequest(): void
    {
        $this->place(self::EXAMPLE, 'FindSampleFiles.php');
        $this->runAll();
        file_put_contents(AppDataRoot::tasksDir() . '/FindSampleFiles.php', "\n", FILE_APPEND);
        $lock = fopen(AppDataRoot::runtimeDir() . '/' . ScriptTaskProbeRun::LOCK_FILE, 'c');
        self::assertIsResource($lock);
        self::assertTrue(flock($lock, LOCK_EX));

        $output = $this->runAll();

        flock($lock, LOCK_UN);
        fclose($lock);
        self::assertStringContainsString('Another check of the script tasks is running, and it checks again before it ends.', $output);
        self::assertGreaterThan(0, filesize(AppDataRoot::runtimeDir() . '/' . ScriptTaskProbeRun::REQUEST_FILE));
        self::assertStringContainsString('Checked 1 script task files', $this->runAll());
    }

    /** Check Again probes a file whose fingerprint already has an answer, so a new built-in task's key reaches it. */
    public function testAgainProbesAnUnchangedFile(): void
    {
        $this->place(self::EXAMPLE, 'FindSampleFiles.php');
        $this->place(self::FIXTURES . '/Evaluates.php', 'Evaluates.php');
        self::assertStringContainsString('Checked 2 script task files', $this->runAll());
        self::assertStringContainsString('Checked 0 script task files', $this->runAll());

        self::assertStringContainsString('Checked 2 script task files', $this->runAll(ScriptTaskProbeLauncher::EVERY_FILE));
        self::assertSame(['Evaluates.php' => 'failed', 'FindSampleFiles.php' => 'new'], $this->states());
    }

    /**
     * Runs `bin/script-task-probe.php` with the launcher's arguments on the pinned data root and
     * answers its output.
     *
     * @param list<string> $arguments
     */
    private function runAll(array $arguments = ScriptTaskProbeLauncher::UNANSWERED_FILES): string
    {
        $process = proc_open(
            [PHP_BINARY, ScriptTaskProbe::SCRIPT, ...$arguments],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), $stdout . $stderr);

        return $stdout;
    }

    /** @return array<string, string> file name => state */
    private function states(): array
    {
        $db = new \SQLite3(AppDataRoot::resolve() . '/databases/tabularr.db', SQLITE3_OPEN_READONLY);
        $rows = $db->query('SELECT file_name, state FROM script_tasks ORDER BY file_name');
        self::assertNotFalse($rows);
        $states = [];
        while (is_array($row = $rows->fetchArray(SQLITE3_ASSOC))) {
            self::assertIsString($row['file_name']);
            self::assertIsString($row['state']);
            $states[$row['file_name']] = $row['state'];
        }
        $rows->finalize();
        $db->close();

        return $states;
    }
}
