<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Repositories;

use App\Config\SettingsRegistry;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Tmdb\TmdbModule;
use App\Core\Database\Changes\ConnectionChangeProbe;
use App\Core\Database\Changes\RunningWriters;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\FolderGroupCountCacheRepository;
use App\MediaTable\Presets\AdditionalFiles;
use App\Web\Models\MediaQueryState;
use App\Web\Models\TitleCard;
use App\Web\Models\TitleCardPage;
use App\Web\Query\FolderCountLock;
use App\Web\Query\KeptFolderViews;
use App\Web\Query\MediaTableQueryBuilder;
use App\Web\Query\PreparedSortFiles;
use App\Web\Query\SharedQuerySets;
use App\Web\Query\SharedTitleSets;
use App\Web\Query\TitleSetMaterializer;
use App\Web\Query\TitleSortValues;
use App\Web\Repositories\MediaTableRepository;
use App\Web\Repositories\TitleCardRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\LibraryMutationDatabaseTest;
use Tests\Support\Temp\TemporaryDirectory;
use Tests\Support\Web\SeedsMediaTableRows;
use Tests\Support\Web\TitleArtworkUrlsFactory;

/** Pins which titles the Posters view shows, their counts and order, and when a kept set is read again. */
final class TitleCardRepositoryTest extends LibraryMutationDatabaseTest
{
    use SeedsMediaTableRows;

    private TitleCardRepository $cards;
    private TitleSetMaterializer $sets;
    private string $sortsFolder;
    private float $now = 1000.0;
    private int $fills = 0;

    /** Whether a task run runs, which builds a view that {@see KeptFolderViews} keeps. */
    private bool $running = false;

