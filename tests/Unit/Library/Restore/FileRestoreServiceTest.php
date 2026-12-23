<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Restore;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Cache\VersionedCache;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Files\FileTransfer;
use App\Core\Files\FittedFileName;
use App\Core\Files\NetworkShareLookup;
use App\Core\Files\WritePolicy;
use App\Core\Files\WriteRefusal;
use App\Core\Files\WriteVerdict;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Models\ResultSubtype;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Library\Cleanup\RegenerableFileDataCleaner;
use App\Library\Cleanup\TrashFolder;
use App\Library\Cleanup\TrashPathProvider;
use App\Library\Files\DeleteReason;
use App\Library\Files\MediaFileEventRepository;
use App\Library\Files\MediaFileLifecycleRepository;
use App\Library\Files\MediaFileRepository;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Files\TrashRemovalReason;
use App\Library\Paths\TitlePathResolver;
use App\Library\Restore\FileRestoreService;
use App\Library\Restore\RestoreCompletionQueue;
use App\Library\Restore\RestoredSidecars;
use App\Library\Restore\TrashSourceResolver;
use App\Library\Restore\WaitingOutputs;
use App\Library\Scanner\EdgeHashReader;
use App\Library\Services\LiveFileRegistrar;
use App\Library\Services\ProcessedFileLineageService;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Metadata\VersionTagEditor;
use App\MediaProcessing\Metadata\VersionTagStyleFactory;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Services\FileInstaller;
use App\Tasks\User\Subtitles\FixSubtitleFiles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLongNameConfig;
use Tests\Support\Files\FileLookup;
use Tests\Support\Files\FileRowLookup;
use Tests\Support\Files\FixedWritePolicy;
use Tests\Support\FileTransferFactory;
use Tests\Support\Library\BuildsTitleMakingFileRules;
use Tests\Support\MediaInfo\RecordingMediaInfoHistory;
use Tests\Support\MigrationStates;
use Tests\Support\OutputTempPaths;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\Temp\ReachesLongSharePaths;
use Tests\Support\TitleTagPolicyFixture;

/**
 * End-to-end coverage for the restore path, against a real SQLite database built by the
 * production {@see SchemaMigrator} and real files on disk, because the whole point of
 * this class is that the filesystem and the database must end up agreeing, and a mocked
 * filesystem cannot show that.
 *
 * The headline case is {@see testRestoreSwapsTheFilesBackAndFlipsBothRows}: the old
 * "rollback" only ever touched the DB and guarded on the original still being at its
 * library path, which it never is, because installing a new version moves it to trash
 * first. That guard made the feature unreachable, and would have left the DB describing
 * a file that was not there if it had passed.
 */
final class FileRestoreServiceTest extends TestCase
{
    use BuildsTitleMakingFileRules;

    use CreatesTemporaryDirectories;
    use ReachesLongSharePaths;

    /** The safety policies of a test that has one, set before the subject is built. */
    private ?\App\Library\TitleTags\TitleTagPolicyService $titleTagPolicies = null;

    /** The NFO files a video's restore puts back, a stub that puts back none unless a test sets it. */
    private ?\App\Library\Restore\RestoredNfoFiles $nfoFiles = null;

    private ?WaitingOutputs $waitingOutputs = null;

    /** What lists the subtitle tracks inside a restored video, with the MediaInfo it reads them from, in a test that has them. */
    private ?\App\MediaProcessing\Subtitles\Checks\EmbeddedTrackChecks $trackChecks = null;

    private ?\App\MediaInfo\Database\MediaInfoRepository $mediaInfo = null;

    private string $tempDir;
    private string $libraryDir;
    private string $trashDir;
    private string $now = '2026-07-27 10:00:00';
    private RecordingMediaInfoHistory $history;

    protected function setUp(): void
    {
        $this->history = new RecordingMediaInfoHistory();
        $this->tempDir = $this->createTemporaryDirectory('restore') . '/restore';
        $this->libraryDir = $this->tempDir . '/Series/Show';
        $this->trashDir = $this->tempDir . '/Trash';
        mkdir($this->libraryDir, 0777, true);
        mkdir($this->trashDir, 0777, true);
    }

    /**
     * The full undo of a task replacement: the trashed original comes back to its own
     * path, the replacement it produced is moved to trash (not deleted), and the two
     * rows swap live/deleted state.
     */
    public function testRestoreSwapsTheFilesBackAndFlipsBothRows(): void
    {
        $db = $this->freshDb();
        $itemId = $this->seedChain($db, $this->tempDir . '/Series/Show');

        $originalPath = $this->libraryDir . '/a.mkv';
        $installedPath = $this->libraryDir . '/a [CMv1].mkv';
        $trashedPath = $this->trashDir . '/FixSubtitleFiles/a.mkv';
        mkdir(dirname($trashedPath), 0777, true);
        file_put_contents($trashedPath, 'ORIGINAL');
        file_put_contents($installedPath, 'REWRITTEN');

        $originalId = $this->insertFile($db, $itemId, $originalPath, deletedAt: $this->now, reason: DeleteReason::PROCESSED, trashedPath: $trashedPath);
        $newId = $this->insertFile($db, $itemId, $installedPath);
        $this->seedReplacementEvent($db, $originalId, $newId);

        $result = $this->service()->restore($originalId, TrashFolder::of('FileRestoreSystemTask'));

        self::assertTrue($result->isSuccess(), $result->getMessage());

        // Disk
        self::assertFileExists($originalPath);
        self::assertSame('ORIGINAL', file_get_contents($originalPath));
        self::assertFileDoesNotExist($trashedPath, 'The restored bytes must be MOVED back, not copied.');
        self::assertFileDoesNotExist($installedPath, 'The replacement must be moved out of the way.');

        // The replacement went to the trash tree rather than being deleted, so the
        // restore is itself undoable, and it went to the restoring task's folder rather than
        // to the top of the trash.
        self::assertNotNull($this->findUnder($this->trashDir, 'REWRITTEN'));
        self::assertNotNull($this->findUnder($this->trashDir . '/FileRestoreSystemTask', 'REWRITTEN'));

        // The retired successor keeps its MediaInfo for a compare, and the version that is
        // live again drops its own old snapshot.
        self::assertSame([$newId], $this->history->kept);
        self::assertSame([$originalId], $this->history->forgotten);

        // Database
        $restored = $this->row($db, $originalId);
        self::assertNull($restored['deleted_at']);
        self::assertNull($restored['deleted_reason']);
        self::assertNull($restored['trashed_path'], 'A live row must not still advertise a trash copy.');
        self::assertSame(strlen('ORIGINAL'), RowCast::int($restored['file_size'] ?? null), 'The row keeps the size it recorded for these bytes.');

        // …but the ledger row itself survives, marked. That is the whole point of the
        // durable ledger: the app permanently knows this file was once in the trash, even
        // though no restore surface will ever offer it again.
        $ledger = $this->trashLedgerRow($db, $originalId);
        self::assertNotNull($ledger, 'The record that this file was trashed must not be deleted.');
        self::assertSame(TrashRemovalReason::RESTORED, $ledger['deleted_reason']);
        self::assertNotSame('', RowCast::string($ledger['deleted_at'] ?? null), 'A reason without a timestamp hides from every guard.');

        $superseded = $this->row($db, $newId);
        self::assertNotNull($superseded['deleted_at']);
        self::assertSame(DeleteReason::ROLLED_BACK, $superseded['deleted_reason']);
        self::assertNotEmpty($superseded['trashed_path'], 'The displaced file records where it went, so it can be restored in turn.');
    }

    /**
     * A sidecar cleaned in place keeps its name, and its pre-clean copy sits in the trash as
     * `<name>.ORIGINAL.srt`. The superseded row learns where that copy is only from the
     * installer's record, and without it the restore searches for the sidecar's own name and
     * finds nothing. This carries the record through the lineage write the reconciler makes.
     */
    public function testASidecarCleanedInPlaceIsRestoredFromItsOriginalCopy(): void
    {
        $db = $this->freshDb();
        $itemId = $this->seedChain($db, $this->tempDir . '/Series/Show');

        $sidecar = $this->libraryDir . '/a.en.srt';
        $backup = $this->trashDir . '/CleanSubtitleFiles/Show/a.en.ORIGINAL.srt';
        mkdir(dirname($backup), 0777, true);
        file_put_contents($backup, 'ORIGINAL');
        file_put_contents($sidecar, 'CLEANED');
        $originalId = $this->insertFile($db, $itemId, $sidecar);

        $item = new TaskRunFile($sidecar);
        $recorded = $this->inPlaceInstaller()->recordInPlaceEdit($item, $backup);
        self::assertTrue($recorded->isSuccess(), $recorded->getMessage());
        $replacement = $item->getReplacement();
        self::assertNotNull($replacement);

        $lineage = $this->lifecycle()->replaceProcessedFile(
            $replacement->originalPath,
            $replacement->installedPath,
            DeleteReason::PROCESSED,
            $this->now,
            null,
            $originalId,
            $replacement->trashPath,
        );
        $newId = RowCast::int($lineage['new_media_file_id'] ?? null);
        self::assertGreaterThan(0, $newId);
        self::assertNotSame($originalId, $newId);
        $this->seedReplacementEvent($db, $originalId, $newId);

        $result = $this->service()->restore($originalId, TrashFolder::of('FileRestoreSystemTask'));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame('ORIGINAL', file_get_contents($sidecar));
        self::assertFileDoesNotExist($backup, 'The restored bytes must be moved back, not copied.');
        self::assertNotNull($this->findUnder($this->trashDir, 'CLEANED'), 'The cleaned version goes to the trash, so the restore is undoable.');
        self::assertNull($this->row($db, $originalId)['deleted_at']);
        self::assertSame(DeleteReason::ROLLED_BACK, $this->row($db, $newId)['deleted_reason']);
    }

    /** A restore writes a durable history event, so it shows up in the file timeline. */
    public function testRestoreRecordsADurableHistoryEvent(): void
    {
        $db = $this->freshDb();
        $itemId = $this->seedChain($db, $this->tempDir . '/Series/Show');

        $trashedPath = $this->trashDir . '/a.mkv';
        file_put_contents($trashedPath, 'ORIGINAL');
        file_put_contents($this->libraryDir . '/a [CMv1].mkv', 'REWRITTEN');

        $originalId = $this->insertFile($db, $itemId, $this->libraryDir . '/a.mkv', deletedAt: $this->now, reason: DeleteReason::PROCESSED, trashedPath: $trashedPath);
        $newId = $this->insertFile($db, $itemId, $this->libraryDir . '/a [CMv1].mkv');
        $this->seedReplacementEvent($db, $originalId, $newId);

        self::assertTrue($this->service()->restore($originalId, TrashFolder::of('FileRestoreSystemTask'))->isSuccess());

        $event = $db->querySingle(
            "SELECT media_file_id || ':' || new_media_file_id || ':' || kind
             FROM media_file_events WHERE kind = '" . FileRestoreService::EVENT_RESTORED . "'",
        );
        // Direction matches every other lineage edge: subject. The row that took over.
        self::assertSame($newId . ':' . $originalId . ':restored', $event);
    }

