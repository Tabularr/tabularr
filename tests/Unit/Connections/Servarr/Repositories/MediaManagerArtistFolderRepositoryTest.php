<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Repositories;

use App\Connections\Servarr\Repositories\MediaManagerArtistFolderRepository;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use PHPUnit\Framework\TestCase;

/**
 * The cache's write asymmetry is the behavior here: probes are *artist*-scoped
 * but rows are *(folder, artist)*-scoped, so a positive write must leave other artists' rows
 * for the same folder alone. Getting that wrong silently re-imposes one-artist-per-folder,
 * which is the model this whole feature exists to remove.
 */
final class MediaManagerArtistFolderRepositoryTest extends TestCase
{
    private const string FRESH = '2000-01-01 00:00:00';

    public function testTrailingSeparatorsShareAnAnswerAndCaseVariantsStayDistinct(): void
    {
        $repository = $this->createRepository($this->createDb());
        $this->record($repository->recordArtistFolders(1, 42, [' D:/Music/Artist/// ', 'D:\\Music\\Artist\\'], self::FRESH));
        $this->record($repository->recordArtistFolders(1, 43, ['D:/Music/artist/'], self::FRESH));

        self::assertSame([
            'D:/Music/Artist' => [42], 'D:/Music/artist' => [43],
        ], $repository->findByFolders(1, ['D:/Music/Artist/', 'D:/Music/artist\\', 'D:/Music/ARTIST'], self::FRESH));
    }

    public function testDescendantLookupUsesDirectoryBoundariesAndPreservesCase(): void
    {
        $repository = $this->createRepository($this->createDb());
        $this->record($repository->recordArtistFolders(1, 42, ['D:/Music/Artist/Album'], self::FRESH));
        $this->record($repository->recordArtistFolders(1, 43, ['D:/Music/artist/Album'], self::FRESH));
        $this->record($repository->recordArtistFolders(
            1,
            44,
            ['D:/Music/Artist Extra/Album', 'D:/Music/Artist0/Album', 'D:/Music/Artist'],
            self::FRESH,
        ));

        self::assertSame([42], $repository->findArtistIdsUnderFolder(1, 'D:\\Music\\Artist\\\\', self::FRESH));
    }


    public function testTwoArtistsCanOwnTheSameFolder(): void
    {
        $db = $this->createDb();
        $repository = $this->createRepository($db);

        $this->record($repository->recordArtistFolders(1, 369, ['/Music/A$AP Ferg feat. Future'], '2026-07-27 10:00:00'));
        $this->record($repository->recordArtistFolders(1, 700, ['/Music/A$AP Ferg feat. Future'], '2026-07-27 10:00:00'));

        $found = $repository->findByFolders(1, ['/Music/A$AP Ferg feat. Future'], self::FRESH);

        self::assertSame([369, 700], $found['/Music/A$AP Ferg feat. Future']);
    }

    public function testRecordingOneArtistDoesNotEvictAnother(): void
    {
        // The regression this guards: a folder-scoped replace on a positive write would have
        // deleted artist 369's row when artist 700 was probed.
        $db = $this->createDb();
        $repository = $this->createRepository($db);
        $folder = '/Music/Shared';

        $this->record($repository->recordArtistFolders(1, 369, [$folder], '2026-07-27 10:00:00'));
        $this->record($repository->recordArtistFolders(1, 700, [$folder], '2026-07-27 11:00:00'));

        $found = $repository->findByFolders(1, [$folder], self::FRESH);

        self::assertContains(369, $found[$folder], 'the first artist survived the second probe');
        self::assertContains(700, $found[$folder]);
    }

    public function testAPositiveClearsTheNegativeSentinelItRefutes(): void
    {
        $db = $this->createDb();
        $repository = $this->createRepository($db);
        $folder = '/Music/Later Found';

        $this->record($repository->recordNoArtist(1, [$folder], '2026-07-27 10:00:00'));
        $this->record($repository->recordArtistFolders(1, 42, [$folder], '2026-07-27 11:00:00'));

        $found = $repository->findByFolders(1, [$folder], self::FRESH);

        self::assertSame([42], $found[$folder], 'the sentinel is gone, not merged with the positive');
    }

    public function testANegativeReplacesEveryPositiveForThatFolder(): void
    {
        $db = $this->createDb();
        $repository = $this->createRepository($db);
        $folder = '/Music/Gone From Lidarr';

        $this->record($repository->recordArtistFolders(1, 42, [$folder], '2026-07-27 10:00:00'));
        $this->record($repository->recordArtistFolders(1, 43, [$folder], '2026-07-27 10:00:00'));
        $this->record($repository->recordNoArtist(1, [$folder], '2026-07-27 11:00:00'));

        $found = $repository->findByFolders(1, [$folder], self::FRESH);

        self::assertSame([MediaManagerArtistFolderRepository::NO_ARTIST], $found[$folder]);
    }

