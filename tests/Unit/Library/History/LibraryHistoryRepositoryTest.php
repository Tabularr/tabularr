<?php

declare(strict_types=1);

namespace Tests\Unit\Library\History;

use App\Config\Model\MediaKind;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Library\History\FileHistoryStatus;
use App\Library\History\HistoryFile;
use App\Library\History\HistoryScope;
use App\Library\History\HistoryTitle;
use App\Library\History\LibraryHistoryRepository;
use App\Library\History\TitleHistoryStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;

/**
 * Runs the history reads against the current schema, over a library that converted, trashed,
 * lost, moved and dropped files around one date.
 */
final class LibraryHistoryRepositoryTest extends TestCase
{
    use AssertsResults;

    private const string DATE = '2026-09-15 00:00:00';
    private const string EARLY = '2026-08-13 00:00:00';

    private SqliteConnection $db;
    private LibraryHistoryRepository $repository;
    private int $shows;
    private int $oldShows;
    private int $workFolder;

    /** @var array<string, int> */
    private array $titles = [];

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $logger = self::createStub(LoggerInterface::class);
        (new CurrentSchema($main, new SchemaDdlOperations($main, $logger)))->create();
        $this->repository = new LibraryHistoryRepository($main, new SqliteRunnerFactory(), $logger, new ResultHandler($logger));

        $this->shows = $this->library('Shows', 'library', null);
        $this->oldShows = $this->library('Old Shows', 'library', '2026-11-07 17:14:15');
        $this->workFolder = $this->library('detect', 'work_folder', null);
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testAnEmptyDatabaseHasNoFirstIndexedDate(): void
    {
        self::assertNull(self::assertSucceeded($this->repository->firstIndexedAt()));
    }

    public function testTheFirstIndexedDateCountsDeletedVersions(): void
    {
        $this->seedLibrary();

        self::assertSame(strtotime('2026-08-10 00:00:00 UTC'), self::assertSucceeded($this->repository->firstIndexedAt()));
    }

    public function testFilesAtADateMarkEachLogicalFileHereOrRemoved(): void
    {
        $this->seedLibrary();

        $files = $this->filesAt(false);

        self::assertSame([
            '/shows/A/S01E01.mkv' => FileHistoryStatus::Here,
            '/shows/A/S01E02.avi' => FileHistoryStatus::Here,
            '/shows/A/S01E03-E04.mkv' => FileHistoryStatus::Removed,
            '/shows/At/boundary.mkv' => FileHistoryStatus::Here,
            '/shows/B/B.mkv' => FileHistoryStatus::Removed,
            '/shows/E/E.mkv' => FileHistoryStatus::Removed,
            '/shows/F/S01E01.mkv' => FileHistoryStatus::Here,
            '/shows/T/T.mkv' => FileHistoryStatus::Removed,
            '/shows/W/W.mkv' => FileHistoryStatus::Here,
            '/old/G/G.mkv' => FileHistoryStatus::LibraryRemoved,
        ], array_map(static fn(HistoryFile $file): FileHistoryStatus => $file->status, $files));
    }

    /** A file without a title, as an artist folder's picture is, is listed with no title. */
    public function testAFileWithoutATitleIsListedWithNoTitle(): void
    {
        $this->seedLibrary();
        $untitled = $this->file($this->item($this->title('Z', 'movie', null, 900, null), []), $this->shows, '/shows/folder.jpg', 10, self::EARLY, null, null);
        $this->db->exec("UPDATE media_files SET media_item_id = NULL WHERE id = $untitled");

        $file = $this->filesAt(false)['/shows/folder.jpg'] ?? null;

        self::assertNotNull($file);
        self::assertSame(FileHistoryStatus::Here, $file->status);
        self::assertSame(0, $file->title->id);
    }

    /**
     * A removed file without a title is in the removed list by its path, with its removal, and a
     * file at a path that holds a live version again is not.
     */
    public function testARemovedFileWithoutATitleIsListedAsRemoved(): void
    {
        $this->seedLibrary();
        $item = $this->item($this->title('Z', 'movie', null, 900, null), []);
        $gone = $this->file($item, $this->shows, '/shows/Artist/folder.jpg', 10, self::EARLY, '2026-10-04 00:00:00', 'missing');
        $back = $this->file($item, $this->shows, '/shows/Artist/artist.nfo', 10, self::EARLY, '2026-10-04 00:00:00', 'missing');
        $this->file($item, $this->shows, '/shows/Artist/artist.nfo', 10, '2026-10-05 00:00:00', null, null);
        $this->db->exec("UPDATE media_files SET media_item_id = NULL WHERE file_path LIKE '/shows/Artist/%'");
        $this->db->exec("INSERT INTO media_file_trash_entries (media_file_id, trashed_path, trashed_reason, task_key) VALUES ($gone, '/trash/folder.jpg', 'trashed', 'abcd1234')");

        self::assertContains('/shows/Artist/folder.jpg', $this->removedAfter(strtotime(self::DATE . ' UTC')));
        self::assertNotContains('/shows/Artist/artist.nfo', $this->removedAfter(null));

        $removed = $this->filesAt(true);
        self::assertArrayHasKey('/shows/Artist/folder.jpg', $removed);
        self::assertArrayNotHasKey('/shows/Artist/artist.nfo', $removed);
        $file = $removed['/shows/Artist/folder.jpg'];
        self::assertNotNull($file->removal);
        self::assertSame('2026-10-04 00:00:00', $file->removal->removedAt);
        self::assertSame('abcd1234', $file->removal->taskKey);
        self::assertTrue($file->removal->inTrash);
        self::assertSame(0, $file->title->id);
        self::assertSame(FileHistoryStatus::Here, $this->filesAt(false)['/shows/Artist/artist.nfo']->status);
        self::assertSame($back, $this->filesAt(false)['/shows/Artist/artist.nfo']->mediaFileId);
    }

