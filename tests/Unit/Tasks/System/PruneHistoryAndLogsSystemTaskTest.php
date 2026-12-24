<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Auth\LoginAttemptPruner;
use App\Config\Config;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionFailure;
use App\Connections\Registry\ConnectionHealthLedger;
use App\Connections\Registry\ConnectionOutage;
use App\Connections\Registry\ConnectionReach;
use App\Connections\Registry\ConnectionsNotRead;
use App\Connections\Servarr\Services\FilenameLayoutPuller;
use App\Core\Database\PlannerStatisticsRefresher;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\MediaManager\MediaManagerFilenameLayoutSources;
use App\MediaManager\SeriesTypes\SeriesTypes;
use App\MediaProcessing\Subtitles\Facts\SubtitleComparisonRepository;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Housekeeping\JobsPruner;
use App\Tasks\Housekeeping\LogFilePruner;
use App\Tasks\Housekeeping\TaskHistoryPruner;
use App\Tasks\System\PruneHistoryAndLogsSystemTask;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\UnbrokenTimes;
use Tests\Support\Connections\ConnectionReaches;
use Tests\Support\MediaManager\MediaManagerPorts;
use Tests\Support\Tasks\StageRows;
use Tests\Support\Tasks\TaskKeys;

/**
 * The runner is thin, but the sequencing IS the contract of merging three chores into
 * one task: every step runs even when an earlier one fails (a broken task-history prune
 * must not stop logs from being swept), each step's own counts reach the progress line,
 * and one failure makes the whole task fail rather than being swallowed into a green run.
 */
final class PruneHistoryAndLogsSystemTaskTest extends TestCase
{
    public function testStepProgressNamesEachResultAndReachesItsFinalPercentage(): void
    {
        $events = [];
        $reporter = self::createStub(TaskProgressReporter::class);
        $reporter->method('emit')->willReturnCallback(static function (string $status, int $percent, string $message) use (&$events): void {
            $events[] = [$status, $percent, $message];
        });
        $puller = $this->createMock(FilenameLayoutPuller::class);
        $puller->method('automaticConnection')->willReturnCallback(self::managerOf(...));
        $types = [];
        $puller->expects(self::exactly(2))->method('pullIfAutomatic')->willReturnCallback(static function (string $type) use (&$types): Result {
            $types[] = $type;
            return Result::successWithArray(['layout' => '{Title}', 'connectionName' => $type]);
        });
        $result = $this->task(Result::successWithInt(1, 'history done'), Result::successWithInt(1, 'jobs done'), Result::successWithInt(0, 'logs done'), puller: $puller)
            ->execute($this->context(), $reporter);

        self::assertTrue($result->isSuccess());
        self::assertSame(['sonarr', 'radarr'], $types);
        self::assertSame([
            ['running', 5, NameMark::fromStars('Starting *Prune History and Logs*.')],
            ['running', 4, 'Task history (runtime database): history done'],
            ['running', 9, 'Event history (runtime database): ok.'],
            ['running', 14, 'Requests Plex made of the metadata provider (runtime database): ok.'],
            ['running', 19, 'Subtitle timing comparisons (runtime database): ok.'],
            ['running', 23, 'Speech profiles and waveforms no longer kept (runtime database): Dropped 0 speech profiles and waveforms.'],
            ['running', 28, 'Checks against the audio no longer kept (runtime database): ok.'],
            ['running', 33, 'What Tesseract read of image-based subtitles, not opened for a while (runtime database): ok.'],
            ['running', 38, 'Stored counts nothing counted again (runtime database): ok.'],
            ['running', 42, 'Task metadata (main database): jobs done'],
            ['running', 47, 'Log files: logs done'],
            ['running', 52, 'Login attempts: Pruned 0 login attempts.'],
            ['running', 57, NameMark::fromStars('*MediaInfo History* (main database): ok.')],
            ['running', 61, 'Metadata provider data (main database): ok.'],
            ['running', 66, 'Metadata provider images and credits: ok.'],
            ['running', 71, 'People with no credit (main database): ok.'],
            ['running', 76, 'NFO files not read any more (main database): ok.'],
            ['running', 80, 'Unused shared strings (main database): ok.'],
            ['running', 85, NameMark::fromStars('Naming Formats: Refreshed the *Automatic* formats from 2 media managers.')],
            ['running', 90, 'Series types: Read the type of 0 series.'],
            ['running', 95, 'Query planner statistics: Refreshed query-planner statistics: 171 index rows in 12 ms.'],
        ], $events);
        $outcome = $result->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        self::assertSame(NameMark::fromStars('*Prune History and Logs* cleaned up old task history and old task records.'), $outcome->terminalMessage());
    }

