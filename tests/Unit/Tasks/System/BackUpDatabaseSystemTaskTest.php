<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Backup\BackupService;
use App\Backup\BackupStep;
use App\Backup\LibraryList\LibraryListExport;
use App\Backup\LibraryList\LibraryListExporter;
use App\Backup\LibraryList\LibraryListRequest;
use App\Backup\LibraryList\LibraryListTrigger;
use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\System\BackUpDatabaseSystemTask;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\TaskKeys;

/**
 * The scheduled Back Up Database task is a thin wrapper over
 * BackupService::createBackup() (which itself applies retention via the
 * backups.retention_count setting). These tests lock in the contract that
 * matters at the task boundary: a backup failure is a REAL task failure
 * (job to failed), never best-effort swallowed, and a success reports clean.
 *
 * Retention pruning lives in BackupService::pruneOldBackups() and is exercised
 * against a real SQLite DB + filesystem, not from this thin runner.
 */
final class BackUpDatabaseSystemTaskTest extends TestCase
{
    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function archiveSizes(): iterable
    {
        yield 'one byte' => [['backup_size_bytes' => 1], ' of 1 B'];
        yield 'megabyte' => [['backup_size_bytes' => 1048576, 'compressed' => false], ' of 1.00 MB'];
        yield 'gigabyte boundary' => [['backup_size_bytes' => 1073741824, 'compressed' => true], ' of 1.00 GB, compressed'];
        yield 'numeric flag is not compression' => [['backup_size_bytes' => 1048576, 'compressed' => 1], ' of 1.00 MB'];
        yield 'missing size' => [[], ''];
        yield 'negative size' => [['backup_size_bytes' => -1, 'compressed' => true], ''];
    }

    /** @param array<string, mixed> $facts */
    #[\PHPUnit\Framework\Attributes\DataProvider('archiveSizes')]
    public function testBackupFactsReachTheOutcomeAndOpeningProgress(array $facts, string $size): void
    {
        $service = self::createStub(BackupService::class);
        $service->method('createBackup')->willReturn(Result::successWithArray($facts));
        $events = [];
        $reporter = self::createStub(TaskProgressReporter::class);
        $reporter->method('emit')->willReturnCallback(static function (string $status, int $percent, string $message, ?string $file, string $level) use (&$events): void {
            $events[] = [$status, $percent, $message, $file, $level];
        });
        $result = $this->createTask($service)->execute($this->context(), $reporter);

        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        self::assertSame(NameMark::of('Back Up Database') . ' made a backup' . $size . ', and keeps the newest 4 backups.', $outcome->terminalMessage());
        self::assertSame([['running', 20, 'Creating database backup.', null, 'info']], $events);
    }

    /**
     * The copy, the check, and the compression each report how far they are, so Backup History's
     * Creating row and the task monitor show a percentage that moves rather than 20 for minutes,
     * and the run hands its job to the backup, so a stopped backup can say who stopped it.
     */
    public function testEachStepOfTheBackupReportsItsProgress(): void
    {
        $gb = 1_073_741_824;
        $service = $this->createMock(BackupService::class);
        $service->expects(self::once())->method('createBackup')
            ->with(null, 11, self::isInstanceOf(\Closure::class))
            ->willReturnCallback(static function (?string $name, int $jobId, \Closure $onProgress) use ($gb): Result {
                $onProgress(BackupStep::Copy, 0, 6 * $gb);
                $onProgress(BackupStep::Copy, 3 * $gb, 6 * $gb);
                $onProgress(BackupStep::Copy, 3 * $gb, 6 * $gb);
                $onProgress(BackupStep::Copy, 6 * $gb, 6 * $gb);
                $onProgress(BackupStep::Check, 0, 6 * $gb);
                $onProgress(BackupStep::Compress, 3 * $gb, 6 * $gb);

                return Result::successWithArray(['backup_size_bytes' => $gb, 'compressed' => true]);
            });
        $events = [];
        $reporter = self::createStub(TaskProgressReporter::class);
        $reporter->method('emit')->willReturnCallback(static function (string $status, int $percent, string $message) use (&$events): void {
            $events[] = [$percent, $message];
        });

        self::assertTrue($this->createTask($service)->execute($this->context(), $reporter)->isSuccess());

        self::assertSame([
            [20, 'Creating database backup.'],
            [20, 'Copying the database: 0 B of 6.00 GB.'],
            [45, 'Copying the database: 3.00 GB of 6.00 GB.'],
            [70, 'Copying the database: 6.00 GB of 6.00 GB.'],
            [72, 'Checking the copy of the database.'],
            [85, 'Compressing the backup: 3.00 GB of 6.00 GB read.'],
        ], $events, 'The same figure twice is reported once.');
    }

    private function context(): TaskExecutionContext
    {
        return new TaskExecutionContext(
            jobId      : 11,
            taskKey     : TaskKeys::of(BackUpDatabaseSystemTask::class),
            config     : [],
            targetPaths: [],
            mediaFileId: null,
        );
    }