    /** A recorded name past 255 bytes is refused before the trash copy is touched. */
    public function testARecordedNamePastTheNameLimitIsNotRestored(): void
    {
        $db = $this->freshDb();
        $itemId = $this->seedChain($db, $this->tempDir . '/Series/Show');
        $trashedPath = $this->trashDir . '/MoveToTrash/a.mkv';
        mkdir(dirname($trashedPath), 0777, true);
        file_put_contents($trashedPath, 'ORIGINAL');
        $long = str_repeat('a', 252) . '.mkv';
        $fileId = $this->insertFile($db, $itemId, $this->libraryDir . '/' . $long, deletedAt: $this->now, reason: DeleteReason::TRASHED, trashedPath: $trashedPath);

        $result = $this->service()->restore($fileId, TrashFolder::of('FileRestoreSystemTask'));

        self::assertTrue($result->isInvalidArgumentFailure());
        self::assertSame('This file cannot be restored. The name ' . $long . ' is ' . FittedFileName::measure(256, new NetworkShareLookup()->nameLengthUnit($this->libraryDir)) . ', past the 255 a file name can hold.', $result->getMessage());
        self::assertSame('ORIGINAL', file_get_contents($trashedPath));
        self::assertNotNull($this->row($db, $fileId)['deleted_at']);
    }

    /** A trashed file with no successor comes back to a path nothing else claims. */
    /**
     * A version the database did not answer about stops the restore with the database's
     * failure, rather than saying Tabularr has no record of it, and nothing moves.
     */
    public function testARestoreWhoseFileReadFailsStopsWithTheDatabaseFailure(): void
    {
        $db = $this->freshDb();
        $itemId = $this->seedChain($db, $this->tempDir . '/Series/Show');
        $trashedPath = $this->trashDir . '/MoveToTrash/a.mkv';
        mkdir(dirname($trashedPath), 0777, true);
        file_put_contents($trashedPath, 'ORIGINAL');
        $fileId = $this->insertFile($db, $itemId, $this->libraryDir . '/a.mkv', deletedAt: $this->now, reason: DeleteReason::TRASHED, trashedPath: $trashedPath);
        $db->exec('ALTER TABLE media_files RENAME TO unreadable_media_files');

        $result = $this->service()->restore($fileId, TrashFolder::of('FileRestoreSystemTask'));

        self::assertSame([true, false, true], [$result->isDatabaseFailure(), is_file($this->libraryDir . '/a.mkv'), is_file($trashedPath)]);
    }

    /**
     * A replacement the database did not answer about stops the restore before anything moves,
     * because reading it as no replacement would put the version back beside the live file
     * that took its place, and the folder would hold both.
     */
    public function testARestoreWhoseReplacementReadFailsLeavesTheVersionInTheTrash(): void
    {
        $db = $this->freshDb();
        $itemId = $this->seedChain($db, $this->tempDir . '/Series/Show');
        $trashedPath = $this->trashDir . '/MoveToTrash/a.mkv';
        mkdir(dirname($trashedPath), 0777, true);
        file_put_contents($trashedPath, 'ORIGINAL');
        $successorPath = $this->libraryDir . '/a [CMv1].mkv';
        file_put_contents($successorPath, 'REPLACEMENT');
        $versionId = $this->insertFile($db, $itemId, $this->libraryDir . '/a.mkv', deletedAt: $this->now, reason: DeleteReason::PROCESSED, trashedPath: $trashedPath);
        $successorId = $this->insertFile($db, $itemId, $successorPath);
        $this->seedReplacementEvent($db, $versionId, $successorId);
        // Every other read of the events still answers, as when the database is busy for one read.
        $columns = [];
        $info = $db->query('PRAGMA table_info(media_file_events)');
        self::assertNotFalse($info);
        while (is_array($column = $info->fetchArray(SQLITE3_ASSOC))) {
            $name = is_string($column['name'] ?? null) ? $column['name'] : '';
            $columns[] = $name === 'new_media_file_id' ? 'abs(-9223372036854775808) AS new_media_file_id' : $name;
        }
        self::assertTrue($db->exec('ALTER TABLE media_file_events RENAME TO answering_events'));
        self::assertTrue($db->exec('CREATE VIEW media_file_events AS SELECT ' . implode(', ', $columns) . ' FROM answering_events'));

        $result = $this->service()->restore($versionId, TrashFolder::of('FileRestoreSystemTask'));

        self::assertSame(
            [true, false, true, true],
            [$result->isDatabaseFailure(), is_file($this->libraryDir . '/a.mkv'), is_file($trashedPath), is_file($successorPath)],
            $result->getMessage(),
        );
    }

    public function testRestoringATrashedFileWithNoSuccessorJustPutsItBack(): void
    {
        $db = $this->freshDb();
        $itemId = $this->seedChain($db, $this->tempDir . '/Series/Show');

        $trashedPath = $this->trashDir . '/MoveToTrash/a.mkv';
        mkdir(dirname($trashedPath), 0777, true);
        file_put_contents($trashedPath, 'ORIGINAL');

        $fileId = $this->insertFile($db, $itemId, $this->libraryDir . '/a.mkv', deletedAt: $this->now, reason: DeleteReason::TRASHED, trashedPath: $trashedPath);

        $result = $this->service()->restore($fileId, TrashFolder::of('FileRestoreSystemTask'));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertFileExists($this->libraryDir . '/a.mkv');
        self::assertNull($this->row($db, $fileId)['deleted_at']);

        /** @var array{superseded_media_file_id: int|null} $payload */
        $payload = $result->getValue();
        self::assertNull($payload['superseded_media_file_id']);
        self::assertSame([], $this->history->kept, 'A restore with no successor retires no version.');
    }

    /**
     * A video whose track listing was owed when it went to the trash is read by its restore, and no later
     * scan reads it again, so the restore lists its tracks.
     */
    public function testARestoredVideoHasTheListingItWasOwed(): void
    {
        $db = $this->freshDb();
        $itemId = $this->seedChain($db, $this->tempDir . '/Series/Show');
        $trashedPath = $this->trashDir . '/a.mkv';
        file_put_contents($trashedPath, 'ORIGINAL');
        $fileId = $this->insertFile($db, $itemId, $this->libraryDir . '/a.mkv', deletedAt: $this->now, reason: DeleteReason::TRASHED, trashedPath: $trashedPath);
        $tracks = [new \App\MediaInfo\Models\MediaInfoText(streamOrder: 2, format: 'UTF-8')];
        $this->mediaInfo = self::createStub(\App\MediaInfo\Database\MediaInfoRepository::class);
        $this->mediaInfo->method('findRecordByMediaFileId')->willReturn(Result::successWithNullableObject(new \App\MediaInfo\Models\MediaInfoRecord(textTracks: $tracks), \App\MediaInfo\Models\MediaInfoRecord::class));
        $this->trackChecks = $this->createMock(\App\MediaProcessing\Subtitles\Checks\EmbeddedTrackChecks::class);
        $this->trackChecks->expects(self::once())->method('listOwed')->with($fileId, $tracks)->willReturn(Result::successWithInt(1));
        $this->trackChecks->expects(self::never())->method('owedListingFollows');
        $this->trackChecks->expects(self::never())->method('videoRestored');

        self::assertTrue($this->service()->restore($fileId, TrashFolder::of('FileRestoreSystemTask'))->isSuccess());
    }

    /** A restored video asks for the NFO files Move to Trash took with it, once it is back. */
    public function testARestoredVideoPutsBackTheNfoFilesTrashedWithIt(): void
    {
        $db = $this->freshDb();
        $itemId = $this->seedChain($db, $this->tempDir . '/Series/Show');
        $trashedPath = $this->trashDir . '/MoveToTrash/a.mkv';
        mkdir(dirname($trashedPath), 0777, true);
        file_put_contents($trashedPath, 'ORIGINAL');
        $fileId = $this->insertFile($db, $itemId, $this->libraryDir . '/a.mkv', deletedAt: $this->now, reason: DeleteReason::TRASHED, trashedPath: $trashedPath);
        $nfoFiles = $this->createMock(\App\Library\Restore\RestoredNfoFiles::class);
        $nfoFiles->expects(self::once())->method('putBackWith')
            ->with(self::callback(fn(\App\Library\Models\MediaFile $video): bool => $video->id === $fileId && is_file($this->libraryDir . '/a.mkv')))
            ->willReturn([$this->libraryDir . '/movie.nfo']);
        $this->nfoFiles = $nfoFiles;

        $result = $this->service()->restore($fileId, TrashFolder::of('FileRestoreSystemTask'));

        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /**
     * A restored row with no edge hash has it filled from the file put back, when the file
     * still carries the row's size and modification time.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('restoredTimes')]
    public function testARestoredRowsEmptyEdgeHashIsFilledWhenItsFileIsUnchanged(int $recordedMtime, bool $filled): void
    {
        $db = $this->freshDb();
        $itemId = $this->seedChain($db, $this->tempDir . '/Series/Show');
        $trashedPath = $this->trashDir . '/MoveToTrash/a.mkv';
        mkdir(dirname($trashedPath), 0777, true);
        file_put_contents($trashedPath, 'ORIGINAL');
        touch($trashedPath, 1_700_000_000);
        $fileId = $this->insertFile($db, $itemId, $this->libraryDir . '/a.mkv', deletedAt: $this->now, reason: DeleteReason::TRASHED, trashedPath: $trashedPath);
        $db->exec("UPDATE media_files SET edge_hash = NULL, file_size = 8, file_mtime = {$recordedMtime} WHERE id = {$fileId}");

        self::assertTrue($this->service()->restore($fileId, TrashFolder::of('FileRestoreSystemTask'))->isSuccess());

        $half = hash('xxh3', 'ORIGINAL');
        self::assertSame(
            $filled ? strtoupper($half . $half) : null,
            $db->querySingle("SELECT CASE WHEN edge_hash IS NULL THEN NULL ELSE hex(edge_hash) END FROM media_files WHERE id = {$fileId}"),
        );
    }

    /** @return iterable<string, array{int, bool}> */
    public static function restoredTimes(): iterable
    {
        yield 'the recorded time' => [1_700_000_000, true];
        yield 'another time' => [1_600_000_000, false];
    }

    /**
     * The restore destination is the recorded path, its trailing space included. The stored
     * path names the file, and a trimmed one names a different file. The write check is the
     * first thing to see the destination, so this holds on a host that refuses the name.
     */
    public function testARecordedPathEndingInASpaceIsTheRestoreDestination(): void
    {
        $db = $this->freshDb();
        $itemId = $this->seedChain($db, $this->tempDir . '/Series/Show');
        $recordedPath = $this->libraryDir . '/Episode ';
        $fileId = $this->insertFile($db, $itemId, $recordedPath, deletedAt: $this->now, reason: DeleteReason::TRASHED, trashedPath: $this->trashDir . '/MoveToTrash/Episode');
        $policy = new class implements WritePolicy {
            /** @var list<string> */
            public array $asked = [];

            public function isReadOnly(): bool
            {
                return false;
            }

            public function verdictFor(string $path): WriteVerdict
            {
                $this->asked[] = $path;
                return WriteVerdict::refused(WriteRefusal::LibraryReadOnly, 'refused');
            }

            public function inPlaceVerdictFor(string $path): WriteVerdict
            {
                return $this->verdictFor($path);
            }

            public function placementVerdictFor(string $path): WriteVerdict
            {
                return $this->verdictFor($path);
            }
        };

        $result = $this->service(writePolicy: $policy)->restore($fileId, TrashFolder::of('FileRestoreSystemTask'));

        self::assertSame([true, 'This file cannot be restored: refused'], [$result->isFailure(), $result->getMessage()]);
        self::assertSame([$recordedPath], $policy->asked);
    }

    /**
     * A recorded path ending in a space is restored to exactly that path. PHP on Windows refuses
     * such a name, so the file can exist only on another host.
     */
    public function testARecordedPathEndingInASpaceIsRestoredToExactlyThatPath(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('PHP on Windows refuses a file name that ends in a space.');
        }
        $db = $this->freshDb();
        $itemId = $this->seedChain($db, $this->tempDir . '/Series/Show');

        $trashedPath = $this->trashDir . '/MoveToTrash/Episode';
        mkdir(dirname($trashedPath), 0777, true);
        file_put_contents($trashedPath, 'ORIGINAL');

        $recordedPath = $this->libraryDir . '/Episode ';
        $fileId = $this->insertFile($db, $itemId, $recordedPath, deletedAt: $this->now, reason: DeleteReason::TRASHED, trashedPath: $trashedPath);

        $result = $this->service()->restore($fileId, TrashFolder::of('FileRestoreSystemTask'));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        /** @var array{restored_path: string} $payload */
        $payload = $result->getValue();
        self::assertSame($recordedPath, $payload['restored_path']);
        self::assertSame($recordedPath, $this->row($db, $fileId)['file_path']);
        self::assertFileExists($recordedPath);
    }