    public function testTheMonitorListsEachStepWithWhatItDid(): void
    {
        $rows = StageRows::watch();
        $result = $this->task(Result::successWithInt(1, 'Deleted 1 run.'), Result::databaseFailure('The database is locked.'), Result::successWithInt(0, 'logs done'))
            ->execute($this->context(), $rows->reporter());
        self::assertTrue($result->isFailure());

        self::assertCount(20, $rows->rows());
        self::assertSame(['Task history (runtime database)', 'done', '1 cleaned up'], $rows->rows()[0]);
        self::assertSame(['Subtitle timing comparisons (runtime database)', 'skipped', ''], $rows->rows()[3]);
        self::assertSame(['Speech profiles and waveforms no longer kept (runtime database)', 'skipped', ''], $rows->rows()[4]);
        self::assertSame(['Checks against the audio no longer kept (runtime database)', 'skipped', ''], $rows->rows()[5]);
        self::assertSame(['What Tesseract read of image-based subtitles, not opened for a while (runtime database)', 'skipped', ''], $rows->rows()[6]);
        self::assertSame(['Stored counts nothing counted again (runtime database)', 'skipped', ''], $rows->rows()[7]);
        // A step whose work failed says failed, never that it had nothing to do.
        self::assertSame(['Task metadata (main database)', 'failed'], array_slice($rows->rows()[8], 0, 2));
        self::assertStringEndsWith('.', $rows->rows()[8][2]);
        self::assertStringNotContainsString('Failed: ', $rows->rows()[8][2]);
        self::assertSame(['Log files', 'skipped', ''], $rows->rows()[9], 'A step with nothing to clean up says so.');
        self::assertSame(['Series types', 'done', ''], $rows->rows()[18]);
        self::assertSame(['Query planner statistics', 'done', ''], $rows->rows()[19]);
    }

    public function testFailureProgressNamesTheStepAndAReasonForTheReader(): void
    {
        $events = [];
        $reporter = self::createStub(TaskProgressReporter::class);
        $reporter->method('emit')->willReturnCallback(static function (string $status, int $percent, string $message, ?string $file, string $level) use (&$events): void {
            $events[] = [$status, $percent, $message, $file, $level];
        });
        $result = $this->task(Result::databaseFailure('history refused'), Result::successWithInt(0), Result::successWithInt(0))
            ->execute($this->context(), $reporter);

        self::assertTrue($result->isRuntimeFailure());
        self::assertSame(['running', 4, 'Task history (runtime database) failed: ' . ReaderMessage::DATABASE_ERROR, null, 'error'], $events[1]);
        self::assertSame('Task history (runtime database) failed: ' . ReaderMessage::DATABASE_ERROR, $result->getMessage());
        self::assertSame(['failed', 100, $result->getMessage(), null, 'error'], end($events));
    }

    public function testRunsEveryStepAndReportsCompleted(): void
    {
        $captured = [];
        $result = $this->task(
            Result::successWithInt(19, 'Pruned 19 run-data rows.')->withCategory('TaskHistoryPruner'),
            Result::successWithInt(7, 'Pruned 7 job rows.')->withCategory('JobsPruner'),
            Result::successWithInt(2, 'Compressed 1 log archive; deleted 2 archives.')->withCategory('LogFilePruner'),
        )->execute($this->context(), $this->reporterCapturing($captured));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        // The closing line is handed to the worker, which owns the run's terminal event.
        $outcome = $result->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        self::assertSame('completed', $outcome->terminalStatus());
        self::assertSame(
            NameMark::fromStars('*Prune History and Logs* cleaned up old task history, old task records, ')
            . 'and old log files.',
            $outcome->terminalMessage(),
        );
        self::assertTrue($outcome->notable(), 'a run that pruned rows has news');
        self::assertNotSame('completed', $this->terminalStatus($captured));

        // Each step's own numbers reach the user, with the log-prefix stripped.
        $messages = implode("\n", array_column($captured, 1));
        self::assertStringContainsString('Pruned 19 run-data rows.', $messages);
        self::assertStringContainsString('Pruned 7 job rows.', $messages);
        self::assertStringContainsString('deleted 2 archives.', $messages);
        self::assertStringNotContainsString('[JobsPruner]', $messages, 'the class-name log prefix is noise on a progress line');
    }

