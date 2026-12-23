<?php

declare(strict_types=1);

namespace Tests\Integration\Web;

use App\Config\Model\MetadataSource;
use App\Core\Database\SqliteConnection;
use App\Core\Utils\RowCast;
use App\Library\Artwork\ArtworkSourceRepository;
use App\Library\MetadataChoices\TitleMetadataChoiceRepository;
use App\Library\TitleTags\TitleTagAssignmentRepository;
use App\Library\TitleTags\TitleTagMappingExclusionRepository;
use App\MediaManager\Repositories\MediaManagerTitleRepository;
use App\MediaProcessing\Metadata\Cache\MkvMergeMetadataCache;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaServer\Repositories\MediaServerNfoEchoRepository;
use App\MetadataProvider\Repositories\MetadataProviderEpisodeRepository;
use App\MetadataProvider\Repositories\MetadataProviderTitleRepository;
use App\Web\Models\MediaQueryState;
use App\Web\Repositories\MediaComparisonRepository;
use App\Web\Repositories\MediaTableRepository;
use App\Web\Repositories\MediaTitleCommandsRepository;
use App\Web\Repositories\MetadataChoiceTitleRepository;
use App\Web\Repositories\NfoDetailRepository;
use App\Web\Repositories\SearchFileEstimate;
use App\Web\Repositories\TitleCardRepository;
use App\Web\Repositories\TitleCastRepository;
use App\Web\Repositories\TitleDetailsRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Database\LiveLibraryStatistics;
use Tests\Support\Library\BootsTheAppOnItsOwnRoot;

/**
 * The statements the title page and the Media table run read only the rows they need, with the
 * planner statistics of a large library, so a reader that starts walking a table of hundreds of
 * thousands of rows fails here rather than in a live server's slow request lines.
 *
 * Each case runs the reader the page runs, on the schema a fresh install builds with one series of
 * three files matched on TMDB, plans every statement it ran with {@see LiveLibraryStatistics}, and
 * holds that none reads a whole table that holds more than {@see LARGE_TABLE} rows on that library.
 * The title page's readers read one title, so they may not walk such a table through an index either.
 * A page of the Media table walks the sort's index in its order and stops at the page's end, so its
 * plans may walk an index, never a whole table, and its search finds the files through the index of
 * the file names. docs/CODING_STANDARDS.md "Speed checks" states the rule.
 */
final class TitlePageAndMediaTableQueryPlansTest extends TestCase
{
    use BootsTheAppOnItsOwnRoot;

    /** The fewest rows of a table no reader of one page may read whole. */
    private const int LARGE_TABLE = 10_000;

    protected function setUp(): void
    {
        $this->bootTheApp('title-page-plans');
        $this->seed();
        LiveLibraryStatistics::installOn($this->appDb());
    }

    protected function tearDown(): void
    {
        $this->shutDownTheApp();
        parent::tearDown();
    }