    /**
     * A trashed file whose share path passes MAX_PATH comes back, because the restore and the
     * engine under it open the device spelling the scan uses. The database stays local.
     */
    #[Group('long-share-path')]
    public function testATrashedFileOnALongSharePathIsPutBack(): void
    {
        $long = self::longFolderName('s') . '/' . self::longFolderName('e');
        $this->requireLongShareSpelling($this->tempDir);
        $library = $this->longShareFolder($this->tempDir, 'Series/' . $long);
        $trashed = $this->longShareFolder($this->tempDir, 'Trash/MoveToTrash/' . $long) . '/a.mkv.trashed';
        file_put_contents($this->tempDir . '/Trash/MoveToTrash/' . $long . '/a.mkv.trashed', 'ORIGINAL');
        $this->trashDir = $this->shareSpellingOf($this->tempDir) . '/Trash';
        $db = $this->freshDb();
        $itemId = $this->seedChain($db, $library);
        $fileId = $this->insertFile($db, $itemId, $library . '/a.mkv', deletedAt: $this->now, reason: DeleteReason::TRASHED, trashedPath: $trashed);

        $result = $this->service(FileTransferFactory::measuringDevices())->restore($fileId, TrashFolder::of('FileRestoreSystemTask'));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame('ORIGINAL', (string) file_get_contents($this->tempDir . '/Series/' . $long . '/a.mkv'));
        self::assertSame(strlen('ORIGINAL'), RowCast::int($this->row($db, $fileId)['file_size'] ?? null), 'the row keeps the size of the bytes it named, read from the long path');
    }

    /**
     * A track Delete Title trashed under its artist and album goes back to its album folder,
     * which the delete removed and the restore makes again.
     */
    public function testATrashedAlbumTrackGoesBackToItsAlbumFolder(): void
    {
        $db = $this->freshDb();
        $albumDir = $this->tempDir . '/Music/808 State/Gorgeous (1998)';
        $itemId = $this->seedChain($db, $albumDir);

        $trashedPath = $this->trashDir . '/DeleteTitle/808 State/Gorgeous (1998)/01 - Plan 9.mp3.trashed';
        mkdir(dirname($trashedPath), 0777, true);
        file_put_contents($trashedPath, 'AUDIO');

        $fileId = $this->insertFile($db, $itemId, $albumDir . '/01 - Plan 9.mp3', deletedAt: $this->now, reason: DeleteReason::TRASHED, trashedPath: $trashedPath);

        $result = $this->service()->restore($fileId, TrashFolder::of('FileRestoreSystemTask'));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame('AUDIO', file_get_contents($albumDir . '/01 - Plan 9.mp3'));
        self::assertFileDoesNotExist($trashedPath);
        self::assertNull($this->row($db, $fileId)['deleted_at']);
    }

    /**
     * An untracked file sitting at the restore path is moved aside, never overwritten:
     * it is data the app did not put there, and clobbering it would be the worst
     * possible outcome of an "undo".
     */
    public function testAnUntrackedOccupantIsMovedToTrashRatherThanOverwritten(): void
    {
        $db = $this->freshDb();
        $itemId = $this->seedChain($db, $this->tempDir . '/Series/Show');

        $originalPath = $this->libraryDir . '/a.mkv';
        $trashedPath = $this->trashDir . '/a.mkv';
        file_put_contents($trashedPath, 'ORIGINAL');
        file_put_contents($originalPath, 'SOMETHING ELSE');

        $fileId = $this->insertFile($db, $itemId, $originalPath, deletedAt: $this->now, reason: DeleteReason::TRASHED, trashedPath: $trashedPath);

        self::assertTrue($this->service()->restore($fileId, TrashFolder::of('FileRestoreSystemTask'))->isSuccess());

        self::assertSame('ORIGINAL', file_get_contents($originalPath));
        self::assertNotNull($this->findUnder($this->trashDir, 'SOMETHING ELSE'), 'The untracked occupant must survive in the trash.');
    }

    /** A policy keeps the file a restore would move aside, so nothing moves either way. */
    public function testAProtectedOccupantRefusesTheRestore(): void
    {
        $db = $this->freshDb();
        $itemId = $this->seedChain($db, $this->tempDir . '/Series/Show');
        $originalPath = $this->libraryDir . '/a.mkv';
        $trashedPath = $this->trashDir . '/a.mkv';
        file_put_contents($trashedPath, 'ORIGINAL');
        file_put_contents($originalPath, 'CURRENT');
        $fileId = $this->insertFile($db, $itemId, $originalPath, deletedAt: $this->now, reason: DeleteReason::TRASHED, trashedPath: $trashedPath);
        $fixture = new TitleTagPolicyFixture();
        $fixture->protect($originalPath, 'protect_destructive');
        $this->titleTagPolicies = $fixture->service;

        $restored = $this->service()->restore($fileId, TrashFolder::of('FileRestoreSystemTask'));

        self::assertTrue($restored->isFailure());
        self::assertSame('This file cannot be restored: the safety policy "Keep it" protects the file it would replace.', $restored->getMessage());
        self::assertSame(['CURRENT', 'ORIGINAL'], [file_get_contents($originalPath), file_get_contents($trashedPath)]);
    }

    /**
     * A version whose live successor stands at another path, with an output made from it waiting
     * in Staged Files, stays in the trash, and the successor stays where it is, because setting it
     * aside would leave that output with no original to replace.
     */
    public function testASuccessorWhoseOutputWaitsInStagedFilesRefusesTheRestore(): void
    {
        $db = $this->freshDb();
        $itemId = $this->seedChain($db, $this->tempDir . '/Series/Show');
        $trashedPath = $this->trashDir . '/MoveToTrash/a.avi';
        mkdir(dirname($trashedPath), 0777, true);
        file_put_contents($trashedPath, 'ORIGINAL');
        $successorPath = $this->libraryDir . '/a.mkv';
        file_put_contents($successorPath, 'REPLACEMENT');
        $versionId = $this->insertFile($db, $itemId, $this->libraryDir . '/a.avi', deletedAt: $this->now, reason: DeleteReason::PROCESSED, trashedPath: $trashedPath);
        $successorId = $this->insertFile($db, $itemId, $successorPath);
        $this->seedReplacementEvent($db, $versionId, $successorId);
        $waiting = self::createStub(WaitingOutputs::class);
        $waiting->method('refusalFor')->willReturnCallback(static fn(string $path): ?string => basename($path) === 'a.mkv' ? 'The output of Add Stereo AAC Track is waiting.' : null);
        $this->waitingOutputs = $waiting;

        $result = $this->service()->restore($versionId, TrashFolder::of('FileRestoreSystemTask'));

        self::assertTrue($result->isFailure());
        self::assertSame('The output of Add Stereo AAC Track is waiting.', $result->getMessage());
        self::assertSame([false, true, true], [is_file($this->libraryDir . '/a.avi'), is_file($trashedPath), is_file($successorPath)]);
    }

    /**
     * A TRACKED file squatting on the restore path (not the version's successor. E.g. a
     * later scan adopted a manual copy) is displaced to trash and its row retired, with
     * its own trashed_path so it can be brought back in turn. It is not the successor,
     * so the payload must not name it as one.
     */
    public function testATrackedSquatterIsRetiredWithItsOwnTrashPath(): void
    {
        $db = $this->freshDb();
        $itemId = $this->seedChain($db, $this->tempDir . '/Series/Show');

        $originalPath = $this->libraryDir . '/a.mkv';
        $trashedPath = $this->trashDir . '/a.mkv';
        file_put_contents($trashedPath, 'ORIGINAL');
        file_put_contents($originalPath, 'SQUATTER');

        $fileId = $this->insertFile($db, $itemId, $originalPath, deletedAt: $this->now, reason: DeleteReason::TRASHED, trashedPath: $trashedPath);
        $squatterId = $this->insertFile($db, $itemId, $originalPath);

        $result = $this->service()->restore($fileId, TrashFolder::of('FileRestoreSystemTask'));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame('ORIGINAL', file_get_contents($originalPath));

        $squatter = $this->row($db, $squatterId);
        self::assertNotNull($squatter['deleted_at'], 'A live row pointing at a path whose file was moved away would be a lie.');
        self::assertSame(DeleteReason::ROLLED_BACK, $squatter['deleted_reason']);
        $squatterTrashPath = RowCast::string($squatter['trashed_path'] ?? '');
        self::assertFileExists($squatterTrashPath);
        self::assertSame('SQUATTER', file_get_contents($squatterTrashPath));

        /** @var array{superseded_media_file_id: int|null} $payload */
        $payload = $result->getValue();
        self::assertNull($payload['superseded_media_file_id'], 'A squatter is not this version\'s successor.');
    }

    /**
     * A restore that cannot read which row lists the file at its destination stops before any
     * file moves, because moving that file aside and leaving its row live would list a file that
     * sits in the trash. Every other read still answers, as when one read fails.
     */
    public function testARestoreWhoseReadOfTheFileInTheWayFailsMovesNothing(): void
    {
        $db = $this->freshDb();
        $itemId = $this->seedChain($db, $this->tempDir . '/Series/Show');

        $originalPath = $this->libraryDir . '/a.mkv';
        $trashedPath = $this->trashDir . '/a.mkv';
        file_put_contents($trashedPath, 'ORIGINAL');
        file_put_contents($originalPath, 'SQUATTER');

        $fileId = $this->insertFile($db, $itemId, $originalPath, deletedAt: $this->now, reason: DeleteReason::TRASHED, trashedPath: $trashedPath);
        $squatterId = $this->insertFile($db, $itemId, $originalPath);
        // Only the read of a live file by its path touches the entries of an item, so a row of
        // them that cannot be read fails that read alone.
        self::assertTrue($db->exec('ALTER TABLE media_entry_items RENAME TO answering_entry_items'));
        self::assertTrue($db->exec(
            'CREATE VIEW media_entry_items AS SELECT abs(-9223372036854775808) AS media_item_id, 0 AS media_entry_id, 1 AS position',
        ));

        $result = $this->service()->restore($fileId, TrashFolder::of('FileRestoreSystemTask'));

        self::assertSame(
            [true, 'SQUATTER', true, null],
            [$result->isDatabaseFailure(), file_get_contents($originalPath), is_file($trashedPath), $this->row($db, $squatterId)['deleted_at']],
            $result->getMessage(),
        );
        self::assertNotNull($this->row($db, $fileId)['deleted_at'], 'The version stays in the trash.');
    }

