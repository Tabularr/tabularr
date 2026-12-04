<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Inventory;

use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\MediaInfo\Models\MediaInfoText;
use App\MediaProcessing\Subtitles\Inventory\InventoryVideoRow;
use App\MediaProcessing\Subtitles\Inventory\SubtitleInventoryRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\Subtitles\SeedsSubtitleLibrary;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class SubtitleInventoryRepositoryTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use SeedsSubtitleLibrary;

    private const array VIDEO = ['mkv', 'mp4'];

    private SqliteConnection $db;
    private SubtitleInventoryRepository $repository;
    /** @var array{0: int, 1: int} */
    private array $show;

    protected function setUp(): void
    {
        $this->db = $this->libraryDatabase($this->createTemporaryDirectory('inventory-repo'))->getDb();
        $this->repository = new SubtitleInventoryRepository($this->openLibraryDatabase(), self::createStub(LoggerInterface::class), new SqliteRunnerFactory(), resultHandler: new \App\Core\Utils\ResultHandler(self::createStub(LoggerInterface::class)), );
        $this->show = $this->seedShow($this->db, 'Show', '/tv/Show');
    }

    protected function tearDown(): void
    {
        $this->closeLibraryDatabases();
    }

    public function testVideosByIdSkipDeletedRowsAndOtherFiles(): void
    {
        $e2 = $this->seedVideo($this->db, $this->show, '/tv/Show/S01/Show S01E02.mkv', [2]);
        $e1 = $this->seedVideo($this->db, $this->show, '/tv/Show/S01/Show S01E01.MP4', [1], size: 77, mtime: 88);
        $deleted = $this->seedFile($this->db, '/tv/Show/S01/Old.mkv', deletedAt: '2026-01-01 00:00:00');
        $subtitle = $this->seedFile($this->db, '/tv/Show/S01/Show S01E01.en.srt');

        $result = $this->repository->findVideosByIds([$e2, $e1, $deleted, $subtitle, 424242], self::VIDEO);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $rows = $result->getValue();
        self::assertSame([$e1, $e2], array_map(static fn(InventoryVideoRow $row): int => $row->id, $rows));
        self::assertSame('Show S01E01.MP4', $rows[0]->filename);
        self::assertSame(77, $rows[0]->fileSize);
        self::assertSame(88, $rows[0]->fileMtime);
        self::assertSame('Show', $rows[0]->titleName);
    }

    public function testNoIdsReadNothing(): void
    {
        $result = $this->repository->findVideosByIds([], self::VIDEO);

        self::assertTrue($result->isSuccess());
        self::assertSame([], $result->getValue());
    }

    public function testNoExtensionsMatchNothingRatherThanFailing(): void
    {
        $id = $this->seedVideo($this->db, $this->show, '/tv/Show/S01/Show S01E01.mkv', [1]);

        $result = $this->repository->findVideosByIds([$id], []);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([], $result->getValue());
    }

    public function testVideosUnderAFolderIncludeSubfoldersAndStopAtTheLimit(): void
    {
        $this->seedVideo($this->db, $this->show, '/tv/Show/Season 02/Show S02E01.mkv', []);
        $this->seedVideo($this->db, $this->show, '/tv/Show/Season 01/Show S01E10.mkv', [10]);
        $this->seedVideo($this->db, $this->show, '/tv/Show/Season 01/Show S01E02.mkv', [2]);
        $this->seedVideo($this->db, $this->show, '/tv/Show 2/Season 01/Other S01E01.mkv', []);
        $this->seedFile($this->db, '/tv/Show/Season 01/Show S01E02.en.srt');

        $all = $this->repository->findVideosUnderFolder('/tv/Show', self::VIDEO, 100);
        $two = $this->repository->findVideosUnderFolder('/tv/Show/', self::VIDEO, 2);

        self::assertTrue($all->isSuccess(), $all->getMessage());
        self::assertTrue($two->isSuccess(), $two->getMessage());
        // Natural order, so E02 sorts before E10, and `Show 2` is a sibling, not a child.
        self::assertSame(
            ['/tv/Show/Season 01/Show S01E02.mkv', '/tv/Show/Season 01/Show S01E10.mkv', '/tv/Show/Season 02/Show S02E01.mkv'],
            array_map(static fn(InventoryVideoRow $row): string => $row->filePath, $all->getValue()),
        );
        self::assertCount(2, $two->getValue());
    }

    public function testAnEmptyFolderIsRefused(): void
    {
        self::assertTrue($this->repository->findVideosUnderFolder('', self::VIDEO, 10)->isFailure());
    }

    public function testEpisodesComeFromTheIdentityChainInPositionOrder(): void
    {
        $double = $this->seedVideo($this->db, $this->show, '/tv/Show/S01/Show S01E03-E04.mkv', [3, 4], 'Two Parts');
        $movie = $this->seedFile($this->db, '/tv/Show/S01/Extra.mkv');

        $result = $this->repository->findEpisodes([$double, $movie]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(
            [$double => [['season' => 1, 'episode' => 3, 'name' => 'Two Parts'], ['season' => 1, 'episode' => 4, 'name' => 'Two Parts']]],
            $result->getValue(),
        );
    }

    public function testTextTracksComeInStreamOrderPerVideo(): void
    {
        $first = $this->seedVideo($this->db, $this->show, '/tv/Show/S01/A.mkv', [1]);
        $second = $this->seedVideo($this->db, $this->show, '/tv/Show/S01/B.mkv', [2]);
        $this->seedTextTrack($this->db, $first, ['stream_order' => 5, 'title' => 'Late', 'language' => 'es']);
        $this->seedTextTrack($this->db, $first, ['stream_order' => 2, 'title' => 'Early', 'language' => 'en', 'element_count' => 611, 'forced' => 1]);
        $this->seedTextTrack($this->db, $second, ['stream_order' => 3, 'title' => 'Only']);

        $result = $this->repository->findTextTracks([$first, $second]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $tracks = $result->getValue();
        self::assertSame(['Early', 'Late'], array_map(static fn(MediaInfoText $track): ?string => $track->title, $tracks[$first]));
        self::assertSame(611, $tracks[$first][0]->elementCount);
        self::assertTrue($tracks[$first][0]->forced);
        self::assertSame(['Only'], array_map(static fn(MediaInfoText $track): ?string => $track->title, $tracks[$second]));
    }

    public function testRuntimesSkipAVideoWithoutADuration(): void
    {
        $timed = $this->seedVideo($this->db, $this->show, '/tv/Show/S01/A.mkv', [1]);
        $untimed = $this->seedVideo($this->db, $this->show, '/tv/Show/S01/B.mkv', [2]);
        $this->seedRuntime($this->db, $timed, 1418.5);

        $result = $this->repository->findRuntimes([$timed, $untimed]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([$timed => 1418.5], $result->getValue());
    }

    public function testIndexedSubtitlesAreThoseDirectlyInsideTheFolderAsSpelled(): void
    {
        $inside = $this->seedFile($this->db, '/tv/Show/S01/Show S01E01.en.srt');
        $this->seedFile($this->db, '/tv/Show/S01/Subs/Show S01E01.fr.srt');
        $this->seedFile($this->db, '/tv/Show/s01/Show S01E01.de.srt');
        $this->seedFile($this->db, '/tv/Show/S01/Show S01E01.nfo');
        $this->seedFile($this->db, '/tv/Show/S01/Show S01E01.es.srt', deletedAt: '2026-01-01 00:00:00');

        $result = $this->repository->findIndexedSubtitles(['/tv/Show/S01'], ['srt']);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([['id' => $inside, 'file_path' => '/tv/Show/S01/Show S01E01.en.srt']], $result->getValue());
        self::assertSame([], $this->repository->findIndexedSubtitles([], ['srt'])->getValue());
    }
}