    /**
     * The readers the title page and its panels run for one title, each with what it reads.
     *
     * @return array<string, array{0: \Closure(self): bool}>
     */
    public static function titlePageReaders(): array
    {
        return [
            'the summary of the title' => [static fn(self $test): bool => $test->service(TitleDetailsRepository::class)->fetchSummary(1)->isSuccess()],
            'the cast of the title' => [static fn(self $test): bool => $test->service(TitleCastRepository::class)->fetchCast(1, 20)->isSuccess()],
            'the files of the title' => [static fn(self $test): bool => $test->service(MediaComparisonRepository::class)->listTitleFiles(1)->isSuccess()],
            'the files of one folder of the title' => [static fn(self $test): bool => $test->service(MediaComparisonRepository::class)->listFolderFiles(1, $test->libraryId(), $test->folder())->isSuccess()],
            'the folders of the title' => [static fn(self $test): bool => $test->service(MediaTitleCommandsRepository::class)->folderCounts(1, $test->folder())->isSuccess()],
            'the metadata choices of the title' => [static fn(self $test): bool => $test->service(TitleMetadataChoiceRepository::class)->forTitles([1])->isSuccess()],
            'the provider row the Metadata Matches panel reads' => [static fn(self $test): bool => $test->service(MetadataProviderTitleRepository::class)->rowsFor($test->tmdbConnectionId(), [1])->isSuccess()],
            'the episode orders the providers offer' => [static fn(self $test): bool => $test->service(MetadataProviderEpisodeRepository::class)->offeredOrders([1])->isSuccess()],
            'the media managers that hold the title' => [static fn(self $test): bool => $test->service(MediaManagerTitleRepository::class)->findEditConnections(1)->isSuccess()],
            'the artwork sources of the title' => [static fn(self $test): bool => is_array($test->service(ArtworkSourceRepository::class)->resolveProviderSources(1))],
            'the tags of the title' => [static fn(self $test): bool => $test->service(TitleTagAssignmentRepository::class)->listEffectiveForTitle(1)->isSuccess()],
            'whether a folder is inside a title' => [static fn(self $test): bool => $test->service(TitleCardRepository::class)->isInsideTitle($test->folder() . '/Season 01')->isSuccess()],
            'the media managers that hold the images of the titles' => [static fn(self $test): bool => is_array($test->service(ArtworkSourceRepository::class)->servarrSourcesOf([1]))],
            'the media servers that hold the images of the titles' => [static fn(self $test): bool => is_array($test->service(ArtworkSourceRepository::class)->mediaServerSourcesOf([1]))],
            'the providers that hold the images of the titles' => [static fn(self $test): bool => is_array($test->service(ArtworkSourceRepository::class)->providerSourcesOf([1]))],
            'the title folders of files' => [static fn(self $test): bool => $test->service(TitleCardRepository::class)->titleFoldersOfFiles([$test->fileId()])->isSuccess()],
            'the NFO file of the title' => [static fn(self $test): bool => $test->service(NfoDetailRepository::class)->titleFile(1)->isSuccess()],
            'the NFO file of an episode' => [static fn(self $test): bool => $test->service(NfoDetailRepository::class)->episodeFile($test->fileId())->isSuccess()],
            'the NFO file of an artist' => [static fn(self $test): bool => $test->service(NfoDetailRepository::class)->artistFile(1)->isSuccess()],
            'the episodes the NFO files of the title count' => [static fn(self $test): bool => $test->service(NfoDetailRepository::class)->episodeCounts(1)->isSuccess()],
            'the titles of the metadata choice' => [static fn(self $test): bool => $test->service(MetadataChoiceTitleRepository::class)->titles([1])->isSuccess()],
            'the provider rows of the metadata choice' => [static fn(self $test): bool => $test->service(MetadataChoiceTitleRepository::class)->providerRows([1])->isSuccess()],
            'the titles with no original title' => [static fn(self $test): bool => $test->service(MetadataChoiceTitleRepository::class)->countWithoutOriginalTitle([1])->isSuccess()],
            'the titles Sonarr or Radarr holds' => [static fn(self $test): bool => $test->service(MetadataChoiceTitleRepository::class)->countHeldBy(MetadataSource::from(MetadataSource::SERVARR), [1])->isSuccess()],
            'the titles the NFO files hold' => [static fn(self $test): bool => $test->service(MetadataChoiceTitleRepository::class)->countHeldBy(MetadataSource::from(MetadataSource::NFO), [1])->isSuccess()],
            'the titles TMDB holds' => [static fn(self $test): bool => $test->service(MetadataChoiceTitleRepository::class)->countHeldBy(MetadataSource::from('themoviedb'), [1])->isSuccess()],
            'the titles Plex holds' => [static fn(self $test): bool => $test->service(MetadataChoiceTitleRepository::class)->countHeldBy(MetadataSource::from('plex'), [1])->isSuccess()],
        ];
    }