    public function testRecordingTheSameArtistTwiceRefreshesRatherThanDuplicates(): void
    {
        $db = $this->createDb();
        $repository = $this->createRepository($db);
        $folder = '/Music/Stable';

        $this->record($repository->recordArtistFolders(1, 42, [$folder], '2026-07-01 10:00:00'));
        $this->record($repository->recordArtistFolders(1, 42, [$folder], '2026-07-27 10:00:00'));

        self::assertSame(1, (int) $db->querySingle('SELECT COUNT(*) FROM runtime.mediamanager_artist_folders'));
        self::assertSame(
            '2026-07-27 10:00:00',
            RowCast::string($db->querySingle('SELECT checked_at FROM runtime.mediamanager_artist_folders')),
        );
    }

    public function testStaleRowsAreNotTreatedAsAnswers(): void
    {
        // Absence must read as "unknown", never as "nothing". Otherwise an expired negative
        // would keep suppressing a probe forever.
        $db = $this->createDb();
        $repository = $this->createRepository($db);

        $this->record($repository->recordArtistFolders(1, 42, ['/Music/Old'], '2020-01-01 00:00:00'));

        $found = $repository->findByFolders(1, ['/Music/Old'], '2026-07-01 00:00:00');

        self::assertArrayNotHasKey('/Music/Old', $found);
    }

    public function testFindByFoldersIsScopedToItsConnection(): void
    {
        $db = $this->createDb();
        $repository = $this->createRepository($db);

        $this->record($repository->recordArtistFolders(1, 42, ['/Music/Shared'], '2026-07-27 10:00:00'));

        self::assertSame([], $repository->findByFolders(2, ['/Music/Shared'], self::FRESH));
    }

    public function testFindByFoldersHandlesAnEmptyListAndChunksALargeOne(): void
    {
        $db = $this->createDb();
        $repository = $this->createRepository($db);

        self::assertSame([], $repository->findByFolders(1, [], self::FRESH));

        // Comfortably past the internal chunk size, so the multi-statement path runs.
        $folders = [];
        for ($i = 0; $i < 950; $i++) {
            $folders[] = '/Music/Artist ' . $i;
        }
        $this->record($repository->recordArtistFolders(1, 42, [$folders[0], $folders[500], $folders[949]], '2026-07-27 10:00:00'));

        $found = $repository->findByFolders(1, $folders, self::FRESH);

        self::assertCount(3, $found, 'every chunk contributed its hits');
        self::assertSame([42], $found[$folders[949]], 'the last chunk was queried too');
    }

    public function testArtistFolderMoveReadsTheFreshCandidateSetBelowTheFolder(): void
    {
        $db = $this->createDb();
        $repository = $this->createRepository($db);

        $this->record($repository->recordArtistFolders(1, 42, ['/Music/Artist/Album A'], '2026-07-27 10:00:00'));
        $this->record($repository->recordArtistFolders(1, 43, ['/Music/Artist/Album B'], '2026-07-27 10:00:00'));
        $this->record($repository->recordArtistFolders(1, 99, ['/Music/Other/Album'], '2026-07-27 10:00:00'));
        $this->record($repository->recordArtistFolders(1, 77, ['/Music/Artist/Old Album'], '2020-01-01 00:00:00'));
        $this->record($repository->recordArtistFolders(2, 88, ['/Music/Artist/Other Instance'], '2026-07-27 10:00:00'));

        $ids = $repository->findArtistIdsUnderFolder(1, '/Music/Artist', '2026-07-01 00:00:00');

        self::assertSame([42, 43], $ids);
    }

    public function testFindProbedArtistIdsIsTheResumptionMarker(): void
    {
        $db = $this->createDb();
        $repository = $this->createRepository($db);

        $this->record($repository->recordArtistFolders(1, 42, ['/Music/A'], '2026-07-27 10:00:00'));
        $this->record($repository->recordArtistFolders(1, 43, ['/Music/B'], '2026-07-27 10:00:00'));
        $this->record($repository->recordNoArtist(1, ['/Music/C'], '2026-07-27 10:00:00'));
        $this->record($repository->recordArtistFolders(1, 44, ['/Music/D'], '2020-01-01 00:00:00'));

        // Cutoff sits between artist 44's ancient probe and the three recent rows.
        $probed = $repository->findProbedArtistIds(1, '2026-07-01 00:00:00');

        self::assertSame([42, 43], array_keys($probed), 'sentinel excluded, and so is the stale probe');
        self::assertArrayNotHasKey(44, $probed, 'a stale probe must be repeated');

        // Widen the window past artist 44's row and it becomes a valid resumption marker again.
        self::assertArrayHasKey(44, $repository->findProbedArtistIds(1, self::FRESH));
    }

