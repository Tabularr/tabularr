<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Config\AppDataRoot;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\System\ExportAsCsvSystemTask;
use App\Tasks\System\ViewExport\ViewCsvFile;
use App\Web\Services\ExportedViewFiles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Pins which runs the Task Monitor's Download CSV and its route serve a file for. */
final class ExportedViewFilesTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $root;
    private string|false $previousDataDir;

    protected function setUp(): void
    {
        $this->root = $this->createTemporaryDirectory('exported-view-files');
        $this->previousDataDir = getenv(AppDataRoot::ENV_VAR);
        putenv(AppDataRoot::ENV_VAR . '=' . $this->root);
        AppDataRoot::resetForTests();
        mkdir(AppDataRoot::exportsDir());
    }

    protected function tearDown(): void
    {
        putenv($this->previousDataDir === false ? AppDataRoot::ENV_VAR : AppDataRoot::ENV_VAR . '=' . $this->previousDataDir);
        AppDataRoot::resetForTests();
    }

    public function testAFinishedExportOffersItsFile(): void
    {
        file_put_contents(ViewCsvFile::path(12), "a\r\n");
        $files = $this->files(self::job(12, self::exportKey(), 'completed'));

        self::assertSame(ViewCsvFile::path(12), $files->pathOf(12));
        self::assertSame('/ui/tasks/12/export', $files->downloadUrl(12));
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function runsWithoutADownload(): iterable
    {
        yield 'another task' => ['bb911f39', 'completed', true];
        yield 'a running export' => ['', 'running', true];
        yield 'a failed export' => ['', 'failed', true];
        yield 'a file deleted since' => ['', 'completed', false];
    }

    #[DataProvider('runsWithoutADownload')]
    public function testOtherRunsOfferNoFile(string $taskKey, string $status, bool $fileThere): void
    {
        if ($fileThere) {
            file_put_contents(ViewCsvFile::path(12), "a\r\n");
        }
        $files = $this->files(self::job(12, $taskKey === '' ? self::exportKey() : $taskKey, $status));

        self::assertNull($files->pathOf(12));
        self::assertSame('', $files->downloadUrl(12));
    }

    private function files(TaskJob $job): ExportedViewFiles
    {
        $jobs = self::createStub(TaskJobRepository::class);
        $jobs->method('getById')->willReturn(Result::successWithObject($job));

        return new ExportedViewFiles($jobs, new TaskRegistry(), new ResultHandler(self::createStub(LoggerInterface::class)));
    }

    private static function exportKey(): string
    {
        return (new TaskRegistry())->keyFor(ExportAsCsvSystemTask::class);
    }

    private static function job(int $id, string $taskKey, string $status): TaskJob
    {
        $job = TaskJob::fromRow(['id' => $id, 'task_key' => $taskKey, 'status' => $status]);
        self::assertTrue($job->isSuccess());

        return $job->getValue();
    }
}