    /** @param \Closure(self): bool $read */
    #[DataProvider('titlePageReaders')]
    public function testEachReaderOfTheTitlePageReadsOnlyTheRowsOfItsTitle(\Closure $read): void
    {
        $plans = $this->plansOfWhatRuns(fn(): bool => $read($this));

        self::assertNotSame([], $plans, 'The reader ran no SELECT, so this case holds nothing.');
        self::assertSame([], $this->readingWholeLargeTables($plans, true));
    }

    /**
     * The readers a request of the Media page or the title page runs through `exists()`,
     * `fetchUntil()`, or `fetchColumnList()`, which SEARCH-AND-PANEL-SPEED 2 found the list of
     * readers without a plan missed, each with what it reads and the index that answers it.
     *
     * @return array<string, array{0: \Closure(self): bool, 1: string}>
     */
    public static function readersThroughOtherReads(): array
    {
        return [
            'whether a tag link and a title exist' => [static fn(self $test): bool => $test->service(TitleTagMappingExclusionRepository::class)->pairExists(1, 1)->isSuccess(), 'USING INTEGER PRIMARY KEY'],
            'the tag links hidden on a title' => [static fn(self $test): bool => $test->service(TitleTagMappingExclusionRepository::class)->mappingIdsForTitle(1)->isSuccess(), 'idx_tag_mapping_exclusions_title'],
            'whether Tabularr wrote any NFO file' => [static fn(self $test): bool => $test->service(MediaServerNfoEchoRepository::class)->judgeTitles([1])->isSuccess(), 'idx_nfo_files_written ('],
            'the mkvmerge answer kept for a file' => [static fn(self $test): bool => $test->service(MkvMergeMetadataCache::class)->getCache(new TaskRunFile($test->fileOnDisk()))->isSuccess(), 'sqlite_autoindex_cache_mkvmerge_entries_1'],
        ];
    }

    /** @param \Closure(self): bool $read */
    #[DataProvider('readersThroughOtherReads')]
    public function testEachReaderThroughAnotherReadSeeksItsIndex(\Closure $read, string $index): void
    {
        $plans = $this->plansOfWhatRuns(fn(): bool => $read($this));

        self::assertNotSame([], $plans, 'The reader ran no SELECT, so this case holds nothing.');
        self::assertStringContainsString($index, implode("\n", $plans));
        self::assertSame([], $this->readingWholeLargeTables($plans, true));
    }

    /** A page of the Flat view and its count, in the Media table's default order. */
    public function testAFlatViewPageAndItsCountReadNoWholeTable(): void
    {
        $plans = $this->plansOfWhatRuns(fn(): bool => $this->mediaTable()->fetchRows($this->state('flat', ''))->isSuccess()
            && $this->mediaTable()->countRows($this->state('flat', ''))->isSuccess());

        self::assertSame([], $this->readingWholeLargeTables($plans, false));
    }

    /**
     * SPEED-HUNT 4: a search of the Media table finds its files through the index of the file names
     * and the titles' own indexes, where the count and the page tested every file's name: the count
     * of `batman` took 8 ms that way against 450 ms on a library of more than 500,000 files.
     */
    public function testASearchFindsItsFilesThroughTheIndexOfTheFileNames(): void
    {
        $state = $this->state('flat', 'episode');
        $state->searchFindsFewFiles = true;
        $plans = $this->plansOfWhatRuns(fn(): bool => $this->mediaTable()->countRows($state)->isSuccess());

        self::assertStringContainsString('fts5_search_file_names VIRTUAL TABLE INDEX', implode("\n", $plans));
        // A part of a title's name is found by reading each title's name, every one on the large
        // library, because no index finds a part of a word, and the files are never read whole.
        self::assertSame([], $this->readingWholeLargeTables($plans, true, ['media_titles']));
    }

