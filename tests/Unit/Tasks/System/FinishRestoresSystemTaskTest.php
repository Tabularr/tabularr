<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Config\Model\LibraryPath;
use App\Config\Registry\LibraryRegistry;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ScanRequests;
use App\Connections\Servarr\Clients\ServarrFilesClient;
use App\Connections\Servarr\Clients\ServarrLanguageClient;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Connections\Servarr\Resolution\ServarrTitleHolder;
use App\Connections\Servarr\Resolution\ServarrTitleResolver;
use App\Connections\Servarr\Services\ServarrContextProcessor;
use App\Connections\Servarr\Services\ServarrCustomFormatProcessor;
use App\Connections\Servarr\Updates\LidarrUpdateProcessor;
use App\Connections\Servarr\Updates\ServarrCommandProcessor;
use App\Connections\Servarr\Updates\ServarrFileEditorProcessor;
use App\Connections\Servarr\Updates\ServarrFolderRenameProcessor;
use App\Connections\Servarr\Updates\ServarrProcessor;
use App\Connections\Servarr\Updates\ServarrSyncCoordinator;
use App\Connections\Servarr\Updates\ServarrTagProcessor;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;
use App\Library\Models\MediaFile;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use App\MediaManager\TrashUnmonitorCoordinator;
use App\MediaServer\Notify\LibraryChangeBroadcaster;
use App\MediaServer\Notify\MediaServerNotifier;
use App\MediaServer\Notify\MediaServerNotifyClient;
use App\MediaServer\Notify\MediaServerNotifyClients;
use App\MediaServer\Notify\MediaServerRequests;
use App\MediaServer\Notify\MediaServerUpdateType;
use App\MediaServer\Notify\RequestPacer;
use App\MediaServer\Repositories\MediaServerItemCopyRepository;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\System\FinishRestoresSystemTask;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Connections\Servarr\NoOwedPathSender;
use Tests\Support\Files\FileLookup;
use Tests\Support\Files\UnreadableMediaFiles;
use Tests\Support\MediaManager\RecordingFileRecords;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Finish Restores uses the app change gates for rescans, notifications and monitoring. */
final class FinishRestoresSystemTaskTest extends TestCase
{
    use UnreadableMediaFiles;
    use CreatesTemporaryDirectories;
    private const string PATH = '/tv/Show {tvdb-123}/S01E01.mkv';

    /** @return iterable<string, array{string, ScanRequests}> */
    public static function managerChoices(): iterable
    {
        foreach (['sonarr', 'radarr', 'lidarr'] as $type) {
            foreach (ScanRequests::cases() as $choice) {
                yield $type . '/' . $choice->value => [$type, $choice];
            }
        }
    }