    /**
     * When the restore move itself fails after a tracked squatter was displaced, the
     * squatter's file is put back AND its row is still live. Retiring the row during
     * displacement would have left a soft-deleted record pointing at a live file.
     */
    public function testAFailedRestoreMovePutsATrackedSquatterBackWithItsRowStillLive(): void
    {
        $db = $this->freshDb();
        $itemId = $this->seedChain($db, $this->tempDir . '/Series/Show');

        $originalPath = $this->libraryDir . '/a.mkv';
        $trashedPath = $this->trashDir . '/a.mkv';
        file_put_contents($trashedPath, 'ORIGINAL');
        file_put_contents($originalPath, 'SQUATTER');

        $fileId = $this->insertFile($db, $itemId, $originalPath, deletedAt: $this->now, reason: DeleteReason::TRASHED, trashedPath: $trashedPath);
        $squatterId = $this->insertFile($db, $itemId, $originalPath);

        // Fail exactly the restore's own move (trash. Library path); the displacement
        // and un-displacement moves still work, which is what makes this the narrow case.
        // The stand-in is on the ENGINE, not on the service: since the ladder moved into
        // FileTransfer there is no per-caller mover left to override, which is the point of
        // it being there. Only the restore's own hop fails; the displacement and the
        // un-displacement still work, and that is what makes this the narrow case.
        $result = $this->service(FileTransferFactory::refusingToMoveFrom($trashedPath))->restore($fileId, TrashFolder::of('FileRestoreSystemTask'));

        self::assertTrue($result->isFailure());

        // Everything is exactly as before the attempt.
        self::assertSame('SQUATTER', file_get_contents($originalPath), 'The displaced squatter must be put back.');
        self::assertSame('ORIGINAL', file_get_contents($trashedPath), 'The trashed copy must stay in the trash.');
        self::assertNull($this->row($db, $squatterId)['deleted_at'], 'The squatter row must still be live — its file is.');
        self::assertNotNull($this->row($db, $fileId)['deleted_at'], 'The version row must still be soft-deleted.');
    }

    /**
     * A trash copy with the read-only attribute on another drive is not copied back on Windows,
     * and the failure a person reads is the sentence that says how to clear the attribute,
     * without the log's line after it.
     */
    #[\PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily('Windows')]
    public function testARestoreOfAReadOnlyTrashCopyFromAnotherDriveSaysHowToClearTheAttribute(): void
    {
        $db = $this->freshDb();
        $itemId = $this->seedChain($db, $this->tempDir . '/Series/Show');
        $originalPath = $this->libraryDir . '/a.mkv';
        $trashedPath = $this->trashDir . '/a.mkv';
        file_put_contents($trashedPath, 'ORIGINAL');
        chmod($trashedPath, 0444);
        $fileId = $this->insertFile($db, $itemId, $originalPath, deletedAt: $this->now, reason: DeleteReason::TRASHED, trashedPath: $trashedPath);

        try {
            $result = $this->service(FileTransferFactory::crossDevice())->restore($fileId, TrashFolder::of('FileRestoreSystemTask'));
        } finally {
            chmod($trashedPath, 0666);
        }

        self::assertTrue($result->isFailure());
        self::assertStringStartsWith('Could not move the original back into place: ' . $trashedPath . ' has the read-only attribute', $result->getMessage());
        self::assertStringNotContainsString("\n", $result->getMessage(), 'the log line stays in the cause');
        self::assertSame('ORIGINAL', file_get_contents($trashedPath));
        self::assertFileDoesNotExist($originalPath);
    }

    /**
     * A restore whose trash copy has the read-only attribute is refused before the live file is
     * set aside, so the live file is never copied to the trash on another drive and back again.
     * A live file with the attribute is refused the same way before the trash copy is touched.
     */
    #[\PHPUnit\Framework\Attributes\RequiresOperatingSystemFamily('Windows')]
    #[DataProvider('readOnlyEnds')]
    public function testARestoreWithAReadOnlyFileOnEitherEndIsRefusedBeforeAnyByteIsCopied(string $readOnly): void
    {
        $db = $this->freshDb();
        $itemId = $this->seedChain($db, $this->libraryDir);
        $destination = $this->libraryDir . '/original.mkv';
        $successor = $this->libraryDir . '/successor.mkv';
        $backup = $this->trashDir . '/original.mkv';
        file_put_contents($successor, 'SUCCESSOR');
        file_put_contents($backup, 'ORIGINAL');
        $id = $this->insertFile($db, $itemId, $destination, $this->now, DeleteReason::PROCESSED, $backup);
        $successorId = $this->insertFile($db, $itemId, $successor);
        $this->seedReplacementEvent($db, $id, $successorId);
        $attributed = $readOnly === 'trash copy' ? $backup : $successor;
        chmod($attributed, 0444);
        $chunks = 0;
        $transfer = FileTransferFactory::crossDeviceWritingWith(static function ($handle, string $chunk) use (&$chunks): int|false {
            $chunks++;

            return fwrite($handle, $chunk);
        });

        try {
            $result = $this->service($transfer)->restore($id, TrashFolder::of('FileRestoreSystemTask'));
        } finally {
            chmod($attributed, 0666);
        }

        self::assertTrue($result->isFailure());
        self::assertStringContainsString($attributed . ' has the read-only attribute', $result->getMessage());
        self::assertStringNotContainsString("\n", $result->getMessage(), 'the log line stays in the cause');
        self::assertSame(0, $chunks, 'no byte was copied');
        self::assertSame(['SUCCESSOR', 'ORIGINAL'], [file_get_contents($successor), file_get_contents($backup)]);
        self::assertFileDoesNotExist($destination);
        self::assertNull($this->row($db, $successorId)['deleted_at']);
    }

    /** @return iterable<string, array{string}> */
    public static function readOnlyEnds(): iterable
    {
        yield 'trash copy' => ['trash copy'];
        yield 'live file' => ['live file'];
    }

    public function testRestoreRefusesAVersionThatIsAlreadyLive(): void
    {
        $db = $this->freshDb();
        $itemId = $this->seedChain($db, $this->tempDir . '/Series/Show');
        $fileId = $this->insertFile($db, $itemId, $this->libraryDir . '/a.mkv');

        $result = $this->service()->restore($fileId, TrashFolder::of('FileRestoreSystemTask'));

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('already the live file', $result->getMessage());
    }

    public function testRestoreFailsCleanlyWhenTheTrashedCopyIsGone(): void
    {
        $db = $this->freshDb();
        $itemId = $this->seedChain($db, $this->tempDir . '/Series/Show');
        file_put_contents($this->libraryDir . '/a [CMv1].mkv', 'REWRITTEN');

        $fileId = $this->insertFile(
            $db,
            $itemId,
            $this->libraryDir . '/a.mkv',
            deletedAt: $this->now,
            reason: DeleteReason::PROCESSED,
            trashedPath: $this->trashDir . '/never-written.mkv',
        );
        $successorId = $this->insertFile($db, $itemId, $this->libraryDir . '/a [CMv1].mkv');
        $this->seedReplacementEvent($db, $fileId, $successorId);
        $before = [$this->row($db, $fileId), $this->row($db, $successorId)];

        $result = $this->service()->restore($fileId, TrashFolder::of('FileRestoreSystemTask'));

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('no longer available', $result->getMessage());
        // Nothing was touched: the replacement is still in place and still live.
        self::assertFileExists($this->libraryDir . '/a [CMv1].mkv');
        self::assertNotNull($this->row($db, $fileId)['deleted_at']);
        self::assertSame(ResultSubtype::FileNotFoundFailure, $result->getSubtype());
        self::assertSame($before, [$this->row($db, $fileId), $this->row($db, $successorId)]);
        self::assertSame('REWRITTEN', file_get_contents($this->libraryDir . '/a [CMv1].mkv'));
    }

    /**
     * A restore stopped after the copy left the trash and before the record changed left the file
     * at its path, with this version's size and time. Asked again, the restore finishes the record.
     */
    public function testARestoreStoppedAfterItsMoveIsFinishedByTheNextOne(): void
    {
        $db = $this->freshDb();
        $itemId = $this->seedChain($db, $this->tempDir . '/Series/Show');
        $trashedPath = $this->trashDir . '/MoveToTrash/a.mkv';
        mkdir(dirname($trashedPath), 0777, true);
        file_put_contents($trashedPath, 'ORIGINAL');
        touch($trashedPath, 1_700_000_000);
        $fileId = $this->insertFile($db, $itemId, $this->libraryDir . '/a.mkv', deletedAt: $this->now, reason: DeleteReason::TRASHED, trashedPath: $trashedPath);
        rename($trashedPath, $this->libraryDir . '/a.mkv');

        $result = $this->service()->restore($fileId, TrashFolder::of('FileRestoreSystemTask'));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertNull($this->row($db, $fileId)['deleted_at']);
        self::assertSame('ORIGINAL', file_get_contents($this->libraryDir . '/a.mkv'));
    }

    /** A share shows the trash copy at the name it left for a minute after the restore was killed in its move. */
    public function testARestoreWhoseTrashCopyAShareStillShowsIsFinishedByTheNextOne(): void
    {
        $db = $this->freshDb();
        $itemId = $this->seedChain($db, $this->tempDir . '/Series/Show');
        $trashedPath = $this->trashDir . '/MoveToTrash/a.mkv';
        mkdir(dirname($trashedPath), 0777, true);
        file_put_contents($trashedPath, 'ORIGINAL');
        touch($trashedPath, 1_700_000_000);
        $fileId = $this->insertFile($db, $itemId, $this->libraryDir . '/a.mkv', deletedAt: $this->now, reason: DeleteReason::TRASHED, trashedPath: $trashedPath);
        rename($trashedPath, $this->libraryDir . '/a.mkv');
        $transfer = FileTransferFactory::showingFormerNames();
        $transfer->show($trashedPath, $this->libraryDir . '/a.mkv');

        $result = $this->service($transfer)->restore($fileId, TrashFolder::of('FileRestoreSystemTask'));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertNull($this->row($db, $fileId)['deleted_at']);
        self::assertSame('ORIGINAL', file_get_contents($this->libraryDir . '/a.mkv'));
        self::assertSame([], glob($this->trashDir . '/FileRestoreSystemTask/*') ?: [], 'The file is not moved aside for itself.');
    }