    /**
     * The question of whether a search finds few files, which decides how its page is read, counts
     * the names that hold each word in the index of the file names alone, and stops at its cap.
     */
    public function testTheEstimateOfASearchReadsOnlyTheIndexOfTheFileNames(): void
    {
        $few = null;
        $plans = $this->plansOfWhatRuns(function () use (&$few): bool {
            $few = $this->service(SearchFileEstimate::class)->findsFewFiles($this->state('flat', 'show episode'));

            return true;
        });

        self::assertTrue($few, 'three files hold each word');
        self::assertCount(1, $plans, 'one statement counts the names of a word');
        foreach ($plans as $plan) {
            self::assertSame('CO-ROUTINE (subquery-1) | SCAN fts5_search_file_names VIRTUAL TABLE INDEX 0:M1 | SCAN (subquery-1)', $plan);
        }
    }

    private function mediaTable(): MediaTableRepository
    {
        return $this->service(MediaTableRepository::class);
    }

    private function state(string $view, string $search): MediaQueryState
    {
        $state = new MediaQueryState();
        $state->q = $search;
        $state->type = 'all';
        $state->sort = 'filename';
        $state->dir = 'asc';
        $state->page = 1;
        $state->perPage = 200;
        $state->view = $view;
        $state->path = '';
        $state->activeLibraryIds = [];
        $state->mode = 'virtual';
        $state->filterRules = [];

        return $state;
    }

    /** A file on disk under the app's root, which the mkvmerge cache asks the time and size of. */
    private function fileOnDisk(): string
    {
        $path = $this->appRoot . '/cached.mkv';
        self::assertNotFalse(file_put_contents($path, 'mkv'));

        return $path;
    }

    private function fileId(): int
    {
        return (int) $this->appDb()->querySingle('SELECT MIN(id) FROM media_files');
    }

    private function tmdbConnectionId(): int
    {
        return (int) $this->appDb()->querySingle("SELECT id FROM connections WHERE type = 'themoviedb'");
    }

    private function libraryId(): int
    {
        return (int) $this->appDb()->querySingle('SELECT id FROM libraries ORDER BY id LIMIT 1');
    }

    private function folder(): string
    {
        return $this->appRoot . '/media/Shows/Show One';
    }

    /**
     * One library of series and one series in it, of three episode files, matched on TMDB by a
     * search, so each reader of the title finds its title, its files, and its match.
     */
    private function seed(): void
    {
        $db = $this->appDb();
        $at = '2026-08-31 00:00:00';
        $this->insert($db, "INSERT INTO libraries (config_key, name, created_at, updated_at) VALUES ('shows', 'Shows', :at, :at)", [':at' => $at]);
        $this->insert($db, "INSERT INTO connections (config_key, name, type, enabled, address, created_at, updated_at) VALUES ('tmdb', 'TMDB', 'themoviedb', 1, 'http://127.0.0.1:1', :at, :at)", [':at' => $at]);
        $this->insert($db, 'INSERT INTO media_titles (id, title, title_normalized, title_path, kind, created_at, updated_at) VALUES (1, :title, :normalized, :path, :kind, :at, :at)', [':title' => 'Show One', ':normalized' => 'show one', ':path' => $this->folder(), ':kind' => 'series', ':at' => $at]);
        $this->insert($db, 'INSERT INTO media_items (id, media_title_id, created_at, updated_at) VALUES (1, 1, :at, :at)', [':at' => $at]);
        for ($episode = 1; $episode <= 3; $episode++) {
            $this->insert($db, 'INSERT INTO media_files (library_id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES (:library, 1, :path, :name, :ext, 1024, 1, :at)', [
                ':library' => $this->libraryId(), ':path' => $this->folder() . '/Show One - S01E0' . $episode . ' - Episode.mkv',
                ':name' => 'Show One - S01E0' . $episode . ' - Episode.mkv', ':ext' => 'mkv', ':at' => $at,
            ]);
        }
        $connection = (int) $db->querySingle("SELECT id FROM connections WHERE type = 'themoviedb'");
        $this->insert($db, "INSERT INTO metadataprovider_titles (connection_id, media_title_id, service, provider_id, match_kind, fetched_at, created_at, updated_at) VALUES (:connection, 1, 'tmdb', '7', 'search', :at, :at, :at)", [':connection' => $connection, ':at' => $at]);
    }