    public function testAConvertedFileIsListedAsTheVersionPresentOnTheDate(): void
    {
        $this->seedLibrary();

        $converted = $this->filesAt(false)['/shows/A/S01E02.avi'];

        self::assertNull($converted->removal);
        self::assertSame(1500, $converted->size);
        self::assertSame([[1, 2]], $converted->episodes);
    }

    public function testATrashedFileCarriesItsTaskItsTrashCopyAndItsEntries(): void
    {
        $this->seedLibrary();

        $trashed = $this->filesAt(false)['/shows/A/S01E03-E04.mkv'];

        self::assertNotNull($trashed->removal);
        self::assertSame('2026-10-02 08:00:00', $trashed->removal->removedAt);
        self::assertSame('trashed', $trashed->removal->reason);
        self::assertSame('abcd1234', $trashed->removal->taskKey);
        self::assertTrue($trashed->removal->inTrash);
        self::assertSame([[1, 3], [1, 4]], $trashed->episodes);
        self::assertSame('Alpha', $trashed->title->title);
        self::assertSame(MediaKind::Series, $trashed->title->kind);
        self::assertSame(100, $trashed->title->tvdbId);
        self::assertSame(200, $trashed->title->tmdbId);
        self::assertSame('tt0000001', $trashed->title->imdbId);
    }

    public function testAFileDeletedOutsideTheAppNamesTheLastTaskThatEvaluatedIt(): void
    {
        $this->seedLibrary();

        $files = $this->filesAt(false);

        self::assertNotNull($files['/shows/B/B.mkv']->removal);
        self::assertNull($files['/shows/B/B.mkv']->removal->taskKey);
        self::assertNull($files['/shows/B/B.mkv']->removal->inTrash);
        self::assertNotNull($files['/shows/E/E.mkv']->removal);
        self::assertSame('beef0002', $files['/shows/E/E.mkv']->removal->taskKey);
    }

    public function testTwoVersionsRemovedTogetherReportTheLaterOne(): void
    {
        $this->seedLibrary();

        $removal = $this->filesAt(false)['/shows/T/T.mkv']->removal;

        self::assertNotNull($removal);
        self::assertSame('missing', $removal->reason);
    }

    public function testRemovedOnlyListsTheFilesWhoseItemHasNoLiveVersion(): void
    {
        $this->seedLibrary();

        self::assertSame(
            ['/shows/A/S01E03-E04.mkv', '/shows/B/B.mkv', '/shows/E/E.mkv', '/shows/T/T.mkv', '/old/G/G.mkv'],
            array_keys($this->filesAt(true)),
        );
    }

    public function testAScopeListsOnlyItsLibraries(): void
    {
        $this->seedLibrary();

        $paths = [];
        self::assertSucceeded($this->repository->streamFilesAt(
            strtotime(self::DATE . ' UTC'),
            new HistoryScope([$this->oldShows]),
            false,
            static function (HistoryFile $file) use (&$paths): bool {
                $paths[] = $file->path;
                return true;
            },
        ));

        self::assertSame(['/old/G/G.mkv'], $paths);
    }

    public function testAFolderAndFileScopeListsWhatIsUnderIt(): void
    {
        $this->seedLibrary();

        self::assertSame(
            ['/shows/A/S01E01.mkv', '/shows/A/S01E02.avi', '/shows/A/S01E03-E04.mkv', '/shows/B/B.mkv'],
            $this->pathsAt(new HistoryScope([], ['/shows/A'], ['/shows/B/B.mkv'])),
        );
        self::assertSame(['/shows/B/B.mkv'], $this->pathsAt(new HistoryScope([$this->shows], [], ['/shows/B/B.mkv', '/old/G/G.mkv'])));
    }