    /**
     * A restore stopped after its move had not put back the NFO files trashed with the video yet,
     * so the run that finishes it puts them back.
     */
    public function testARestoreFinishedAfterAStopPutsBackTheNfoFiles(): void
    {
        $db = $this->freshDb();
        $itemId = $this->seedChain($db, $this->tempDir . '/Series/Show');
        $trashedPath = $this->trashDir . '/MoveToTrash/a.mkv';
        mkdir(dirname($trashedPath), 0777, true);
        file_put_contents($trashedPath, 'ORIGINAL');
        touch($trashedPath, 1_700_000_000);
        $fileId = $this->insertFile($db, $itemId, $this->libraryDir . '/a.mkv', deletedAt: $this->now, reason: DeleteReason::TRASHED, trashedPath: $trashedPath);
        rename($trashedPath, $this->libraryDir . '/a.mkv');
        $nfoFiles = $this->createMock(\App\Library\Restore\RestoredNfoFiles::class);
        $nfoFiles->expects(self::once())->method('putBackWith')
            ->with(self::callback(static fn(\App\Library\Models\MediaFile $video): bool => $video->id === $fileId))
            ->willReturn([$this->libraryDir . '/a.nfo']);
        $this->nfoFiles = $nfoFiles;

        $result = $this->service()->restore($fileId, TrashFolder::of('FileRestoreSystemTask'));

        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /**
     * A restore stopped after its move, whose next run cannot read which row lists the path, says
     * the database did not answer, rather than finishing over a row it could not see or calling
     * the copy gone.
     */
    public function testAStoppedRestoreWhoseRowReadFailsIsNeitherFinishedNorCalledGone(): void
    {
        $db = $this->freshDb();
        $itemId = $this->seedChain($db, $this->tempDir . '/Series/Show');
        $trashedPath = $this->trashDir . '/MoveToTrash/a.mkv';
        mkdir(dirname($trashedPath), 0777, true);
        file_put_contents($trashedPath, 'ORIGINAL');
        touch($trashedPath, 1_700_000_000);
        $fileId = $this->insertFile($db, $itemId, $this->libraryDir . '/a.mkv', deletedAt: $this->now, reason: DeleteReason::TRASHED, trashedPath: $trashedPath);
        rename($trashedPath, $this->libraryDir . '/a.mkv');
        $files = $this->getMockBuilder(MediaFileRepository::class)
            ->setConstructorArgs([$this->createMainDatabase(), self::createStub(LoggerInterface::class), new SqliteRunnerFactory()])
            ->onlyMethods(['findLiveFileByPath'])
            ->getMock();
        $files->expects(self::atLeastOnce())->method('findLiveFileByPath')->willReturn(FileRowLookup::failed());

        $result = $this->service(files: $files)->restore($fileId, TrashFolder::of('FileRestoreSystemTask'));

        self::assertSame([true, true], [$result->isDatabaseFailure(), $this->row($db, $fileId)['deleted_at'] !== null], $result->getMessage());
    }

    /**
     * The same, when the read of what replaced the version fails, which before this said that the
     * original file is no longer available.
     */
    public function testAStoppedRestoreWhoseReplacementReadFailsIsNotCalledGone(): void
    {
        $db = $this->freshDb();
        $itemId = $this->seedChain($db, $this->tempDir . '/Series/Show');
        $trashedPath = $this->trashDir . '/MoveToTrash/a.mkv';
        mkdir(dirname($trashedPath), 0777, true);
        file_put_contents($trashedPath, 'ORIGINAL');
        touch($trashedPath, 1_700_000_000);
        $fileId = $this->insertFile($db, $itemId, $this->libraryDir . '/a.mkv', deletedAt: $this->now, reason: DeleteReason::TRASHED, trashedPath: $trashedPath);
        rename($trashedPath, $this->libraryDir . '/a.mkv');
        $this->seedReplacementEvent($db, $fileId, $this->insertFile($db, $itemId, $this->libraryDir . '/a [CMv1].mkv', deletedAt: $this->now, reason: DeleteReason::TRASHED));
        $columns = [];
        $info = $db->query('PRAGMA table_info(media_file_events)');
        self::assertNotFalse($info);
        while (is_array($column = $info->fetchArray(SQLITE3_ASSOC))) {
            $name = is_string($column['name'] ?? null) ? $column['name'] : '';
            $columns[] = $name === 'new_media_file_id' ? 'abs(-9223372036854775808) AS new_media_file_id' : $name;
        }
        self::assertTrue($db->exec('ALTER TABLE media_file_events RENAME TO answering_events'));
        self::assertTrue($db->exec('CREATE VIEW media_file_events AS SELECT ' . implode(', ', $columns) . ' FROM answering_events'));

        $result = $this->service()->restore($fileId, TrashFolder::of('FileRestoreSystemTask'));

        self::assertSame([true, true], [$result->isDatabaseFailure(), $this->row($db, $fileId)['deleted_at'] !== null], $result->getMessage());
    }

    /**
     * A restore to another disk stopped after its copy took the name and before the trash copy went
     * left the same bytes in both places. The next restore finishes that move, and moves no copy of
     * the version itself aside into the trash.
     */
    public function testARestoreStoppedAfterItsCopyLandedFinishesTheMove(): void
    {
        $db = $this->freshDb();
        $itemId = $this->seedChain($db, $this->tempDir . '/Series/Show');
        $trashedPath = $this->trashDir . '/MoveToTrash/a.mkv';
        mkdir(dirname($trashedPath), 0777, true);
        file_put_contents($trashedPath, 'ORIGINAL');
        touch($trashedPath, 1_700_000_000);
        $fileId = $this->insertFile($db, $itemId, $this->libraryDir . '/a.mkv', deletedAt: $this->now, reason: DeleteReason::TRASHED, trashedPath: $trashedPath);
        copy($trashedPath, $this->libraryDir . '/a.mkv');
        touch($this->libraryDir . '/a.mkv', 1_700_000_000);

        $result = $this->service(FileTransferFactory::crossDevice())->restore($fileId, TrashFolder::of('FileRestoreSystemTask'));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertNull($this->row($db, $fileId)['deleted_at']);
        self::assertSame('ORIGINAL', file_get_contents($this->libraryDir . '/a.mkv'));
        $inTrash = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->trashDir, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof \SplFileInfo) {
                $inTrash[] = $file->getPathname();
            }
        }
        self::assertSame([], $inTrash, 'The copy the stopped restore placed went to the trash as a second copy.');
    }

    /**
     * A restore that ended between the rename aside of the trash copy and its delete left that copy
     * under a finishing name in the trash. The next restore gives it its name back and finishes.
     */
    public function testARestoreStoppedBeforeItRemovedTheSetAsideTrashCopyFinishesTheMove(): void
    {
        $db = $this->freshDb();
        $itemId = $this->seedChain($db, $this->tempDir . '/Series/Show');
        $trashedPath = $this->trashDir . '/MoveToTrash/a.mkv';
        mkdir(dirname($trashedPath), 0777, true);
        file_put_contents($trashedPath, 'ORIGINAL');
        touch($trashedPath, 1_700_000_000);
        $fileId = $this->insertFile($db, $itemId, $this->libraryDir . '/a.mkv', deletedAt: $this->now, reason: DeleteReason::TRASHED, trashedPath: $trashedPath);
        copy($trashedPath, $this->libraryDir . '/a.mkv');
        touch($this->libraryDir . '/a.mkv', 1_700_000_000);
        rename($trashedPath, $trashedPath . '.1a2b3c4d.move-finishing');

        $result = $this->service(FileTransferFactory::crossDevice())->restore($fileId, TrashFolder::of('FileRestoreSystemTask'));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertNull($this->row($db, $fileId)['deleted_at']);
        self::assertSame('ORIGINAL', file_get_contents($this->libraryDir . '/a.mkv'));
        $inTrash = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->trashDir, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof \SplFileInfo) {
                $inTrash[] = $file->getPathname();
            }
        }
        self::assertSame([], $inTrash, 'The set-aside trash copy stayed beside the restored file.');
    }

    /** Another file at the path is not taken for the restored one, so the restore still says the copy is gone. */
    public function testAnotherFileAtThePathIsNotTakenForAStoppedRestore(): void
    {
        $db = $this->freshDb();
        $itemId = $this->seedChain($db, $this->tempDir . '/Series/Show');
        $trashedPath = $this->trashDir . '/MoveToTrash/a.mkv';
        mkdir(dirname($trashedPath), 0777, true);
        file_put_contents($trashedPath, 'ORIGINAL');
        touch($trashedPath, 1_700_000_000);
        $fileId = $this->insertFile($db, $itemId, $this->libraryDir . '/a.mkv', deletedAt: $this->now, reason: DeleteReason::TRASHED, trashedPath: $trashedPath);
        unlink($trashedPath);
        file_put_contents($this->libraryDir . '/a.mkv', 'SOMETHING ELSE');

        $result = $this->service()->restore($fileId, TrashFolder::of('FileRestoreSystemTask'));

        self::assertTrue($result->isFailure());
        self::assertNotNull($this->row($db, $fileId)['deleted_at']);
        self::assertSame('SOMETHING ELSE', file_get_contents($this->libraryDir . '/a.mkv'));
    }

    /** Restoring the first generation retires the second processed output and preserves both backups. */
    public function testRestoreFollowsTwoProcessedGenerations(): void
    {
        $db = $this->freshDb();
        $itemId = $this->seedChain($db, $this->libraryDir);
        $original = $this->libraryDir . '/original.mkv';
        $first = $this->libraryDir . '/first.mkv';
        $second = $this->libraryDir . '/second.mkv';
        $originalBackup = $this->trashDir . '/original.mkv';
        $firstBackup = $this->trashDir . '/first.mkv';
        file_put_contents($originalBackup, 'ORIGINAL');
        file_put_contents($firstBackup, 'FIRST');
        file_put_contents($first, 'FIRST');
        file_put_contents($second, 'SECOND');
        $originalId = $this->insertFile($db, $itemId, $original);
        $logger = self::createStub(LoggerInterface::class);
        $lineage = new ProcessedFileLineageService(
            $this->lifecycle(),
            $logger,
            self::createStub(RegenerableFileDataCleaner::class),
            new ResultHandler($logger),
            self::createStub(EdgeHashReader::class),
            self::createStub(LiveFileRegistrar::class),
            self::createStub(TitlePathResolver::class),
            new \Tests\Support\MediaInfo\RecordingMediaInfoHistory(),
            self::createStub(\App\Library\Identity\MediaIdentityRepository::class),
        );

        $firstResult = $lineage->recordProcessedReplacement(
            $original,
            $first,
            'convert',
            oldMediaFileId: $originalId,
            trashedPath: $originalBackup,
            purgeOldFile: false,
        );
        self::assertTrue($firstResult->isSuccess(), $firstResult->getMessage());
        $firstId = RowCast::int($firstResult->getValue()['new_media_file_id'] ?? null);
        $this->seedReplacementEvent($db, $originalId, $firstId);
        $secondResult = $lineage->recordProcessedReplacement(
            $first,
            $second,
            'convert',
            oldMediaFileId: $firstId,
            trashedPath: $firstBackup,
            purgeOldFile: false,
        );
        self::assertTrue($secondResult->isSuccess(), $secondResult->getMessage());
        $secondId = RowCast::int($secondResult->getValue()['new_media_file_id'] ?? null);
        $this->seedReplacementEvent($db, $firstId, $secondId);
        unlink($first);

        $result = $this->service()->restore($originalId, TrashFolder::of('FileRestoreSystemTask'));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([
            'restored_media_file_id' => $originalId,
            'restored_path' => $original,
            'superseded_media_file_id' => $secondId,
            'source_path' => $originalBackup,
            'subtitles' => '',
        ], $result->getValue());
        self::assertSame([
            null, DeleteReason::PROCESSED, DeleteReason::ROLLED_BACK,
            $itemId, $itemId, $itemId, 'ORIGINAL', 'FIRST', true, false, false,
        ], [
            $this->row($db, $originalId)['deleted_at'],
            $this->row($db, $firstId)['deleted_reason'],
            $this->row($db, $secondId)['deleted_reason'],
            $this->row($db, $originalId)['media_item_id'],
            $this->row($db, $firstId)['media_item_id'],
            $this->row($db, $secondId)['media_item_id'],
            file_get_contents($original),
            file_get_contents($firstBackup),
            $this->findUnder($this->trashDir, 'SECOND') !== null,
            is_file($originalBackup), is_file($second),
        ]);
    }

    /** A failed displacement leaves the occupant, backup and library rows intact. */
    public function testRestoreStopsWhenTheOccupiedDestinationCannotMove(): void
    {
        $db = $this->freshDb();
        $itemId = $this->seedChain($db, $this->libraryDir);
        $destination = $this->libraryDir . '/occupied.mkv';
        $backup = $this->trashDir . '/occupied.mkv';
        file_put_contents($destination, 'OCCUPANT');
        file_put_contents($backup, 'ORIGINAL');
        $id = $this->insertFile($db, $itemId, $destination, $this->now, DeleteReason::TRASHED, $backup);
        $occupantId = $this->insertFile($db, $itemId, $destination);
        $before = [$this->row($db, $id), $this->row($db, $occupantId)];

        $result = $this->service(FileTransferFactory::refusingToMoveFrom($destination))->restore($id, TrashFolder::of('FileRestoreSystemTask'));

        self::assertSame([true, ResultSubtype::FileSystemFailure], [$result->isFailure(), $result->getSubtype()]);
        self::assertSame([$before, 'OCCUPANT', 'ORIGINAL'], [
            [$this->row($db, $id), $this->row($db, $occupantId)],
            file_get_contents($destination), file_get_contents($backup),
        ]);
    }

    /** An invalid id is rejected before any file record is needed. */
    public function testRestoreRejectsZeroId(): void
    {
        $this->freshDb();

        $result = $this->service()->restore(0, TrashFolder::of('FileRestoreSystemTask'));

        self::assertSame([true, ResultSubtype::InvalidArgumentFailure, 'A media_file ID is required.'], [
            $result->isFailure(), $result->getSubtype(), $result->getMessage(),
        ]);
    }

    /** A deleted record without a destination cannot restore its bytes. */
    public function testRestoreRejectsAnEmptyStoredPath(): void
    {
        $db = $this->freshDb();
        $itemId = $this->seedChain($db, $this->libraryDir);
        $id = $this->insertFile($db, $itemId, '', $this->now, DeleteReason::TRASHED);

        $result = $this->service()->restore($id, TrashFolder::of('FileRestoreSystemTask'));

        self::assertSame([true, ResultSubtype::InvalidArgumentFailure,
            'The record of this version has no path to restore to.'], [
                $result->isFailure(), $result->getSubtype(), $result->getMessage(),
            ]);
    }

    public function testRestoreRejectsANonExistentId(): void
    {
        $this->freshDb();

        self::assertTrue($this->service()->restore(4242, TrashFolder::of('FileRestoreSystemTask'))->isFailure());
    }

    /**
     * A restore puts the user's file back where it came from, which is a write into the
     * library the setting is about. It is refused before the trash copy is even looked for,
     * and the endpoint renders the message on the Restore button.
     */
    public function testRestoreIsRefusedWhileTheLibraryIsReadOnly(): void
    {
        $db = $this->freshDb();
        $itemId = $this->seedChain($db, $this->tempDir . '/Series/Show');

        $originalPath = $this->libraryDir . '/a.mkv';
        $trashedPath = $this->trashDir . '/FixSubtitleFiles/a.mkv';
        mkdir(dirname($trashedPath), 0777, true);
        file_put_contents($trashedPath, 'ORIGINAL');

        $originalId = $this->insertFile($db, $itemId, $originalPath, deletedAt: $this->now, reason: DeleteReason::PROCESSED, trashedPath: $trashedPath);

        $result = $this->service(writePolicy: FixedWritePolicy::readOnlyUnder([$this->libraryDir]))
            ->restore($originalId, TrashFolder::of('FileRestoreSystemTask'));

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('This library is read only', $result->getMessage());
        self::assertFileExists($trashedPath, 'a refused restore must leave the trash copy alone');
        self::assertFileDoesNotExist($originalPath);
    }

    /** The general setting refuses every restore, with its own sentence. */
    public function testRestoreIsRefusedWhileTheInstallIsReadOnly(): void
    {
        $db = $this->freshDb();
        $itemId = $this->seedChain($db, $this->tempDir . '/Series/Show');

        $originalPath = $this->libraryDir . '/a.mkv';
        $trashedPath = $this->trashDir . '/FixSubtitleFiles/a.mkv';
        mkdir(dirname($trashedPath), 0777, true);
        file_put_contents($trashedPath, 'ORIGINAL');

        $originalId = $this->insertFile($db, $itemId, $originalPath, deletedAt: $this->now, reason: DeleteReason::PROCESSED, trashedPath: $trashedPath);

        $result = $this->service(writePolicy: FixedWritePolicy::globallyReadOnly())->restore($originalId, TrashFolder::of('FileRestoreSystemTask'));

        self::assertTrue($result->isFailure());
        self::assertStringContainsString(WritePolicy::GLOBAL_READ_ONLY_MESSAGE, $result->getMessage());
        self::assertFileExists($trashedPath);
    }

    /** A failed occupant displacement returns the successor and preserves every affected row. */
    #[DataProvider('displacementCases')]
    public function testFailedOccupantDisplacementReturnsTheSuccessor(bool $crossDevice, bool $trackedOccupant): void
    {
        $db = $this->freshDb();
        $itemId = $this->seedChain($db, $this->libraryDir);
        $destination = $this->libraryDir . '/original.mkv';
        $successor = $this->libraryDir . '/successor.mkv';
        $backup = $this->trashDir . '/original.mkv';
        file_put_contents($destination, 'OCCUPANT');
        file_put_contents($successor, 'SUCCESSOR');
        file_put_contents($backup, 'ORIGINAL');
        touch($successor, 1600000000);
        $id = $this->insertFile($db, $itemId, $destination, $this->now, DeleteReason::PROCESSED, $backup);
        $successorId = $this->insertFile($db, $itemId, $successor);
        $occupantId = $trackedOccupant ? $this->insertFile($db, $itemId, $destination) : null;
        $this->seedReplacementEvent($db, $id, $successorId);
        $ids = $occupantId === null ? [$id, $successorId] : [$id, $successorId, $occupantId];
        $before = array_map(fn(int $fileId): array => [
            $this->row($db, $fileId), $this->trashLedgerRow($db, $fileId),
        ], $ids);
        $transfer = $crossDevice
            ? FileTransferFactory::crossDeviceRefusingCopyFrom([$destination])
            : FileTransferFactory::refusingToMoveFrom($destination);

        $result = $this->service($transfer)->restore($id, TrashFolder::of('FileRestoreSystemTask'));

        self::assertSame([true, ResultSubtype::FileSystemFailure], [$result->isFailure(), $result->getSubtype()]);
        self::assertFileExists($successor);
        clearstatcache();
        self::assertSame(['SUCCESSOR', 'OCCUPANT', 'ORIGINAL', 1600000000], [
            file_get_contents($successor), file_get_contents($destination),
            file_get_contents($backup), filemtime($successor),
        ]);
        self::assertSame($before, array_map(fn(int $fileId): array => [
            $this->row($db, $fileId), $this->trashLedgerRow($db, $fileId),
        ], $ids));
        self::assertNull($this->findUnder($this->trashDir, 'SUCCESSOR'));
        self::assertSame(1, $db->querySingle('SELECT COUNT(*) FROM media_file_events'));
    }

    /** @return iterable<string, array{bool, bool}> */
    public static function displacementCases(): iterable
    {
        yield 'same device, untracked occupant' => [false, false];
        yield 'same device, tracked occupant' => [false, true];
        yield 'cross device, untracked occupant' => [true, false];
        yield 'cross device, tracked occupant' => [true, true];
    }

    /** A failed return logs both paths and keeps the displaced bytes available in trash. */
    public function testFailedDisplacementRollbackLogsBothPaths(): void
    {
        $db = $this->freshDb();
        $itemId = $this->seedChain($db, $this->libraryDir);
        $destination = $this->libraryDir . '/original.mkv';
        $successor = $this->libraryDir . '/successor.mkv';
        $backup = $this->trashDir . '/original.mkv';
        $successorTrash = $this->trashDir . '/FileRestoreSystemTask/successor.mkv';
        file_put_contents($destination, 'OCCUPANT');
        file_put_contents($successor, 'SUCCESSOR');
        file_put_contents($backup, 'ORIGINAL');
        $id = $this->insertFile($db, $itemId, $destination, $this->now, DeleteReason::PROCESSED, $backup);
        $successorId = $this->insertFile($db, $itemId, $successor);
        $this->seedReplacementEvent($db, $id, $successorId);
        $before = [$this->row($db, $id), $this->row($db, $successorId)];
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with(
            'Restore failed and a displaced file could not be put back: '
            . 'it is at ' . PathNormalizer::forDisplay($successorTrash) . ' and ' . PathNormalizer::forDisplay($successor) . ' is now empty.',
            'FileRestoreService',
        );

        $result = $this->service(
            FileTransferFactory::crossDeviceRefusingCopyFrom([$destination, $successorTrash]),
            logger: $logger,
        )->restore($id, TrashFolder::of('FileRestoreSystemTask'));

        self::assertSame([true, ResultSubtype::FileSystemFailure], [$result->isFailure(), $result->getSubtype()]);
        self::assertFileDoesNotExist($successor);
        self::assertSame(['SUCCESSOR', 'OCCUPANT', 'ORIGINAL', $before], [
            file_get_contents($successorTrash), file_get_contents($destination), file_get_contents($backup),
            [$this->row($db, $id), $this->row($db, $successorId)],
        ]);
    }

    /** Completion is queued only after the restored bytes, live row and history agree. */
    public function testRestoreQueuesCompletionAfterDiskAndDatabaseCommit(): void
    {
        $db = $this->freshDb();
        $item = $this->seedChain($db, $this->libraryDir);
        $path = $this->libraryDir . '/episode.mkv';
        $trash = $this->trashDir . '/episode.mkv';
        file_put_contents($trash, 'ORIGINAL');
        $id = $this->insertFile($db, $item, $path, $this->now, DeleteReason::TRASHED, $trash);
        $queue = $this->createMock(RestoreCompletionQueue::class);
        $queue->expects(self::once())->method('queue')->with($id, $path)
            ->willReturnCallback(function () use ($db, $id, $path, $trash): Result {
                self::assertSame('ORIGINAL', file_get_contents($path));
                self::assertFileDoesNotExist($trash);
                self::assertNull($this->row($db, $id)['deleted_at']);
                self::assertSame(1, $db->querySingle("SELECT COUNT(*) FROM media_file_events WHERE kind = 'restored'"));
                return Result::successWithInt(42);
            });

        self::assertTrue($this->service(completionQueue: $queue)->restore($id, TrashFolder::of('FileRestoreSystemTask'))->isSuccess());
    }

    /** A queue failure remains visible in the log without undoing a completed restore. */
    public function testCompletionQueueFailureDoesNotFailTheRestore(): void
    {
        $db = $this->freshDb();
        $item = $this->seedChain($db, $this->libraryDir);
        $path = $this->libraryDir . '/episode.mkv';
        $trash = $this->trashDir . '/episode.mkv';
        file_put_contents($trash, 'ORIGINAL');
        $id = $this->insertFile($db, $item, $path, $this->now, DeleteReason::TRASHED, $trash);
        $queue = $this->createMock(RestoreCompletionQueue::class);
        $queue->expects(self::once())->method('queue')->with($id, $path)
            ->willReturn(Result::databaseFailure('Completion queue unavailable.'));
        $logger = new \Tests\Support\Logging\SpyLogger();

        self::assertTrue($this->service(logger: $logger, completionQueue: $queue)->restore($id, TrashFolder::of('FileRestoreSystemTask'))->isSuccess());
        self::assertNull($this->row($db, $id)['deleted_at']);
        self::assertSame('ORIGINAL', file_get_contents($path));
        self::assertStringContainsString('Completion queue unavailable.', json_encode($logger->entries, JSON_THROW_ON_ERROR));
    }

    /** A dry run leaves bytes, ledger and completion queue untouched. */
    public function testDryRunDoesNotRestoreOrQueueCompletion(): void
    {
        $db = $this->freshDb();
        $item = $this->seedChain($db, $this->libraryDir);
        $path = $this->libraryDir . '/episode.mkv';
        $trash = $this->trashDir . '/episode.mkv';
        file_put_contents($trash, 'ORIGINAL');
        $id = $this->insertFile($db, $item, $path, $this->now, DeleteReason::TRASHED, $trash);
        $before = $this->row($db, $id);
        $queue = $this->createMock(RestoreCompletionQueue::class);
        $queue->expects(self::never())->method('queue');

        self::assertTrue($this->service(completionQueue: $queue, dryRun: true)->restore($id, TrashFolder::of('FileRestoreSystemTask'))->isDryRunNoOp());
        self::assertSame($before, $this->row($db, $id));
        self::assertFileDoesNotExist($path);
        self::assertSame('ORIGINAL', file_get_contents($trash));
        self::assertSame(0, $db->querySingle('SELECT COUNT(*) FROM media_file_events'));
    }

    /** A failed move leaves monitoring records held because no completion is queued. */
    public function testFailedRestoreDoesNotQueueCompletion(): void
    {
        $db = $this->freshDb();
        $item = $this->seedChain($db, $this->libraryDir);
        $path = $this->libraryDir . '/episode.mkv';
        $trash = $this->trashDir . '/episode.mkv';
        file_put_contents($trash, 'ORIGINAL');
        $id = $this->insertFile($db, $item, $path, $this->now, DeleteReason::TRASHED, $trash);
        $queue = $this->createMock(RestoreCompletionQueue::class);
        $queue->expects(self::never())->method('queue');

        $result = $this->service(FileTransferFactory::refusingToMoveFrom($trash), completionQueue: $queue)->restore($id, TrashFolder::of('FileRestoreSystemTask'));

        self::assertTrue($result->isFailure());
        self::assertSame($this->now, $this->row($db, $id)['deleted_at']);
        self::assertSame('ORIGINAL', file_get_contents($trash));
    }

    /** The next scan sees a live file with matching size and mtime, so it adds no ledger change. */
    public function testRestoredFileTakesTheNextScansFastPath(): void
    {
        $db = $this->freshDb();
        $item = $this->seedChain($db, $this->libraryDir);
        $path = $this->libraryDir . '/episode.mkv';
        $trash = $this->trashDir . '/episode.mkv';
        file_put_contents($trash, 'ORIGINAL');
        touch($trash, 1600000000);
        $id = $this->insertFile($db, $item, $path, $this->now, DeleteReason::TRASHED, $trash);
        self::assertTrue($this->service()->restore($id, TrashFolder::of('FileRestoreSystemTask'))->isSuccess());
        $logger = self::createStub(LoggerInterface::class);
        $paths = self::createStub(\App\Library\Scanner\ScanTitlePathCache::class);
        $paths->method('resolve')->willReturn($this->libraryDir);
        $classifier = new \App\Library\Scanner\FileChangeClassifier(
            $logger,
            new MediaFileRepository($this->createMainDatabase(), $logger, new SqliteRunnerFactory()),
            $this->lifecycle(),
            self::createStub(\App\Library\Scanner\EdgeHashProcessor::class),
            $paths,
            new ResultHandler($logger),
            new \App\Library\Scanner\DirectoryNameIndex(),
            self::titleMakingFileRule(),
        );

        self::assertSame(\App\Library\Scanner\FileClass::FastPath, $classifier->classify($path)->class);
    }

    /** A scan that read the replacement as changed gave its path a new row, which is still the one to set aside. */
    public function testAReplacementThatChangedOnDiskIsSetAside(): void
    {
        $db = $this->freshDb();
        $item = $this->seedChain($db, $this->libraryDir);
        $trash = $this->trashDir . '/a.avi';
        file_put_contents($trash, 'ORIGINAL');
        $installed = $this->libraryDir . '/a.mkv';
        file_put_contents($installed, 'REWRITTEN');
        $originalId = $this->insertFile($db, $item, $this->libraryDir . '/a.avi', $this->now, DeleteReason::PROCESSED, $trash);
        $firstId = $this->insertFile($db, $item, $installed, $this->now, DeleteReason::CHANGED);
        $this->seedReplacementEvent($db, $originalId, $firstId);
        $liveId = $this->insertFile($db, $item, $installed);

        $result = $this->service()->restore($originalId, TrashFolder::of('FileRestoreSystemTask'));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertFileDoesNotExist($installed);
        self::assertSame(DeleteReason::ROLLED_BACK, $this->row($db, $liveId)['deleted_reason']);
    }

    /**
     * A restore whose walk reaches a row a scan ended as changed, and cannot read which row lists
     * that path now, moves nothing, because the live file there would stay beside the version
     * put back.
     */
    public function testARestoreThatCannotReadTheRowAfterAChangeMovesNothing(): void
    {
        $db = $this->freshDb();
        $item = $this->seedChain($db, $this->libraryDir);
        $trash = $this->trashDir . '/a.avi';
        file_put_contents($trash, 'ORIGINAL');
        $installed = $this->libraryDir . '/a.mkv';
        file_put_contents($installed, 'REWRITTEN');
        $originalId = $this->insertFile($db, $item, $this->libraryDir . '/a.avi', $this->now, DeleteReason::PROCESSED, $trash);
        $firstId = $this->insertFile($db, $item, $installed, $this->now, DeleteReason::CHANGED);
        $this->seedReplacementEvent($db, $originalId, $firstId);
        $liveId = $this->insertFile($db, $item, $installed);
        // A real repository whose read of a row by its path alone gets no answer.
        $files = $this->getMockBuilder(MediaFileRepository::class)
            ->setConstructorArgs([$this->createMainDatabase(), self::createStub(LoggerInterface::class), new SqliteRunnerFactory()])
            ->onlyMethods(['findMediaFileIdentityByPath'])
            ->getMock();
        $files->expects(self::atLeastOnce())->method('findMediaFileIdentityByPath')->willReturn(FileRowLookup::failed());

        $result = $this->service(files: $files)->restore($originalId, TrashFolder::of('FileRestoreSystemTask'));

        self::assertSame(
            [true, 'REWRITTEN', 'ORIGINAL', null],
            [$result->isDatabaseFailure(), file_get_contents($installed), file_get_contents($trash), $this->row($db, $liveId)['deleted_at']],
            $result->getMessage(),
        );
    }

    /** The walk goes on past a changed row, to a version a later task installed under another name. */
    public function testAVersionInstalledAfterAChangeOnDiskIsSetAside(): void
    {
        $db = $this->freshDb();
        $item = $this->seedChain($db, $this->libraryDir);
        $trash = $this->trashDir . '/a.avi';
        file_put_contents($trash, 'ORIGINAL');
        $latest = $this->libraryDir . '/a [CMv2].mkv';
        file_put_contents($latest, 'LATEST');
        $originalId = $this->insertFile($db, $item, $this->libraryDir . '/a.avi', $this->now, DeleteReason::PROCESSED, $trash);
        $firstId = $this->insertFile($db, $item, $this->libraryDir . '/a.mkv', $this->now, DeleteReason::CHANGED);
        $secondId = $this->insertFile($db, $item, $this->libraryDir . '/a.mkv', $this->now, DeleteReason::PROCESSED);
        $latestId = $this->insertFile($db, $item, $latest);
        $this->seedReplacementEvent($db, $originalId, $firstId);
        $this->seedReplacementEvent($db, $secondId, $latestId);

        $result = $this->service()->restore($originalId, TrashFolder::of('FileRestoreSystemTask'));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertFileDoesNotExist($latest);
        self::assertSame(DeleteReason::ROLLED_BACK, $this->row($db, $latestId)['deleted_reason']);
    }

    /** An install dates the copy it trashes to that moment, and the next scan must still know the file. */
    public function testARestoredOriginalTakesItsRecordedTimeBack(): void
    {
        [$id, $path] = $this->trashedWithNewTime('ORIGINAL');

        self::assertTrue($this->service()->restore($id, TrashFolder::of('FileRestoreSystemTask'))->isSuccess());

        clearstatcache(true, $path);
        self::assertSame(1600000000, filemtime($path));
    }

    /** Other bytes of the same size are a changed file, which the next scan must read. */
    public function testARestoredFileOfOtherBytesKeepsItsTime(): void
    {
        [$id, $path] = $this->trashedWithNewTime('REPLACED');

        self::assertTrue($this->service()->restore($id, TrashFolder::of('FileRestoreSystemTask'))->isSuccess());

        clearstatcache(true, $path);
        self::assertSame(1700000000, filemtime($path));
    }

    /**
     * A row that records the eight bytes `ORIGINAL` from 1600000000, and a trash copy dated
     * 1700000000 that holds `$bytes`.
     *
     * @return array{int, string}
     */
    private function trashedWithNewTime(string $bytes): array
    {
        $db = $this->freshDb();
        $item = $this->seedChain($db, $this->libraryDir);
        $path = $this->libraryDir . '/episode.mkv';
        $trash = $this->trashDir . '/episode.mkv';
        file_put_contents($trash, 'ORIGINAL');
        $hash = (new \App\Library\Scanner\EdgeHashProcessor(self::createStub(LoggerInterface::class)))->calculate($trash);
        self::assertTrue($hash->isSuccess());
        touch($trash, 1600000000);
        $id = $this->insertFile($db, $item, $path, $this->now, DeleteReason::PROCESSED, $trash);
        $set = $db->prepare('UPDATE media_files SET edge_hash = :hash WHERE id = :id');
        self::assertNotFalse($set);
        $set->bindValue(':hash', $hash->getValue(), SQLITE3_BLOB);
        $set->bindValue(':id', $id, SQLITE3_INTEGER);
        self::assertNotFalse($set->execute());
        file_put_contents($trash, $bytes);
        touch($trash, 1700000000);

        return [$id, $path];
    }

    // Harness

    private function service(
        ?FileTransfer $fileTransfer = null,
        ?WritePolicy $writePolicy = null,
        ?LoggerInterface $logger = null,
        ?RestoreCompletionQueue $completionQueue = null,
        bool $dryRun = false,
        ?MediaFileRepository $files = null,
    ): FileRestoreService {
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->tempDir);
        $config->method('getTrashDir')->willReturn($this->trashDir);

        $logger ??= self::createStub(LoggerInterface::class);
        $resultHandler = new ResultHandler($logger);

        $cleaner = self::createStub(RegenerableFileDataCleaner::class);
        $cleaner->method('purgeReplaced')->willReturn(Result::success());

        $mainDatabase = $this->createMainDatabase();
        $runnerFactory = new SqliteRunnerFactory();

        // A real TrashPathProvider needs the title-path machinery; the destination for a
        // displaced file only has to be somewhere under the trash dir, so a stub that
        // mirrors the real "trash root + basename, made unique" shape is enough here and
        // keeps the test about restore rather than about path construction
        // (TrashPathProviderTest pins that).
        $trashPathProvider = self::createStub(TrashPathProvider::class);
        $trashPathProvider->method('decidingFolder')->willReturn($this->trashDir);
        $trashPathProvider->method('getTrashFile')->willReturnCallback(function (string $path, TrashFolder $folder): Result {
            $destination = $this->trashDir . '/' . $folder->name . '/' . basename($path);
            @mkdir(dirname($destination), 0777, true);
            for ($i = 1; file_exists($destination); $i++) {
                $destination = $this->trashDir . '/' . $folder->name . '/' . $i . '-' . basename($path);
            }
            return Result::successWithString($destination);
        });

        if ($completionQueue === null) {
            $completionQueue = self::createStub(RestoreCompletionQueue::class);
            $completionQueue->method('queue')->willReturn(Result::successWithInt(42));
        }
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('isDryRun')->willReturn($dryRun);

        return new FileRestoreService(
            $files ?? new MediaFileRepository($mainDatabase, $logger, $runnerFactory),
            new MediaFileLifecycleRepository(
                $mainDatabase,
                $logger,
                $runnerFactory,
                $this->writeTransaction($mainDatabase, $logger, $runnerFactory),
                new MediaFileRepository($mainDatabase, $logger, $runnerFactory),
            ),
            new MediaFileEventRepository($mainDatabase, $runnerFactory, $logger),
            new TrashSourceResolver($logger, \Tests\Support\TrashLocationsFactory::forConfig($config)),
            $trashPathProvider,
            $cleaner,
            self::createStub(MediaInfoService::class),
            $fileTransfer ?? FileTransferFactory::sameDevice(),
            $writePolicy ?? FixedWritePolicy::readAndWrite(),
            $resultHandler,
            $logger,
            $completionQueue,
            $runOptions,
            $this->history,
            new \App\Library\Scanner\EdgeHashFiller(
                new \App\Library\Scanner\EdgeHashProcessor($logger),
                $this->lifecycle(),
                $resultHandler,
            ),
            $this->titleTagPolicies ?? TitleTagPolicyFixture::unprotected(),
            self::noJoinedSubtitle(),
            new EdgeHashReader(new \App\Library\Scanner\EdgeHashProcessor($logger), $resultHandler),
            $this->nfoFiles ?? self::createStub(\App\Library\Restore\RestoredNfoFiles::class),
            $this->waitingOutputs ?? self::createStub(WaitingOutputs::class),
            new \App\Library\Files\LiveFileFinder($files ?? new MediaFileRepository($mainDatabase, $logger, $runnerFactory), new MediaFileEventRepository($mainDatabase, $runnerFactory, $logger), $logger),
            embeddedTrackChecks: $this->trackChecks,
            mediaInfo: $this->mediaInfo,
        );
    }

    /** The lifecycle repository the reconciler's lineage write goes through. */
    private function lifecycle(): MediaFileLifecycleRepository
    {
        $logger = self::createStub(LoggerInterface::class);
        $mainDatabase = $this->createMainDatabase();
        $runnerFactory = new SqliteRunnerFactory();

        return new MediaFileLifecycleRepository(
            $mainDatabase,
            $logger,
            $runnerFactory,
            $this->writeTransaction($mainDatabase, $logger, $runnerFactory),
            new MediaFileRepository($mainDatabase, $logger, $runnerFactory),
        );
    }

    /** The installer for its in-place record, which reads nothing but the dry-run flag. */
    private function inPlaceInstaller(): FileInstaller
    {
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('isDryRun')->willReturn(false);
        $logger = self::createStub(LoggerInterface::class);

        return new FileInstaller(
            FileTransferFactory::sidecarFiles(),
            self::createStub(TrashPathProvider::class),
            self::createStub(VersionTagEditor::class),
            self::createStub(VersionTagStyleFactory::class),
            $runOptions,
            $logger,
            new ResultHandler($logger),
            FileTransferFactory::sameDevice(),
            OutputTempPaths::alwaysReturning('unused'),
            FixedLongNameConfig::policy(),
        );
    }

    private function freshDb(): SqliteConnection
    {
        $db = $this->createMainDatabase()->getDb();

        $taskDb = self::createStub(RuntimeDatabase::class);
        $taskDb->method('ensureAttached')->willReturn(Result::success('attached.', LogLevel::Debug)->withCategory('RuntimeDatabase'));
        $cacheDb = self::createStub(CacheSchema::class);
        $cacheDb->method('ensure')->willReturn(Result::success('ensured.', LogLevel::Debug)->withCategory('CacheSchema'));

        (new SchemaMigrator(
            new \App\Core\Utils\SystemMonotonicClock(),
            $this->createMainDatabase(),
            self::createStub(LoggerInterface::class),
            $taskDb,
            $cacheDb,
            MigrationStates::temporary(),
            MigrationStates::temporaryLock(),
        ))->migrate();

        return $db;
    }

    private function createMainDatabase(): MainDatabase
    {
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->tempDir);


        return new MainDatabase(new \App\Core\Utils\SystemMonotonicClock(), $config, self::createStub(LoggerInterface::class));
    }

    private function writeTransaction(MainDatabase $db, LoggerInterface $logger, SqliteRunnerFactory $factory): MediaWriteTransaction
    {
        $cache = self::createStub(VersionedCache::class);
        $cache->method('bump')->willReturn(Result::success());
        return new MediaWriteTransaction($db, $logger, $factory);
    }

    private function seedChain(SqliteConnection $db, string $titlePath): int
    {
        $stmt = $db->prepare('INSERT INTO media_titles (title, title_path, created_at, updated_at) VALUES (:t, :p, :n, :n)');
        self::assertNotFalse($stmt);
        $stmt->bindValue(':t', 'Show', SQLITE3_TEXT);
        $stmt->bindValue(':p', $titlePath, SQLITE3_TEXT);
        $stmt->bindValue(':n', $this->now, SQLITE3_TEXT);
        self::assertNotFalse($stmt->execute());
        $titleId = (int) $db->lastInsertRowID();

        $db->exec(
            "INSERT INTO media_items (media_title_id, created_at, updated_at)
             VALUES ({$titleId}, '{$this->now}', '{$this->now}')",
        );

        return (int) $db->lastInsertRowID();
    }

    private function insertFile(
        SqliteConnection $db,
        int     $itemId,
        string  $path,
        ?string $deletedAt = null,
        ?string $reason = null,
        ?string $trashedPath = null,
    ): int {
        $stmt = $db->prepare(
            'INSERT INTO media_files
                (media_item_id, library_id, file_path, filename, file_extension, file_size,
                 edge_hash, file_mtime, created_at, deleted_at, deleted_reason)
             VALUES (:item, NULL, :path, :fn, :ext, :size, NULL, :mtime, :now, :del, :reason)',
        );
        self::assertNotFalse($stmt);
        // A row records the stats of the bytes it names, which a trashed row's bytes still carry.
        // The device spelling, because a share path past MAX_PATH answers no plain call.
        $bytes = WindowsLongPath::forPhp($trashedPath ?? $path);
        clearstatcache(true, $bytes);
        $stmt->bindValue(':size', is_file($bytes) ? (int) filesize($bytes) : 0, SQLITE3_INTEGER);
        $stmt->bindValue(':mtime', is_file($bytes) ? (int) filemtime($bytes) : 0, SQLITE3_INTEGER);
        $stmt->bindValue(':item', $itemId, SQLITE3_INTEGER);
        $stmt->bindValue(':path', $path, SQLITE3_TEXT);
        $stmt->bindValue(':fn', basename($path), SQLITE3_TEXT);
        $stmt->bindValue(':ext', strtolower((string) pathinfo($path, PATHINFO_EXTENSION)), SQLITE3_TEXT);
        $stmt->bindValue(':now', $this->now, SQLITE3_TEXT);
        $stmt->bindValue(':del', $deletedAt, $deletedAt === null ? SQLITE3_NULL : SQLITE3_TEXT);
        $stmt->bindValue(':reason', $reason, $reason === null ? SQLITE3_NULL : SQLITE3_TEXT);
        self::assertNotFalse($stmt->execute());

        $id = (int) $db->lastInsertRowID();

        // The trash location is a side-table fact since v41. Media_files stays slim.
        if ($trashedPath !== null) {
            $trashStmt = $db->prepare('INSERT INTO media_file_trash_entries (media_file_id, trashed_path) VALUES (:id, :trash)');
            self::assertNotFalse($trashStmt);
            $trashStmt->bindValue(':id', $id, SQLITE3_INTEGER);
            $trashStmt->bindValue(':trash', $trashedPath, SQLITE3_TEXT);
            self::assertNotFalse($trashStmt->execute());
        }

        return $id;
    }

    /**
     * The durable old-to-new edge a real run writes via TaskRunHistory when a task installs
     * a replacement. The restore path finds the successor through this log, not by path,
     * because a rename leaves the replacement at a different filename entirely.
     */
    private function seedReplacementEvent(SqliteConnection $db, int $oldId, int $newId): void
    {
        self::assertTrue($db->exec("INSERT OR IGNORE INTO jobs (id, task_key) VALUES (1, '" . TaskKeys::of(FixSubtitleFiles::class) . "')"));
        $stmt = $db->prepare(
            "INSERT INTO media_file_events (media_file_id, new_media_file_id, job_id, task_key, kind, created_at)
             VALUES (:old, :new, 1, '" . TaskKeys::of(FixSubtitleFiles::class) . "', 'changed', :now)",
        );
        self::assertNotFalse($stmt);
        $stmt->bindValue(':old', $oldId, SQLITE3_INTEGER);
        $stmt->bindValue(':new', $newId, SQLITE3_INTEGER);
        $stmt->bindValue(':now', $this->now, SQLITE3_TEXT);
        self::assertNotFalse($stmt->execute());
    }

    /**
     * The row as callers see it: the backbone columns plus the trash location joined
     * in from `media_file_trash_entries` (a side table since v41), so the assertions read the
     * same `trashed_path` key the production queries expose.
     *
     * `AND mft.deleted_at IS NULL` is part of "as callers see it", not a convenience: a
     * ledger row now outlives the copy it points at (v71), so every production query that
     * offers a restore or a trashed-copy preview carries this guard. Dropping it here
     * would make the assertions read a `trashed_path` no caller can ever see.
     *
     * @return array<string, mixed>
     */
    private function row(SqliteConnection $db, int $id): array
    {
        $result = $db->query(
            'SELECT mf.*, mft.trashed_path
             FROM media_files mf
             LEFT JOIN media_file_trash_entries mft ON mft.media_file_id = mf.id AND mft.deleted_at IS NULL
             WHERE mf.id = ' . $id,
        );
        self::assertNotFalse($result);
        $row = $result->fetchArray(SQLITE3_ASSOC);
        self::assertIsArray($row);

        return $row;
    }

    /**
     * The durable ledger row for a media file, unguarded. The one read that deliberately
     * sees removed rows, the way Settings / Trash does.
     *
     * @return array<string, mixed>|null
     */
    private function trashLedgerRow(SqliteConnection $db, int $id): ?array
    {
        $result = $db->query(
            'SELECT trashed_path, deleted_at, deleted_reason
             FROM media_file_trash_entries WHERE media_file_id = ' . $id,
        );
        self::assertNotFalse($result);
        $row = $result->fetchArray(SQLITE3_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** The first file under $root whose contents equal $contents, or null. */
    private function findUnder(string $root, string $contents): ?string
    {
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::LEAVES_ONLY,
        );
        foreach ($iterator as $entry) {
            /** @var \SplFileInfo $entry */
            if ($entry->isFile() && file_get_contents($entry->getPathname()) === $contents) {
                return $entry->getPathname();
            }
        }

        return null;
    }

    private static function noJoinedSubtitle(): RestoredSidecars
    {
        $sidecars = self::createStub(RestoredSidecars::class);
        $sidecars->method('joinedFrom')->willReturnCallback(static fn(): mixed => FileLookup::found(null));

        return $sidecars;
    }
}
