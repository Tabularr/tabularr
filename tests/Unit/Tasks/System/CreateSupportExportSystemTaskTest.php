<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Backup\SupportExport\SupportExportService;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Models\ResultSubtype;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Models\TaskOutcome;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\System\CreateSupportExportSystemTask;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Tasks\TaskKeys;

/** Pins support-export deliverables and failures without copying any database. */
final class CreateSupportExportSystemTaskTest extends TestCase
{
    public function testValidationAcceptsTheSystemContext(): void
    {
        $result = $this->task(Result::success())->validate($this->context());
        self::assertSame([true, 'Input validated.', LogLevel::Debug, 'CreateSupportExportSystemTask'], [
            $result->isSuccess(), $result->getMessage(), $result->getLogLevel(), $result->getCategory(),
        ]);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function exports(): iterable
    {
        yield 'library only' => [['path' => '/scratch/library.gz'], 'Support export written to /scratch/library.gz'];
        yield 'library size' => [['path' => '/scratch/library.gz', 'size_bytes' => 1024], 'Support export written to /scratch/library.gz (1.00 KB)'];
        yield 'two sized files' => [[
            'path' => '/scratch/library.gz', 'size_bytes' => '1024', 'tasks_path' => '/scratch/tasks.gz', 'tasks_size_bytes' => '2048',
        ], 'Support export written to /scratch/library.gz (1.00 KB), with task logs in tasks.gz (2.00 KB) beside it. Send both'];
        yield 'task logs without size' => [[
            'path' => '/scratch/library.gz', 'size_bytes' => 0, 'tasks_path' => '/scratch/tasks.gz', 'tasks_size_bytes' => -1,
        ], 'Support export written to /scratch/library.gz, with task logs in tasks.gz beside it. Send both'];
        yield 'missing fields' => [[], 'Support export written to '];
    }

    /** @param array<string, mixed> $value */
    #[DataProvider('exports')]
    public function testSuccessNamesTheDeliverablesAndRedaction(array $value, string $prefix): void
    {
        $logger = new SpyLogger();
        $events = [];
        $task = $this->task(Result::successWithArray($value, 'Export ready.'), $logger);
        $result = $task->execute($this->context(), $this->reporter($events));
        $outcome = $result->isSuccess() ? $result->getValue() : null;
        $message = $prefix . '. Removed: ' . SupportExportService::redactionSummary() . '. File paths and names stay.';
        self::assertSame([true, 'CreateSupportExportSystemTask', $message, ['completed', $message, true], [
            ['running', 20, 'Copying the database and removing credentials.', null, 'info'],
        ], ['execute: jobId=83']], [
            $result->isSuccess(), $result->getCategory(), $result->getMessage(),
            $outcome instanceof TaskOutcome ? [$outcome->terminalStatus(), $outcome->terminalMessage(), $outcome->notable()] : null,
            $events, $logger->messagesAt(LogLevel::Debug),
        ]);
    }

    /** A failed export preserves its reason and reports failed progress. */
    public function testFailureIsLoggedAndReportedAsAFailedTask(): void
    {
        $logger = new SpyLogger();
        $events = [];
        $result = $this->task(Result::fileSystemFailure('Export directory is full.'), $logger)->execute($this->context(), $this->reporter($events));
        self::assertSame([false, ResultSubtype::RuntimeFailure, 'CreateSupportExportSystemTask', 'Export directory is full.', [
            ['running', 20, 'Copying the database and removing credentials.', null, 'info'],
            ['failed', 100, NameMark::fromStars('The support export failed, because Tabularr could not use a folder or a file it needs, so it wrote no new file. The run\'s *Run Info* names it.'), null, 'error'],
        ], ['Export directory is full.']], [
            $result->isSuccess(), $result->getSubtype(), $result->getCategory(), $result->getMessage(), $events, $logger->messagesAt(LogLevel::Error),
        ]);
    }

    /** @return iterable<string, array{Result<mixed>, string}> */
    public static function failures(): iterable
    {
        yield 'a full disk' => [
            Result::databaseFailure('Failed to sanitize the export copy: database or disk is full'),
            'The support export failed, because a disk was full, so it wrote no new file. Free some space, then run Export Support Database again.',
        ];
        yield 'a folder' => [
            Result::fileSystemFailure('Failed to create the support export folder: /data/support'),
            NameMark::fromStars('The support export failed, because Tabularr could not use a folder or a file it needs, so it wrote no new file. The run\'s *Run Info* names it.'),
        ];
        yield 'the copy' => [
            Result::databaseFailure('Failed to sanitize the export copy: UNIQUE constraint failed'),
            NameMark::fromStars('The support export failed, so it wrote no new file. The run\'s *Run Info* says why.'),
        ];
    }

    /**
     * The failed line, which the Support section of the Logs page and the task monitor show, says in
     * Tabularr's words what failed and what a person can do, and the system's own message stays in
     * the run's error, which Run Info shows, and in the log.
     *
     * @param Result<mixed> $failure
     */
    #[DataProvider('failures')]
    public function testAFailedExportSaysWhatFailedInTabularrsWords(Result $failure, string $line): void
    {
        $events = [];
        $result = $this->task($failure)->execute($this->context(), $this->reporter($events));

        self::assertSame([false, ReaderMessage::of($failure)], [$result->isSuccess(), $result->getMessage()]);
        self::assertSame(['failed', 100, $line, null, 'error'], end($events));
    }

    /** @param Result<mixed> $export */
    private function task(Result $export, ?SpyLogger $logger = null): CreateSupportExportSystemTask
    {
        $logger ??= new SpyLogger();
        $service = self::createStub(SupportExportService::class);
        $service->method('createExport')->willReturn($export);
        return new CreateSupportExportSystemTask($service, new ByteFormatter(), $logger, new ResultHandler($logger));
    }

    /** @param list<array{string, int, string, ?string, string}> $events */
    private function reporter(array &$events): TaskProgressReporter
    {
        $reporter = self::createStub(TaskProgressReporter::class);
        $reporter->method('emit')->willReturnCallback(static function (string $status, int $percent, string $message, ?string $file, string $level) use (&$events): void {
            $events[] = [$status, $percent, $message, $file, $level];
        });
        return $reporter;
    }

    private function context(): TaskExecutionContext
    {
        return new TaskExecutionContext(83, TaskKeys::of(CreateSupportExportSystemTask::class), [], [], null);
    }
}