    private function createTask(
        BackupService $backupService,
        bool $exportLibraryList = false,
        ?LibraryListExporter $exporter = null,
        ?LoggerInterface $logger = null,
        int $keep = 4,
    ): BackUpDatabaseSystemTask {
        $config = self::createStub(Config::class);
        $config->method('settingBool')->willReturnCallback(static fn(string $key): bool => $key === 'backups.export_library_list' && $exportLibraryList);
        $config->method('settingInt')->willReturnCallback(static fn(string $key): int => $key === 'backups.retention_count' ? $keep : 0);
        if ($exporter === null) {
            $exporter = self::createStub(LibraryListExporter::class);
            $exporter->method('timezone')->willReturn(new \DateTimeZone('UTC'));
        }

        return new BackUpDatabaseSystemTask(
            $backupService,
            $logger ?? self::createStub(LoggerInterface::class),
            new ResultHandler(self::createStub(LoggerInterface::class)),
            new ByteFormatter(),
            $exporter,
            $config,
        );
    }

    public function testNoLibraryListIsWrittenWhileTheSettingIsOff(): void
    {
        $service = self::createStub(BackupService::class);
        $service->method('createBackup')->willReturn(Result::successWithArray(['backup_id' => 1]));
        $exporter = $this->createMock(LibraryListExporter::class);
        $exporter->expects(self::never())->method('export');

        $result = $this->createTask($service, false, $exporter)->execute($this->context(), self::createStub(TaskProgressReporter::class));

        self::assertTrue($result->isSuccess());
    }

    public function testTheSettingWritesTodaysListAfterTheBackupAndTheOutcomeSaysSo(): void
    {
        $service = self::createStub(BackupService::class);
        $service->method('createBackup')->willReturn(Result::successWithArray(['backup_id' => 1]));
        $exporter = $this->createMock(LibraryListExporter::class);
        $exporter->method('timezone')->willReturn(new \DateTimeZone('UTC'));
        $exporter->expects(self::once())->method('export')
            ->with(self::callback(static fn(LibraryListRequest $request): bool => $request->trigger === LibraryListTrigger::Backup && !$request->removedOnly))
            ->willReturn(Result::successWithObject(new LibraryListExport('library-list-20261115-120000', '/lists/library-list-20261115-120000', 1794772800, '2026-11-15', false, LibraryListTrigger::Backup, 2, 3, 2048, [])));

        $result = $this->createTask($service, true, $exporter)->execute($this->context(), self::createStub(TaskProgressReporter::class));

        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        self::assertSame(
            NameMark::fromStars('*Back Up Database* made a backup, and keeps the newest 4 backups. Library list for 2026-11-15 written to /lists/library-list-20261115-120000: 2 titles and 3 files, 2.00 KB.'),
            $outcome->terminalMessage(),
        );
    }

    /** A list that fails is a warning on the Events page and a sentence in the outcome, never a failed backup. */
    public function testAFailedListNeverFailsTheBackup(): void
    {
        $service = self::createStub(BackupService::class);
        $service->method('createBackup')->willReturn(Result::successWithArray(['backup_id' => 1]));
        $exporter = self::createStub(LibraryListExporter::class);
        $exporter->method('timezone')->willReturn(new \DateTimeZone('UTC'));
        $exporter->method('export')->willReturn(Result::fileSystemFailure('The Library List Folder /gone does not exist.', LogLevel::Notice));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('warning')->with('The library list after the backup was not written: The Library List Folder /gone does not exist.');

        $result = $this->createTask($service, true, $exporter, $logger)->execute($this->context(), self::createStub(TaskProgressReporter::class));

        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        self::assertSame(
            NameMark::fromStars('*Back Up Database* made a backup, and keeps the newest 4 backups. The library list was not written: The Library List Folder /gone does not exist.'),
            $outcome->terminalMessage(),
        );
    }

    public function testValidateAlwaysSucceeds(): void
    {
        $result = $this->createTask(self::createStub(BackupService::class))->validate($this->context());
        self::assertTrue($result->isSuccess());
    }

    public function testExecuteSucceedsWhenBackupSucceeds(): void
    {
        $backupService = $this->createMock(BackupService::class);
        $backupService->expects(self::once())->method('createBackup')->with(null)
            ->willReturn(Result::successWithArray(['backup_id' => 1], 'created.')->withCategory('test'));

        $result = $this->createTask($backupService)->execute(
            $this->context(),
            self::createStub(TaskProgressReporter::class),
        );

        self::assertTrue($result->isSuccess());
    }