    public function testAScopeWithRemovedLibrariesAddsTheirFilesToItsLibrariesAndPaths(): void
    {
        $this->seedLibrary();

        self::assertSame(['/shows/B/B.mkv'], $this->pathsAt(new HistoryScope([], [], ['/shows/B/B.mkv'])));
        self::assertSame(['/shows/B/B.mkv', '/old/G/G.mkv'], $this->pathsAt(new HistoryScope([], [], ['/shows/B/B.mkv'], true)), 'The removed library streams as its own chunk after the paths.');
        self::assertNotContains('/old/G/G.mkv', $this->pathsAt(new HistoryScope([$this->shows])));
        self::assertContains('/old/G/G.mkv', $this->pathsAt(new HistoryScope([$this->shows], [], [], true)));
    }

    public function testNestedFoldersInSeparateChunksListAFileOncePerChunk(): void
    {
        $this->seedLibrary();
        $directories = array_merge(['/shows/A'], array_map(static fn(int $n): string => '/elsewhere/' . $n, range(1, 200)), ['/shows']);

        $paths = $this->pathsAt(new HistoryScope([], $directories));

        self::assertSame(2, count(array_keys($paths, '/shows/A/S01E01.mkv', true)));
        self::assertSame(1, count(array_keys($paths, '/shows/B/B.mkv', true)));
    }

    public function testATitleReadRefusesAFolderScope(): void
    {
        $result = $this->repository->streamTitlesAt(strtotime(self::DATE . ' UTC'), new HistoryScope([], ['/shows']), false, static fn(): bool => true);

        self::assertTrue($result->isFailure());
    }

    public function testTheLiveFileIdFollowsAFileReplacedInPlace(): void
    {
        $this->seedLibrary();
        $replaced = $this->item($this->title('R', 'movie', null, 1300, null), []);
        $old = $this->file($replaced, $this->shows, '/shows/R/R.mkv', 10, self::EARLY, '2026-10-04 00:00:00', 'processed');
        $new = $this->file($replaced, $this->shows, '/shows/R/R.mkv', 12, '2026-10-04 00:00:00', null, null);
        $other = $this->item($this->title('S', 'movie', null, 1400, null), []);
        $this->file($other, $this->shows, '/shows/S/S.mkv', 10, self::EARLY, '2026-10-04 00:00:00', 'missing');
        $this->file($this->item($this->title('S2', 'movie', null, 1500, null), []), $this->shows, '/shows/S/S.mkv', 10, '2026-10-04 00:00:00', null, null);

        $files = $this->filesAt(false);

        self::assertSame($old, $files['/shows/R/R.mkv']->mediaFileId);
        self::assertSame($new, $files['/shows/R/R.mkv']->liveFileId);
        self::assertSame(FileHistoryStatus::Here, $files['/shows/R/R.mkv']->status);
        self::assertSame($files['/shows/A/S01E01.mkv']->mediaFileId, $files['/shows/A/S01E01.mkv']->liveFileId);
        self::assertNull($files['/shows/A/S01E02.avi']->liveFileId);
        self::assertNull($files['/shows/B/B.mkv']->liveFileId);
        self::assertNull($files['/shows/S/S.mkv']->liveFileId);
        self::assertSame(FileHistoryStatus::Removed, $files['/shows/S/S.mkv']->status);
    }

    public function testRemovedAfterADateListsEachRemovedItemsLastVersion(): void
    {
        $this->seedLibrary();

        self::assertSame(
            ['/shows/A/S01E03-E04.mkv', '/shows/B/B.mkv', '/shows/E/E.mkv', '/shows/H/H.mkv', '/shows/T/T.mkv', '/old/G/G.mkv'],
            $this->removedAfter(strtotime(self::DATE . ' UTC')),
        );
    }

    public function testRemovedAfterNoDateListsEveryRemovalTheHistoryHolds(): void
    {
        $this->seedLibrary();

        self::assertSame(
            ['/shows/A/S01E03-E04.mkv', '/shows/At/gone-at-date.mkv', '/shows/B/B.mkv', '/shows/E/E.mkv', '/shows/Early/early.mkv', '/shows/H/H.mkv', '/shows/T/T.mkv', '/old/G/G.mkv'],
            $this->removedAfter(null),
        );
    }

    /**
     * Each copy of an episode has a line of versions of its own. A copy that left while another
     * stays is no removal of the episode, and when every copy is gone the episode is removed once,
     * by the copy that left last.
     */
    public function testAnEpisodeIsRemovedOnlyWhenEveryCopyIsGoneAndThenOnce(): void
    {
        $show = $this->title('K', 'series', 1300, null, null);
        $this->file($this->item($show, [1]), $this->shows, '/shows/K/S01E01 720p.mkv', 10, self::EARLY, '2026-10-01 00:00:00', 'missing');
        $this->file($this->item($show, [1]), $this->shows, '/shows/K/S01E01 1080p.mkv', 10, self::EARLY, null, null);
        $this->file($this->item($show, [2]), $this->shows, '/shows/K/S01E02 720p.mkv', 10, self::EARLY, '2026-10-01 00:00:00', 'missing');
        $this->file($this->item($show, [2]), $this->shows, '/shows/K/S01E02 1080p.mkv', 10, self::EARLY, '2026-10-02 00:00:00', 'missing');
        $this->file($this->item($show, [2, 3]), $this->shows, '/shows/K/S01E02-E03.mkv', 10, self::EARLY, '2026-10-01 00:00:00', 'missing');

        self::assertSame(['/shows/K/S01E02 1080p.mkv', '/shows/K/S01E02-E03.mkv'], $this->removedAfter(null));
    }

