<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileLifecycleRepository;
use App\Library\Files\MediaFileRepository;
use App\Library\Scanner\DirectoryNameIndex;
use App\Library\Scanner\EdgeHashFiller;
use App\Library\Scanner\EdgeHashFillPass;
use App\Library\Scanner\EdgeHashProcessor;
use App\Library\Scanner\FileChangeClassifier;
use App\Library\Scanner\FileClass;
use App\Library\Scanner\LiveFileSnapshot;
use App\Library\Scanner\LiveFileSnapshotBuilder;
use App\Library\Scanner\ScanTitlePathCache;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Files\FileLookup;
use Tests\Support\Files\FileRowLookup;
use Tests\Support\Files\UnreadableMediaFiles;
use Tests\Support\Library\BuildsTitleMakingFileRules;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * FileChangeClassifier is the pure reconciliation decision: given a file on disk and the
 * live DB snapshot, it decides what happened to that file since the last scan. Fast-path
 * (unchanged), restored, relinked, renamed, moved, or new, and returns a value object.
 *
 * Two things are load-bearing and pinned here. First, each branch and its boundary: the
 * renamed/moved split hinges on same-vs-different directory; the edge-hash mismatch and
 * still-existing-source guards both fall back to "new" rather than risk a wrong relink.
 * Second, the identity invariant, classification is PURE: it only READS the repository
 * and never calls softDeleteFile()/relinkMediaFileItem(). A scan can never purge media
 * identity from here because this class emits no mutation at all; it hands a verdict to the
 * caller, which owns every write.
 */
#[AllowMockObjectsWithoutExpectations]
final class FileChangeClassifierTest extends TestCase
{
    use BuildsTitleMakingFileRules;

    use CreatesTemporaryDirectories;
    use UnreadableMediaFiles;

    /** The edge hash the file reads as, unless a test sets another. */
    private const string HASH = 'edgehashvalue';

    /** @var Result<string> */
    private Result $hash;
    private string $tempDir;
    private string $file;
    private int $size;
    private int $mtime;

    /** @var Result<array<string, mixed>|null> The row a replaced file of the same bytes had. */
    private Result $replaced;

    /** @var MediaFileRepository&MockObject */
    private MediaFileRepository $repo;
    /** @var MediaFileLifecycleRepository&MockObject */
    private MediaFileLifecycleRepository $lifecycleRepo;
    /** @var EdgeHashProcessor&Stub */
    private EdgeHashProcessor $edgeHash;
    /** @var ScanTitlePathCache&Stub */
    private ScanTitlePathCache $titlePathCache;
    /**
     * The logger behind a REAL ResultHandler, not a mocked handler.
     *
     * A mocked handler would prove only that log() was called; the thing worth pinning is
     * that an unhashable file lands in the log at WARNING. The processor mints its
     * failures at that level deliberately, and a revert to the factory default Error would
     * put a per-file error line in front of the user for a supported degradation.
     *
     * @var LoggerInterface&MockObject
     */
    private LoggerInterface $resultLogger;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('file-change-classifier');
        $this->file = $this->tempDir . '/S01E01.mkv';
        file_put_contents($this->file, str_repeat('x', 2048));
        $this->size = (int) filesize($this->file);
        $this->mtime = (int) filemtime($this->file);

        $this->replaced = Result::success();
        $this->repo = $this->createMock(MediaFileRepository::class);
        $this->repo->method('findReplacedFileByEdgeHashAndSize')->willReturnCallback(fn(): Result => $this->replaced);
        $this->lifecycleRepo = $this->createMock(MediaFileLifecycleRepository::class);
        $this->hash = Result::successWithString(self::HASH);
        $this->edgeHash = self::createStub(EdgeHashProcessor::class);
        $this->edgeHash->method('calculate')->willReturnCallback(fn(): Result => $this->hash);
        $this->resultLogger = $this->createMock(LoggerInterface::class);
        $this->titlePathCache = self::createStub(ScanTitlePathCache::class);
        $this->titlePathCache->method('resolve')->willReturn($this->tempDir);