    #[DataProvider('managerChoices')]
    public function testRestoreRescansTheTitleAndSendsCreatedThroughConnectionChoices(string $type, ScanRequests $choice): void
    {
        $logger = self::createStub(LoggerInterface::class);
        $options = self::createStub(RunOptions::class);
        $meta = ServarrTypeMeta::forType($type);
        self::assertNotNull($meta);
        $context = new ServarrContext($meta, dirname(self::PATH), 'http://manager', 'key', 7, scanRequests: $choice);
        $contexts = self::createStub(ServarrContextProcessor::class);
        $contexts->method('create')->willReturn($context);
        $contexts->method('extractExternalId')->willReturn('123');
        $lookup = self::createStub(ServarrTitleResolver::class);
        $lookup->method('resolve')->willReturn(Result::successWithArray(['id' => 12]));
        $commands = $this->createMock(ServarrCommandProcessor::class);
        $commands->expects($choice->includesAppChanges() && $type !== 'lidarr' ? self::once() : self::never())
            ->method('sendRescanCommand')->with($context, 12, $meta->rescanCommand)->willReturn(true);
        $lidarr = $this->createMock(LidarrUpdateProcessor::class);
        $lidarr->expects($choice->includesAppChanges() && $type === 'lidarr' ? self::once() : self::never())
            ->method('rescanPath')->with($context, self::PATH)->willReturn(true);
        // No title the media manager holds is known at the path, so the path itself is rescanned.
        $satellites = self::createStub(MediaManagerSatelliteRepository::class);
        $satellites->method('findTitlePathOf')->willReturn(Result::success());
        $processor = new ServarrProcessor(
            $logger,
            $contexts,
            $lookup,
            $commands,
            self::createStub(ServarrTagProcessor::class),
            self::createStub(ServarrFolderRenameProcessor::class),
            self::createStub(ServarrCustomFormatProcessor::class),
            self::createStub(ServarrFilesClient::class),
            self::createStub(ServarrFileEditorProcessor::class),
            $satellites,
            $lidarr,
            new ResultHandler($logger),
            self::createStub(ServarrTitleHolder::class),
            new NoOwedPathSender(),
            self::createStub(ServarrLanguageClient::class),
        );

        $connections = [];
        foreach (['plex', 'jellyfin', 'emby'] as $server) {
            foreach (ScanRequests::cases() as $serverChoice) {
                $connections[] = new Connection(
                    $server . '-' . $serverChoice->value,
                    $server,
                    $server,
                    true,
                    'host',
                    80,
                    false,
                    '',
                    'key',
                    '',
                    [['remote' => '/srv', 'local' => '/tv']],
                    $serverChoice,
                );
            }
        }
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getConnections')->willReturn($connections);
        $registry->method('buildConnectionBaseUrl')->willReturn('http://server');
        $libraries = self::createStub(LibraryRegistry::class);
        $libraries->method('findLibraryPathForPath')->willReturn(new LibraryPath('/tv', 'series', 1, null, false, array_column($connections, 'id')));
        $config = self::createStub(Config::class);
        $config->method('settingInt')->willReturn(0);
        $sent = [];
        $client = $this->createMock(MediaServerNotifyClient::class);
        $client->expects(self::exactly(6))->method('requests')->willReturnCallback(
            static function (Connection $connection, string $url, array $updates) use (&$sent): MediaServerRequests {
                self::assertSame([['path' => '/srv/Show {tvdb-123}', 'type' => MediaServerUpdateType::Created, 'title' => '/srv/Show {tvdb-123}']], $updates);
                return new MediaServerRequests([static function () use ($connection, &$sent): null {
                    $sent[] = $connection->id;

                    return null;
                }]);
            },
        );
        $notifier = new MediaServerNotifier(
            $config,
            $options,
            $libraries,
            $registry,
            new MediaServerNotifyClients(['plex' => $client, 'jellyfin' => $client, 'emby' => $client]),
            new RequestPacer(sys_get_temp_dir(), $logger),
            self::createStub(MediaServerItemCopyRepository::class),
            self::createStub(\App\MediaServer\Notify\RemovalLedgers::class),
            $logger,
            new ResultHandler($logger),
            self::createConfiguredStub(\App\MediaServer\Notify\ServerKeyReader::class, ['current' => \App\MediaServer\Notify\ServerKeys::byAddress()]),
        );
        $broadcaster = new LibraryChangeBroadcaster(new ServarrSyncCoordinator($processor, $logger, self::createStub(\App\Connections\Servarr\Updates\ServarrRefreshPassGuard::class), self::createStub(\App\Connections\Servarr\Services\ServarrSyncService::class), new RecordingFileRecords()), $notifier, self::createStub(\App\MediaServer\Sync\MediaServerAppChangeReads::class));
        $unmonitor = $this->createMock(TrashUnmonitorCoordinator::class);
        $unmonitor->expects(self::once())->method('afterRestore')->with(5)->willReturnCallback(
            static function () use (&$sent): Result {
                self::assertCount(6, $sent, 'The restored path is broadcast before monitoring resumes.');
                return Result::successWithString('Recorded items monitored again.');
            },
        );

        $task = $this->task($this->files(), $broadcaster, $unmonitor, $options, new ResultHandler($logger));
        self::assertTrue($task->validate($this->context())->isSuccess());
        self::assertTrue($task->execute($this->context(), self::createStub(TaskProgressReporter::class))->isSuccess());
        self::assertSame(['plex-app', 'plex-all', 'jellyfin-app', 'jellyfin-all', 'emby-app', 'emby-all'], $sent);
    }