    public function testAFailingStepDoesNotStopTheOnesAfterIt(): void
    {
        $jobsPruner = $this->createMock(JobsPruner::class);
        $jobsPruner->expects(self::once())->method('run')->willReturn(Result::successWithInt(0, 'ok.')->withCategory('JobsPruner'));
        $logPruner = $this->createMock(LogFilePruner::class);
        $logPruner->expects(self::once())->method('run')->willReturn(Result::successWithInt(0, 'ok.')->withCategory('LogFilePruner'));

        $loginAttemptPruner = $this->createMock(LoginAttemptPruner::class);
        $loginAttemptPruner->expects(self::once())->method('prune')
            ->willReturn(Result::successWithInt(0, 'ok.')->withCategory('LoginAttemptPruner'));

        $historyPruner = self::createStub(TaskHistoryPruner::class);
        $historyPruner->method('run')->willReturn(Result::databaseFailure('sweep failed.')->withCategory('TaskHistoryPruner'));

        $eventsPruner = $this->createMock(\App\Tasks\Housekeeping\EventsPruner::class);
        $eventsPruner->expects(self::once())->method('run')->willReturn(Result::successWithInt(0, 'ok.')->withCategory('EventsPruner'));

        // The statistics refresh is the LAST step, so it is the one a step failing first
        // would strand. Assert it is reached rather than assuming it.
        $plannerStatistics = $this->createMock(PlannerStatisticsRefresher::class);
        $plannerStatistics->expects(self::once())->method('run')
            ->willReturn(Result::successWithInt(171, 'ok.')->withCategory('PlannerStatisticsRefresher'));

        $task = new PruneHistoryAndLogsSystemTask(
            $historyPruner,
            $eventsPruner,
            $jobsPruner,
            $logPruner,
            $loginAttemptPruner,
            $this->pruner(\App\Tasks\Housekeeping\MediaInfoHistoryPruner::class, 'run'),
            $this->pruner(\App\MetadataProvider\MetadataProviderExpiry::class, 'run'),
            $this->pruner(\App\MetadataProvider\MetadataProviderImageExpiry::class, 'run'),
            $this->pruner(\App\Tasks\Housekeeping\UnlinkedPeopleSweeper::class, 'run'),
            $this->pruner(\App\Tasks\Housekeeping\NfoRowSweeper::class, 'run'),
            $this->pruner(\App\Tasks\Housekeeping\SharedStringSweeper::class, 'run'),
            new MediaManagerFilenameLayoutSources(MediaManagerPorts::keyedLike(FilenameLayoutPuller::class, $this->idleLayoutPuller())),
            $this->seriesTypes(),
            $plannerStatistics,
            $this->pruner(\App\MediaServer\ProviderSetup\ProviderRequestLog::class, 'prune'),
            $this->pruner(SubtitleComparisonRepository::class, 'prune'),
            $this->pruner(\App\Core\Database\Changes\SharedCounts::class, 'prune'),
            $this->pruner(\App\MediaProcessing\Subtitles\Speech\SpeechProfiles::class, 'prune'),
            $this->pruner(\App\MediaProcessing\Subtitles\Speech\SpeechChecks::class, 'prune'),
            $this->pruner(\App\MediaProcessing\Subtitles\Waveform\WaveformStore::class, 'prune'),
            $this->pruner(\App\MediaProcessing\Subtitles\Speech\AudioReadingSpace::class, 'prune'),
            $this->pruner(\App\MediaProcessing\Subtitles\Ocr\OcrReadingStore::class, 'prune'),
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            deadline: new \App\Tasks\Execution\TaskDeadline(new \Tests\Support\Clock\SettableMonotonicClock()),
            reach: ConnectionReaches::with(self::createStub(ConnectionHealthLedger::class), self::createStub(Config::class)),
        );

        $captured = [];
        $result = $task->execute($this->context(), $this->reporterCapturing($captured));

        self::assertTrue($result->isFailure());
        self::assertTrue($result->isRuntimeFailure());
        self::assertSame('failed', $this->terminalStatus($captured));
        self::assertStringContainsString('Task history', $result->getMessage(), 'the failing step must be named');
    }

