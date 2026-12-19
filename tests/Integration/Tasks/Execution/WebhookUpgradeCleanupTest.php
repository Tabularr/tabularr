<?php

declare(strict_types=1);

namespace Tests\Integration\Tasks\Execution;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Files\FileTransfer;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Json;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\TrashFolder;
use App\Library\Files\DeleteReason;
use App\Library\Files\MediaFileEventRepository;
use App\Library\Files\MediaFileLifecycleRepository;
use App\Library\Files\MediaFileRepository;
use App\MediaInfo\History\MediaInfoHistory;
use App\MediaInfo\History\MediaInfoSnapshot;
use App\MediaInfo\History\MediaInfoSnapshotRepository;
use App\MediaManager\MediaManagerFileReader;
use App\MediaManager\MediaManagerFileReaders;
use App\MediaManager\Repositories\UpgradeReplacementRepository;
use App\Tasks\Execution\Support\WebhookUpgradeCleanup;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Jobs\TaskQueueRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FileTransferFactory;
use Tests\Support\FlatTrashPathProvider;
use Tests\Support\LibraryMutationDatabaseTest;
use Tests\Support\TitleTagPolicyFixture;

/** Exercises replacement lineage, real file moves and the durable restore ledger together. */
final class WebhookUpgradeCleanupTest extends LibraryMutationDatabaseTest
{
    use \Tests\Support\Temp\CreatesTemporaryDirectories;

    /** The safety policies of a test that has one, set before the subject is built. */
    private ?\App\Library\TitleTags\TitleTagPolicyService $titleTagPolicies = null;