    /**
     * A file is removed only while one of its episodes has no file now. Each case lists its files as
     * the episodes they hold, when each arrived and left, and whether it is a side file, and what each
     * list says: the removed files with the episodes still missing where others of the file are back,
     * and the files of the date with what became of them.
     *
     * @param list<array{0: string, 1: list<int>, 2?: string|null, 3?: string|null, 4?: array<string, mixed>}> $files
     * @param array<string, list<array{int|null, int}>> $removed
     * @param array<string, string> $atDate Each file of the date as `here`, or as when it was removed.
     */
    #[DataProvider('episodesOfFiles')]
    public function testAFileIsRemovedOnlyWhileOneOfItsEpisodesHasNoFile(string $kind, array $files, array $removed, array $atDate): void
    {
        $title = $this->title('M', $kind, $kind === 'series' ? 1400 : null, 1401, null);
        $videos = [];
        foreach ($files as $file) {
            [$name, $episodes] = $file;
            $item = $this->item($title, $episodes, RowCast::int($file[4]['part'] ?? 1));
            if (isset($file[4]['beside']) || isset($file[4]['side'])) {
                $video = $videos[RowCast::string($file[4]['beside'] ?? null)] ?? 'NULL';
                $this->db->exec("UPDATE media_items SET kind = 'companion', video_item_id = $video WHERE id = $item");
            }
            $videos[$name] = $item;
            $this->file($item, $this->shows, '/shows/M/' . $name, 10, $file[2] ?? self::EARLY, $file[3] ?? null, isset($file[3]) ? 'missing' : null);
        }

        $after = $this->listed(fn(\Closure $onFile): Result => $this->repository->streamRemovedAfter(null, HistoryScope::everyLibrary(), $onFile));
        self::assertSame($removed, array_map(static fn(HistoryFile $file): array => $file->missingEpisodes, $after), 'The removed files, and which of their episodes are missing where others are back.');

        $date = RowCast::int(strtotime(self::DATE . ' UTC'));
        $then = array_map(
            static fn(HistoryFile $file): string => $file->removal === null ? 'here' : substr($file->removal->removedAt, 0, 10),
            $this->listed(fn(\Closure $onFile): Result => $this->repository->streamFilesAt($date, HistoryScope::everyLibrary(), false, $onFile)),
        );
        ksort($then);
        self::assertSame($atDate, $then, 'The files of the date.');

        $lost = array_keys($this->listed(fn(\Closure $onFile): Result => $this->repository->streamFilesAt($date, HistoryScope::everyLibrary(), true, $onFile)));
        sort($lost);
        self::assertSame(array_keys(array_filter($then, static fn(string $says): bool => $says !== 'here')), $lost, 'The removed files of the date alone are the ones the whole list marks.');
        self::assertSame($removed === [], $lost === [], 'Both lists know a removal, or neither does.');
    }

    /**
     * The files a stream of the history gives, by file name.
     *
     * @param \Closure(\Closure(HistoryFile): bool): Result<int> $stream
     * @return array<string, HistoryFile>
     */
    private function listed(\Closure $stream): array
    {
        $listed = [];
        self::assertSucceeded($stream(static function (HistoryFile $file) use (&$listed): bool {
            $listed[basename($file->path)] = $file;

            return true;
        }));

        return $listed;
    }