    /** A media manager the restore could not tell is named first, with why, and the run has errors. */
    public function testAMediaManagerTheRestoreCouldNotTellLeadsTheMessage(): void
    {
        $broadcaster = self::createStub(LibraryChangeBroadcaster::class);
        $broadcaster->method('connectionsNotTold')->willReturn('Lab Sonarr did not answer, so it was not told about the changes. Nothing is accepting connections at 192.168.1.201:8989.');
        $unmonitor = self::createStub(TrashUnmonitorCoordinator::class);
        $unmonitor->method('afterRestore')->willReturn(Result::successWithString('Recorded items monitored again.'));
        $options = self::createStub(RunOptions::class);

        $done = $this->task($this->files(), $broadcaster, $unmonitor, $options, new ResultHandler(self::createStub(LoggerInterface::class)))
            ->execute($this->context(), self::createStub(TaskProgressReporter::class));

        self::assertTrue($done->isSuccess());
        $outcome = $done->getValue();
        self::assertInstanceOf(\App\Tasks\Execution\Models\SystemTaskOutcome::class, $outcome);
        self::assertSame('Lab Sonarr did not answer, so it was not told about the changes. Nothing is accepting connections at 192.168.1.201:8989. Restore updates finished.', $outcome->message);
        self::assertTrue($outcome->withErrors);
    }

    public function testDryRunSendsNothingAndKeepsTheUnmonitorRecord(): void
    {
        $broadcaster = $this->createMock(LibraryChangeBroadcaster::class);
        $broadcaster->expects(self::never())->method('afterCopy');
        $unmonitor = $this->createMock(TrashUnmonitorCoordinator::class);
        $unmonitor->expects(self::never())->method('afterRestore');
        $options = self::createStub(RunOptions::class);
        $options->method('isDryRun')->willReturn(true);
        $task = $this->task($this->files(), $broadcaster, $unmonitor, $options, self::createStub(ResultHandler::class));

        self::assertTrue($task->execute($this->context(), self::createStub(TaskProgressReporter::class))->isDryRunNoOp());
    }

    public function testQueuedDryRunOptionsReachTheNotificationGuard(): void
    {
        $broadcaster = $this->createMock(LibraryChangeBroadcaster::class);
        $broadcaster->expects(self::never())->method('afterCopy');
        $unmonitor = $this->createMock(TrashUnmonitorCoordinator::class);
        $unmonitor->expects(self::never())->method('afterRestore');
        $options = new RunOptions([]);
        $task = $this->task($this->files(), $broadcaster, $unmonitor, $options, self::createStub(ResultHandler::class));
        $context = new TaskExecutionContext(1, TaskKeys::of(FinishRestoresSystemTask::class), ['restored_media_file_id' => 5, 'dry_run' => true], [self::PATH], null);

        self::assertTrue($task->validate($context)->isSuccess());
        self::assertTrue($task->execute($context, self::createStub(TaskProgressReporter::class))->isDryRunNoOp());
        self::assertTrue($options->isDryRun());
    }

    public function testARecordReleaseFailureFailsCompletionAfterTheScanRequest(): void
    {
        $broadcaster = $this->createMock(LibraryChangeBroadcaster::class);
        $sent = false;
        $broadcaster->expects(self::once())->method('afterCopy')->with([self::PATH], true)
            ->willReturnCallback(static function () use (&$sent): void {
                $sent = true;
            });
        $failure = Result::databaseFailure('Unmonitor records unavailable.');
        $unmonitor = $this->createMock(TrashUnmonitorCoordinator::class);
        $unmonitor->expects(self::once())->method('afterRestore')->with(5)->willReturnCallback(
            static function () use (&$sent, $failure): Result {
                self::assertTrue($sent);
                return $failure;
            },
        );
        $task = $this->task($this->files(), $broadcaster, $unmonitor, self::createStub(RunOptions::class), self::createStub(ResultHandler::class));

        self::assertSame($failure, $task->execute($this->context(), self::createStub(TaskProgressReporter::class)));
    }