    private string $root;
    private string $title;
    private string $old;
    private string $installed;
    private string $upgrade;
    private MediaFileEventRepository $events;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = $this->createTemporaryDirectory('upgrade-cleanup');
        $this->title = $this->root . '/Show';
        mkdir($this->title, 0777, true);
        mkdir($this->root . '/trash');
        mkdir($this->root . '/Other');
        $this->old = $this->title . '/Episode [CR].mkv';
        $this->installed = $this->title . '/Episode [CMv1 CR].mkv';
        $this->upgrade = $this->title . '/Episode [UPGRADE].mkv';
        file_put_contents($this->installed, 'installed bytes');
        file_put_contents($this->upgrade, 'upgrade bytes');
        $stmt = $this->db->prepare("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES (1, :path, 'series', '2026-01-01', '2026-01-01')");
        self::assertNotFalse($stmt);
        $stmt->bindValue(':path', $this->title, SQLITE3_TEXT);
        $executed = $stmt->execute();
        self::assertNotFalse($executed);
        $executed->finalize();
        $stmt->close();
        $this->exec("INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at) VALUES (1, 1, 'media', '2026-01-01', '2026-01-01')");
        $this->seedFile(1, $this->old, DeleteReason::PROCESSED);
        $this->seedFile(2, $this->installed);
        // The installed version's MediaInfo, probed from its own bytes.
        $this->exec("INSERT INTO mediainfo_general_tracks (media_file_id, source_mtime, source_size, format) SELECT id, file_mtime, file_size, 'Matroska' FROM media_files WHERE id = 2");
        $this->events = new MediaFileEventRepository($this->main, $this->factory, $this->logger);
        $this->assertSucceeded($this->events->record(1, 2, null, null, 'changed'));
    }

    /** @return iterable<string, array{string}> */
    public static function apps(): iterable
    {
        yield 'Sonarr' => ['sonarr'];
        yield 'Radarr' => ['radarr'];
    }

    #[DataProvider('apps')]
    public function testAnUpgradeTrashesItsRecordedSuccessorWithARestoreRecord(string $type): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')->willReturnCallback(function (string $message) use ($type): void {
            self::assertStringContainsString($type === 'sonarr' ? 'Sonarr' : 'Radarr', $message);
            self::assertStringContainsString($this->installed, $message);
            self::assertStringContainsString($this->upgrade, $message);
        });
        $this->assertSucceeded($this->cleaner(logger: $logger)->clean($this->facts($type), 42, 'test-task', TrashFolder::of('CleanUpAfterUpgradesSystemTask')));

        self::assertFileDoesNotExist($this->installed);
        self::assertFileExists($this->upgrade);
        $ledger = $this->rows('SELECT * FROM media_file_trash_entries');
        self::assertCount(1, $ledger);
        self::assertSame(2, $ledger[0]['media_file_id']);
        self::assertNull($ledger[0]['deleted_at']);
        self::assertIsString($ledger[0]['trashed_path']);
        self::assertSame('installed bytes', file_get_contents($ledger[0]['trashed_path']));
        $file = $this->rows('SELECT deleted_at, deleted_reason FROM media_files WHERE id = 2')[0];
        self::assertNotNull($file['deleted_at']);
        self::assertSame(DeleteReason::MEDIA_MANAGER_UPGRADED, $file['deleted_reason']);
        $record = $this->rows('SELECT * FROM media_file_events ORDER BY id DESC')[0];
        self::assertSame(2, $record['media_file_id']);
        self::assertNull($record['new_media_file_id']);
        self::assertSame(42, $record['job_id']);
        self::assertIsString($record['details_json']);
        $details = Json::decodeObjectOrEmpty($record['details_json']);
        self::assertIsString($details['reason']);
        self::assertStringContainsString(($type === 'sonarr' ? 'Sonarr' : 'Radarr') . ' upgrade', $details['reason']);
        self::assertSame($this->upgrade, $details['upgrade_path']);
        self::assertCount(1, $this->rows('SELECT * FROM media_titles'));
        self::assertCount(1, $this->rows('SELECT * FROM media_items'));
        // The next scan of the folder deletes the replaced version's MediaInfo, so the cleanup
        // keeps it for a compare first.
        $snapshot = (new MediaInfoSnapshotRepository($this->main, $this->factory, $this->logger))->find(2)->getValue();
        self::assertInstanceOf(MediaInfoSnapshot::class, $snapshot);
        self::assertSame('Matroska', $snapshot->record->general?->format);
    }

    /** @return iterable<string, array{string}> */
    public static function refusals(): iterable
    {
        foreach (['old exists', 'manager row', 'live manager tracks', 'outside title', 'no replacement',
            'no old row', 'successor missing', 'changed bytes', 'different title', 'dry run', 'manager unavailable',
            'unrelated same item', 'ordinary missing row', 'non-upgrade'] as $case) {
            yield $case => [$case];
        }
    }

    #[DataProvider('refusals')]
    public function testARefusedCleanupChangesNeitherTheDiskNorTheDatabase(string $case): void
    {
        $tracked = [];
        $unavailable = false;
        $facts = $this->facts('sonarr');
        if ($case === 'old exists') {
            file_put_contents($this->old, 'old bytes');
        } elseif ($case === 'manager row') {
            $this->exec("INSERT INTO connections (id, config_key, name, type, enabled, address, port, api_key, created_at, updated_at) VALUES (1, 'lab', 'Lab', 'sonarr', 1, 'localhost', 1, '', '2026-01-01', '2026-01-01')");
            $this->exec("INSERT INTO mediamanager_files (media_file_id, connection_id, service, remote_file_id, created_at, updated_at) VALUES (2, 1, 'sonarr', '10', '2026-01-01', '2026-01-01')");
        } elseif ($case === 'live manager tracks') {
            $tracked = [basename($this->installed)];
        } elseif ($case === 'outside title') {
            $outside = $this->root . '/Other/Episode.mkv';
            rename($this->installed, $outside);
            $this->setPath(2, $outside);
        } elseif ($case === 'no replacement' || $case === 'unrelated same item') {
            $this->exec('DELETE FROM media_file_events');
        } elseif ($case === 'no old row') {
            $facts[0]['file'] = $this->title . '/Unknown.mkv';
        } elseif ($case === 'successor missing') {
            unlink($this->installed);
        } elseif ($case === 'changed bytes') {
            file_put_contents($this->installed, 'a foreign file under the installed name');
        } elseif ($case === 'different title') {
            $this->exec("UPDATE media_titles SET title_path = '/another/title' WHERE id = 1");
        } elseif ($case === 'ordinary missing row') {
            $this->exec("UPDATE media_files SET deleted_reason = 'missing' WHERE id = 1");
        } elseif ($case === 'non-upgrade') {
            $facts = [];
        }
        $unavailable = $case === 'manager unavailable';
        $database = $this->snapshot();
        $disk = $this->disk();
        $this->assertSucceeded($this->cleaner($tracked, $case === 'dry run', $unavailable, false)->clean($facts, 42, 'test-task', TrashFolder::of('CleanUpAfterUpgradesSystemTask')));
        self::assertSame($database, $this->snapshot());
        self::assertSame($disk, $this->disk());
    }

    /** A policy keeps the file an upgrade would trash, and the run's row for it names the policy. */
    public function testAProtectedSuccessorStays(): void
    {
        $fixture = new TitleTagPolicyFixture();
        $fixture->protect($this->installed, 'protect_destructive');
        $this->titleTagPolicies = $fixture->service;

        self::assertSame(0, $this->assertSucceeded($this->cleaner()->clean($this->facts('sonarr'), 42, 'test-task', TrashFolder::of('CleanUpAfterUpgradesSystemTask'))));

        self::assertFileExists($this->installed);
        self::assertSame([], $this->rows('SELECT * FROM media_file_trash_entries'));
    }

    public function testChainedRenamesFollowOnlyTheirRecordedEvents(): void
    {
        $this->seedFile(3, $this->title . '/Intermediate.mkv', DeleteReason::RENAMED);
        $this->exec('DELETE FROM media_file_events');
        $this->assertSucceeded($this->events->record(1, 3, null, null, 'changed'));
        $this->assertSucceeded($this->events->record(3, 2, null, null, 'changed'));
        $this->assertSucceeded($this->cleaner()->clean($this->facts('sonarr'), 42, 'test-task', TrashFolder::of('CleanUpAfterUpgradesSystemTask')));
        self::assertFileDoesNotExist($this->installed);
        self::assertCount(1, $this->rows('SELECT * FROM media_file_trash_entries'));
    }

    public function testASecondWebhookDoesNotTrashAnythingAgain(): void
    {
        $cleaner = $this->cleaner();
        $this->assertSucceeded($cleaner->clean($this->facts('sonarr'), 42, 'test-task', TrashFolder::of('CleanUpAfterUpgradesSystemTask')));
        $snapshot = $this->snapshot();
        $disk = $this->disk();
        $this->assertSucceeded($cleaner->clean($this->facts('sonarr'), 42, 'test-task', TrashFolder::of('CleanUpAfterUpgradesSystemTask')));
        self::assertSame($snapshot, $this->snapshot());
        self::assertSame($disk, $this->disk());
    }

    public function testAnUpgradeTrashesItsSuccessorEvenWhenTheRecordedMtimeHasDrifted(): void
    {
        // A network-mounted library can still be settling the file's reported mtime seconds
        // after the write that installed it, which is exactly the window a season upgrade's
        // webhook tends to land in. The size is unchanged, so the cleanup must not refuse it.
        self::assertTrue(touch($this->installed, filemtime($this->installed) + 30));
        $this->assertSucceeded($this->cleaner()->clean($this->facts('sonarr'), 42, 'test-task', TrashFolder::of('CleanUpAfterUpgradesSystemTask')));
        self::assertFileDoesNotExist($this->installed);
        self::assertCount(1, $this->rows('SELECT * FROM media_file_trash_entries'));
    }

    public function testAnUpgradeTrashesItsSuccessorEvenWhenARenameCarriedOverTheDeletedFilesOwnManagerRow(): void
    {
        // A rename carries the old file's media-manager tracking row forward onto the
        // renamed file, so the row this webhook's own deletedFiles entry names sits on the
        // candidate too. It must not look like a different, still-live file is tracked there.
        $this->exec("INSERT INTO connections (id, config_key, name, type, enabled, address, port, api_key, created_at, updated_at) VALUES (1, 'lab', 'Lab', 'sonarr', 1, 'localhost', 1, '', '2026-01-01', '2026-01-01')");
        $this->exec("INSERT INTO mediamanager_files (media_file_id, connection_id, service, remote_file_id, created_at, updated_at) VALUES (2, 1, 'sonarr', '10', '2026-01-01', '2026-01-01')");
        $this->assertSucceeded($this->cleaner()->clean($this->facts('sonarr', '10'), 42, 'test-task', TrashFolder::of('CleanUpAfterUpgradesSystemTask')));
        self::assertFileDoesNotExist($this->installed);
        self::assertCount(1, $this->rows('SELECT * FROM media_file_trash_entries'));
    }

    public function testCleanupStillWorksAfterAnotherWebhookTaskRenamesTheUpgrade(): void
    {
        rename($this->upgrade, $this->title . '/Upgrade [CMv1].mkv');
        $this->assertSucceeded($this->cleaner()->clean($this->facts('sonarr'), 42, 'test-task', TrashFolder::of('CleanUpAfterUpgradesSystemTask')));
        self::assertFileDoesNotExist($this->installed);
        self::assertCount(1, $this->rows('SELECT * FROM media_file_trash_entries'));
    }

    public function testAFailedTrashMoveLeavesTheDatabaseAndSourceAlone(): void
    {
        $transfer = $this->createMock(FileTransfer::class);
        $transfer->expects(self::once())->method('move')->willReturn(Result::fileSystemFailure('Transfer refused'));
        $before = $this->snapshot();
        $disk = $this->disk();
        $result = $this->cleaner(transfer: $transfer)->clean($this->facts('sonarr'), 42, 'test-task', TrashFolder::of('CleanUpAfterUpgradesSystemTask'));
        self::assertTrue($result->isFileSystemFailure());
        $result->log(self::createStub(ResultHandler::class), __METHOD__);
        self::assertSame($before, $this->snapshot());
        self::assertSame($disk, $this->disk());
    }

    public function testAFailedLedgerWriteRollsTheFileBackThroughTheTransferEngine(): void
    {
        $this->exec("CREATE TRIGGER refuse_trash BEFORE INSERT ON media_file_trash_entries BEGIN SELECT RAISE(ABORT, 'Ledger write refused'); END");
        $before = $this->snapshot();
        $disk = $this->disk();
        $result = $this->cleaner()->clean($this->facts('radarr'), 42, 'test-task', TrashFolder::of('CleanUpAfterUpgradesSystemTask'));
        self::assertTrue($result->isDatabaseFailure());
        $result->log(self::createStub(ResultHandler::class), __METHOD__);
        self::assertSame($before, $this->snapshot());
        self::assertSame($disk, $this->disk());
    }

    public function testARecordedCycleResolvesToNothing(): void
    {
        $this->exec("UPDATE media_files SET deleted_at = '2026-01-01', deleted_reason = 'processed' WHERE id = 2");
        $this->assertSucceeded($this->events->record(2, 1, null, null, 'changed'));
        $before = $this->snapshot();
        $this->assertSucceeded($this->cleaner(claimExpected: false)->clean($this->facts('sonarr'), 42, 'test-task', TrashFolder::of('CleanUpAfterUpgradesSystemTask')));
        self::assertSame($before, $this->snapshot());
        self::assertFileExists($this->installed);
    }

    public function testAnActiveMutationClaimLeavesTheFileInPlace(): void
    {
        $queue = $this->createMock(TaskQueueRepository::class);
        $queue->expects(self::once())->method('tryClaimFileForProcessing')->willReturn(Result::successWithBool(false));
        $queue->expects(self::never())->method('releaseFileClaim');
        $before = $this->snapshot();
        $this->assertSucceeded($this->cleaner(queue: $queue)->clean($this->facts('sonarr'), 42, 'test-task', TrashFolder::of('CleanUpAfterUpgradesSystemTask')));
        self::assertSame($before, $this->snapshot());
        self::assertFileExists($this->installed);
    }

    public function testAQueryFailureRefusesTheCleanup(): void
    {
        $this->exec('DROP TABLE mediamanager_files');
        $before = $this->disk();
        $result = (new UpgradeReplacementRepository($this->main, $this->logger, $this->factory))->findCandidate($this->old, $this->title, 'sonarr', '');
        self::assertTrue($result->isFailure());
        $result->log(self::createStub(ResultHandler::class), __METHOD__);
        $cleaned = $this->cleaner(claimExpected: false)->clean($this->facts('sonarr'), 42, 'test-task', TrashFolder::of('CleanUpAfterUpgradesSystemTask'))
            ->log(self::createStub(ResultHandler::class), __METHOD__);
        self::assertTrue($cleaned->isFailure());
        self::assertSame($before, $this->disk());
        self::assertCount(0, $this->rows('SELECT * FROM media_file_trash_entries'));
    }

    /** @param list<string> $tracked */
    private function cleaner(
        array $tracked = [],
        bool $dryRun = false,
        bool $unavailable = false,
        bool $claimExpected = true,
        ?FileTransfer $transfer = null,
        ?LoggerInterface $logger = null,
        ?TaskQueueRepository $queue = null,
    ): WebhookUpgradeCleanup {
        $reader = self::createStub(MediaManagerFileReader::class);
        $reader->method('knownFilePaths')->willReturn($unavailable ? Result::dependencyFailure('Offline') : Result::successWithArray($tracked));
        $jobs = $this->createMock(TaskJobLifecycleRepository::class);
        $jobs->expects($claimExpected ? self::atLeastOnce() : self::never())->method('seedJobFiles')->willReturn(Result::successWithInt(1));
        $jobs->method('updateJobFileStatus')->willReturn(Result::successWithInt(1));
        if ($queue === null) {
            $queue = self::createStub(TaskQueueRepository::class);
            $queue->method('tryClaimFileForProcessing')->willReturn(Result::successWithBool(true));
            $queue->method('releaseFileClaim')->willReturn(Result::success());
        }
        $options = new RunOptions([]);
        $options->setScriptDefaults(['dry_run' => $dryRun]);
        $files = new MediaFileRepository($this->main, $this->logger, $this->factory);
        return new WebhookUpgradeCleanup(
            new UpgradeReplacementRepository($this->main, $this->logger, $this->factory),
            new MediaManagerFileReaders(['sonarr' => $reader, 'radarr' => $reader]),
            new FlatTrashPathProvider(fn(): string => $this->root . '/trash'),
            $transfer ?? FileTransferFactory::sameDevice(),
            new MediaFileLifecycleRepository($this->main, $this->logger, $this->factory, $this->transaction, $files),
            $this->events,
            $this->transaction,
            $jobs,
            $queue,
            $options,
            $logger ?? $this->logger,
            new ResultHandler($this->logger),
            new MediaInfoHistory(new MediaInfoSnapshotRepository($this->main, $this->factory, $this->logger), $this->historyConfig()),
            $this->titleTagPolicies ?? TitleTagPolicyFixture::unprotected(),
        );
    }

    private function historyConfig(): Config
    {
        $config = self::createStub(Config::class);
        $config->method('settingInt')->willReturnMap([['history.mediainfo_retention_days', 90]]);

        return $config;
    }

    /** @return list<array{type: string, file: string, title: string, upgrade: string, id: string}> */
    private function facts(string $type, string $deletedId = ''): array
    {
        return [['type' => $type, 'file' => $this->old, 'title' => $this->title, 'upgrade' => $this->upgrade, 'id' => $deletedId]];
    }

    private function seedFile(int $id, string $path, ?string $reason = null): void
    {
        $stmt = $this->db->prepare('INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, deleted_at, deleted_reason, created_at) VALUES (:id, 1, :path, :name, :ext, :size, :mtime, :deleted, :reason, :created)');
        self::assertNotFalse($stmt);
        foreach ([':id' => $id, ':size' => is_file($path) ? filesize($path) : 1, ':mtime' => is_file($path) ? filemtime($path) : 1] as $key => $value) {
            $stmt->bindValue($key, $value, SQLITE3_INTEGER);
        }
        foreach ([':path' => $path, ':name' => basename($path), ':ext' => 'mkv', ':created' => '2026-01-01', ':deleted' => $reason === null ? null : '2026-01-01', ':reason' => $reason] as $key => $value) {
            $stmt->bindValue($key, $value, $value === null ? SQLITE3_NULL : SQLITE3_TEXT);
        }
        $executed = $stmt->execute();
        self::assertNotFalse($executed);
        $executed->finalize();
        $stmt->close();
    }

    private function setPath(int $id, string $path): void
    {
        $stmt = $this->db->prepare('UPDATE media_files SET file_path = :path WHERE id = :id');
        self::assertNotFalse($stmt);
        $stmt->bindValue(':path', $path, SQLITE3_TEXT);
        $stmt->bindValue(':id', $id, SQLITE3_INTEGER);
        $executed = $stmt->execute();
        self::assertNotFalse($executed);
        $executed->finalize();
        $stmt->close();
    }

    /** @return array<string, list<array<string, mixed>>> */
    private function snapshot(): array
    {
        $snapshot = [];
        foreach (['media_files', 'media_file_events', 'media_file_trash_entries', 'media_titles', 'media_items', 'media_file_snapshots'] as $table) {
            $snapshot[$table] = $this->rows('SELECT * FROM ' . $table);
        }
        return $snapshot;
    }

    /** @return array<string, string> */
    private function disk(): array
    {
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            self::assertInstanceOf(\SplFileInfo::class, $file);
            if ($file->isFile()) {
                $hash = hash_file('sha256', $file->getPathname());
                self::assertIsString($hash);
                $files[$file->getPathname()] = $hash;
            }
        }
        ksort($files);
        return $files;
    }
}