    public function testNamesEveryFailingStepInTheTerminalMessage(): void
    {
        $captured = [];
        $result = $this->task(
            Result::databaseFailure('nope.')->withCategory('TaskHistoryPruner'),
            Result::successWithInt(0, 'ok.')->withCategory('JobsPruner'),
            Result::fileSystemFailure('log dir unreadable.')->withCategory('LogFilePruner'),
        )->execute($this->context(), $this->reporterCapturing($captured));

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('Task history', $result->getMessage());
        self::assertStringContainsString('Log files', $result->getMessage());
        self::assertStringNotContainsString('Job metadata', $result->getMessage(), 'a step that succeeded must not be blamed');
    }

    /**
 * An hourly tick that pruned nothing is not notable, so the worker keeps it out of
 * the event history. Kills: the noise this whole redesign exists to remove.
 */
    public function testAnIdleTickIsNotNotableAndSaysSo(): void
    {
        $captured = [];
        $result = $this->task(
            Result::successWithInt(0, 'Pruned 0 run-data rows.')->withCategory('TaskHistoryPruner'),
            Result::successWithInt(0, 'Pruned 0 job rows.')->withCategory('JobsPruner'),
            Result::successWithInt(0, 'Deleted 0 archives.')->withCategory('LogFilePruner'),
        )->execute($this->context(), $this->reporterCapturing($captured));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        self::assertFalse($outcome->notable());
        self::assertSame(
            NameMark::fromStars('*Prune History and Logs* found nothing to clean up.'),
            $outcome->terminalMessage(),
        );
    }

    /**
 * The layout pull re-writes the same layout on every Automatic tick and reports how
 * many connections it refreshed. Counting that as work made every idle maintenance
 * run notable, which is exactly the bug.
 */
    public function testRefreshingTheFilenameLayoutsAloneIsNotNotable(): void
    {
        $puller = self::createStub(FilenameLayoutPuller::class);
        $puller->method('automaticConnection')->willReturnCallback(self::managerOf(...));
        $puller->method('pullIfAutomatic')->willReturn(
            Result::successWithArray(['layout' => '{Series Title}', 'connectionName' => 'sonarr'])
                ->withCategory('FilenameLayoutPuller'),
        );

        $task = new PruneHistoryAndLogsSystemTask(
            $this->pruner(TaskHistoryPruner::class, 'run'),
            $this->pruner(\App\Tasks\Housekeeping\EventsPruner::class, 'run'),
            $this->pruner(JobsPruner::class, 'run'),
            $this->pruner(LogFilePruner::class, 'run'),
            $this->pruner(LoginAttemptPruner::class, 'prune'),
            $this->pruner(\App\Tasks\Housekeeping\MediaInfoHistoryPruner::class, 'run'),
            $this->pruner(\App\MetadataProvider\MetadataProviderExpiry::class, 'run'),
            $this->pruner(\App\MetadataProvider\MetadataProviderImageExpiry::class, 'run'),
            $this->pruner(\App\Tasks\Housekeeping\UnlinkedPeopleSweeper::class, 'run'),
            $this->pruner(\App\Tasks\Housekeeping\NfoRowSweeper::class, 'run'),
            $this->pruner(\App\Tasks\Housekeeping\SharedStringSweeper::class, 'run'),
            new MediaManagerFilenameLayoutSources(MediaManagerPorts::keyedLike(FilenameLayoutPuller::class, $puller)),
            $this->seriesTypes(),
            $this->plannerStatistics(),
            $this->pruner(\App\MediaServer\ProviderSetup\ProviderRequestLog::class, 'prune'),
            $this->pruner(SubtitleComparisonRepository::class, 'prune'),
            $this->pruner(\App\Core\Database\Changes\SharedCounts::class, 'prune'),
            $this->pruner(\App\MediaProcessing\Subtitles\Speech\SpeechProfiles::class, 'prune'),
            $this->pruner(\App\MediaProcessing\Subtitles\Speech\SpeechChecks::class, 'prune'),
            $this->pruner(\App\MediaProcessing\Subtitles\Waveform\WaveformStore::class, 'prune'),
            $this->pruner(\App\MediaProcessing\Subtitles\Speech\AudioReadingSpace::class, 'prune'),
            $this->pruner(\App\MediaProcessing\Subtitles\Ocr\OcrReadingStore::class, 'prune'),
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            deadline: new \App\Tasks\Execution\TaskDeadline(new \Tests\Support\Clock\SettableMonotonicClock()),
            reach: ConnectionReaches::with(self::createStub(ConnectionHealthLedger::class), self::createStub(Config::class)),
        );

        $captured = [];
        $result = $task->execute($this->context(), $this->reporterCapturing($captured));
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        self::assertFalse($outcome->notable());
    }

