<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Cleanup;

use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\RegenerableFileDataCleaner;
use App\Library\Release\MediaFileReleaseRepository;
use App\MediaInfo\Database\MediaInfoRepository;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use App\MediaServer\Repositories\MediaServerFileRepository;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;

/**
 * Covers the Tier-1 cleanup funnel. The one place allowed to hard-delete regenerable
 * data for soft-deleted files.
 *
 * Everything here is about what must *not* happen. This class issues destructive
 * deletes, so the assertions that matter are the negative ones: an empty id list must
 * reach none of the repositories, and a failed mediainfo delete must stop before the
 * later deletes rather than half-applying the purge. Both are invisible to a test that
 * only checks the returned counts, so they are asserted with explicit call expectations.
 *
 * The count arrays are asserted whole rather than key by key, on purpose: a Tier-1 table
 * added to one method and forgotten in the other fails here. That asymmetry is the bug
 * class this suite exists for -- see RegenerableFileDataCleaner's class docblock on how
 * mediaserver_files came to be missing from both.
 */
#[AllowMockObjectsWithoutExpectations]
final class RegenerableFileDataCleanerTest extends TestCase
{
    private MediaInfoRepository&MockObject $mediainfo;
    private MediaManagerSatelliteRepository&MockObject $servarr;
    private MediaServerFileRepository&MockObject $mediaServer;
    private MediaFileReleaseRepository&MockObject $release;
    private SpyLogger $logger;
    private RegenerableFileDataCleaner $cleaner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->mediainfo = $this->createMock(MediaInfoRepository::class);
        $this->servarr = $this->createMock(MediaManagerSatelliteRepository::class);
        $this->mediaServer = $this->createMock(MediaServerFileRepository::class);
        $this->release = $this->createMock(MediaFileReleaseRepository::class);
        $this->logger = new SpyLogger();
        $this->cleaner = new RegenerableFileDataCleaner(
            $this->mediainfo,
            $this->servarr,
            $this->mediaServer,
            new ResultHandler($this->logger),
            $this->logger,
            $this->release,
        );
    }

    // purgeByMediaFileIds

    /**
     * The empty-list guard. Without it both repositories receive an empty id set, and
     * an `IN ()` built from nothing is either a syntax error or. Far worse, if the
     * builder degrades to an unbounded predicate. A delete across the whole table.
     * Asserting the returned zeroes alone would not catch that; the `never()`
     * expectations are the actual guard.
     */
    public function testAnEmptyIdListDeletesNothingAtAll(): void
    {
        $this->mediainfo->expects($this->never())->method('deleteByMediaFileIds');
        $this->servarr->expects($this->never())->method('deleteByMediaFileIds');
        $this->mediaServer->expects($this->never())->method('deleteFilesByMediaFileIds');
        $this->release->expects($this->never())->method('deleteUneditedByMediaFileIds');

        $result = $this->cleaner->purgeByMediaFileIds([]);

        self::assertTrue($result->isSuccess());
        self::assertSame(['mediainfo' => 0, 'mediamanager' => 0, 'mediaserver' => 0], $result->getValue());
    }

    /** The happy path forwards the ids untouched and reports each table's own count. */
    public function testEveryTableIsPurgedAndTheirCountsAreReportedSeparately(): void
    {
        $this->mediainfo->expects($this->once())
            ->method('deleteByMediaFileIds')
            ->with([7, 8, 9])
            ->willReturn(Result::successWithInt(4));
        $this->servarr->expects($this->once())
            ->method('deleteByMediaFileIds')
            ->with([7, 8, 9])
            ->willReturn(Result::successWithInt(2));
        $this->mediaServer->expects($this->once())
            ->method('deleteFilesByMediaFileIds')
            ->with([7, 8, 9])
            ->willReturn(Result::successWithInt(6));
        $this->release->expects($this->never())->method('deleteByMediaFileIds');
        $this->release->expects($this->once())
            ->method('deleteUneditedByMediaFileIds')
            ->with([7, 8, 9])
            ->willReturn(Result::successWithInt(5));

        $result = $this->cleaner->purgeByMediaFileIds([7, 8, 9]);

        self::assertTrue($result->isSuccess());
        // Keyed, not positional: a swap here would misreport which table was cleaned.
        self::assertSame(['mediainfo' => 4, 'mediamanager' => 2, 'mediaserver' => 6], $result->getValue());
    }

    /**
     * Ordering under failure. If mediainfo cannot be cleaned the purge stops. Running
     * the servarr delete anyway would leave the two tables inconsistent for a set of
     * files the caller has been told was not purged at all.
     */
    public function testAFailedMediaInfoDeleteStopsBeforeTouchingTheLaterTables(): void
    {
        $this->mediainfo->method('deleteByMediaFileIds')
            ->willReturn(Result::databaseFailure('mediainfo delete exploded'));
        $this->servarr->expects($this->never())->method('deleteByMediaFileIds');
        $this->mediaServer->expects($this->never())->method('deleteFilesByMediaFileIds');
        $this->release->expects($this->never())->method('deleteUneditedByMediaFileIds');

        $result = $this->cleaner->purgeByMediaFileIds([1]);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('mediainfo delete exploded', $result->getMessage());
    }

    /** A servarr failure is surfaced rather than being folded into a success. */
    public function testAFailedServarrDeleteIsReturnedAsAFailure(): void
    {
        $this->mediainfo->method('deleteByMediaFileIds')->willReturn(Result::successWithInt(3));
        $this->servarr->method('deleteByMediaFileIds')
            ->willReturn(Result::databaseFailure('servarr delete exploded'));
        $this->mediaServer->expects($this->never())->method('deleteFilesByMediaFileIds');
        $this->release->expects($this->never())->method('deleteUneditedByMediaFileIds');

        $result = $this->cleaner->purgeByMediaFileIds([1]);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('servarr delete exploded', $result->getMessage());
    }

    /**
     * mediaserver_files is the table whose absence from this funnel aborted every
     * "Purge Scanned Data" run on a library with Plex/Jellyfin/Emby data: it carries an
     * enforced FK onto media_files with no cascade, so its failure has to reach the
     * caller rather than being folded into a success that lets the hard delete proceed.
     */
    public function testAFailedMediaServerDeleteIsReturnedAsAFailure(): void
    {
        $this->mediainfo->method('deleteByMediaFileIds')->willReturn(Result::successWithInt(3));
        $this->servarr->method('deleteByMediaFileIds')->willReturn(Result::successWithInt(1));
        $this->release->method('deleteUneditedByMediaFileIds')->willReturn(Result::successWithInt(1));
        $this->mediaServer->method('deleteFilesByMediaFileIds')
            ->willReturn(Result::databaseFailure('mediaserver delete exploded'));

        $result = $this->cleaner->purgeByMediaFileIds([1]);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('mediaserver delete exploded', $result->getMessage());
    }

    /** The rows of the files themselves go next, and a release row left behind would refuse that. */
    public function testAPurgeOfTheFilesOwnRowsTakesTheEditedReleaseRowsToo(): void
    {
        $this->mediainfo->method('deleteByMediaFileIds')->willReturn(Result::successWithInt(1));
        $this->servarr->method('deleteByMediaFileIds')->willReturn(Result::successWithInt(1));
        $this->mediaServer->method('deleteFilesByMediaFileIds')->willReturn(Result::successWithInt(1));
        $this->release->expects($this->never())->method('deleteUneditedByMediaFileIds');
        $this->release->expects($this->once())->method('deleteByMediaFileIds')->with([7, 8])->willReturn(Result::successWithInt(2));

        self::assertTrue($this->cleaner->purgeForDeletedRows([7, 8])->isSuccess());
    }

    /** Facts that could not be carried are in the old row alone. */
    #[DataProvider('carries')]
    public function testAReplacedFileLosesItsReleaseRowOnlyOnceItsFactsAreCarried(bool $carried): void
    {
        $this->mediainfo->expects($this->once())->method('deleteByMediaFileIds')->with([7])->willReturn(Result::successWithInt(1));
        $this->servarr->expects($this->once())->method('deleteByMediaFileIds')->with([7])->willReturn(Result::successWithInt(1));
        $this->mediaServer->expects($this->once())->method('deleteFilesByMediaFileIds')->with([7])->willReturn(Result::successWithInt(1));
        $this->release->expects($this->never())->method('deleteByMediaFileIds');
        $this->release->expects($carried ? $this->once() : $this->never())->method('deleteUneditedByMediaFileIds')->with([7])->willReturn(Result::successWithInt(1));

        self::assertTrue($this->cleaner->purgeReplaced(7, $carried)->isSuccess());
    }

    /** @return iterable<string, array{bool}> */
    public static function carries(): iterable
    {
        yield 'carried' => [true];
        yield 'not carried' => [false];
    }

    // purgeByScope

    /** Scopes are forwarded to both repositories unchanged, and counts kept apart. */
    public function testScopePurgeForwardsBothScopeListsAndReportsBothCounts(): void
    {
        $dirs = ['/media/movies'];
        $files = ['/media/movies/a.mkv'];

        $this->mediainfo->expects($this->once())
            ->method('cleanupDeletedRowsInScope')
            ->with($dirs, $files)
            ->willReturn(\App\Core\Models\Result::successWithInt(11));
        $this->servarr->expects($this->once())
            ->method('deleteByScope')
            ->with($dirs, $files)
            ->willReturn(Result::successWithInt(5));
        $this->mediaServer->expects($this->once())
            ->method('deleteFilesByScope')
            ->with($dirs, $files)
            ->willReturn(Result::successWithInt(3));
        $this->release->expects($this->once())
            ->method('deleteByScope')
            ->with($dirs, $files)
            ->willReturn(Result::successWithInt(4));

        $result = $this->cleaner->purgeByScope($dirs, $files);

        self::assertTrue($result->isSuccess());
        // `release` is counted like the rest, so the log line names what it deleted.
        self::assertSame(
            ['mediainfo' => 11, 'mediamanager' => 5, 'mediaserver' => 3, 'release' => 4],
            $result->getValue(),
        );
    }

    /**
     * The scope path is deliberately less strict than the id path: mediainfo runs
     * first and is not a Result, so a servarr failure cannot un-delete it. The
     * contract is therefore "do the servarr work, report the failure, but still
     * account for what mediainfo removed". The debug line has to carry the real
     * mediainfo count even though the call returns a failure, or a scan's cleanup
     * summary under-reports every partially failed purge.
     */
    public function testScopePurgeStillAccountsForMediaInfoWhenServarrFails(): void
    {
        $this->mediainfo->method('cleanupDeletedRowsInScope')->willReturn(\App\Core\Models\Result::successWithInt(9));
        $this->servarr->method('deleteByScope')
            ->willReturn(Result::databaseFailure('scope delete exploded'));
        $this->mediaServer->method('deleteFilesByScope')->willReturn(Result::successWithInt(0));
        $this->release->method('deleteByScope')->willReturn(Result::successWithInt(0));

        $result = $this->cleaner->purgeByScope(['/media'], []);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('scope delete exploded', $result->getMessage());
        self::assertNotSame(
            [],
            $this->logLinesContaining('Scope purge complete: mediainfo=9 servarr=0 mediaserver=0'),
            'The 9 mediainfo rows really were deleted; the summary must say so.',
        );
    }

    /**
     * Unlike the id path there is no empty-scope guard here, and that is deliberate.
     * An empty scope means "the whole library" for a scan-driven cleanup. Pinning it
     * stops someone copying the `=== []` guard across from purgeByMediaFileIds, which
     * would silently turn every full-library cleanup into a no-op.
     */
    public function testAnEmptyScopeIsForwardedRatherThanShortCircuited(): void
    {
        $this->mediainfo->expects($this->once())
            ->method('cleanupDeletedRowsInScope')
            ->with([], [])
            ->willReturn(\App\Core\Models\Result::successWithInt(0));
        $this->servarr->expects($this->once())
            ->method('deleteByScope')
            ->with([], [])
            ->willReturn(Result::successWithInt(0));
        $this->mediaServer->expects($this->once())
            ->method('deleteFilesByScope')
            ->with([], [])
            ->willReturn(Result::successWithInt(0));
        $this->release->expects($this->once())
            ->method('deleteByScope')
            ->with([], [])
            ->willReturn(Result::successWithInt(0));

        $result = $this->cleaner->purgeByScope([], []);

        self::assertTrue($result->isSuccess());
    }

    /** @return list<string> */
    private function logLinesContaining(string $needle): array
    {
        $lines = [];
        foreach ($this->logger->entries as $entry) {
            $message = $entry['message'];
            if (is_string($message) && str_contains($message, $needle)) {
                $lines[] = $message;
            }
        }

        return $lines;
    }
    /** The optional release repository does not block cleanup of the remaining satellites. */
    public function testScopeCleanupWithoutAReleaseRepositoryKeepsTheOtherCounts(): void
    {
        $this->mediainfo->expects(self::once())->method('cleanupDeletedRowsInScope')
            ->with(['/media'], ['/file'])->willReturn(Result::successWithInt(4));
        $this->servarr->expects(self::once())->method('deleteByScope')
            ->with(['/media'], ['/file'])->willReturn(Result::successWithInt(3));
        $this->mediaServer->expects(self::once())->method('deleteFilesByScope')
            ->with(['/media'], ['/file'])->willReturn(Result::successWithInt(2));
        $cleaner = new RegenerableFileDataCleaner(
            $this->mediainfo,
            $this->servarr,
            $this->mediaServer,
            new ResultHandler($this->logger),
            $this->logger,
        );

        $result = $cleaner->purgeByScope(['/media'], ['/file']);

        self::assertTrue($result->isSuccess());
        self::assertSame(['mediainfo' => 4, 'mediamanager' => 3, 'mediaserver' => 2, 'release' => 0], $result->getValue());
    }

}