    /** @return iterable<string, array{string, list<array<int, mixed>>, array<string, list<array{int|null, int}>>, array<string, string>}> */
    public static function episodesOfFiles(): iterable
    {
        $gone = '2026-10-01 00:00:00';
        $late = '2026-10-02 00:00:00';
        $later = '2026-10-03 00:00:00';

        yield 'a double replaced by two singles' => ['series', [['E1-E2.mkv', [1, 2], null, $gone], ['E1.mkv', [1], $gone], ['E2.mkv', [2], $gone]], [], ['E1-E2.mkv' => 'here']];
        yield 'two singles replaced by a double' => ['series', [['E1.mkv', [1], null, $gone], ['E2.mkv', [2], null, $gone], ['E1-E2.mkv', [1, 2], $gone]], [], ['E1.mkv' => 'here', 'E2.mkv' => 'here']];
        yield 'a double of which one episode is back' => ['series', [['E1-E2.mkv', [1, 2], null, $gone], ['E1.mkv', [1], $gone]], ['E1-E2.mkv' => [[1, 2]]], ['E1-E2.mkv' => '2026-10-01']];
        yield 'a double of which the later single left' => [
            'series',
            [['E1-E2.mkv', [1, 2], null, $gone], ['E1.mkv', [1], $gone], ['E2.mkv', [2], $gone, $late]],
            ['E2.mkv' => []],
            ['E1-E2.mkv' => '2026-10-02'],
        ];
        yield 'a double, and then a single of one of its episodes, gone' => [
            'series',
            [['E1-E2.mkv', [1, 2], null, $gone], ['E1.mkv', [1], $gone, $late]],
            ['E1-E2.mkv' => [], 'E1.mkv' => []],
            ['E1-E2.mkv' => '2026-10-01'],
        ];
        yield 'a double gone whole' => ['series', [['E1-E2.mkv', [1, 2], null, $gone]], ['E1-E2.mkv' => []], ['E1-E2.mkv' => '2026-10-01']];
        yield 'three episodes of which the first and the last are missing' => ['series', [['E1-E3.mkv', [1, 2, 3], null, $gone], ['E2.mkv', [2], $gone]], ['E1-E3.mkv' => [[1, 1], [1, 3]]], ['E1-E3.mkv' => '2026-10-01']];
        yield 'one copy of two left' => ['series', [['a.mkv', [1], null, $gone], ['b.mkv', [1]]], [], ['a.mkv' => 'here', 'b.mkv' => 'here']];
        yield 'both copies left, the one that left last is listed' => ['series', [['a.mkv', [1], null, $gone], ['b.mkv', [1], null, $late]], ['b.mkv' => []], ['a.mkv' => '2026-10-02', 'b.mkv' => '2026-10-02']];
        yield 'a copy that came after the date left too' => ['series', [['a.mkv', [1], null, $gone], ['b.mkv', [1], $gone, $later]], ['b.mkv' => []], ['a.mkv' => '2026-10-03']];
        yield 'the second part of an episode' => ['series', [['cd1.mkv', [1]], ['cd2.mkv', [1], null, $gone, ['part' => 2]]], ['cd2.mkv' => []], ['cd1.mkv' => 'here', 'cd2.mkv' => '2026-10-01']];
        yield 'the second part of a film' => ['movie', [['cd1.mkv', []], ['cd2.mkv', [], null, $gone, ['part' => 2]]], ['cd2.mkv' => []], ['cd1.mkv' => 'here', 'cd2.mkv' => '2026-10-01']];
        yield 'a copy of a film' => ['movie', [['a.mkv', [], null, $gone], ['b.mkv', []]], [], ['a.mkv' => 'here', 'b.mkv' => 'here']];
        yield 'a song, and an album in one file of which one song is back' => ['music', [['album.flac', [1, 2], null, $gone], ['02.flac', [2], $gone]], ['album.flac' => [[1, 1]]], ['album.flac' => '2026-10-01']];
        yield 'a video and its subtitle gone together' => [
            'series',
            [['E1.mkv', [1], null, $gone], ['E1.srt', [1], null, $gone, ['beside' => 'E1.mkv']]],
            ['E1.mkv' => []],
            ['E1.mkv' => '2026-10-01', 'E1.srt' => '2026-10-01'],
        ];
        yield 'a video whose subtitle stays' => ['series', [['E1.mkv', [1], null, $gone], ['E1.srt', [1], null, null, ['beside' => 'E1.mkv']]], ['E1.mkv' => []], ['E1.mkv' => '2026-10-01', 'E1.srt' => 'here']];
        yield 'a film whose poster stays' => ['movie', [['film.mkv', [], null, $gone], ['poster.jpg', [], null, null, ['side' => true]]], ['film.mkv' => []], ['film.mkv' => '2026-10-01', 'poster.jpg' => 'here']];
        yield 'a subtitle whose video stays' => ['series', [['E1.mkv', [1]], ['E1.srt', [1], null, $gone, ['beside' => 'E1.mkv']]], [], ['E1.mkv' => 'here', 'E1.srt' => 'here']];
    }

    public function testTitlesAtADateRollUpTheirFilesThenAndNow(): void
    {
        $this->seedLibrary();

        $titles = $this->titlesAt(false);

        self::assertSame(['A', 'At', 'B', 'E', 'F', 'G', 'T', 'W'], array_keys($titles));
        $alpha = $titles['A'];
        self::assertSame(TitleHistoryStatus::PartlyRemoved, $alpha->status);
        self::assertSame(3, $alpha->filesThen);
        self::assertSame(1000 + 1500 + 2000, $alpha->sizeThen);
        self::assertSame(1, $alpha->filesRemoved);
        self::assertSame(2, $alpha->filesNow);
        self::assertSame('2026-10-02 08:00:00', $alpha->removedAt);
        self::assertSame($this->shows, $alpha->libraryId);
        self::assertNull($alpha->heldByTitleId);
        self::assertSame(TitleHistoryStatus::Here, $titles['At']->status);
        self::assertSame(TitleHistoryStatus::LibraryRemoved, $titles['G']->status);
        self::assertFalse($alpha->waitsInWorkFolder());
    }