    /** @param Result<int>|null $expired */
    private function expiry(?Result $expired): \App\MetadataProvider\MetadataProviderExpiry
    {
        $expiry = self::createStub(\App\MetadataProvider\MetadataProviderExpiry::class);
        $expiry->method('run')->willReturn($expired ?? Result::successWithInt(0, 'ok.'));

        return $expiry;
    }

    /**
 * A pruner mock whose one method reports that it removed nothing.
 *
 * @template T of object
 * @param class-string<T> $class
 * @return T&Stub
 */
    private function pruner(string $class, string $method): object
    {
        $mock = self::createStub($class);
        $mock->method($method)->willReturn(Result::successWithInt(0, 'ok.'));

        return $mock;
    }

    public function testExpiredMetadataProviderDataReachesTheClosingSentence(): void
    {
        $captured = [];
        $result = $this->task(
            Result::successWithInt(0, 'ok.'),
            Result::successWithInt(0, 'ok.'),
            Result::successWithInt(0, 'ok.'),
            expired: Result::successWithInt(3, 'Expired metadata provider data deleted.'),
        )->execute($this->context(), $this->reporterCapturing($captured));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        self::assertSame(NameMark::fromStars('*Prune History and Logs* cleaned up expired metadata provider data.'), $outcome->terminalMessage());
    }

    /** Prune History and Logs deletes the kept timing comparisons of the New Subtitles page older than 30 days, and says so. */
    /** Stored counts nothing counted again for 30 days are deleted, which the closing sentence names. */
    public function testOldStoredCountsReachTheClosingSentence(): void
    {
        $captured = [];
        $result = $this->task(
            Result::successWithInt(0, 'ok.'),
            Result::successWithInt(0, 'ok.'),
            Result::successWithInt(0, 'ok.'),
            sharedCounts: Result::successWithInt(60, 'Deleted 60 stored counts not counted for 30 days.'),
        )->execute($this->context(), $this->reporterCapturing($captured));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        self::assertSame(NameMark::fromStars('*Prune History and Logs* cleaned up old stored counts.'), $outcome->terminalMessage());
    }

    /** @param Result<int>|null $pruned */
    private function sharedCounts(?Result $pruned): \App\Core\Database\Changes\SharedCounts
    {
        $counts = self::createStub(\App\Core\Database\Changes\SharedCounts::class);
        $counts->method('prune')->willReturn($pruned ?? Result::successWithInt(0, 'ok.'));

        return $counts;
    }

    /** Speech profiles that Audio Reading Retention no longer keeps are dropped, which the closing sentence names. */
    public function testOldSpeechProfilesReachTheClosingSentence(): void
    {
        $captured = [];
        $result = $this->task(
            Result::successWithInt(0, 'ok.'),
            Result::successWithInt(0, 'ok.'),
            Result::successWithInt(0, 'ok.'),
            speechProfiles: Result::successWithInt(2, 'Dropped 2 old speech profiles and asks.'),
        )->execute($this->context(), $this->reporterCapturing($captured));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        self::assertSame(NameMark::fromStars('*Prune History and Logs* cleaned up old speech profiles and waveforms.'), $outcome->terminalMessage());
    }

    public function testOldChecksAgainstTheSpeechReachTheClosingSentence(): void
    {
        $captured = [];
        $result = $this->task(
            Result::successWithInt(0, 'ok.'),
            Result::successWithInt(0, 'ok.'),
            Result::successWithInt(0, 'ok.'),
            speechChecks: Result::successWithInt(3, 'ok.'),
        )->execute($this->context(), $this->reporterCapturing($captured));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        self::assertSame(NameMark::fromStars('*Prune History and Logs* cleaned up old checks against the audio.'), $outcome->terminalMessage());
    }