        // The identity invariant, asserted on EVERY classification: the classifier never
        // deletes or relinks. Those are the caller's writes, gated by user confirmation.
        $this->lifecycleRepo->expects($this->never())->method('softDeleteFile');
        $this->lifecycleRepo->expects($this->never())->method('relinkMediaFileItem');
    }

    protected function tearDown(): void
    {
        // Sweep the whole directory rather than the one fixture: a case that writes a second
        // file would otherwise leave rmdir() failing silently and the temp dir behind, once
        // per run, forever.
    }

    private function classifier(?MediaFileRepository $repo = null, ?\App\Library\Rename\UnfinishedTradeFiles $trades = null): FileChangeClassifier
    {
        return new FileChangeClassifier(
            self::createStub(LoggerInterface::class),
            $repo ?? $this->repo,
            $this->lifecycleRepo,
            $this->edgeHash,
            $this->titlePathCache,
            new ResultHandler($this->resultLogger),
            new DirectoryNameIndex(),
            self::titleMakingFileRule(),
            $trades,
        );
    }

    /** A file met at the path of another one while the two trade file names is not read, restored, or registered, and one that left after the walk is not reported. */
    public function testAFileOfAnUnfinishedTradeIsLeftAsItIs(): void
    {
        $owed = new \Tests\Support\Library\OwedNameTradesFactory();
        $gone = $this->tempDir . '/S01E02.mkv';
        self::assertTrue($owed->repository->write([
            new \App\Library\Rename\NameTradeMember($this->file, $gone),
            new \App\Library\Rename\NameTradeMember($gone, $this->file),
        ], new \App\Core\Process\ProcessIdentity(42, 'mark'), 1)->isSuccess());
        $this->repo->expects($this->never())->method('findLiveFileByPath');
        $this->lifecycleRepo->expects($this->never())->method('tryRestoreDeletedFile');
        $classifier = $this->classifier(trades: $owed->files());

        self::assertSame([FileClass::InTrade, FileClass::InTrade], [$classifier->classify($this->file)->class, $classifier->classify($gone)->class]);
    }

    #[DataProvider('relocationHashes')]
    public function testRelocationRequiresTwoEqualEdgeHashes(bool $moved, ?string $storedHash): void
    {
        $this->lifecycleRepo->method('tryRestoreDeletedFile')->willReturn(Result::success());
        $this->repo->method('findLiveFileByPath')->willReturn(FileRowLookup::found(null));
        $oldPath = $this->tempDir . ($moved ? '/old-folder/old.mkv' : '/old.mkv');
        $this->hash = Result::successWithString('same-content');
        $this->repo->method('findLiveFileCandidatesByEdgeHashAndSize')->willReturn(Result::successWithArray([[
            'media_file_id' => 9,
            'file_path' => $oldPath,
            'edge_hash' => $storedHash,
        ]]));

        $classification = $this->classifier()->classify($this->file);

        self::assertSame($storedHash === null ? FileClass::New : ($moved ? FileClass::Moved : FileClass::Renamed), $classification->class);
        self::assertSame($storedHash === null ? null : 9, $classification->matchedLive['media_file_id'] ?? null);
    }

    /** @return iterable<string, array{bool, ?string}> */
    public static function relocationHashes(): iterable
    {
        yield 'rename with matching hash' => [false, 'same-content'];
        yield 'move with matching hash' => [true, 'same-content'];
        yield 'rename with missing hash' => [false, null];
        yield 'move with missing hash' => [true, null];
    }

    /** A Unicode case rename preserves the source identity on a case-folding filesystem. */
    public function testAUnicodeCaseRenameUsesTheDirectoryListing(): void
    {
        $this->lifecycleRepo->method('tryRestoreDeletedFile')->willReturn(Result::success());
        $this->repo->method('findLiveFileByPath')->willReturn(FileRowLookup::found(null));
        $path = $this->tempDir . '/épisode.mkv';
        $oldPath = $this->tempDir . '/ÉPISODE.mkv';
        file_put_contents($path, 'content');
        if (!file_exists($oldPath)) {
            self::markTestSkipped('This filesystem keeps Unicode case spellings distinct.');
        }
        $this->repo->method('findLiveFileCandidatesByEdgeHashAndSize')->willReturn(Result::successWithArray([[
            'media_file_id' => 9, 'edge_hash' => self::HASH, 'file_path' => $oldPath,
        ]]));

        $classification = $this->classifier()->classify($path);

        self::assertSame(FileClass::Renamed, $classification->class);
        self::assertSame(9, $classification->matchedLive['media_file_id'] ?? null);
    }

    public function testAnUnreadableFileClassifiesAsUnreadableWithoutTouchingTheRepo(): void
    {
        $this->repo->expects($this->never())->method('findLiveFileByPath');

        $classification = $this->classifier()->classify(
            $this->tempDir . '/does-not-exist.mkv',
        );

        self::assertSame(FileClass::Unreadable, $classification->class);
        self::assertNull($classification->scannedFile);
    }

    /** Windows stats a symbolic link whose target is gone as an empty file, which is no file at all. */
    public function testASymbolicLinkWhoseTargetIsGoneClassifiesAsUnreadable(): void
    {
        $target = $this->tempDir . '/target.mkv';
        $link = $this->tempDir . '/link.mkv';
        file_put_contents($target, 'x');
        if (!@symlink($target, $link)) {
            self::markTestSkipped('Cannot create a file symlink here.');
        }
        unlink($target);
        $this->repo->expects($this->never())->method('findLiveFileByPath');

        $classification = $this->classifier()->classify($link);

        self::assertSame(FileClass::Unreadable, $classification->class);
        self::assertStringContainsString('symbolic link to', FileChangeClassifier::statFailureReason($link));
        unlink($link);
    }

    public function testAnUnchangedFileHitsTheSnapshotFastPath(): void
    {
        // A live row whose path, size, mtime and title_path all match the file on disk.
        // The in-memory fast path that spares a per-file DB round-trip.
        $builder = new LiveFileSnapshotBuilder();
        $builder->add($this->file, 7, $this->size, $this->mtime, $this->tempDir);
        $snapshot = $builder->build();

        $classification = $this->classifier()->classify($this->file, $snapshot);

        self::assertSame(FileClass::FastPath, $classification->class);
    }

    /** @return iterable<string, array{bool, string, FileClass}> */
    public static function replacementsInPlace(): iterable
    {
        yield 'named by an event, new content' => [true, 'the old content', FileClass::Changed];
        yield 'named by an event, the same content' => [true, self::HASH, FileClass::FastPath];
        yield 'not named, new content' => [false, 'the old content', FileClass::FastPath];
    }

    /**
     * A file replaced by one of the same size within the same second keeps its row's size and
     * time. One a watcher's events named has its edge hash read, and new content is a new version.
     */
    #[DataProvider('replacementsInPlace')]
    public function testAFileAnEventNamedIsReadForANewVersionOfTheSameSizeAndTime(bool $named, string $storedHash, FileClass $expected): void
    {
        $this->repo->method('findLiveFileCandidatesByEdgeHashAndSize')->willReturn(Result::successWithArray([]));
        $builder = new LiveFileSnapshotBuilder();
        $builder->add($this->file, 7, $this->size, $this->mtime, $this->tempDir);
        $this->repo->method('findLiveFileByPath')->willReturn(FileRowLookup::found(['media_file_id' => 7, 'file_path' => $this->file]));
        $this->repo->method('findFileById')->willReturn(FileLookup::found(new \App\Library\Models\MediaFile(7, 3, 1, $this->file, 'S01E01.mkv', 'mkv', $this->size, $storedHash, $this->mtime, null, null, '2026-01-01 00:00:00')));

        $classification = $this->classifier()->classify($this->file, $builder->build(), $this->fills(), $named);

        self::assertSame($expected, $classification->class);
        if ($expected === FileClass::Changed) {
            self::assertSame(self::HASH, $classification->scannedFile?->edgeHash, 'The new version carries the hash just read.');
            self::assertSame(7, $classification->matchedLive['media_file_id'] ?? null);
        }
    }

    /** An unchanged file with no edge hash has it filled and stays a fast path hit. */
    public function testAnUnchangedFilesEmptyEdgeHashIsFilled(): void
    {
        $this->lifecycleRepo->expects($this->once())->method('fillEmptyEdgeHash')
            ->with(7, $this->size, $this->mtime, self::HASH)->willReturn(Result::successWithInt(1));

        $classification = $this->classifier()->classify($this->file, $this->snapshotWithoutHash(), $this->fills());

        self::assertSame(FileClass::FastPath, $classification->class);
    }

    /** A stored hash is never read for again. */
    public function testAnUnchangedFileWithAnEdgeHashIsNotRead(): void
    {
        $builder = new LiveFileSnapshotBuilder();
        $builder->add($this->file, 7, $this->size, $this->mtime, $this->tempDir);
        $this->edgeHash = $this->createMock(EdgeHashProcessor::class);
        $this->edgeHash->expects($this->never())->method('calculate');
        $this->lifecycleRepo->expects($this->never())->method('fillEmptyEdgeHash');

        self::assertSame(FileClass::FastPath, $this->classifier()->classify($this->file, $builder->build(), $this->fills())->class);
    }

    /** A file that cannot be read is still an unchanged one. */
    public function testAnUnchangedFileThatCannotBeReadStaysUnchanged(): void
    {
        $this->hash = Result::fileSystemFailure('refused', LogLevel::Warning);
        $this->lifecycleRepo->expects($this->never())->method('fillEmptyEdgeHash');

        self::assertSame(FileClass::FastPath, $this->classifier()->classify($this->file, $this->snapshotWithoutHash(), $this->fills())->class);
    }

    /** A file that changes while its hash is read is the changed file it would have been. */
    public function testAFileThatChangesWhileItsHashIsReadClassifiesAsChanged(): void
    {
        $this->repo->method('findLiveFileCandidatesByEdgeHashAndSize')->willReturn(Result::successWithArray([]));
        $this->repo->method('findLiveFileByPath')->willReturn(FileRowLookup::found([
            'media_file_id' => 7,
            'file_path'     => $this->file,
            'file_size'     => $this->size,
            'file_mtime'    => $this->mtime,
        ]));
        $this->edgeHash = self::createStub(EdgeHashProcessor::class);
        $this->edgeHash->method('calculate')->willReturnCallback(function (): Result {
            file_put_contents($this->file, 'shorter');

            return $this->hash;
        });
        $this->lifecycleRepo->expects($this->never())->method('fillEmptyEdgeHash');

        $classification = $this->classifier()->classify($this->file, $this->snapshotWithoutHash(), $this->fills());

        self::assertSame(FileClass::Changed, $classification->class);
        self::assertSame(7, $classification->scannedFile?->fileSize, 'the size of the new bytes');
        self::assertSame(self::HASH, $classification->scannedFile->edgeHash);
    }

    /** A file removed while its hash is read is one the scan could not stat. */
    public function testAFileRemovedWhileItsHashIsReadClassifiesAsUnreadable(): void
    {
        $this->edgeHash = self::createStub(EdgeHashProcessor::class);
        $this->edgeHash->method('calculate')->willReturnCallback(function (): Result {
            unlink($this->file);

            return Result::fileSystemFailure('gone', LogLevel::Warning);
        });

        self::assertSame(FileClass::Unreadable, $this->classifier()->classify($this->file, $this->snapshotWithoutHash(), $this->fills())->class);
    }

    /** A relinked file keeps its row, so its empty hash is filled too, and a stored one is not read for. */
    #[DataProvider('storedHashes')]
    public function testARelinkedFileIsReadOnlyWhenItsRowHasNoEdgeHash(?string $stored): void
    {
        $this->repo->method('hasLiveExactPathSizeMtime')->willReturn(false);
        $this->repo->method('findLiveFileByPath')->willReturn(FileRowLookup::found([
            'media_file_id' => 7,
            'file_path'     => $this->file,
            'file_size'     => $this->size,
            'file_mtime'    => $this->mtime,
        ]));
        $this->repo->method('findFileById')->willReturn(FileLookup::found(\App\Library\Models\MediaFile::fromRow([
            'id' => 7, 'media_item_id' => 1, 'file_path' => $this->file, 'edge_hash' => $stored,
        ])));
        $this->edgeHash = $this->createMock(EdgeHashProcessor::class);
        $this->edgeHash->expects($stored === null ? $this->once() : $this->never())->method('calculate')->willReturn($this->hash);
        $this->lifecycleRepo->expects($stored === null ? $this->once() : $this->never())->method('fillEmptyEdgeHash')
            ->with(7, $this->size, $this->mtime, self::HASH)->willReturn(Result::successWithInt(1));

        self::assertSame(FileClass::Relinked, $this->classifier()->classify($this->file, null, $this->fills())->class);
    }

    /** A file that changes while its relinked row's hash is read is a changed file. */
    public function testARelinkedFileThatChangesWhileItsHashIsReadClassifiesAsChanged(): void
    {
        $this->repo->method('findLiveFileCandidatesByEdgeHashAndSize')->willReturn(Result::successWithArray([]));
        $this->repo->method('hasLiveExactPathSizeMtime')->willReturn(false);
        $this->repo->method('findLiveFileByPath')->willReturn(FileRowLookup::found([
            'media_file_id' => 7,
            'file_path'     => $this->file,
            'file_size'     => $this->size,
            'file_mtime'    => $this->mtime,
        ]));
        $this->repo->method('findFileById')->willReturn(FileLookup::found(\App\Library\Models\MediaFile::fromRow([
            'id' => 7, 'media_item_id' => 1, 'file_path' => $this->file, 'edge_hash' => null,
        ])));
        $this->edgeHash = self::createStub(EdgeHashProcessor::class);
        $this->edgeHash->method('calculate')->willReturnCallback(function (): Result {
            file_put_contents($this->file, 'shorter');

            return $this->hash;
        });
        $this->lifecycleRepo->expects($this->never())->method('fillEmptyEdgeHash');

        self::assertSame(FileClass::Changed, $this->classifier()->classify($this->file, null, $this->fills())->class);
    }

    /** @return iterable<string, array{?string}> */
    public static function storedHashes(): iterable
    {
        yield 'no hash' => [null];
        yield 'a stored hash' => ['stored'];
    }

    private function snapshotWithoutHash(): LiveFileSnapshot
    {
        $builder = new LiveFileSnapshotBuilder();
        $builder->add($this->file, 7, $this->size, $this->mtime, $this->tempDir, false);

        return $builder->build();
    }

    private function fills(): EdgeHashFillPass
    {
        return new EdgeHashFillPass(new EdgeHashFiller($this->edgeHash, $this->lifecycleRepo, new ResultHandler($this->resultLogger)), new SettableMonotonicClock());
    }

    public function testWithNoSnapshotTheFastPathFallsBackToTheIndexedRepoCheck(): void
    {
        $this->repo->method('hasLiveExactPathSizeMtime')->willReturn(true);

        $classification = $this->classifier()->classify($this->file);

        self::assertSame(FileClass::FastPath, $classification->class);
    }

    /**
     * A file whose row the database did not answer about is left for the next scan, because
     * classifying it as new would register it again beside its own row.
     */
    public function testAFileWhoseRowReadFailsIsLeftUnanswered(): void
    {
        $classification = $this->classifier($this->unreadableMediaFiles($this->createTemporaryDirectory('classifier-unread')))->classify($this->file);

        self::assertSame(['unanswered', null], [$classification->class->value, $classification->matchedLive]);
    }

    public function testAFileUnknownToTheDatabaseClassifiesAsNew(): void
    {
        $this->lifecycleRepo->method('tryRestoreDeletedFile')->willReturn(Result::success());
        $this->repo->method('hasLiveExactPathSizeMtime')->willReturn(false);
        $this->repo->method('findLiveFileByPath')->willReturn(FileRowLookup::found(null));
        $this->repo->method('findLiveFileCandidatesByEdgeHashAndSize')->willReturn(Result::successWithArray([]));

        $classification = $this->classifier()->classify($this->file);

        self::assertSame(FileClass::New, $classification->class);
        self::assertNotNull($classification->scannedFile);
    }

    /**
     *  An empty file has no signature to be identified BY.
     *
     * Size 0 matches every other empty file, and so does the edge hash. Hashing nothing
     * gives them all the same digest. So a signature lookup returns the whole set and picks
     * a "source" by row order. Here a vanished empty file is on offer and the classifier must
     * still say New: adopting that row would hand this file another title's media_item.
     */
    public function testAnEmptyFileNeverAdoptsAnotherEmptyFilesIdentity(): void
    {
        $this->lifecycleRepo->method('tryRestoreDeletedFile')->willReturn(Result::success());
        $empty = $this->tempDir . '/sidecar.txt';
        file_put_contents($empty, '');

        $this->repo->method('hasLiveExactPathSizeMtime')->willReturn(false);
        $this->repo->method('findLiveFileByPath')->willReturn(FileRowLookup::found(null));
        // A same-signature row whose file is gone from disk, for any non-empty file this is
        // exactly the evidence that makes a move a move.
        $this->repo->method('findLiveFileCandidatesByEdgeHashAndSize')->willReturn(Result::successWithArray([[
            'media_file_id' => 99,
            'edge_hash'     => self::HASH,
            'file_path'     => $this->tempDir . '/some-other-show.txt',
        ]]));

        $classification = $this->classifier()->classify($empty);

        self::assertSame(FileClass::New, $classification->class);
        self::assertNull($classification->matchedLive);
    }

    /**
     * The guard sits BEFORE the candidate query, so N empty files cost N lookups rather than
     * N². Each returned candidate is probed with file_exists() over the media mount.
     */
    public function testAnEmptyFileIsNotLookedUpBySignatureAtAll(): void
    {
        $this->lifecycleRepo->method('tryRestoreDeletedFile')->willReturn(Result::success());
        $empty = $this->tempDir . '/sidecar.txt';
        file_put_contents($empty, '');

        $this->repo->method('hasLiveExactPathSizeMtime')->willReturn(false);
        $this->repo->method('findLiveFileByPath')->willReturn(FileRowLookup::found(null));
        $this->hash = Result::successWithString('hash-of-nothing');
        $this->repo->expects($this->never())->method('findLiveFileCandidatesByEdgeHashAndSize');

        $classification = $this->classifier()->classify($empty);

        self::assertSame(FileClass::New, $classification->class);
    }

    // a file the processor cannot fingerprint

    /**
     * The Google Drive case, from the classifier's side: `.gsheet` placeholders stat as 180
     * bytes and refuse every read, so `calculate()` comes back a failure. That is a supported
     * degradation, the file is still classified and still indexed, but it must not be a
     * SILENT one, or "why did this file come back as new?" has no answer anywhere.
     */
    public function testAFileTheProcessorCannotHashIsStillClassifiedAndTheFailureIsLogged(): void
    {
        $this->repo->method('hasLiveExactPathSizeMtime')->willReturn(false);
        $this->repo->method('findLiveFileByPath')->willReturn(FileRowLookup::found(null));
        $this->hash = Result::runtimeFailure('Failed to read the first chunk for edge hash: x.gsheet', LogLevel::Warning);

        // Notice, which keeps it off the Events page, because a file nobody can read takes
        // MediaInfo's unreadable verdict and that warning is its one row. ResultHandler routes
        // every non-echo level through log(LogLevel, …).
        $this->resultLogger->expects($this->once())
            ->method('log')
            ->with(LogLevel::Notice, self::stringContains('Failed to read the first chunk for edge hash'));
        $this->resultLogger->expects($this->never())->method('error');

        $classification = $this->classifier()->classify($this->file);

        self::assertSame(FileClass::New, $classification->class);
        // The degradation itself: no fingerprint on the row, so identity falls to size+mtime.
        self::assertNull($classification->scannedFile?->edgeHash);
    }

    /**
     * A file with no hash has no signature, so it is always new, never moved or renamed, and no
     * candidate is looked up for it. A wrong relink moves a file between titles, and a missed
     * one costs a mediainfo re-extraction. A later scan fills its hash once it can be read.
     */
    public function testAnUnhashableFileIsNewAndNoCandidateIsLookedUp(): void
    {
        $this->repo->method('hasLiveExactPathSizeMtime')->willReturn(false);
        $this->repo->method('findLiveFileByPath')->willReturn(FileRowLookup::found(null));
        $this->hash = Result::runtimeFailure('unreadable', LogLevel::Warning);
        $this->repo->expects($this->never())->method('findLiveFileCandidatesByEdgeHashAndSize');

        self::assertSame(FileClass::New, $this->classifier()->classify($this->file)->class);
    }

    /** The guard is about EMPTY, not about small. One byte is still a signature. */
    public function testAOneByteFileIsStillMatchedBySignature(): void
    {
        $this->lifecycleRepo->method('tryRestoreDeletedFile')->willReturn(Result::success());
        $tiny = $this->tempDir . '/tiny.mkv';
        file_put_contents($tiny, 'x');

        $this->repo->method('hasLiveExactPathSizeMtime')->willReturn(false);
        $this->repo->method('findLiveFileByPath')->willReturn(FileRowLookup::found(null));
        $this->repo->method('findLiveFileCandidatesByEdgeHashAndSize')->willReturn(Result::successWithArray([[
            'media_file_id' => 99,
            'edge_hash'     => self::HASH,
            'file_path'     => $this->tempDir . '/gone.mkv',
        ]]));

        $classification = $this->classifier()->classify($tiny);

        self::assertSame(FileClass::Renamed, $classification->class);
        self::assertSame(99, $classification->matchedLive['media_file_id'] ?? null);
    }

    public function testASoftDeletedFileMatchedByEdgeHashClassifiesAsRestored(): void
    {
        $this->repo->method('findLiveFileCandidatesByEdgeHashAndSize')->willReturn(Result::successWithArray([]));
        $this->repo->method('findLiveFileByPath')->willReturn(FileRowLookup::found(null));
        $this->repo->method('hasLiveExactPathSizeMtime')->willReturn(false);
        $this->hash = Result::successWithString('edgehashvalue');
        $this->lifecycleRepo->method('tryRestoreDeletedFile')->willReturn(Result::successWithInt(4242));

        $classification = $this->classifier()->classify($this->file);

        self::assertSame(FileClass::Restored, $classification->class);
        self::assertSame(4242, $classification->restoredId);
    }

    /**
     * Same path, same size and mtime, but the resolved title_path moved (e.g. a title-depth
     * fix). The row is relinked in place, never soft-deleted and recreated.
     */
    public function testASamePathSameStatsRowClassifiesAsRelinked(): void
    {
        $this->repo->method('hasLiveExactPathSizeMtime')->willReturn(false);
        $this->repo->method('findLiveFileByPath')->willReturn(FileRowLookup::found([
            'media_file_id' => 7,
            'file_path'     => $this->file,
            'file_size'     => $this->size,
            'file_mtime'    => $this->mtime,
        ]));

        $classification = $this->classifier()->classify($this->file);

        self::assertSame(FileClass::Relinked, $classification->class);
        self::assertSame(7, $classification->matchedLive['media_file_id'] ?? null);
    }

    /**
     * Same path with a new size or modification time is new content at that path, which
     * classifies as changed. No deleted row is restored over the live one.
     */
    public function testASamePathChangedStatsRowClassifiesAsChanged(): void
    {
        $this->repo->method('findLiveFileCandidatesByEdgeHashAndSize')->willReturn(Result::successWithArray([]));
        $this->repo->method('hasLiveExactPathSizeMtime')->willReturn(false);
        $this->repo->method('findLiveFileByPath')->willReturn(FileRowLookup::found([
            'media_file_id' => 7,
            'file_path'     => $this->file,
            'file_size'     => $this->size,
            'file_mtime'    => $this->mtime - 60,
        ]));
        $this->hash = Result::successWithString('edgehashvalue');
        $this->lifecycleRepo->expects($this->never())->method('tryRestoreDeletedFile');

        $classification = $this->classifier()->classify($this->file);

        self::assertSame(FileClass::Changed, $classification->class);
        self::assertSame(['media_file_id' => 7, 'file_path' => $this->file], $classification->matchedLive);
    }

    /** A dangling symbolic link names the target that cannot be opened. */
    public function testADanglingLinkIsUnreadableAndNamesItsTarget(): void
    {
        $link = $this->tempDir . '/E17 - Dangling Symlink.mkv';
        if (!@symlink($this->tempDir . '/missing-target.mkv', $link)) {
            self::markTestSkipped('This account cannot create a symbolic link here; the lab runs this on Linux.');
        }

        $classification = $this->classifier()->classify($link);

        self::assertSame(FileClass::Unreadable, $classification->class);
        self::assertStringContainsString('symbolic link to ' . $this->tempDir . '/missing-target.mkv', $classification->reason);
    }

    /** A signature match whose old path is in the same directory is a rename. */
    public function testASignatureMatchInTheSameDirectoryClassifiesAsRenamed(): void
    {
        $this->lifecycleRepo->method('tryRestoreDeletedFile')->willReturn(Result::success());
        $this->repo->method('hasLiveExactPathSizeMtime')->willReturn(false);
        $this->repo->method('findLiveFileByPath')->willReturn(FileRowLookup::found(null));
        // Old path: same dir, different (now-vanished) name.
        $this->repo->method('findLiveFileCandidatesByEdgeHashAndSize')->willReturn(Result::successWithArray([[
            'media_file_id' => 9,
            'edge_hash'     => self::HASH,
            'file_path'     => $this->tempDir . '/OLDNAME.mkv',
        ]]));

        $classification = $this->classifier()->classify($this->file);

        self::assertSame(FileClass::Renamed, $classification->class);
    }

    /** The same signature match, but from a different directory, is a move. */
    public function testASignatureMatchInADifferentDirectoryClassifiesAsMoved(): void
    {
        $this->lifecycleRepo->method('tryRestoreDeletedFile')->willReturn(Result::success());
        $this->repo->method('hasLiveExactPathSizeMtime')->willReturn(false);
        $this->repo->method('findLiveFileByPath')->willReturn(FileRowLookup::found(null));
        $this->repo->method('findLiveFileCandidatesByEdgeHashAndSize')->willReturn(Result::successWithArray([[
            'media_file_id' => 11,
            'edge_hash'     => self::HASH,
            'file_path'     => $this->tempDir . '/other-folder/S01E01.mkv',
        ]]));

        $classification = $this->classifier()->classify($this->file);

        self::assertSame(FileClass::Moved, $classification->class);
    }

    /**
     * Safety fallback: a rename/move candidate whose stored hash does not
     * match the file's is treated as NEW rather than risk relinking the wrong identity.
     */
    public function testAnEdgeHashMismatchOnACandidateFallsBackToNew(): void
    {
        $this->repo->method('hasLiveExactPathSizeMtime')->willReturn(false);
        $this->hash = Result::successWithString('NEWHASH');
        $this->lifecycleRepo->method('tryRestoreDeletedFile')->willReturn(Result::success());
        $this->repo->method('findLiveFileByPath')->willReturn(FileRowLookup::found(null));
        // Found by edge-hash+size, but the stored hash differs from the file's current one.
        $this->repo->method('findLiveFileCandidatesByEdgeHashAndSize')->willReturn(Result::successWithArray([[
            'media_file_id' => 13,
            'file_path'     => $this->tempDir . '/OLDNAME.mkv',
            'edge_hash'     => 'STALEHASH',
        ]]));

        $classification = $this->classifier()->classify($this->file);

        self::assertSame(FileClass::New, $classification->class);
    }

    /**
     * Safety fallback: if EVERY signature candidate still exists on disk, the match is
     * ambiguous (live copies, not a move) and the new file is treated as NEW.
     */
    public function testAnAmbiguousMatchWhoseSourceStillExistsFallsBackToNew(): void
    {
        $this->lifecycleRepo->method('tryRestoreDeletedFile')->willReturn(Result::success());
        // The "old" path physically exists, so the move cannot be trusted.
        $stillThere = $this->tempDir . '/still-here.mkv';
        file_put_contents($stillThere, str_repeat('x', 2048));

        try {
            $this->repo->method('hasLiveExactPathSizeMtime')->willReturn(false);
            $this->repo->method('findLiveFileByPath')->willReturn(FileRowLookup::found(null));
            $this->repo->method('findLiveFileCandidatesByEdgeHashAndSize')->willReturn(Result::successWithArray([[
                'media_file_id' => 15,
                'edge_hash'     => self::HASH,
                'file_path'     => $stillThere,
            ]]));

            $classification = $this->classifier()->classify($this->file);

            self::assertSame(FileClass::New, $classification->class);
        } finally {
            unlink($stillThere);
        }
    }

    /**
     * The path of the old row still opens, though another file is there now, so the file moved. The same
     * poster lies beside many titles, so a side file is told by its bytes only inside its own title.
     */
    #[DataProvider('filesWhoseOldPathHoldsAnother')]
    public function testAFileWhoseOldPathHoldsAnotherFileWasRenamed(string $name, string $titleOfRow, FileClass $expected): void
    {
        $this->lifecycleRepo->method('tryRestoreDeletedFile')->willReturn(Result::success());
        $scanned = $this->tempDir . '/' . $name;
        file_put_contents($scanned, str_repeat('x', 2048));
        $old = $this->tempDir . '/Old ' . $name;
        file_put_contents($old, 'another file');
        $this->repo->method('findLiveFileByPath')->willReturn(FileRowLookup::found(null));
        $this->repo->method('findLiveFileCandidatesByEdgeHashAndSize')->willReturn(Result::successWithArray([[
            'media_file_id' => 15,
            'edge_hash'     => self::HASH,
            'file_path'     => $old,
            'title_path'    => $titleOfRow === 'own' ? $this->tempDir : '/another title',
        ]]));

        self::assertSame($expected, $this->classifier()->classify($scanned)->class);
    }

    /** @return iterable<string, array{string, string, FileClass}> */
    public static function filesWhoseOldPathHoldsAnother(): iterable
    {
        yield 'a video of another title' => ['S01E02.mkv', 'other', FileClass::Renamed];
        yield 'a subtitle of its own title' => ['S01E02.srt', 'own', FileClass::Renamed];
        yield 'a subtitle of another title' => ['S01E02.srt', 'other', FileClass::New];
    }

    /** The scan met another file at the old path first and closed the row, and its file is found by its bytes. */
    public function testAFileThatWasReplacedAtItsPathIsFollowedToItsNewOne(): void
    {
        $this->lifecycleRepo->method('tryRestoreDeletedFile')->willReturn(Result::success());
        $this->repo->method('findLiveFileByPath')->willReturn(FileRowLookup::found(null));
        $this->repo->method('findLiveFileCandidatesByEdgeHashAndSize')->willReturn(Result::successWithArray([]));
        $this->replaced = Result::successWithArray(['media_file_id' => 15, 'edge_hash' => self::HASH, 'file_path' => $this->tempDir . '/S01E09.mkv', 'title_path' => $this->tempDir]);

        $classification = $this->classifier()->classify($this->file);

        self::assertSame(FileClass::Renamed, $classification->class);
        self::assertTrue($classification->matchedLive['replaced'] ?? false);
    }

    /** Two files swapped their names, so the live row at the path is the other one's, and the file's own row comes along. */
    public function testAChangedFileNamesTheRowItsBytesCameFrom(): void
    {
        $this->repo->method('findLiveFileByPath')->willReturn(FileRowLookup::found(['media_file_id' => 3, 'file_path' => $this->file, 'file_size' => 9, 'file_mtime' => 1]));
        $this->repo->method('findLiveFileCandidatesByEdgeHashAndSize')->willReturn(Result::successWithArray([[
            'media_file_id' => 15, 'edge_hash' => self::HASH, 'file_path' => $this->tempDir . '/S01E09.mkv', 'title_path' => $this->tempDir,
        ]]));

        $classification = $this->classifier()->classify($this->file);

        self::assertSame(FileClass::Changed, $classification->class);
        self::assertSame([3, 15], [$classification->matchedLive['media_file_id'] ?? null, $classification->cameFrom['media_file_id'] ?? null]);
    }

    /**
     * A case-only rename is a rename, on the filesystem that folds case.
     *
     * Both halves of the surviving-copy test lie here at once. The old spelling still answers
     * `file_exists()`, so it reads as a live copy, and the new spelling matches no stored path
     * byte for byte, so the walk offers it as a new file. Before the same-file test the library
     * ended with two live rows for one file and a scan that reported nothing missing. It is the
     * app's own commonest rename: the rename task, a version-tag bump and sidecar renaming all
     * produce this pair.
     */
    public function testACaseOnlyRenameIsARenameWhereTheFilesystemFoldsCase(): void
    {
        $this->lifecycleRepo->method('tryRestoreDeletedFile')->willReturn(Result::success());
        if (!$this->temporaryDirectoryFoldsCase()) {
            self::markTestSkipped('This filesystem holds the two spellings as two files.');
        }

        $original = $this->tempDir . '/Abc.mkv';
        file_put_contents($original, str_repeat('z', 4096));
        $renamed = $this->tempDir . '/abc.mkv';
        self::assertTrue(rename($original, $renamed));

        try {
            $this->repo->method('hasLiveExactPathSizeMtime')->willReturn(false);
            $this->repo->method('findLiveFileByPath')->willReturn(FileRowLookup::found(null));
            // The index holds the spelling that was there when the file was indexed.
            $this->repo->method('findLiveFileCandidatesByEdgeHashAndSize')->willReturn(Result::successWithArray([[
                'media_file_id' => 31,
                'edge_hash'     => self::HASH,
                'file_path'     => $original,
            ]]));

            $classification = $this->classifier()->classify($renamed);

            self::assertSame(FileClass::Renamed, $classification->class);
            self::assertSame(31, $classification->matchedLive['media_file_id'] ?? null);
        } finally {
            unlink($renamed);
        }
    }

    /**
     * Two real files whose paths differ only in case are two identities, on the filesystem that
     * keeps them apart.
     *
     * The spelling alone must not excuse the surviving-copy test, or this file adopts the other
     * one's row and the library loses an identity that is still on disk. The answer belongs to
     * the mount, so this test runs where the previous one skips.
     */
    public function testTwoFilesThatDifferOnlyInCaseStayTwoFilesWhereTheFilesystemKeepsThem(): void
    {
        if ($this->temporaryDirectoryFoldsCase()) {
            self::markTestSkipped('This filesystem folds the two spellings onto one file.');
        }

        $sibling = $this->tempDir . '/Abc.mkv';
        $scanned = $this->tempDir . '/abc.mkv';
        file_put_contents($sibling, str_repeat('z', 4096));
        file_put_contents($scanned, str_repeat('z', 4096));

        try {
            $this->lifecycleRepo->method('tryRestoreDeletedFile')->willReturn(Result::success());
            $this->repo->method('hasLiveExactPathSizeMtime')->willReturn(false);
            $this->repo->method('findLiveFileByPath')->willReturn(FileRowLookup::found(null));
            $this->repo->method('findLiveFileCandidatesByEdgeHashAndSize')->willReturn(Result::successWithArray([[
                'media_file_id' => 32,
                'edge_hash'     => self::HASH,
                'file_path'     => $sibling,
            ]]));

            $classification = $this->classifier()->classify($scanned);

            self::assertSame(FileClass::New, $classification->class);
        } finally {
            unlink($sibling);
            unlink($scanned);
        }
    }

    /**
     * Renaming a folder's capitalization moves the files in it, rather than copying them.
     *
     * Every basename below a renamed folder is spelled exactly as it was, so a test that asks
     * the file's own directory for the file's own name is answered yes on any mount, and every
     * file in the folder registers as a second copy. The divergence is the folder's name, so
     * that is the component whose parent is asked. `getDeleteReason()` then sees two different
     * directories and calls it a move, which is what it is.
     */
    public function testACaseOnlyFolderRenameMovesTheFilesInIt(): void
    {
        $this->lifecycleRepo->method('tryRestoreDeletedFile')->willReturn(Result::success());
        if (!$this->temporaryDirectoryFoldsCase()) {
            self::markTestSkipped('This filesystem holds the two spellings as two files.');
        }

        $original = $this->tempDir . '/Folder';
        mkdir($original);
        $indexedAs = $original . '/ep.mkv';
        file_put_contents($indexedAs, str_repeat('z', 4096));

        $renamed = $this->tempDir . '/folder';
        self::assertTrue(rename($original, $renamed));
        if (!in_array('folder', (array) scandir($this->tempDir), true)) {
            self::markTestSkipped('This mount does not carry out a case-only folder rename.');
        }

        $this->repo->method('hasLiveExactPathSizeMtime')->willReturn(false);
        $this->repo->method('findLiveFileByPath')->willReturn(FileRowLookup::found(null));
        $this->repo->method('findLiveFileCandidatesByEdgeHashAndSize')->willReturn(Result::successWithArray([[
            'media_file_id' => 34,
            'edge_hash'     => self::HASH,
            'file_path'     => $indexedAs,
        ]]));

        $classification = $this->classifier()->classify($renamed . '/ep.mkv');

        self::assertSame(FileClass::Moved, $classification->class);
        self::assertSame(34, $classification->matchedLive['media_file_id'] ?? null);
    }

    /**
     * A folder renamed by case while two of its files swap names: the file now at one name came
     * from the other name under the old folder spelling, which still opens, because the folded
     * path reaches the other file. The old folder spelling is gone from the listing, so the old
     * row is this file's source, and it moves rather than leaving a second live row behind.
     */
    public function testAFolderRenamedByCaseWhileTwoFilesSwapMovesEachFile(): void
    {
        $this->lifecycleRepo->method('tryRestoreDeletedFile')->willReturn(Result::success());
        if (!$this->temporaryDirectoryFoldsCase()) {
            self::markTestSkipped('This filesystem holds the two spellings as two files.');
        }

        $original = $this->tempDir . '/Show';
        mkdir($original . '/Season 01', 0777, true);
        file_put_contents($original . '/Season 01/one.mkv', str_repeat('a', 4096));
        file_put_contents($original . '/Season 01/two.mkv', str_repeat('b', 4096));
        $renamed = $this->tempDir . '/show';
        self::assertTrue(rename($original, $renamed));
        if (!in_array('show', (array) scandir($this->tempDir), true)) {
            self::markTestSkipped('This mount does not carry out a case-only folder rename.');
        }
        self::assertTrue(rename($renamed . '/Season 01/one.mkv', $renamed . '/Season 01/swap.mkv'));
        self::assertTrue(rename($renamed . '/Season 01/two.mkv', $renamed . '/Season 01/one.mkv'));
        self::assertTrue(rename($renamed . '/Season 01/swap.mkv', $renamed . '/Season 01/two.mkv'));

        $this->repo->method('hasLiveExactPathSizeMtime')->willReturn(false);
        $this->repo->method('findLiveFileByPath')->willReturn(FileRowLookup::found(null));
        // The file now at two.mkv carries what the row of one.mkv under the old spelling stored.
        $this->repo->method('findLiveFileCandidatesByEdgeHashAndSize')->willReturn(Result::successWithArray([[
            'media_file_id' => 41,
            'edge_hash'     => self::HASH,
            'file_path'     => $original . '/Season 01/one.mkv',
        ]]));

        $classification = $this->classifier()->classify($renamed . '/Season 01/two.mkv');

        self::assertSame(FileClass::Moved, $classification->class);
        self::assertSame(41, $classification->matchedLive['media_file_id'] ?? null);
    }

    /**
     * A hardlinked pair is two names for one file, and two names is two identities.
     *
     * The inode is the same, the device is the same and `realpath()` resolves each name to
     * itself, so an identity test built on any of those calls this one file and hands the
     * scanned name the other name's row. The directory is the witness that gets it right: it
     * lists both spellings, so both are on disk and neither vanished.
     */
    public function testAHardlinkedPairIsTwoFilesBecauseTheDirectoryListsBothNames(): void
    {
        if ($this->temporaryDirectoryFoldsCase()) {
            self::markTestSkipped('This filesystem folds the two spellings onto one file.');
        }

        $linked = $this->tempDir . '/Abc.mkv';
        $scanned = $this->tempDir . '/abc.mkv';
        file_put_contents($linked, str_repeat('z', 4096));
        if (!@link($linked, $scanned)) {
            unlink($linked);
            self::markTestSkipped('This filesystem refuses a hardlink.');
        }

        try {
            $this->lifecycleRepo->method('tryRestoreDeletedFile')->willReturn(Result::success());
            $this->repo->method('hasLiveExactPathSizeMtime')->willReturn(false);
            $this->repo->method('findLiveFileByPath')->willReturn(FileRowLookup::found(null));
            $this->repo->method('findLiveFileCandidatesByEdgeHashAndSize')->willReturn(Result::successWithArray([[
                'media_file_id' => 33,
                'edge_hash'     => self::HASH,
                'file_path'     => $linked,
            ]]));

            $classification = $this->classifier()->classify($scanned);

            self::assertSame(FileClass::New, $classification->class);
        } finally {
            unlink($scanned);
            unlink($linked);
        }
    }

    /** Whether the fixture directory's filesystem folds case, probed rather than assumed. */
    private function temporaryDirectoryFoldsCase(): bool
    {
        $probe = $this->tempDir . '/CaseFoldProbe.tmp';
        file_put_contents($probe, 'probe');

        try {
            return file_exists($this->tempDir . '/casefoldprobe.tmp');
        } finally {
            unlink($probe);
        }
    }

    /**
     * The whole reason the lookup returns a LIST: identical content legitimately lives at
     * several paths (every zero-byte file in the library shares one edge hash and size), and
     * the source that moved is the candidate that vanished. Not whichever the index yielded
     * first. A surviving copy ahead of it in id order must not mask it.
     */
    public function testASurvivingCopyDoesNotMaskTheCandidateThatActuallyVanished(): void
    {
        $this->lifecycleRepo->method('tryRestoreDeletedFile')->willReturn(Result::success());
        $survivor = $this->tempDir . '/copy-still-here.mkv';
        file_put_contents($survivor, str_repeat('x', 2048));

        try {
            $this->repo->method('hasLiveExactPathSizeMtime')->willReturn(false);
            $this->repo->method('findLiveFileByPath')->willReturn(FileRowLookup::found(null));
            $this->repo->method('findLiveFileCandidatesByEdgeHashAndSize')->willReturn(Result::successWithArray([
                ['media_file_id' => 15, 'edge_hash' => self::HASH, 'file_path' => $survivor],
                ['media_file_id' => 16, 'edge_hash' => self::HASH, 'file_path' => $this->tempDir . '/gone/S01E01.mkv'],
            ]));

            $classification = $this->classifier()->classify($this->file);

            self::assertSame(FileClass::Moved, $classification->class);
            self::assertSame(16, $classification->matchedLive['media_file_id'] ?? null);
        } finally {
            unlink($survivor);
        }
    }

    /**
     * A tracked link whose target has gone is still on disk, so it is a copy and not the source
     * of a move. It is older than the real source here, as the trap set's link was on a lab
     * guest, and it must not take the moved file's identity.
     */
    public function testADanglingLinkIsNotTheSourceOfAMove(): void
    {
        $link = $this->tempDir . '/S01E16 - Symlink.mkv';
        if (!@symlink($this->tempDir . '/moved-away-target.mkv', $link)) {
            self::markTestSkipped('This account cannot create a symbolic link here; the lab runs this on Linux.');
        }

        $this->lifecycleRepo->method('tryRestoreDeletedFile')->willReturn(Result::success());
        $this->repo->method('hasLiveExactPathSizeMtime')->willReturn(false);
        $this->repo->method('findLiveFileByPath')->willReturn(FileRowLookup::found(null));
        $this->repo->method('findLiveFileCandidatesByEdgeHashAndSize')->willReturn(Result::successWithArray([
            ['media_file_id' => 75, 'edge_hash' => self::HASH, 'file_path' => $link],
            ['media_file_id' => 82, 'edge_hash' => self::HASH, 'file_path' => $this->tempDir . '/gone/Loose Movie (2020).mkv'],
        ]));

        $classification = $this->classifier()->classify($this->file);

        self::assertSame(FileClass::Moved, $classification->class);
        self::assertSame(82, $classification->matchedLive['media_file_id'] ?? null);
    }

    /** A dangling link as the only candidate leaves the file new, as a surviving copy does. */
    public function testADanglingLinkAloneLeavesTheFileNew(): void
    {
        $link = $this->tempDir . '/S01E16 - Symlink.mkv';
        if (!@symlink($this->tempDir . '/moved-away-target.mkv', $link)) {
            self::markTestSkipped('This account cannot create a symbolic link here; the lab runs this on Linux.');
        }

        $this->lifecycleRepo->method('tryRestoreDeletedFile')->willReturn(Result::success());
        $this->repo->method('hasLiveExactPathSizeMtime')->willReturn(false);
        $this->repo->method('findLiveFileByPath')->willReturn(FileRowLookup::found(null));
        $this->repo->method('findLiveFileCandidatesByEdgeHashAndSize')->willReturn(Result::successWithArray([
            ['media_file_id' => 75, 'edge_hash' => self::HASH, 'file_path' => $link],
        ]));

        $classification = $this->classifier()->classify($this->file);

        self::assertSame(FileClass::New, $classification->class);
    }

    /**
     * Order is evidence, not preference: among several vanished candidates the oldest id wins.
     * Each match soft-deletes the row it claimed (the caller's write), so a folder of identical
     * files consumes its sources one at a time instead of every file claiming the same row.
     */
    public function testAmongSeveralVanishedCandidatesTheOldestIdIsClaimed(): void
    {
        $this->lifecycleRepo->method('tryRestoreDeletedFile')->willReturn(Result::success());
        $this->repo->method('hasLiveExactPathSizeMtime')->willReturn(false);
        $this->repo->method('findLiveFileByPath')->willReturn(FileRowLookup::found(null));
        $this->repo->method('findLiveFileCandidatesByEdgeHashAndSize')->willReturn(Result::successWithArray([
            ['media_file_id' => 21, 'edge_hash' => self::HASH, 'file_path' => $this->tempDir . '/gone/first.mkv'],
            ['media_file_id' => 22, 'edge_hash' => self::HASH, 'file_path' => $this->tempDir . '/gone/second.mkv'],
        ]));

        $classification = $this->classifier()->classify($this->file);

        self::assertSame(FileClass::Moved, $classification->class);
        self::assertSame(21, $classification->matchedLive['media_file_id'] ?? null);
    }

    /**
     * The edge-hash veto still applies to whichever candidate the vanished-source scan picks.
     * A stale stored hash on the surviving-copy path must not slip a wrong identity through the
     * candidate behind it.
     */
    public function testTheEdgeHashVetoAppliesToTheSelectedCandidateNotTheFirstOne(): void
    {
        $survivor = $this->tempDir . '/hash-copy-still-here.mkv';
        file_put_contents($survivor, str_repeat('x', 2048));

        try {
            $this->repo->method('hasLiveExactPathSizeMtime')->willReturn(false);
            $this->hash = Result::successWithString('NEWHASH');
            $this->lifecycleRepo->method('tryRestoreDeletedFile')->willReturn(Result::success());
            $this->repo->method('findLiveFileByPath')->willReturn(FileRowLookup::found(null));
            $this->repo->method('findLiveFileCandidatesByEdgeHashAndSize')->willReturn(Result::successWithArray([
                ['media_file_id' => 31, 'file_path' => $survivor, 'edge_hash' => 'NEWHASH'],
                ['media_file_id' => 32, 'file_path' => $this->tempDir . '/gone/x.mkv', 'edge_hash' => 'STALEHASH'],
            ]));

            $classification = $this->classifier()->classify($this->file);

            self::assertSame(FileClass::New, $classification->class);
        } finally {
            unlink($survivor);
        }
    }

    // -- statFailureReason() --------------------------------------------------

    /**
     * A share path of MAX_PATH or more is named as the cause, with its length and with PHP as
     * what failed. The length is measured against a platform constant, so this half of the
     * message is a fact rather than a guess, and it names no Windows setting.
     */
    public function testALongSharePathIsNamedAsTheCause(): void
    {
        if (DIRECTORY_SEPARATOR !== '\\') {
            self::markTestSkipped('MAX_PATH is a Windows limit; POSIX has no equivalent to report.');
        }

        $long = '//server/share/' . str_repeat('d/', 130) . 'file.mkv';
        self::assertGreaterThanOrEqual(FileChangeClassifier::WINDOWS_MAX_PATH, strlen($long));

        $reason = FileChangeClassifier::statFailureReason($long);

        self::assertStringContainsString('on a share is ' . strlen($long) . ' characters', $reason);
        self::assertStringContainsString('PHP could not open it', $reason);
        self::assertStringNotContainsString('limit this Windows install allows', $reason);
        self::assertTrue(FileChangeClassifier::isLongSharePath($long));
        self::assertTrue(FileChangeClassifier::isLongSharePath(str_replace('/', '\\', $long)));
    }

    /** A path of 4,096 bytes or more is one Linux refuses, and no other platform is judged by it. */
    public function testALinuxPathPastPathMaxIsTooLongOnLinuxAlone(): void
    {
        $long = '/media/' . str_repeat('d', FileChangeClassifier::LINUX_PATH_MAX - 7);

        self::assertTrue(FileChangeClassifier::isLinuxPathTooLong($long, HostPlatform::Linux));
        self::assertFalse(FileChangeClassifier::isLinuxPathTooLong(substr($long, 0, -1), HostPlatform::Linux));
        self::assertFalse(FileChangeClassifier::isLinuxPathTooLong($long, HostPlatform::Windows));
        self::assertFalse(FileChangeClassifier::isLinuxPathTooLong($long, HostPlatform::MacOs));
    }

    /**
     * PHP opens a long drive-letter path itself, whatever `LongPathsEnabled` says, so a long
     * local path that fails is not blamed on its length.
     */
    public function testALongDriveLetterPathIsNotBlamedOnItsLength(): void
    {
        $long = 'C:/' . str_repeat('d/', 130) . 'file.mkv';

        self::assertFalse(FileChangeClassifier::isLongSharePath($long));
        self::assertStringContainsString('removed mid-scan', FileChangeClassifier::statFailureReason($long));
        self::assertFalse(FileChangeClassifier::isLongSharePath('//./UNC/server/share/' . str_repeat('d/', 130) . 'file.mkv'));
    }

    /** A short path that will not open gets no invented cause. */
    public function testAShortPathIsNotBlamedOnItsLength(): void
    {
        $reason = FileChangeClassifier::statFailureReason('C:/media/film.mkv');

        self::assertStringNotContainsString('260', $reason);
        self::assertStringContainsString('removed mid-scan', $reason);
        self::assertFalse(FileChangeClassifier::isLongSharePath('C:/media/film.mkv'));
    }

    /**
     *  Windows counts UTF-16 code units; PHP holds the path as UTF-8 bytes.
     *
     * A Japanese character is three bytes and one unit, so a byte count says "too long"
     * about paths Windows opens perfectly well, and this is an anime library, where such
     * names are the norm rather than an edge case. The cost of getting it wrong is a wrong
     * diagnosis in both places that report it: the file would be counted as a MAX_PATH
     * casualty, and the closing sentence would tell the user to enable a machine setting
     * that could not have helped, when the real cause was something else entirely.
     */
    public function testAPathIsMeasuredInTheUnitsWindowsCountsNotInBytes(): void
    {
        if (DIRECTORY_SEPARATOR !== '\\') {
            self::markTestSkipped('MAX_PATH is a Windows limit; POSIX has no equivalent to report.');
        }

        // 200 Japanese characters: 600 bytes, 200 UTF-16 units. Comfortably past a byte
        // count of 260 and comfortably short of Windows' actual limit.
        $under = '//server/share/' . str_repeat("\u{9B3C}", 200) . '.mkv';
        self::assertGreaterThan(FileChangeClassifier::WINDOWS_MAX_PATH, strlen($under));

        self::assertFalse(FileChangeClassifier::isLongSharePath($under));
        self::assertStringContainsString('removed mid-scan', FileChangeClassifier::statFailureReason($under));

        // ...and the same alphabet does cross the limit once there are enough characters,
        // with the reported number being the units rather than the bytes.
        $over = '//server/share/' . str_repeat("\u{9B3C}", 300) . '.mkv';

        self::assertTrue(FileChangeClassifier::isLongSharePath($over));
        $reason = FileChangeClassifier::statFailureReason($over);
        self::assertStringContainsString('319 characters', $reason);
        self::assertStringNotContainsString((string) strlen($over), $reason);
    }

    /**
     * The limit is a Windows one and is claimed as one.
     *
     * The production deployment is Linux, where a 4096-byte path opens perfectly well;
     * reporting "past the Windows limit" there would be a false diagnosis on the only
     * machine that matters most.
     */
    public function testTheLimitIsNotClaimedOnPosix(): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            self::markTestSkipped('This asserts the POSIX side of the platform check.');
        }

        self::assertFalse(FileChangeClassifier::isLongSharePath('//' . str_repeat('d/', 200) . 'file.mkv'));
    }
}