    /** @param array<string, int|string> $values */
    private function insert(SqliteConnection $db, string $sql, array $values): void
    {
        $statement = $db->prepare($sql);
        self::assertNotFalse($statement, $db->lastErrorMsg());
        foreach ($values as $name => $value) {
            $statement->bindValue($name, $value, is_int($value) ? SQLITE3_INTEGER : SQLITE3_TEXT);
        }
        self::assertNotFalse($statement->execute(), $db->lastErrorMsg() . ' in ' . $sql);
    }

    /**
     * Runs `$read` and plans every statement it ran on the app's connection, by its text.
     *
     * @param callable(): bool $read
     * @return array<string, string>
     */
    private function plansOfWhatRuns(callable $read): array
    {
        $db = $this->appDb();
        [$ran, $texts] = $db->recordingStatements($read);
        self::assertTrue($ran, 'The read failed: ' . $db->lastErrorMsg());
        $plans = [];
        foreach ($texts as $sql) {
            if (preg_match('/^\s*(SELECT|WITH)\b/i', $sql) === 1) {
                $plans[$sql] = $this->explain($db, $sql);
            }
        }

        return $plans;
    }

    /**
     * The statements whose plan reads a whole table that holds more than {@see LARGE_TABLE} rows on
     * the large library, each with its plan. With `$indexToo`, walking such a table's whole index
     * counts as well. A table `$allowed` names may be read whole.
     *
     * @param array<string, string> $plans
     * @param list<string> $allowed
     * @return list<string>
     */
    private function readingWholeLargeTables(array $plans, bool $indexToo, array $allowed = []): array
    {
        $rows = LiveLibraryStatistics::tableRows();
        $found = [];
        foreach ($plans as $sql => $plan) {
            $tables = self::tablesByAlias($sql);
            foreach (explode(' | ', $plan) as $step) {
                if (preg_match('/^SCAN (\w+)( USING (?:COVERING )?INDEX \w+)?$/', $step, $scan) !== 1) {
                    continue;
                }
                $table = $tables[$scan[1]] ?? $scan[1];
                if (($rows[$table] ?? 0) > self::LARGE_TABLE && ($indexToo || !isset($scan[2])) && !in_array($table, $allowed, true)) {
                    $found[] = $step . ' (' . $table . ') in ' . preg_replace('/\s+/', ' ', $sql) . "\n  " . $plan;
                }
            }
        }

        return $found;
    }

    /**
     * The table each name in `$sql` stands for, so a plan step that names an alias is weighed by
     * its table.
     *
     * @return array<string, string>
     */
    private static function tablesByAlias(string $sql): array
    {
        $tables = [];
        preg_match_all('/\b(?:FROM|JOIN)\s+(?:main\.|runtime\.)?(\w+)(?:\s+(?:AS\s+)?(\w+))?/i', $sql, $matches, PREG_SET_ORDER);
        foreach ($matches as $match) {
            $tables[$match[1]] = $match[1];
            $alias = $match[2] ?? '';
            if ($alias !== '' && preg_match('/^(?:WHERE|ON|JOIN|LEFT|INNER|CROSS|GROUP|ORDER|LIMIT|USING|UNION|INDEXED|NOT|AND|OR)$/i', $alias) !== 1) {
                $tables[$alias] = $match[1];
            }
        }

        return $tables;
    }

    private function explain(SqliteConnection $db, string $sql): string
    {
        $rows = $db->query('EXPLAIN QUERY PLAN ' . $sql);
        self::assertNotFalse($rows, $db->lastErrorMsg() . ' in ' . $sql);
        $plan = [];
        while (($row = $rows->fetchArray(SQLITE3_ASSOC)) !== false) {
            $plan[] = RowCast::string($row['detail'] ?? null);
        }

        return implode(' | ', $plan);
    }
}