    /** @param Result<int>|null $pruned */
    private function speechChecks(?Result $pruned): \App\MediaProcessing\Subtitles\Speech\SpeechChecks
    {
        $checks = self::createStub(\App\MediaProcessing\Subtitles\Speech\SpeechChecks::class);
        $checks->method('prune')->willReturn($pruned ?? Result::successWithInt(0, 'ok.'));

        return $checks;
    }

    /** @param Result<int>|null $pruned */
    private function speechProfiles(?Result $pruned): \App\MediaProcessing\Subtitles\Speech\SpeechProfiles
    {
        $profiles = self::createStub(\App\MediaProcessing\Subtitles\Speech\SpeechProfiles::class);
        $profiles->method('prune')->willReturn($pruned ?? Result::successWithInt(0, 'ok.'));

        return $profiles;
    }

    public function testOldSubtitleTimingComparisonsReachTheClosingSentence(): void
    {
        $captured = [];
        $result = $this->task(
            Result::successWithInt(0, 'ok.'),
            Result::successWithInt(0, 'ok.'),
            Result::successWithInt(0, 'ok.'),
            comparisons: Result::successWithInt(4, 'Deleted 4 subtitle timing comparisons older than 30 days.'),
        )->execute($this->context(), $this->reporterCapturing($captured));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        self::assertSame(NameMark::fromStars('*Prune History and Logs* cleaned up old subtitle timing comparisons.'), $outcome->terminalMessage());
    }

    /** @param Result<int>|null $pruned */
    private function comparisons(?Result $pruned): SubtitleComparisonRepository
    {
        $repository = self::createStub(SubtitleComparisonRepository::class);
        $repository->method('prune')->willReturn($pruned ?? Result::successWithInt(0, 'ok.'));

        return $repository;
    }

    public function testValidateAlwaysSucceeds(): void
    {
        $task = $this->task(Result::successWithInt(0), Result::successWithInt(0), Result::successWithInt(0));

        self::assertTrue($task->validate($this->context())->isSuccess());
    }

    /**
 * @param Result<int> $history
 * @param Result<int> $jobs
 * @param Result<int> $logs
 * @param Result<int>|null $logins Defaults to a successful no-op prune.
 * @param Result<int>|null $expired The metadata provider sweep, a no-op by default.
 * @param Result<int>|null $comparisons The prune of the kept subtitle timing comparisons, a no-op by default.
 * @param Result<int>|null $sharedCounts The prune of the stored counts, a no-op by default.
 * @param Result<int>|null $speechProfiles The prune of the kept speech profiles, a no-op by default.
 * @param Result<int>|null $speechChecks The prune of the kept checks against the speech, a no-op by default.
 */
    private function task(Result $history, Result $jobs, Result $logs, ?Result $logins = null, ?FilenameLayoutPuller $puller = null, ?Result $expired = null, ?Result $comparisons = null, ?Result $sharedCounts = null, ?Result $speechProfiles = null, ?ConnectionReach $reach = null, ?Result $speechChecks = null): PruneHistoryAndLogsSystemTask
    {
        $historyPruner = self::createStub(TaskHistoryPruner::class);
        $historyPruner->method('run')->willReturn($history);
        $jobsPruner = self::createStub(JobsPruner::class);
        $jobsPruner->method('run')->willReturn($jobs);
        $logPruner = self::createStub(LogFilePruner::class);
        $logPruner->method('run')->willReturn($logs);
        $loginAttemptPruner = self::createStub(LoginAttemptPruner::class);
        $loginAttemptPruner->method('prune')->willReturn($logins ?? Result::successWithInt(0, 'Pruned 0 login attempts.'));

        $eventsPruner = self::createStub(\App\Tasks\Housekeeping\EventsPruner::class);
        $eventsPruner->method('run')->willReturn(Result::successWithInt(0, 'ok.')->withCategory('EventsPruner'));

        return new PruneHistoryAndLogsSystemTask(
            $historyPruner,
            $eventsPruner,
            $jobsPruner,
            $logPruner,
            $loginAttemptPruner,
            $this->pruner(\App\Tasks\Housekeeping\MediaInfoHistoryPruner::class, 'run'),
            $this->expiry($expired),
            $this->pruner(\App\MetadataProvider\MetadataProviderImageExpiry::class, 'run'),
            $this->pruner(\App\Tasks\Housekeeping\UnlinkedPeopleSweeper::class, 'run'),
            $this->pruner(\App\Tasks\Housekeeping\NfoRowSweeper::class, 'run'),
            $this->pruner(\App\Tasks\Housekeeping\SharedStringSweeper::class, 'run'),
            new MediaManagerFilenameLayoutSources(MediaManagerPorts::keyedLike(FilenameLayoutPuller::class, $puller ?? $this->idleLayoutPuller())),
            $this->seriesTypes(),
            $this->plannerStatistics(),
            $this->pruner(\App\MediaServer\ProviderSetup\ProviderRequestLog::class, 'prune'),
            $this->comparisons($comparisons),
            $this->sharedCounts($sharedCounts),
            $this->speechProfiles($speechProfiles),
            $this->speechChecks($speechChecks),
            $this->pruner(\App\MediaProcessing\Subtitles\Waveform\WaveformStore::class, 'prune'),
            $this->pruner(\App\MediaProcessing\Subtitles\Speech\AudioReadingSpace::class, 'prune'),
            $this->pruner(\App\MediaProcessing\Subtitles\Ocr\OcrReadingStore::class, 'prune'),
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            deadline: new \App\Tasks\Execution\TaskDeadline(new \Tests\Support\Clock\SettableMonotonicClock()),
            reach: $reach ?? ConnectionReaches::with(self::createStub(ConnectionHealthLedger::class), self::createStub(Config::class)),
        );
    }