    /** @return iterable<string, array{MediaFile|null}> */
    public static function staleFiles(): iterable
    {
        yield 'gone' => [null];
        yield 'trashed again' => [MediaFile::fromRow(['id' => 5, 'file_path' => self::PATH, 'deleted_at' => '2026-10-17 00:00:00'])];
        yield 'moved again' => [MediaFile::fromRow(['id' => 5, 'file_path' => '/tv/Other/episode.mkv'])];
    }

    #[DataProvider('staleFiles')]
    public function testAFileChangedBeforeTheWorkerRunsSendsNothing(?MediaFile $file): void
    {
        $files = self::createStub(MediaFileRepository::class);
        $files->method('findFileById')->willReturn(FileLookup::found($file));
        $broadcaster = $this->createMock(LibraryChangeBroadcaster::class);
        $broadcaster->expects(self::never())->method('afterCopy');
        $unmonitor = $this->createMock(TrashUnmonitorCoordinator::class);
        $unmonitor->expects(self::never())->method('afterRestore');
        $task = $this->task($files, $broadcaster, $unmonitor, self::createStub(RunOptions::class), self::createStub(ResultHandler::class));

        self::assertTrue($task->execute($this->context(), self::createStub(TaskProgressReporter::class))->isSuccess());
    }

    /** A file the database did not answer about fails the task rather than reading as moved away. */
    public function testAFileReadThatFailsFailsTheTask(): void
    {
        $broadcaster = $this->createMock(LibraryChangeBroadcaster::class);
        $broadcaster->expects(self::never())->method('afterCopy');
        $unmonitor = $this->createMock(TrashUnmonitorCoordinator::class);
        $unmonitor->expects(self::never())->method('afterRestore');
        $task = $this->task($this->unreadableMediaFiles($this->createTemporaryDirectory('unreadable')), $broadcaster, $unmonitor, self::createStub(RunOptions::class), self::createStub(ResultHandler::class));

        self::assertTrue($task->execute($this->context(), self::createStub(TaskProgressReporter::class))->isDatabaseFailure());
    }

    public function testValidationRequiresTheRestoredFileAndPath(): void
    {
        $task = $this->task($this->files(), self::createStub(LibraryChangeBroadcaster::class), self::createStub(TrashUnmonitorCoordinator::class), new RunOptions([]), self::createStub(ResultHandler::class));
        foreach ([[null, []], [0, [self::PATH]], [5, []]] as [$id, $paths]) {
            self::assertTrue($task->validate(new TaskExecutionContext(1, TaskKeys::of(FinishRestoresSystemTask::class), ['restored_media_file_id' => $id], $paths, null))->isFailure());
        }
        self::assertTrue($task->validate($this->context())->isSuccess());
    }

    private function task(
        MediaFileRepository $files,
        LibraryChangeBroadcaster $broadcaster,
        TrashUnmonitorCoordinator $unmonitor,
        RunOptions $options,
        ResultHandler $handler,
    ): FinishRestoresSystemTask {
        $taskOptions = new \App\Tasks\Execution\TaskRunOptions();
        return new FinishRestoresSystemTask(
            $files,
            $broadcaster,
            $unmonitor,
            $options,
            $handler,
            $taskOptions,
            new \App\Tasks\Execution\Support\TaskOptionApplier($options, $taskOptions, self::createStub(\App\Library\Extensions\ExtensionGroupService::class)),
        );
    }

    private function files(): MediaFileRepository
    {
        $files = self::createStub(MediaFileRepository::class);
        $files->method('findFileById')->willReturnCallback(FileLookup::answering(static fn(int $id): ?MediaFile => $id === 5
            ? MediaFile::fromRow(['id' => 5, 'file_path' => self::PATH]) : null));
        return $files;
    }

    private function context(): TaskExecutionContext
    {
        return new TaskExecutionContext(1, TaskKeys::of(FinishRestoresSystemTask::class), ['restored_media_file_id' => 5], [self::PATH], null);
    }
}