    protected function setUp(): void
    {
        parent::setUp();
        self::assertSucceeded((new CacheSchema($this->logger))->ensure($this->db));
        $this->exec("INSERT INTO libraries (id, name) VALUES (1, 'Movies'), (2, 'Music')");
        $this->seedTitle(1, 'Beta', '/m/Beta (2001)', ['kind' => 'movie', 'release_year' => 2001, 'added_at' => 30, 'tmdb_id' => 7, 'rating_imdb' => 8.1]);
        $this->seedTitle(2, 'alpha', '/m/alpha', ['kind' => 'series', 'release_year' => 2010, 'added_at' => 10, 'rating_imdb' => 5.0]);
        $this->seedTitle(3, '', '/m/Unnamed', ['kind' => 'movie', 'added_at' => 20]);
        $this->seedTitle(4, 'Beta', '/m4k/Beta (2001)', ['kind' => 'movie', 'release_year' => 2001, 'tmdb_id' => 7]);
        $this->seedTitle(5, 'Gone', '/m/Gone', ['kind' => 'movie']);
        $this->seedTitle(6, 'Cover', '/music/Artist/Cover', ['kind' => 'album', 'artist' => 'Artist']);
        $this->seedFile(100, 1, '/m/Beta (2001)/beta.mkv');
        $this->seedFile(200, 2, '/m/alpha/s1/a.mkv');
        $this->seedFile(201, 2, '/m/alpha/s1/b.srt');
        $this->seedFile(202, 2, '/m/alpha/s2/c.mkv');
        $this->seedFile(300, 3, '/m/Unnamed/u.mkv');
        $this->seedFile(400, 4, '/m4k/Beta (2001)/beta.mkv');
        $this->seedFile(500, 5, '/m/Gone/g.mkv');
        $this->seedFile(600, 6, '/music/Artist/Cover/1.flac');
        $this->exec("UPDATE media_files SET deleted_at = '2026-11-01 00:00:00' WHERE id = 500");
        $this->exec('UPDATE media_files SET library_id = CASE WHEN id = 600 THEN 2 ELSE 1 END, file_size = id');
        $this->exec("INSERT INTO media_files (id, file_path, filename, file_extension, file_size, file_mtime, created_at, library_id) VALUES (700, '/m/loose.txt', 'loose.txt', 'txt', 1, 1, '2026-01-01', 1)");

        self::assertTrue($this->db->exec("ATTACH DATABASE ':memory:' AS runtime"), $this->db->lastErrorMsg());
        foreach ([...RuntimeSchema::sharedTitleSetStatements(), ...RuntimeSchema::sharedQuerySetStatements(), ...RuntimeSchema::keptFolderViewStatements(), ...RuntimeSchema::keptFolderViewReadStatements()] as $sql) {
            self::assertTrue($this->db->exec($sql), $this->db->lastErrorMsg());
        }
        $results = new ResultHandler($this->logger);
        $writers = new class (fn(): bool => $this->running) implements RunningWriters {
            /** @param \Closure(): bool $running */
            public function __construct(private readonly \Closure $running) {}

            public function anyRunning(): bool
            {
                return ($this->running)();
            }
        };
        $probe = new ConnectionChangeProbe($this->main, $this->factory, $this->logger, $results);
        $locks = new FolderCountLock(TemporaryDirectory::create('title-set-locks'));
        $clock = self::createStub(MonotonicClock::class);
        $clock->method('now')->willReturnCallback(fn(): float => $this->now);
        $this->sets = new TitleSetMaterializer(
            $clock,
            $this->main,
            $this->factory,
            $this->logger,
            $results,
            new MediaTableQueryBuilder(),
            new ConnectionChangeProbe($this->main, $this->factory, $this->logger, $results),
            new FolderGroupCountCacheRepository($this->main, $this->logger, $this->factory),
            new TitleSortValues(new PreparedSortFiles($this->sortsFolder = TemporaryDirectory::create('title-sorts'), $this->logger, new FolderGroupCountCacheRepository($this->main, $this->logger, $this->factory), $clock), new ConnectionChangeProbe($this->main, $this->factory, $this->logger, $results), $this->main, $this->factory, $this->logger),
            new SharedTitleSets($this->main, $this->factory, $this->logger, $results, fn(): int => (int) $this->now),
            new KeptFolderViews($this->main, $this->factory, $this->logger, $results, $probe, $writers, $clock, $locks),
            $locks,
            new SharedQuerySets($this->main, $this->factory, $this->logger, $results, $clock, new FolderCountLock(TemporaryDirectory::create('title-shared-set-locks')), fn(): int => (int) $this->now),
        );
        $table = self::createStub(MediaTableRepository::class);
        $table->method('inFilterRequest')->willReturnCallback(function (MediaQueryState $state, \Closure $read): mixed {
            $this->fills++;

            return $read($state);
        });
        $this->cards = new TitleCardRepository($this->main, $this->logger, $this->factory, $table, $this->sets);
    }

    /** A title with a live file shows once, with every live file it has, and a file of no title is counted apart. */
    public function testEachTitleWithALiveFileShowsOnceWithItsFiles(): void
    {
        $page = $this->page($this->state());

        self::assertSame(['alpha', 'Beta', 'Beta', 'Cover', 'Unnamed'], self::names($page));
        self::assertSame([5, 7, 1, false], [$page->totalTitles, $page->totalMatches, $page->untitledFiles, $page->albumsOnly]);
        self::assertSame([[3, 3, 603], [1, 1, 100]], array_map(static fn(TitleCard $card): array => [$card->matches, $card->files, $card->size], array_slice($page->cards, 0, 2)));
        self::assertSame('Unnamed', $page->cards[4]->name(), 'A title no source named shows its folder.');
    }

    /** A filter shows the titles with a matching file and says how many match of how many. */
    public function testAFilterShowsTheTitlesWithAMatchAndHowManyMatch(): void
    {
        $state = $this->state();
        $state->filterRules = [['source' => 'file', 'field' => 'file_extension', 'operator' => 'eq', 'values' => ['srt']]];

        $page = $this->page($state);

        self::assertSame(['alpha'], self::names($page));
        self::assertSame([1, 3], [$page->cards[0]->matches, $page->cards[0]->files]);
    }

    /** Also Show brings no title in, because a title shows when a file of it matches. */
    public function testAlsoShowBringsNoTitleIn(): void
    {
        $state = $this->state();
        $state->additionalFiles = AdditionalFiles::WholeTitle;
        $state->q = 'b.srt';

        self::assertSame(['alpha'], self::names($this->page($state)));
        self::assertSame(AdditionalFiles::WholeTitle, $state->additionalFiles, 'The request keeps its mode, which a selection reads.');
    }