    /**
     * Two media managers that do not answer leave the run Completed with errors, because its own
     * work was done, and its message leads with which connections did not answer and why, then
     * says what the run did. A step's label alone is never the message.
     */
    public function testMediaManagersThatDoNotAnswerLeaveTheRunCompletedWithErrors(): void
    {
        $puller = self::createStub(FilenameLayoutPuller::class);
        $puller->method('automaticConnection')->willReturnCallback(self::managerOf(...));
        $puller->method('pullIfAutomatic')->willReturnCallback(static fn(string $type): Result => Result::commandFailure(
            'Could not read naming config from ' . $type . ' (http://127.0.0.1/api/v3/config/naming).',
        )->withFailureReason(ConnectionFailure::Refused));

        $captured = [];
        $result = $this->task(Result::successWithInt(3, 'history done'), Result::successWithInt(2, 'jobs done'), Result::successWithInt(0), puller: $puller)
            ->execute($this->context(), $this->reporterCapturing($captured));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        self::assertSame(
            [
                'completed_with_errors',
                'Sonarr and Radarr did not answer, so their filename layouts were not refreshed. '
                . 'Nothing is accepting connections at 127.0.0.1:8989 or 127.0.0.1:7878. '
                . NameMark::fromStars('*Prune History and Logs* cleaned up old task history and old task records.'),
            ],
            [$outcome->terminalStatus(), $outcome->terminalMessage()],
        );
        self::assertTrue($outcome->notable());
    }

    /** A media manager the connection monitor holds unavailable is not asked, and the message says since when and why. */
    public function testAMediaManagerTheMonitorHoldsUnavailableIsLeftOut(): void
    {
        $asked = [];
        $puller = self::createStub(FilenameLayoutPuller::class);
        $puller->method('automaticConnection')->willReturnCallback(self::managerOf(...));
        $puller->method('pullIfAutomatic')->willReturnCallback(static function (string $type) use (&$asked): Result {
            $asked[] = $type;

            return Result::successWithArray(['layout' => '{Movie Title}', 'connectionName' => 'Radarr']);
        });
        $reach = ConnectionReaches::with(self::createStub(ConnectionHealthLedger::class), self::createStub(Config::class), [
            'sonarr' => new ConnectionOutage('2026-12-09 15:14:00', 'Sonarr did not answer at 127.0.0.1:8989; nothing is accepting connections there.'),
        ]);

        $captured = [];
        $result = $this->task(Result::successWithInt(0), Result::successWithInt(0), Result::successWithInt(0), puller: $puller, reach: $reach)
            ->execute($this->context(), $this->reporterCapturing($captured));

        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        self::assertSame(['radarr'], $asked);
        self::assertSame(
            [
                'completed_with_errors',
                UnbrokenTimes::in('Sonarr was left out, so its filename layout was not refreshed, because it has been unavailable since 2026-12-09 15:14:00. ')
                . 'Sonarr did not answer at 127.0.0.1:8989; nothing is accepting connections there. '
                . NameMark::fromStars('*Prune History and Logs* found nothing to clean up.'),
            ],
            [$outcome->terminalStatus(), $outcome->terminalMessage()],
        );
    }