    public function testATitleWhoseFilesWaitInAWorkFolderIsHereWithItsFiles(): void
    {
        $this->seedLibrary();

        $waiting = $this->titlesAt(false)['W'];

        self::assertSame(TitleHistoryStatus::Here, $waiting->status);
        self::assertSame(0, $waiting->filesNow);
        self::assertSame(1, $waiting->filesInWorkFolders);
        self::assertSame(0, $waiting->filesRemoved);
        self::assertTrue($waiting->waitsInWorkFolder());
        self::assertNull($waiting->heldByTitleId);
    }

    public function testARemovedTitleNamesALiveTitleOfTheSameKindThatSharesAnId(): void
    {
        $this->seedLibrary();

        $titles = $this->titlesAt(false);

        self::assertSame(TitleHistoryStatus::Removed, $titles['B']->status);
        self::assertSame($this->titles['C'], $titles['B']->heldByTitleId);
        // Title F shares E's TMDB id but is a series, and TMDB numbers movies and series apart.
        self::assertSame(TitleHistoryStatus::Removed, $titles['E']->status);
        self::assertNull($titles['E']->heldByTitleId);
    }

    public function testRemovedOnlyTitlesAreTheTitlesThatLostAListedFile(): void
    {
        $this->seedLibrary();

        self::assertSame(['A', 'B', 'E', 'G', 'T'], array_keys($this->titlesAt(true)));
    }

    public function testACallbackThatReturnsFalseStopsTheStream(): void
    {
        $this->seedLibrary();

        $seen = 0;
        $result = $this->repository->streamFilesAt(
            strtotime(self::DATE . ' UTC'),
            HistoryScope::everyLibrary(),
            false,
            static function () use (&$seen): bool {
                $seen++;
                return false;
            },
        );

        self::assertSame(1, self::assertSucceeded($result));
        self::assertSame(1, $seen);
    }

    public function testAQueryFailureIsAHandledFailureRatherThanAnEmptyList(): void
    {
        $this->db->exec('DROP TABLE media_file_trash_entries');

        $result = $this->repository->streamFilesAt(strtotime(self::DATE . ' UTC'), HistoryScope::everyLibrary(), false, static fn(): bool => true);

        self::assertTrue($result->isFailure());
        self::assertTrue($result->isHandled());
    }

    /**
     * Seeds the library the tests read. The date is 2026-09-15.
     *
     * A converts E02 after the date, trashes the double episode E03-E04 and keeps E01. At has a
     * file indexed at the date exactly and one removed at the date exactly, which is not after it. B and E go missing,
     * C holds B's TMDB id after the date, and F is a series sharing E's. G's library leaves the
     * app. H arrives and goes after the date, Early goes before it, and T's two versions go in
     * the same second. W's file moves into the work folder after the date, so W and its file
     * are still here. The work folder's own file is never listed.
     */
    private function seedLibrary(): void
    {
        $alpha = $this->title('A', 'series', 100, 200, 'tt0000001');
        $this->file($this->item($alpha, [1]), $this->shows, '/shows/A/S01E01.mkv', 1000, self::EARLY, null, null);
        $converted = $this->item($alpha, [2]);
        $this->file($converted, $this->shows, '/shows/A/S01E02.avi', 1500, self::EARLY, '2026-10-01 08:00:00', 'processed');
        $this->file($converted, $this->shows, '/shows/A/S01E02.mkv', 900, '2026-10-01 08:00:00', null, null);
        $double = $this->file($this->item($alpha, [3, 4]), $this->shows, '/shows/A/S01E03-E04.mkv', 2000, self::EARLY, '2026-10-02 08:00:00', 'trashed');
        $this->db->exec("INSERT INTO media_file_trash_entries (media_file_id, trashed_path, trashed_reason, task_key) VALUES ($double, '/trash/S01E03-E04.mkv', 'trashed', 'abcd1234')");

        $at = $this->title('At', 'movie', null, 500, null);
        $this->file($this->item($at, []), $this->shows, '/shows/At/boundary.mkv', 10, self::DATE, null, null);
        // Its second part, because another file of the same part would be a copy of the one that stays.
        $this->file($this->item($at, [], 2), $this->shows, '/shows/At/gone-at-date.mkv', 10, self::EARLY, self::DATE, 'missing');

        $this->file($this->item($this->title('B', 'movie', null, 300, null), []), $this->shows, '/shows/B/B.mkv', 3000, self::EARLY, '2026-10-05 08:00:00', 'missing');
        $this->file($this->item($this->title('C', 'movie', null, 300, null), []), $this->shows, '/shows/C/C.mkv', 3000, '2026-10-06 08:00:00', null, null);

        $lost = $this->file($this->item($this->title('E', 'movie', null, 400, null), []), $this->shows, '/shows/E/E.mkv', 4000, self::EARLY, '2026-10-07 08:00:00', 'missing');
        $this->db->exec("INSERT INTO media_file_events (media_file_id, task_key, kind, created_at) VALUES ($lost, 'beef0001', 'evaluated', '2026-09-01 00:00:00')");
        $this->db->exec("INSERT INTO media_file_events (media_file_id, task_key, kind, created_at) VALUES ($lost, 'beef0002', 'evaluated', '2026-09-02 00:00:00')");
        $this->db->exec("INSERT INTO media_file_events (media_file_id, task_key, kind, created_at) VALUES ($lost, 'cafe0003', 'media_manager_tag_added', '2026-09-03 00:00:00')");
        $this->file($this->item($this->title('F', 'series', 401, 400, null), [1]), $this->shows, '/shows/F/S01E01.mkv', 10, self::EARLY, null, null);

        $this->file($this->item($this->title('G', 'series', 700, null, null), [1]), $this->oldShows, '/old/G/G.mkv', 7000, self::EARLY, '2026-11-07 17:14:15', 'library_deleted');

        $this->file($this->item($this->title('H', 'movie', null, 800, null), []), $this->shows, '/shows/H/H.mkv', 10, '2026-09-20 00:00:00', '2026-10-10 00:00:00', 'missing');
        $this->file($this->item($this->title('Early', 'movie', null, 900, null), []), $this->shows, '/shows/Early/early.mkv', 10, '2026-08-10 00:00:00', '2026-09-01 00:00:00', 'missing');

        $twin = $this->item($this->title('T', 'movie', null, 1000, null), []);
        $this->file($twin, $this->shows, '/shows/T/T.mkv', 10, self::EARLY, '2026-10-20 00:00:00', 'moved');
        $this->file($twin, $this->shows, '/shows/T/T.mkv', 10, '2026-10-20 00:00:00', '2026-10-20 00:00:00', 'missing');

        $this->file($this->item($this->title('Work', 'movie', null, 1100, null), []), $this->workFolder, '/work/Work.mkv', 10, self::EARLY, '2026-10-01 00:00:00', 'missing');

        $waiting = $this->item($this->title('W', 'movie', null, 1200, null), []);
        $this->file($waiting, $this->shows, '/shows/W/W.mkv', 10, self::EARLY, '2026-10-03 00:00:00', 'moved');
        $this->file($waiting, $this->workFolder, '/work/W.mkv', 10, '2026-10-03 00:00:00', null, null);
    }