    /** Libraries and a folder scope the titles as they scope files, and albums alone are squares. */
    public function testALibraryAndAFolderScopeTheTitles(): void
    {
        $music = $this->state();
        $music->activeLibraryIds = [2];
        $page = $this->page($music);
        self::assertSame([['Cover'], true], [self::names($page), $page->albumsOnly]);

        $folder = $this->state();
        $folder->path = '/m4k';
        self::assertSame(['Beta'], self::names($this->page($folder)));
    }

    /** @return iterable<string, array{string, string, list<int>}> */
    public static function sorts(): iterable
    {
        yield 'none named' => ['', 'asc', [2, 1, 4, 6, 3]];
        yield 'title' => ['file.filename', 'asc', [2, 1, 4, 6, 3]];
        yield 'title down' => ['file.filename', 'desc', [3, 6, 1, 4, 2]];
        yield 'year, with none last' => ['title.release_year', 'asc', [1, 4, 2, 6, 3]];
        yield 'year down, with none last' => ['title.release_year', 'desc', [2, 1, 4, 6, 3]];
        yield 'added' => ['title.added_at', 'desc', [1, 3, 2, 4, 6]];
        yield 'rating' => ['title.rating_imdb', 'desc', [1, 2, 4, 6, 3]];
        yield 'files' => ['calc_title.file_count', 'desc', [2, 1, 4, 6, 3]];
        yield 'size' => ['calc_title.total_file_size', 'asc', [1, 3, 4, 6, 2]];
        yield 'folder' => ['title.title_path', 'asc', [2, 1, 3, 4, 6]];
        yield 'a column of files, the mixed and the empty last' => ['audio.format', 'asc', [1, 6, 2, 4, 3]];
        yield 'and last the other way' => ['audio.format', 'desc', [6, 1, 2, 4, 3]];
        yield 'a slow column' => ['calc_audio.max_channels', 'desc', [2, 1, 6, 4, 3]];
    }

    /** Title 1 and 6 have one format each, the two videos of title 2 differ, and 3 and 4 have no track. */
    private function seedTracks(): void
    {
        $this->exec("INSERT INTO mediainfo_audio_tracks (media_file_id, stream_order, stream_kind_order, format, channels) VALUES (100, 1, 0, 'AAC', 2), (200, 1, 0, 'AC-3', 6), (202, 1, 0, 'DTS', 6), (600, 1, 0, 'FLAC', 2), (600, 2, 1, 'FLAC', 2)");
    }

    /** @param list<int> $expected */
    #[DataProvider('sorts')]
    public function testEachSortReadsTheTitlesOneValue(string $sort, string $direction, array $expected): void
    {
        $this->seedTracks();
        $state = $this->state();
        $state->postersSort = $sort;
        $state->postersDirection = $direction;

        self::assertSame($expected, array_map(static fn(TitleCard $card): int => $card->id, $this->page($state)->cards));
        self::assertCount($sort === 'calc_audio.max_channels' ? 1 : 0, glob($this->sortsFolder . '/*.sort') ?: [], 'A slow column is read in steps.');
    }

    /** A name sorts without the punctuation it starts with and without The, A, or An after it. */
    public function testANameSortsWithoutItsPunctuationAndItsArticle(): void
    {
        $names = ['!Caramba!', '#1 Record', 'The Apple', 'An Apricot', 'a Bear', '"The Cat"', 'The "Dog"', 'Their Egg', 'Another Fig', 'The', 'A', '& & &', 'THE ZOO', '...And Justice', '¿Qué?'];
        foreach ($names as $index => $name) {
            $id = 1000 + $index;
            $this->seedTitle($id, $name, '/many/' . $index, ['kind' => 'movie']);
            $this->seedFile($id, $id, '/many/' . $index . '/x.mkv');
        }
        // One no source named sorts by its folder's own name, the same way.
        $this->seedTitle(1100, '', '/many/The Banana', ['kind' => 'movie']);
        $this->seedFile(1100, 1100, '/many/The Banana/x.mkv');
        $state = $this->state();
        $state->path = '/many';

        self::assertSame(
            ['& & &', '#1 Record', 'A', '...And Justice', 'Another Fig', 'The Apple', 'An Apricot', 'The Banana', 'a Bear', '!Caramba!', '"The Cat"', 'The "Dog"', '¿Qué?', 'The', 'Their Egg', 'THE ZOO'],
            array_map(static fn(TitleCard $card): string => $card->name(), $this->page($state)->cards),
        );
    }