    /** The first usable connection of a media manager type, as the layout source names it. */
    private static function managerOf(string $type): Connection
    {
        return $type === 'radarr'
            ? new Connection('radarr', 'Radarr', 'radarr', true, '127.0.0.1', 7878, false, '', 'key', '')
            : new Connection('sonarr', 'Sonarr', 'sonarr', true, '127.0.0.1', 8989, false, '', 'key', '');
    }

    private function idleLayoutPuller(): FilenameLayoutPuller
    {
        $puller = self::createStub(FilenameLayoutPuller::class);
        $puller->method('pullIfAutomatic')->willReturn(Result::noOp('skipped.')->withCategory('FilenameLayoutPuller'));

        return $puller;
    }

    /**
 * Carries a non-zero count on purpose. The statistics step reports index rows
 * recorded, not rows removed, so. Having no `did` phrase. It must never be what
 * turns an otherwise idle tick into a notable one.
 */
    private function plannerStatistics(): PlannerStatisticsRefresher
    {
        $refresher = self::createStub(PlannerStatisticsRefresher::class);
        $refresher->method('run')->willReturn(
            Result::successWithInt(171, 'Refreshed query-planner statistics: 171 index rows in 12 ms.')
                ->withCategory('PlannerStatisticsRefresher'),
        );

        return $refresher;
    }

    private function context(): TaskExecutionContext
    {
        return new TaskExecutionContext(42, TaskKeys::of(PruneHistoryAndLogsSystemTask::class), [], [], null);
    }

    /**
 * A reporter mock recording (status, message) per emit, so the test can assert the
 * terminal milestone rather than just "emit was called".
 *
 * @param list<array{string, string}> $captured
 */
    private function reporterCapturing(array &$captured): TaskProgressReporter&Stub
    {
        $reporter = self::createStub(TaskProgressReporter::class);
        $reporter->method('emit')->willReturnCallback(
            static function (string $status, int $percent, string $message) use (&$captured): void {
                $captured[] = [$status, $message];
            },
        );

        return $reporter;
    }

    /** @param list<array{string, string}> $captured */
    private function terminalStatus(array $captured): string
    {
        self::assertNotEmpty($captured);

        return $captured[count($captured) - 1][0];
    }

    /**
     * What the fill of the series types does, which finds nothing to fill unless a test says otherwise.
     *
     * @var (\Closure(ConnectionsNotRead): Result<int>)|null
     */
    private ?\Closure $typesFill = null;

    private function seriesTypes(): SeriesTypes
    {
        $types = self::createStub(SeriesTypes::class);
        $types->method('fillOwed')->willReturnCallback(fn(ConnectionReach $reach, ConnectionsNotRead $notRead): Result => $this->typesFill === null
            ? Result::successWithInt(0, 'Read the type of 0 series.')
            : ($this->typesFill)($notRead));

        return $types;
    }

    /** A Sonarr whose series types could not be read is named in the message, and the run's own work stands. */
    public function testASonarrWhoseSeriesTypesCouldNotBeReadIsNamed(): void
    {
        $this->typesFill = static function (ConnectionsNotRead $notRead): Result {
            $notRead->failed(new Connection('sonarr', 'Sonarr', 'sonarr', true, '127.0.0.1', 8989, false, '', 'key', ''), ConnectionFailure::Refused);

            return Result::successWithInt(0);
        };

        $captured = [];
        $result = $this->task(Result::successWithInt(3, 'history done'), Result::successWithInt(0), Result::successWithInt(0))
            ->execute($this->context(), $this->reporterCapturing($captured));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(SystemTaskOutcome::class, $outcome);
        self::assertSame('completed_with_errors', $outcome->terminalStatus());
        self::assertStringStartsWith('Sonarr did not answer, so the types of its series were not read. ', $outcome->terminalMessage());
        self::assertStringEndsWith(NameMark::fromStars('*Prune History and Logs* cleaned up old task history.'), $outcome->terminalMessage());
    }
}