    public function testPruneRemovesOnlyLongDeadRowsOfThatConnection(): void
    {
        $db = $this->createDb();
        $repository = $this->createRepository($db);

        $this->record($repository->recordArtistFolders(1, 42, ['/Music/Old'], '2020-01-01 00:00:00'));
        $this->record($repository->recordArtistFolders(1, 43, ['/Music/New'], '2026-07-27 10:00:00'));
        $this->record($repository->recordArtistFolders(2, 44, ['/Music/OtherConn'], '2020-01-01 00:00:00'));

        $this->record($repository->pruneOlderThan(1, '2026-07-01 00:00:00'));

        self::assertSame(2, (int) $db->querySingle('SELECT COUNT(*) FROM runtime.mediamanager_artist_folders'));
        self::assertSame(1, (int) $db->querySingle(
            "SELECT COUNT(*) FROM runtime.mediamanager_artist_folders WHERE connection_id = 2",
        ));
    }

    public function testDeleteForConnectionRemovesOnlyItsOwnRows(): void
    {
        $db = $this->createDb();
        $repository = $this->createRepository($db);

        $this->record($repository->recordArtistFolders(1, 42, ['/Music/A'], '2026-07-27 10:00:00'));
        $this->record($repository->recordArtistFolders(2, 43, ['/Music/B'], '2026-07-27 10:00:00'));

        $this->record($repository->deleteForConnection(1));

        self::assertSame(1, (int) $db->querySingle('SELECT COUNT(*) FROM runtime.mediamanager_artist_folders'));
    }

    // Helpers

    /**
     * Asserts a write succeeded and consumes its Result. These are all setup calls whose
     * failure would silently invalidate the assertion that follows.
     *
     * @param Result<int> $result
     */
    private function record(Result $result): void
    {
        self::assertFalse($result->isFailure(), $result->getMessage());
    }

    private function createDb(): SqliteConnection
    {
        $db = new SqliteConnection(':memory:');
        // The real DDL, so the test cannot drift from the shipped schema.
        self::assertTrue($db->exec("ATTACH DATABASE ':memory:' AS runtime"));
        (new RuntimeSchema())->ensure($db);

        return $db;
    }

    private function createRepository(SqliteConnection $db): MediaManagerArtistFolderRepository
    {
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($db);

        return new MediaManagerArtistFolderRepository(
            $mainDatabase,
            self::createStub(LoggerInterface::class),
            new SqliteRunnerFactory(),
        );
    }

    /** Write counts include each normalized folder once and accept artist id one. */
    public function testWritesReportTheirNormalizedFolderCounts(): void
    {
        $db = $this->createDb();
        $repository = $this->createRepository($db);
        $positive = $repository->recordArtistFolders(1, 1, ['/Music/A', '/Music/A/', '/Music/B'], self::FRESH);
        self::assertTrue($positive->isSuccess());
        self::assertSame(2, $positive->getValue());
        $negative = $repository->recordNoArtist(1, ['/Music/A', '/Music/B', '/Music/B/'], self::FRESH);
        self::assertTrue($negative->isSuccess());
        self::assertSame(2, $negative->getValue());
        $emptyPositive = $repository->recordArtistFolders(1, 1, [], self::FRESH);
        $emptyNegative = $repository->recordNoArtist(1, [], self::FRESH);
        self::assertTrue($emptyPositive->isSuccess());
        self::assertTrue($emptyNegative->isSuccess());
        self::assertSame([0, 0], [$emptyPositive->getValue(), $emptyNegative->getValue()]);
        self::assertSame(['/Music/A' => [0], '/Music/B' => [0]], $repository->findByFolders(1, ['/Music/A', '/Music/B'], self::FRESH));
        $db->close();
    }

    /** Invalid connection or artist identities cannot create cache rows. */
    public function testInvalidWriteIdentitiesLeaveNoRows(): void
    {
        $db = $this->createDb();
        $repository = $this->createRepository($db);
        foreach ([[0, 1], [1, 0]] as [$connectionId, $artistId]) {
            $result = $repository->recordArtistFolders($connectionId, $artistId, ['/Music/A'], self::FRESH);
            self::assertTrue($result->isSuccess());
            self::assertSame(0, $result->getValue());
        }
        self::assertSame(0, $db->querySingle('SELECT count(*) FROM runtime.mediamanager_artist_folders'));
        $db->close();
    }

}