    /** A title kept as one loose file says so, because its path is no folder. */
    public function testATitleOfOneLooseFileSaysSo(): void
    {
        $this->seedTitle(50, 'Loose', '/m/Loose.mkv', ['kind' => 'movie']);
        $this->seedFile(5000, 50, '/m/Loose.mkv');
        $loose = [];
        foreach ($this->page($this->state())->cards as $card) {
            $loose[$card->name()] = $card->isLoose;
        }

        self::assertTrue($loose['Loose']);
        self::assertFalse($loose['alpha']);
        $inside = $this->cards->isInsideTitle('/m/Loose.mkv');
        self::assertTrue($inside->isSuccess() && $inside->getValue());
    }

    /** Two titles of one work name each other's folder, and a title alone in its work names none. */
    public function testTheSameTitleInTwoFoldersNamesThem(): void
    {
        $also = [];
        foreach ($this->page($this->state())->cards as $card) {
            $also[$card->id] = $card->alsoIn;
        }

        self::assertSame([2 => [], 1 => ['/m4k/Beta (2001)'], 4 => ['/m/Beta (2001)'], 6 => [], 3 => []], $also);
    }

    /**
     * The view's cards take their posters from the artwork authority, which gives a media manager's
     * title and a title a media server does not prove a poster absent for the plain address, a title
     * whose server proves it absent the provider's poster, and a title no source holds none.
     */
    public function testTheCardsPostersComeFromTheArtworkAuthority(): void
    {
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'sonarr', 'S', 'sonarr'), (2, 'plex', 'P', 'plex'), (3, 'tmdb', 'T', 'themoviedb')");
        $stamps = "'2026-11-01', '2026-11-01'";
        $this->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, remote_id, created_at, updated_at) VALUES (2, 1, 'sonarr', '5', {$stamps})");
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_library_id, library_type, remote_id, artwork_flags, created_at, updated_at) VALUES
            (1, 2, 'plex', '1', 'movie', '11', 1, {$stamps}), (3, 2, 'plex', '1', 'movie', '13', 0, {$stamps}), (4, 2, 'plex', '1', 'movie', '14', NULL, {$stamps})");
        $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, poster_path, artwork_flags, fetched_at, created_at, updated_at) VALUES (3, 3, 'themoviedb', '1', 'source_id', '/p.jpg', 1, '2026-11-01', {$stamps})");
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getConnection')->willReturnCallback(static fn(string $key): ?Connection => $key === 'tmdb' ? new Connection('tmdb', 'T', TmdbModule::TYPE, true, '', 443, true, '', 'aaaa.bbbb.cccc', '') : null);
        $ids = array_map(static fn(TitleCard $card): int => $card->id, $this->page($this->state())->cards);

        $posters = TitleArtworkUrlsFactory::over($this->main, $registry)->posters($ids);
        ksort($posters);

        self::assertSame([
            1 => '/media/1/artwork?type=poster',
            2 => '/media/2/artwork?type=poster',
            3 => '/media/3/artwork?type=poster&source=provider',
            4 => '/media/4/artwork?type=poster',
            6 => '',
        ], $posters);
    }

    /** Blocks read positions of one set, so a page past the first matches nothing again. */
    public function testBlocksReadOneSet(): void
    {
        $first = $this->state(2, 1);
        $second = $this->state(2, 2);
        $second->knownTotalRows = 5;

        self::assertSame(['alpha', 'Beta'], self::names($this->page($first)));
        self::assertSame(['Beta', 'Cover'], self::names($this->page($second)));
        self::assertSame(1, $this->fills);
    }

    /** Another sort orders the kept matches again and matches nothing. */
    public function testAnotherSortOrdersTheKeptMatchesAgain(): void
    {
        $this->page($this->state());
        $this->exec('DELETE FROM temp.tbr_titles_matches_1 WHERE id = 2');
        $this->sets->keep();
        $state = $this->state();
        $state->postersSort = 'title.title_path';

        self::assertSame(['Beta', 'Unnamed', 'Beta', 'Cover'], self::names($this->page($state)), 'The title taken out of the kept matches stays out.');
    }

    /** The other direction orders the kept values again and reads none. */
    public function testTheOtherDirectionReadsNoValueAgain(): void
    {
        $this->seedTracks();
        $state = $this->state();
        $state->postersSort = 'audio.format';
        $this->page($state);
        $this->exec("UPDATE temp.tbr_titles_values_1 SET v = 'Z' WHERE id = 1");
        $this->sets->keep();
        $turned = $this->state();
        $turned->postersSort = 'audio.format';
        $turned->postersDirection = 'desc';

        self::assertSame(1, $this->page($turned)->cards[0]->id);

        $another = $this->state();
        $another->postersSort = 'audio.channels';
        $this->page($another);
        $this->forgetStoredSets();
        $this->page($turned);
        self::assertSame(6, $this->page($turned)->cards[0]->id, 'Another column\'s values took their place, so these are read again.');
    }

    /** How many files of each title count is read once for every column. */
    public function testTheCountedFilesAreReadOnce(): void
    {
        $this->seedTracks();
        $state = $this->state();
        $state->postersSort = 'audio.format';
        $this->page($state);
        $this->exec('UPDATE temp.tbr_titles_counted SET n = 99 WHERE t = 1');
        $this->sets->keep();
        $another = $this->state();
        $another->postersSort = 'audio.channels';

        self::assertNotSame(1, $this->page($another)->cards[0]->id, 'Two channels of one file of 99 are no value.');
        $this->sets->dropKeptSets();
        $this->forgetStoredSets();
        self::assertSame(1, $this->page($another)->cards[0]->id);
    }

    /** Another sort orders a kept view again though something wrote to the database, while no file changed. */
    public function testAnotherSortKeepsTheMatchesWhileNoFileChanged(): void
    {
        $this->page($this->state());
        $this->exec('DELETE FROM temp.tbr_titles_matches_1 WHERE id = 2');
        $this->exec("UPDATE media_titles SET title = 'zeta' WHERE id = 6");
        $state = $this->state();
        $state->postersSort = 'title.title_path';
        self::assertSame(['Beta', 'Unnamed', 'Beta', 'zeta'], self::names($this->page($state)), 'The title taken out of the kept matches stays out.');

        $this->now += SettingsRegistry::TITLE_SET_STAMP_SECONDS;
        $this->exec("UPDATE media_titles SET title = 'eta' WHERE id = 6");
        $state->postersSort = 'title.release_year';
        self::assertCount(5, $this->page($state)->cards);
    }

    /** A filtered view fetched again reads its set while nothing was written. */
    public function testAFilteredSetIsReadAgainWhileNothingWasWritten(): void
    {
        $state = $this->state();
        $state->filterRules = [['source' => 'file', 'field' => 'file_extension', 'operator' => 'eq', 'values' => ['mkv']]];
        $this->page($state);
        $this->now += 600;
        $this->page($state);

        self::assertSame(1, $this->fills);
    }

    /** A block of an open view keeps its order though a title was renamed. */
    public function testABlockKeepsTheOrderOfItsView(): void
    {
        $this->page($this->state());
        $this->exec("UPDATE media_titles SET title = 'zeta' WHERE id = 2");
        $state = $this->state(2, 1);
        $state->knownTotalRows = 5;

        self::assertSame(['alpha', 'Beta'], array_map(static fn(TitleCard $card): string => $card->id === 2 ? 'alpha' : $card->title, $this->page($state)->cards), 'An open view keeps its order.');
        self::assertSame(1, $this->fills);
    }

    /** A block of an open view reads its set for a minute after a change, and a fresh view reads the change. */
    public function testABlockOutlivesAChangeAndAFreshViewDoesNot(): void
    {
        $state = $this->state();
        $state->filterRules = [['source' => 'file', 'field' => 'file_extension', 'operator' => 'eq', 'values' => ['mkv']]];
        self::assertCount(4, $this->page($state)->cards);
        $this->exec('UPDATE media_files SET deleted_at = NULL WHERE id = 500');

        $block = clone $state;
        $block->knownTotalRows = 4;
        self::assertCount(4, $this->page($block)->cards);
        self::assertSame(1, $this->fills);

        $this->now += SettingsRegistry::TITLE_SET_BLOCK_SECONDS + 1;
        self::assertCount(5, $this->page($block)->cards);
        self::assertSame(2, $this->fills);

        $this->exec("UPDATE media_files SET deleted_at = '2026-11-02' WHERE id = 500");
        self::assertCount(4, $this->page($state)->cards, 'A fresh view reads the change at once.');
    }

    /**
     * A set built again after a write reads the view {@see KeptFolderViews} keeps of its filter,
     * brought up to date from the files the journal names, and lists the titles and counts a full
     * match of the library lists, whatever a scan writes.
     *
     * @param list<array<string, mixed>> $rules
     */
    #[DataProvider('keptFilters')]
    public function testTheMatchesKeptAcrossWritesStayThoseOfAFullMatch(array $rules, bool $kept): void
    {
        $this->exec("INSERT INTO libraries (id, name, kind) VALUES (9, 'Work', 'work_folder')");
        $this->exec('DELETE FROM media_changes');
        $state = $this->state();
        $state->filterRules = $rules;
        $this->running = true;
        self::assertSame($this->fullMatch($state), self::described($this->page($state)), 'The first set builds the view.');
        self::assertCount($kept ? 1 : 0, $this->rows('SELECT id FROM runtime.cache_folder_views'));

        $writes = [
            'a new file of a title' => "INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at, library_id) VALUES (800, 20, '/m/alpha/s3/c.srt', 'c.srt', 'srt', 1, 1, 'now', 1)",
            'a new file of no title' => "INSERT INTO media_files (id, file_path, filename, file_extension, file_size, file_mtime, created_at, library_id) VALUES (801, '/m/loose2.srt', 'loose2.srt', 'srt', 1, 1, 'now', 1)",
            'a file removed' => "UPDATE media_files SET deleted_at = 'now' WHERE id = 100",
            'a removed file back' => 'UPDATE media_files SET deleted_at = NULL WHERE id = 500',
            'a file moved to another title' => 'UPDATE media_files SET media_item_id = 40 WHERE id = 201',
            'a media item moved to another title' => 'UPDATE media_items SET media_title_id = 1 WHERE id = 20',
            'a new extension' => "UPDATE media_files SET file_extension = 'srt' WHERE id = 300",
            'a file deleted outright' => 'DELETE FROM media_files WHERE id = 400',
            'a file moved into the work folder' => 'UPDATE media_files SET library_id = 9 WHERE id = 202',
            'a title renamed' => "UPDATE media_titles SET title = 'zeta' WHERE id = 2",
        ];
        foreach ($writes as $write => $sql) {
            $this->exec($sql);
            [$page, $fromKeptView] = $this->pageReadingTheKeptView($state);
            self::assertSame($this->fullMatch($state), self::described($page), 'After ' . $write);
            self::assertSame($kept, $fromKeptView, 'After ' . $write . ' the set was matched again rather than read from the kept view.');
        }
    }

    /** @return iterable<string, array{list<array<string, mixed>>, bool}> */
    public static function keptFilters(): iterable
    {
        yield 'no filter' => [[], true];
        yield 'the srt extension' => [[['source' => 'file', 'field' => 'file_extension', 'operator' => 'eq', 'values' => ['srt'], 'enabled' => true]], true];
        // A rule on a title's fields joins the title a second time, beside the filter's own read
        // of it, which the journal cannot keep, so its set is matched as before.
        yield 'movie titles' => [[['source' => 'title', 'field' => 'kind', 'operator' => 'eq', 'values' => ['movie'], 'enabled' => true]], false];
    }

    /**
     * The titles, counts, and totals the request lists when its set is matched from every file,
     * with no set kept in this worker or stored for another and no kept view to read, which the
     * test's kept view is given back after.
     *
     * @return array{0: list<array{0: string, 1: int}>, 1: list<int|bool>}
     */
    private function fullMatch(MediaQueryState $state): array
    {
        $this->sets->dropKeptSets();
        $this->forgetStoredSets();
        $this->exec('UPDATE runtime.cache_folder_views SET stale = 1');
        $running = $this->running;
        $this->running = false;
        [$page, $fromKeptView] = $this->pageReadingTheKeptView($state);
        self::assertFalse($fromKeptView, 'The full match read the kept view.');
        $described = self::described($page);
        $this->running = $running;
        $this->sets->dropKeptSets();
        $this->forgetStoredSets();
        $this->exec('UPDATE runtime.cache_folder_views SET stale = 0');

        return $described;
    }

    /**
     * The request's page, and whether its set's matches were copied from the kept view.
     *
     * @return array{0: TitleCardPage, 1: bool}
     */
    private function pageReadingTheKeptView(MediaQueryState $state): array
    {
        [$page, $runs] = $this->db->countingStatements(fn(): TitleCardPage => $this->page($state));
        $copied = array_filter(array_keys($runs), static fn(string $sql): bool => str_contains($sql, 'FROM "runtime"."cache_folder_view_dirs" WHERE view_id'));

        return [$page, $copied !== []];
    }

    /** @return array{0: list<array{0: string, 1: int}>, 1: list<int|bool>} */
    private static function described(TitleCardPage $page): array
    {
        return [
            array_map(static fn(TitleCard $card): array => [$card->name(), $card->matches], $page->cards),
            [$page->totalTitles, $page->totalMatches, $page->untitledFiles, $page->albumsOnly],
        ];
    }

    /** A view with no filter reuses its set while no file changed, whatever else was written. */
    public function testAWriteThatChangesNoFileKeepsAnUnfilteredSet(): void
    {
        $this->page($this->state());
        $this->exec("INSERT INTO app_settings (setting_key, setting_value) VALUES ('x', 'y')");
        $this->page($this->state());
        self::assertSame(1, $this->fills);

        $this->exec('UPDATE media_files SET deleted_at = NULL WHERE id = 500');
        self::assertCount(6, $this->page($this->state())->cards);
        self::assertSame(2, $this->fills);

        $this->exec("INSERT INTO app_settings (setting_key, setting_value) VALUES ('z', 'y')");
        $this->now += SettingsRegistry::TITLE_SET_STAMP_SECONDS + 1;
        $this->page($this->state());
        self::assertSame(2, $this->fills, 'The writes to every table the set read are counted, and none moved.');

        $this->exec("UPDATE media_titles SET title = 'zeta' WHERE id = 2");
        $this->page($this->state());
        self::assertSame(3, $this->fills, 'A title renamed meanwhile takes its new place.');
    }

    /**
     * A filtered set whose statements read only counted tables is kept across a write to a table it
     * did not read for longer than any time limit, and read again after a write to a file it read.
     */
    public function testACountedSetIsKeptAcrossAWriteToATableItDidNotRead(): void
    {
        $state = $this->state();
        $state->filterRules = [['source' => 'file', 'field' => 'file_extension', 'operator' => 'eq', 'values' => ['mkv']]];
        self::assertCount(4, $this->page($state)->cards);

        $this->exec("INSERT INTO app_settings (setting_key, setting_value) VALUES ('x', 'y')");
        $this->now += SettingsRegistry::TITLE_SET_STAMP_SECONDS + SettingsRegistry::TITLE_SET_BLOCK_SECONDS;
        self::assertCount(4, $this->page($state)->cards);
        self::assertSame(1, $this->fills, 'No table the set read changed.');

        $this->exec('UPDATE media_files SET deleted_at = NULL WHERE id = 500');
        self::assertCount(5, $this->page($state)->cards);
        self::assertSame(2, $this->fills);
    }

    /**
     * A set ordered by a slow column, whose values a request prepares in steps beforehand, is kept
     * across a write to a table it did not read for longer than any time limit, and read again
     * after a write to a table its values read.
     */
    public function testASetInASlowSortIsKeptAcrossAWriteToATableItDidNotRead(): void
    {
        $this->seedTracks();
        $state = $this->state();
        $state->postersSort = 'calc_audio.max_channels';
        $state->postersDirection = 'desc';
        self::assertSame(2, $this->page($state)->cards[0]->id);

        $this->exec("INSERT INTO app_settings (setting_key, setting_value) VALUES ('x', 'y')");
        $this->now += SettingsRegistry::TITLE_SET_STAMP_SECONDS + SettingsRegistry::TITLE_SET_BLOCK_SECONDS;
        self::assertSame(2, $this->page($state)->cards[0]->id);
        self::assertSame(1, $this->fills, 'No table the set read changed.');

        $this->exec('UPDATE mediainfo_audio_tracks SET channels = 8 WHERE media_file_id = 600');
        $this->page($state);
        self::assertSame(2, $this->fills);
    }

    /**
     * A worker keeps two sets of its own, and a third takes the place of the one used longest ago,
     * which the worker then reads from runtime.db rather than building it again.
     */
    public function testAThirdSetTakesTheOldestOnesPlace(): void
    {
        foreach (['', '/m', '/m4k', '/m4k', ''] as $path) {
            $state = $this->state();
            $state->path = $path;
            $this->page($state);
        }

        self::assertSame(3, $this->fills, 'The set the worker gave up is read from the sets runtime.db keeps for every worker.');
        self::assertSame(6, $this->db->querySingle("SELECT COUNT(*) FROM temp.sqlite_master WHERE name LIKE 'tbr_titles_%'"));
        $this->sets->dropKeptSets();
        self::assertSame(0, $this->db->querySingle("SELECT COUNT(*) FROM temp.sqlite_master WHERE name LIKE 'tbr_titles_%'"));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function folders(): iterable
    {
        yield 'a title' => ['/m/alpha', true];
        yield 'a folder of a title' => ['/m/alpha/s1/', true];
        yield 'a folder that holds titles' => ['/m', false];
        yield 'a folder that starts with a title\'s name' => ['/m/alphabet', false];
        yield 'an artist' => ['/music/Artist', false];
        // On Linux and macOS a backslash is part of a name, so the path is no folder of a title.
        yield 'a path of backslashes' => ['\\m\\alpha\\s2', DIRECTORY_SEPARATOR === '\\'];
        yield 'nothing' => ['', false];
    }

    #[DataProvider('folders')]
    public function testAFolderLiesInsideATitleOrNot(string $path, bool $inside): void
    {
        self::assertSame($inside, $this->successValue($this->cards->isInsideTitle($path)));
    }

    public function testFilesNameTheirTitlesFolders(): void
    {
        self::assertSame([200 => '/m/alpha', 600 => '/music/Artist/Cover'], $this->successValue($this->cards->titleFoldersOfFiles([200, 600, 700, 999])));
    }

    /** Deletes the sets stored for every worker, so a page reads this worker's own set or builds one. */
    /** Forgets every set, match, and value stored for the other workers, so the next page reads its own. */
    private function forgetStoredSets(): void
    {
        $this->exec('DELETE FROM runtime.cache_title_set_positions');
        $this->exec('DELETE FROM runtime.cache_title_sets');
        $this->exec('DELETE FROM runtime.cache_query_set_groups');
        $this->exec('DELETE FROM runtime.cache_query_sets');
    }

    private function state(int $perPage = 200, int $page = 1): MediaQueryState
    {
        $state = MediaQueryState::forFilterRules([]);
        $state->view = 'folder';
        $state->postersView = true;
        $state->perPage = $perPage;
        $state->page = $page;

        return $state;
    }

    private function page(MediaQueryState $state): TitleCardPage
    {
        return $this->successValue($this->cards->fetchPage($state));
    }

    /** @return list<string> */
    private static function names(TitleCardPage $page): array
    {
        return array_map(static fn(TitleCard $card): string => $card->name(), $page->cards);
    }
}