    /** @return array<string, HistoryFile> */
    private function filesAt(bool $removedOnly): array
    {
        $files = [];
        self::assertSucceeded($this->repository->streamFilesAt(
            strtotime(self::DATE . ' UTC'),
            HistoryScope::everyLibrary(),
            $removedOnly,
            static function (HistoryFile $file) use (&$files): bool {
                $files[$file->path] = $file;
                return true;
            },
        ));

        // The stream runs in path order, and the expected lists read better by title.
        uksort($files, self::byFolder(...));
        return $files;
    }

    /** @return list<string> */
    private function pathsAt(HistoryScope $scope): array
    {
        $paths = [];
        self::assertSucceeded($this->repository->streamFilesAt(
            strtotime(self::DATE . ' UTC'),
            $scope,
            false,
            static function (HistoryFile $file) use (&$paths): bool {
                $paths[] = $file->path;
                return true;
            },
        ));

        return $paths;
    }

    /** @return list<string> */
    private function removedAfter(?int $after): array
    {
        $paths = [];
        self::assertSucceeded($this->repository->streamRemovedAfter(
            $after,
            HistoryScope::everyLibrary(),
            static function (HistoryFile $file) use (&$paths): bool {
                $paths[] = $file->path;
                return true;
            },
        ));
        usort($paths, self::byFolder(...));
        return $paths;
    }

    /** @return array<string, HistoryTitle> */
    private function titlesAt(bool $removedOnly): array
    {
        $titles = [];
        self::assertSucceeded($this->repository->streamTitlesAt(
            strtotime(self::DATE . ' UTC'),
            HistoryScope::everyLibrary(),
            $removedOnly,
            static function (HistoryTitle $title) use (&$titles): bool {
                $titles[basename($title->title->titlePath)] = $title;
                return true;
            },
        ));
        ksort($titles, SORT_STRING);
        return $titles;
    }

    /** Orders the shows library's paths before the old library's, each in path order. */
    private static function byFolder(string $a, string $b): int
    {
        return [!str_starts_with($a, '/shows/'), $a] <=> [!str_starts_with($b, '/shows/'), $b];
    }

