<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Backup\SupportExport\SupportLogExportService;
use App\Config\AppDataRoot;
use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\BootErrorLog;
use App\Core\Logging\LoggerInterface;
use App\Core\Net\AddressRedactor;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\System\SupportLogsExportSystemTask;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Runs log exports inside a temporary data root without reading any database. */
final class SupportLogsExportSystemTaskTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $root;
    private string|false $previousDataDir;

    protected function setUp(): void
    {
        $this->root = $this->createTemporaryDirectory('system-support-logs');
        $this->previousDataDir = getenv(AppDataRoot::ENV_VAR);
        putenv(AppDataRoot::ENV_VAR . '=' . $this->root);
        AppDataRoot::resetForTests();
    }

    protected function tearDown(): void
    {
        putenv($this->previousDataDir === false ? AppDataRoot::ENV_VAR : AppDataRoot::ENV_VAR . '=' . $this->previousDataDir);
        AppDataRoot::resetForTests();
    }

    public function testTheOutcomeNamesTheArchiveAndItsMeasuredSize(): void
    {
        file_put_contents($this->root . '/app.log', "fixture diagnostic\n");
        $task = $this->task();
        $reporter = $this->createMock(TaskProgressReporter::class);
        $reporter->expects(self::once())->method('emit')->with('running', 20, 'Collecting recent support logs.', null, 'info');
        self::assertTrue($task->validate($this->context())->isSuccess());
        $result = $task->execute($this->context(), $reporter);

        self::assertTrue($result->isSuccess());
        $archives = glob(AppDataRoot::supportExportDir() . '/*.gz');
        self::assertIsArray($archives);
        self::assertCount(1, $archives);
        $size = filesize($archives[0]);
        self::assertIsInt($size);
        self::assertGreaterThan(0, $size);
        $message = 'Support logs written to ' . $archives[0] . ' (' . (new ByteFormatter())->format($size) . ').';
        $outcome = $result->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        self::assertSame([$message, 'SupportLogsExportSystemTask', $message, 'completed', true], [
            $result->getMessage(), $result->getCategory(), $outcome->terminalMessage(), $outcome->terminalStatus(), $outcome->notable(),
        ]);
    }

    /** When the stored secrets cannot be read, the task's line says so after naming the archive. */
    public function testTheOutcomeSaysWhenTheStoredSecretsCouldNotBeRead(): void
    {
        file_put_contents($this->root . '/app.log', "fixture diagnostic
");
        $db = new SqliteConnection(':memory:');
        $db->exec('CREATE TABLE connections (name TEXT)');

        $result = $this->task($db)->execute($this->context(), self::createStub(TaskProgressReporter::class));

        self::assertTrue($result->isSuccess());
        self::assertStringEndsWith('). ' . SupportLogExportService::UNREAD_SECRETS_NOTE, $result->getMessage());
        $db->close();
    }

    #[\PHPUnit\Framework\Attributes\WithoutErrorHandler]
    public function testAnExportDirectoryBlockedByAFileFailsWithItsReason(): void
    {
        $directory = AppDataRoot::supportExportDir();
        if (!is_dir(dirname($directory))) {
            mkdir(dirname($directory), 0777, true);
        }
        file_put_contents($directory, 'blocking fixture');
        $events = [];
        $reporter = self::createStub(TaskProgressReporter::class);
        $reporter->method('emit')->willReturnCallback(static function (string $status, int $percent, string $message, ?string $file, string $level) use (&$events): void {
            $events[] = [$status, $percent, $message, $file, $level];
        });
        $warnings = [];
        set_error_handler(static function (int $severity, string $message) use (&$warnings): bool {
            $warnings[] = [$severity, $message];
            return true;
        });
        try {
            $result = $this->task()->execute($this->context(), $reporter);
        } finally {
            restore_error_handler();
        }
        $reason = 'Failed to create the support export folder: ' . PathNormalizer::forDisplay($directory);

        self::assertTrue($result->isRuntimeFailure());
        self::assertSame([$reason, 'SupportLogsExportSystemTask'], [$result->getMessage(), $result->getCategory()]);
        self::assertSame(['failed', 100, "The support log export failed, because Tabularr could not use a folder or a file it needs, so it wrote no new file. The run's " . NameMark::of('Run Info') . " names it.", null, 'error'], end($events), "The line says in Tabularr's words what failed, and the reason stays in the run's error.");
        self::assertSame('blocking fixture', file_get_contents($directory));
        self::assertSame([[E_WARNING, 'mkdir(): File exists']], $warnings);
    }

    private function task(?SqliteConnection $db = null): SupportLogsExportSystemTask
    {
        $config = self::createStub(Config::class);
        $config->method('getMainLogFile')->willReturn($this->root . '/app.log');
        $library = self::createStub(MainDatabase::class);
        $library->method('getDb')->willReturn($db ?? new SqliteConnection(':memory:'));
        return new SupportLogsExportSystemTask(new SupportLogExportService($config, new BootErrorLog(), self::createStub(LoggerInterface::class), new AddressRedactor(), $library), new ByteFormatter());
    }

    private function context(): TaskExecutionContext
    {
        return new TaskExecutionContext(9, TaskKeys::of(SupportLogsExportSystemTask::class), [], [], null);
    }
}