    /**
 * The closing line is where a user sees `backups.compress` doing something. It must
 * carry the archive's size and say the size is the compressed one. It lives on the
 * returned {@see SystemTaskOutcome}, which is what the worker publishes as the run's
 * one terminal event and writes to `jobs.latest_log_line`.
 */
    public function testCompletionMessageReportsTheArchiveSizeAndCompression(): void
    {
        $backupService = self::createStub(BackupService::class);
        $backupService->method('createBackup')->willReturn(Result::successWithArray([
            'backup_id'         => 1,
            'backup_size_bytes' => 1181116006, // 1.10 GB. The GB branch of the formatter
            'compressed'        => true,
        ], 'created.')->withCategory('test'));

        $result = $this->createTask($backupService)->execute($this->context(), self::createStub(TaskProgressReporter::class));

        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        self::assertSame(
            NameMark::fromStars('*Back Up Database* made a backup of 1.10 GB, compressed, and keeps the newest 4 backups.'),
            $outcome->terminalMessage(),
        );
    }

    /** A result without size facts (older shape, or a mocked service) degrades to the plain line. */
    public function testCompletionMessageOmitsSizeWhenTheResultCarriesNone(): void
    {
        $backupService = self::createStub(BackupService::class);
        $backupService->method('createBackup')
            ->willReturn(Result::successWithArray(['backup_id' => 1], 'created.')->withCategory('test'));

        $result = $this->createTask($backupService)->execute($this->context(), self::createStub(TaskProgressReporter::class));

        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        self::assertSame(NameMark::fromStars('*Back Up Database* made a backup, and keeps the newest 4 backups.'), $outcome->terminalMessage());
    }

    public function testExecuteFailsAndEmitsFailedWhenBackupFails(): void
    {
        $backupService = self::createStub(BackupService::class);
        $backupService->method('createBackup')->willReturn(Result::databaseFailure('database or disk is full'));

        $emitted = [];
        $reporter = self::createStub(TaskProgressReporter::class);
        $reporter->method('emit')->willReturnCallback(
            function (string $status, int $percent, string $message, ?string $file = null, string $level = 'info', array $extra = []) use (&$emitted): void {
                $emitted[] = [$status, $percent, $message, $file, $level];
            },
        );

        $result = $this->createTask($backupService)->execute($this->context(), $reporter);

        self::assertTrue($result->isFailure());
        self::assertSame([
            ['running', 20, 'Creating database backup.', null, 'info'],
            ['failed', 100, 'The backup failed, because a disk was full, so no backup file was kept. Free some space, then run Back Up Database again.', null, 'error'],
        ], $emitted, 'a backup failure must surface as a failed job, not best-effort');
        self::assertSame('database or disk is full', $result->getCause()?->getMessage());
    }

    /** @return iterable<string, array{int, string}> */
    public static function keptCounts(): iterable
    {
        yield 'every backup' => [0, NameMark::fromStars('*Back Up Database* made a backup of 1.00 MB, and keeps every backup.')];
        yield 'one backup' => [1, NameMark::fromStars('*Back Up Database* made a backup of 1.00 MB, and keeps only the newest backup.')];
        yield 'twelve backups' => [12, NameMark::fromStars('*Back Up Database* made a backup of 1.00 MB, and keeps the newest 12 backups.')];
    }

    /** The closing line says how many backups Settings, Backups keeps, rather than that retention was applied. */
    #[\PHPUnit\Framework\Attributes\DataProvider('keptCounts')]
    public function testTheClosingLineSaysHowManyBackupsAreKept(int $keep, string $line): void
    {
        $service = self::createStub(BackupService::class);
        $service->method('createBackup')->willReturn(Result::successWithArray(['backup_size_bytes' => 1048576]));

        $result = $this->createTask($service, keep: $keep)->execute($this->context(), self::createStub(TaskProgressReporter::class));

        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        self::assertSame($line, $outcome->terminalMessage());
    }

    /** @return iterable<string, array{Result<mixed>, string}> */
    public static function failures(): iterable
    {
        yield 'a folder' => [
            Result::fileSystemFailure('The backup was not made, because its working folder could not be created: /data/.backup-working: No such file or directory'),
            'The backup failed, because Tabularr could not use a folder or a file it needs, so no backup file was kept. The run\'s ' . NameMark::of('Run Info') . ' names it.',
        ];
        yield 'the copy' => [
            Result::databaseFailure('Failed to create database backup: disk I/O error'),
            'The backup failed, so no backup file was kept. The run\'s ' . NameMark::of('Run Info') . ' says why.',
        ];
    }

    /**
     * The failed line, which the Backups page and the task monitor show, says in Tabularr's words what
     * failed and what a person can do, and the system's own message stays in the run's error and the log.
     *
     * @param Result<mixed> $failure
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('failures')]
    public function testAFailedBackupSaysWhatFailedInTabularrsWords(Result $failure, string $line): void
    {
        $service = self::createStub(BackupService::class);
        $service->method('createBackup')->willReturn($failure);
        $failed = [];
        $reporter = self::createStub(TaskProgressReporter::class);
        $reporter->method('emit')->willReturnCallback(static function (string $status, int $percent, string $message) use (&$failed): void {
            if ($status === 'failed') {
                $failed[] = $message;
            }
        });

        $result = $this->createTask($service)->execute($this->context(), $reporter);

        self::assertTrue($result->isFailure());
        self::assertSame([$line], $failed);
        self::assertSame(ReaderMessage::of($failure), $result->getMessage());
    }
}