    private function library(string $name, string $kind, ?string $deletedAt): int
    {
        $stmt = $this->db->prepare('INSERT INTO libraries (name, kind, deleted_at) VALUES (:name, :kind, :deleted_at)');
        self::assertNotFalse($stmt);
        $stmt->bindValue(':name', $name, SQLITE3_TEXT);
        $stmt->bindValue(':kind', $kind, SQLITE3_TEXT);
        $stmt->bindValue(':deleted_at', $deletedAt, $deletedAt === null ? SQLITE3_NULL : SQLITE3_TEXT);
        self::assertNotFalse($stmt->execute());
        return $this->db->lastInsertRowID();
    }

    private function title(string $name, string $kind, ?int $tvdbId, ?int $tmdbId, ?string $imdbId): int
    {
        $stmt = $this->db->prepare(
            "INSERT INTO media_titles (title, title_path, release_year, tvdb_id, tmdb_id, imdb_id, kind, created_at, updated_at)
             VALUES (:title, :path, 2020, :tvdb, :tmdb, :imdb, :kind, '2026-08-13 00:00:00', '2026-08-13 00:00:00')",
        );
        self::assertNotFalse($stmt);
        $stmt->bindValue(':title', $name === 'A' ? 'Alpha' : $name, SQLITE3_TEXT);
        $stmt->bindValue(':path', '/titles/' . $name, SQLITE3_TEXT);
        $stmt->bindValue(':tvdb', $tvdbId, $tvdbId === null ? SQLITE3_NULL : SQLITE3_INTEGER);
        $stmt->bindValue(':tmdb', $tmdbId, $tmdbId === null ? SQLITE3_NULL : SQLITE3_INTEGER);
        $stmt->bindValue(':imdb', $imdbId, $imdbId === null ? SQLITE3_NULL : SQLITE3_TEXT);
        $stmt->bindValue(':kind', $kind, SQLITE3_TEXT);
        self::assertNotFalse($stmt->execute());
        $id = $this->db->lastInsertRowID();
        $this->titles[$name] = $id;
        return $id;
    }

    /**
     * A line of the title, linked to season 1 episodes in the given order, or a line that links
     * nothing when there are none.
     *
     * @param list<int> $episodes
     */
    private function item(int $titleId, array $episodes, int $part = 1): int
    {
        self::assertTrue($this->db->exec("INSERT INTO media_items (media_title_id, kind, part_number, created_at, updated_at) VALUES ($titleId, 'media', $part, '2026-08-13', '2026-08-13')"), $this->db->lastErrorMsg());
        $itemId = $this->db->lastInsertRowID();
        if ($episodes === []) {
            return $itemId;
        }

        $volumeId = $this->db->querySingle("SELECT id FROM media_volumes WHERE media_title_id = $titleId AND number = 1");
        if (!is_int($volumeId)) {
            $this->db->exec("INSERT INTO media_volumes (media_title_id, number, created_at, updated_at) VALUES ($titleId, 1, '2026-08-13', '2026-08-13')");
            $volumeId = $this->db->lastInsertRowID();
        }
        foreach ($episodes as $index => $episode) {
            $entryId = $this->db->querySingle("SELECT id FROM media_entries WHERE media_volume_id = $volumeId AND number = $episode");
            if (!is_int($entryId)) {
                $this->db->exec("INSERT INTO media_entries (media_volume_id, media_title_id, number, created_at, updated_at) VALUES ($volumeId, $titleId, $episode, '2026-08-13', '2026-08-13')");
                $entryId = $this->db->lastInsertRowID();
            }
            $position = $index + 1;
            $this->db->exec("INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES ($entryId, $itemId, $titleId, $position, '2026-08-13')");
        }

        return $itemId;
    }

    private function file(int $itemId, int $libraryId, string $path, int $size, string $createdAt, ?string $deletedAt, ?string $reason): int
    {
        $stmt = $this->db->prepare(
            'INSERT INTO media_files (media_item_id, library_id, file_path, filename, file_extension, file_size, file_mtime, created_at, deleted_at, deleted_reason)
             VALUES (:item, :library, :path, :filename, :extension, :size, 1790000000, :created_at, :deleted_at, :reason)',
        );
        self::assertNotFalse($stmt);
        $stmt->bindValue(':item', $itemId, SQLITE3_INTEGER);
        $stmt->bindValue(':library', $libraryId, SQLITE3_INTEGER);
        $stmt->bindValue(':path', $path, SQLITE3_TEXT);
        $stmt->bindValue(':filename', basename($path), SQLITE3_TEXT);
        $stmt->bindValue(':extension', pathinfo($path, PATHINFO_EXTENSION), SQLITE3_TEXT);
        $stmt->bindValue(':size', $size, SQLITE3_INTEGER);
        $stmt->bindValue(':created_at', $createdAt, SQLITE3_TEXT);
        $stmt->bindValue(':deleted_at', $deletedAt, $deletedAt === null ? SQLITE3_NULL : SQLITE3_TEXT);
        $stmt->bindValue(':reason', $reason, $reason === null ? SQLITE3_NULL : SQLITE3_TEXT);
        self::assertNotFalse($stmt->execute());
        return $this->db->lastInsertRowID();
    }
}
