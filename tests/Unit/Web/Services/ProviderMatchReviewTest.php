<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Config\Config;
use App\Config\Model\MediaKind;
use App\Config\Registry\LibraryRegistry;
use App\Config\Registry\ProviderAvailability;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRepository;
use App\Connections\Registry\ConnectionTypeChangePurge;
use App\Core\Database\Changes\ConnectionChangeProbe;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\Schema\TableChangeCounts;
use App\Core\Database\TitleSearch;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use App\ImageCache\ArtworkCacheEntry;
use App\ImageCache\ArtworkCacheStore;
use App\Kernel\Definitions\MediaManagerDefinitions;
use App\Kernel\Definitions\MediaServerDefinitions;
use App\Library\EpisodeGuard\ShownEpisodeKind;
use App\Library\Identity\PeopleRepository;
use App\Library\Libraries\LibraryAffinityRefresh;
use App\Library\Libraries\LibraryRepository;
use App\Library\Merge\MediaTitleOwedMergeRepository;
use App\Library\Owed\OwedWorkLedger;
use App\Library\TitleNames\TitleNameRepository;
use App\Library\ValueObjects\ScanGates;
use App\MediaManager\MediaManagerDeepLinks;
use App\MediaServer\MediaServerDeepLinks;
use App\MediaServer\ProviderSetup\ProviderTextServers;
use App\MetadataProvider\Matching\MetadataProviderMatcher;
use App\MetadataProvider\MetadataProviderArtworkRegistry;
use App\MetadataProvider\MetadataProviderGoneMatches;
use App\MetadataProvider\MetadataProviderMatchDecisions;
use App\MetadataProvider\MetadataProviderMatching;
use App\MetadataProvider\MetadataProviderTitlesRegistry;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\MetadataProvider\Repositories\MatchEvidenceRepository;
use App\MetadataProvider\Repositories\MetadataProviderConversionAbsenceRepository;
use App\MetadataProvider\Repositories\MetadataProviderMatchRepository;
use App\MetadataProvider\Repositories\MetadataProviderSourceIdRepository;
use App\MetadataProvider\Repositories\MetadataProviderTitleChoiceRepository;
use App\MetadataProvider\Repositories\MetadataProviderTitleRepository;
use App\MetadataProvider\RequiredProviders;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Results\TaskResultRepository;
use App\Web\Presenters\EpisodeOrderGroup;
use App\Web\Presenters\EpisodeOrderReviewRow;
use App\Web\Presenters\ReviewMatchesQuery;
use App\Web\Presenters\ReviewMatchRow;
use App\Web\Query\FilterConditionBuilder;
use App\Web\Repositories\MediaManagerLookupRepository;
use App\Web\Repositories\MediaRowEnrichmentRepository;
use App\Web\Services\EpisodeOrderReview;
use App\Web\Services\LibraryScanService;
use App\Web\Services\MediaRowColumnResolver;
use App\Web\Services\MediaRowEnricher;
use App\Web\Services\PlexNotSentColumnResolver;
use App\Web\Services\ProviderMatchReview;
use App\Web\Services\StyleWhenMatcher;
use App\Web\Services\TitleEpisodeOrderColumnResolver;
use App\Web\Services\TitleManagerLinks;
use App\Web\Services\WrongEpisodeReview;
use DI\Container;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use Tests\Support\Artwork\TinyImages;
use Tests\Support\LibraryMutationDatabaseTest;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\MetadataProvider\FakeMetadataProviderTitles;
use Tests\Support\StubConnectionRegistry;
use Tests\Support\Tasks\TaskKeys;

/**
 * Metadata Matches over a real schema: the top bar count, each view's count and the rows each view
 * lists agree under every required provider setting and type, through hides, decisions, fetched
 * rows and the 180-day expiry.
 *
 * Connection 3 is TMDB and 4 TheTVDB. Titles 1 to 4 are movies, 5 to 8 series and 9 an album.
 */
final class ProviderMatchReviewTest extends LibraryMutationDatabaseTest
{
    use \Tests\Support\Artwork\ProvidersOnlyArtwork;
    use \Tests\Support\Temp\CreatesTemporaryDirectories;
    use \Tests\Support\Database\SharedCountsOnTheDatabase;

    private const string TMDB = 'themoviedb';

    private const string TVDB = 'thetvdb';

    /** The key the test counts No Match's half with candidates by, beside No Candidates under the view's own key. */
    private const string CANDIDATES = 'candidates';

    /** @var array<string, string> The required provider settings the config answers. */
    private array $required = [];

    private ?int $wrongTitle = null;

    /** Match Titles by Name, which a test turns off. */
    private bool $matching = true;

    /** @var array<string, int>|null Episode Orders' group counts, or null while TMDB is not usable for it. */
    private ?array $orderGroups = null;

    /** @var array<string, int> The counts of Media Server Matching by kind over the library. */
    private array $wrongKinds = [];

    /** @var list<string> The provider types with a usable connection, which a test narrows to turn one off. */
    private array $usable = [self::TMDB, self::TVDB];

    /** The media servers that take the provider's text, which a test sets to say a server does. */
    private ?ProviderTextServers $providerText = null;

    /** The artwork authority the review asks, which the tests of the posters replace. */
    private ?\App\Web\Services\TitleArtworkUrls $artwork = null;

    /** The image host the candidates' posters come from, which the tests of a candidate's poster set. */
    private ?\App\Core\Http\HttpClient $imageHost = null;

    /** The folder of the artwork cache, '' for none. */
    private string $cacheRoot = '';

    /** @var array<int, string> The half of Media Server: No Match of each series a media server shows a file of wrong. */
    private array $serverHalves = [];

    /** The log of the connection repository, which writes one line each time a connection's database id is looked up. */
    private SpyLogger $lookupLog;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lookupLog = new SpyLogger();
        // With the change counts that let the memo keep a value that read these tables.
        $this->exec("ATTACH DATABASE ':memory:' AS runtime");
        foreach ([...RuntimeSchema::metadataProviderMatchStatements(), ...RuntimeSchema::metadataProviderConversionAbsenceStatements(), ...RuntimeSchema::mediaManagerOwedReadStatements(), ...TableChangeCounts::statements(TableChangeCounts::RUNTIME, 'runtime')] as $sql) {
            $this->exec($sql);
        }
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (3, 'themoviedb', 'TMDB', 'themoviedb'), (4, 'thetvdb', 'TVDB', 'thetvdb')");
        $titles = [];
        foreach (range(1, 9) as $id) {
            $kind = $id <= 4 ? 'movie' : ($id <= 8 ? 'series' : 'album');
            $titles[] = "($id, 'Title $id', '/media/Title $id', '$kind', 'now', 'now')";
        }
        $this->exec('INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES ' . implode(', ', $titles));
        // TMDB searched 1, 2, 5, 6 into review and found nothing for 3 and 7. TheTVDB left 1, 4, 5 and 7 in review and found nothing for 2.
        foreach ([[3, 1, 'review'], [3, 2, 'review'], [3, 5, 'review'], [3, 6, 'review'], [3, 3, 'not_found'], [3, 7, 'not_found'],
            [4, 1, 'review'], [4, 4, 'review'], [4, 5, 'review'], [4, 7, 'review'], [4, 2, 'not_found'], [4, 9, 'review']] as [$connection, $title, $state]) {
            $this->exec("INSERT INTO runtime.metadataprovider_match_attempts (connection_id, media_title_id, inputs_hash, state, provider_id, attempted_at)
                         VALUES ($connection, $title, 'h', '$state', '', '2026-11-0$title')");
        }
        // A source identified 2 on TMDB since its search, and 4 and 8 have TMDB rows. TheTVDB holds 3, 6 and 8.
        foreach ([[3, 2], [3, 4], [3, 8], [4, 3], [4, 6], [4, 8]] as [$connection, $title]) {
            $this->fetched($connection, $title);
        }
        $this->required = [RequiredProviders::KEYS['movie'] => 'tmdb', RequiredProviders::KEYS['series'] => 'tvdb'];
        $review = $this->review();
        self::assertTrue($review->setHidden(5, self::TMDB, true)->isSuccess());
        self::assertTrue($review->setHidden(1, self::TVDB, true)->isSuccess());
        self::assertTrue($this->decisions()->confirm(6, self::TMDB, '1')->isSuccess());
        self::assertTrue($this->decisions()->markNotOnProvider(7, self::TVDB)->isSuccess());
    }

    /**
     * Every table and column the Titles counts read has a change count, so the memo keeps them
     * across a commit to any other table, and a decision that changes them, which writes to one
     * of those tables, shows at once.
     */
    public function testEveryTableTheTitleCountsReadHasAChangeCount(): void
    {
        $review = $this->review();
        // The first read stores Moved' count for every worker, which writes the store, so
        // the read recorded is the one a page makes once it is stored.
        self::assertSucceeded($review->titleFigures());
        // The counts are stored for every worker, so the next read reads the store. With the
        // stored counts dropped it counts again, and what it read, the store left out, is recorded.
        $this->exec("DELETE FROM runtime.cache_shared_counts WHERE count_key LIKE 'title-figures:%'");
        $review = $this->review();
        [$counted, $recorded] = $this->db->recordingStatements(static fn(): Result => $review->titleFigures());
        $texts = array_values(array_filter($recorded, static fn(string $sql): bool => !str_contains($sql, 'cache_shared_counts')));
        $probe = new ConnectionChangeProbe($this->main, $this->factory, $this->logger, new ResultHandler($this->logger));
        $reads = $probe->readsOf($texts);
        $counts = $probe->changeCounts();
        self::assertNotNull($reads, 'The counts read no TEMP table and write nothing.');
        self::assertNotNull($counts);
        self::assertNotSame([], array_filter(array_keys($reads), static fn(string $table): bool => str_ends_with($table, '.metadataprovider_match_attempts')), 'The counts read a table of runtime.db too.');
        foreach ($reads as $table => $columns) {
            $name = str_starts_with($table, '.') ? (isset($counts['main' . $table]) ? 'main' . $table : 'runtime' . $table) : $table;
            self::assertArrayHasKey($name, $counts, $name . ' has a change count');
            $uncounted = $counts[$name]['columns'] === null ? [] : array_diff(array_keys($columns), $counts[$name]['columns'], ['']);
            self::assertSame([], array_values($uncounted), $name . ': an update of every column read moves the count');
        }

        self::assertTrue($review->setHidden(3, self::TMDB, true)->isSuccess());
        self::assertSame($counted->getValue()['hidden'] + 1, $review->titleFigures()->getValue()['hidden']);
    }

    /**
     * A value an older version stored outlives an update, so figures stored in an older shape, such
     * as those of a version without Set by You, are counted again rather than read, and every
     * Metadata Matches page still finds each figure it shows.
     */
    public function testFiguresStoredInAnOlderShapeAreCountedAgain(): void
    {
        self::assertSucceeded($this->review()->titleFigures());
        foreach ($this->rows("SELECT count_key, value_json, watched_json, counted_at FROM runtime.cache_shared_counts WHERE count_key LIKE 'title-figures:%'") as $row) {
            $old = json_decode(RowCast::string($row['value_json'] ?? null), true);
            self::assertIsArray($old);
            unset($old['yours']);
            $key = (string) preg_replace('~^title-figures:\d+:~', 'title-figures:', RowCast::string($row['count_key'] ?? null));
            $this->exec('DELETE FROM runtime.cache_shared_counts');
            $this->exec("INSERT INTO runtime.cache_shared_counts (count_key, value_json, watched_json, counted_at) VALUES ('" . str_replace("'", "''", $key) . "', '" . str_replace("'", "''", (string) json_encode($old)) . "', '" . str_replace("'", "''", RowCast::string($row['watched_json'] ?? null)) . "', " . RowCast::int($row['counted_at'] ?? null) . ')');
        }

        $figures = $this->review()->titleFigures();

        self::assertTrue($figures->isSuccess(), $figures->getMessage());
        self::assertArrayHasKey('yours', $figures->getValue());
    }

    /**
     * The counts of Title Matching are stored once for every worker, so a newly started worker
     * shows what another worker counted and counts nothing again until a table they read changes.
     */
    public function testAWorkerReadsTheTitleCountsAnotherWorkerCounted(): void
    {
        $first = $this->sharedCounts($this->main, $this->logger);
        $counted = self::assertSucceeded($this->review(counts: $first)->titleFigures());
        self::assertSame(1, $first->recounts(), 'The first worker counted.');

        $second = $this->sharedCounts($this->main, $this->logger);
        self::assertSame($counted, self::assertSucceeded($this->review(counts: $second)->titleFigures()));
        self::assertSame(0, $second->recounts(), 'The second worker read the stored counts.');

        self::assertTrue($this->review()->setHidden(3, self::TMDB, true)->isSuccess());
        self::assertSame($counted['hidden'] + 1, self::assertSucceeded($this->review(counts: $second)->titleFigures())['hidden'], 'A decision shows at once.');
        self::assertSame(1, $second->recounts());
    }

    public function testTheDefaultSettingAsksTmdbAboutMoviesAndTheTvdbAboutSeries(): void
    {
        self::assertSame([
            self::CANDIDATES    => [[1, self::TMDB], [5, self::TVDB]],
            'missing-themoviedb' => [[1, 'review'], [3, 'not_found'], [6, 'confirmed'], [7, 'not_found']],
            'missing-thetvdb'   => [[2, 'not_found'], [4, 'review'], [5, 'review'], [7, 'not_on_provider']],
            'hidden'            => [[1, 'review'], [5, 'review']],
        ], $this->listed(MediaKind::Movie, MediaKind::Series));
    }

    /** @return iterable<string, array{string, string, int}> */
    public static function settings(): iterable
    {
        // No Match's two halves: the default has 2 and movie 3, both for both 3 and titles 2, 3 and 7, swapped 1 and titles 2 and 7, and both for movies 3 and titles 2 and 3.
        yield 'default' => ['tmdb', 'tvdb', 3];
        yield 'both for both' => ['both', 'both', 6];
        yield 'swapped' => ['tvdb', 'tmdb', 3];
        yield 'both for movies' => ['both', 'tvdb', 5];
        yield 'a stale value reads as the default' => ['plex', '', 3];
    }

    /**
     * While Match Titles by Name is off, No Match's two halves list and count no title, so the
     * top bar counts the titles that lack a match their kind needs in their place, and the other
     * views stay as they are.
     */
    public function testWhileMatchingIsOffNeedsReviewListsAndCountsNothing(): void
    {
        $before = $this->counts(ReviewMatchesQuery::ALL);
        $this->matching = false;

        $page = $this->review()->page(new ReviewMatchesQuery(ReviewMatchesQuery::NOT_FOUND, group: ReviewMatchesQuery::NO_MATCH_CANDIDATES))->getValue();
        $after = $this->counts(ReviewMatchesQuery::ALL);

        self::assertSame(4, $this->waiting(), 'Movies 1 and 3 lack TMDB, and series 5 and 7 lack TVDB.');
        self::assertSame(0, $page['total']);
        self::assertSame([], $page['rows']);
        self::assertSame(0, $after[self::CANDIDATES]);
        self::assertSame(0, $after[ReviewMatchesQuery::NOT_FOUND], 'No search runs while matching is off, so nothing waits on Not Found.');
        unset($before[self::CANDIDATES], $after[self::CANDIDATES], $before[ReviewMatchesQuery::NOT_FOUND], $after[ReviewMatchesQuery::NOT_FOUND]);
        self::assertSame($before, $after);
        $this->assertAgreement();
    }

    #[DataProvider('settings')]
    public function testTheTopBarEveryViewsCountAndItsRowsAgree(string $movie, string $series, int $waiting): void
    {
        $this->required = [RequiredProviders::KEYS['movie'] => $movie, RequiredProviders::KEYS['series'] => $series];

        self::assertSame($waiting, $this->waiting());
        $this->assertAgreement();
    }

    public function testAMatchAHiddenTitleGetsTakesItOffHiddenAndTheExpiryKeepsItHidden(): void
    {
        $this->fetched(3, 5);
        self::assertSame(1, $this->review()->page(new ReviewMatchesQuery(ReviewMatchesQuery::HIDDEN))->getValue()['total'], 'Title 5 has its TMDB match.');

        self::assertTrue((new MetadataProviderMatchRepository($this->main, $this->logger, $this->factory))->deleteReviewBefore('2099-01-01')->isSuccess());
        self::assertTrue($this->decisions()->clear(1, self::TVDB)->isSuccess());

        $hidden = $this->listed(MediaKind::Movie, MediaKind::Series)['hidden'];
        self::assertSame([[1, 'none']], $hidden, 'An expired search and a cleared decision leave the title hidden, waiting for its next search.');
        self::assertSame(1, $this->waiting(), 'The expiry clears only what waited with candidates, so movie 3 still waits under No Candidates.');
        $this->assertAgreement();
    }

    public function testUnhidingPutsTheTitleBackOnItsViewsAndTheCount(): void
    {
        $this->required = [RequiredProviders::KEYS['movie'] => 'both', RequiredProviders::KEYS['series'] => 'tvdb'];
        $before = $this->waiting();

        self::assertTrue($this->review()->setHidden(1, self::TVDB, false)->isSuccess());

        self::assertSame($before + 1, $this->waiting());
        self::assertContains([1, 'review'], $this->listed(MediaKind::Movie, MediaKind::Series)['missing-thetvdb']);
        $this->assertAgreement();
    }

    /**
     * Every view of every type lists as many rows as it counts, the types add up to All, and To
     * Decide and Not Found under All are what waits under Title Matching.
     */
    private function assertAgreement(): void
    {
        $review = $this->review();
        $all = $this->counts(ReviewMatchesQuery::ALL);
        $figures = $review->titleFigures()->getValue();
        // While matching is off, the titles that lack a match their kind needs wait in place of No Match's two halves.
        $lacking = $this->matching ? 0 : array_sum(array_column($figures['missing'], 'needed'));
        self::assertSame($this->waiting(), $all[self::CANDIDATES] + $all[ReviewMatchesQuery::NOT_FOUND] + $lacking);
        self::assertSame([$all[self::CANDIDATES], $all[ReviewMatchesQuery::NOT_FOUND], $all[ReviewMatchesQuery::HIDDEN]], [$figures['toDecide'], array_sum($figures['notFound']), $figures['hidden']], 'The overview counts what the views list.');
        foreach ($figures['missing'] as $missing) {
            self::assertSame($all[ReviewMatchesQuery::MISSING_PREFIX . $missing['service']], $missing['count'], $missing['service'] . ': the overview counts what Missing lists.');
            self::assertSame($missing['count'], $missing['needed'] + array_sum($missing['unneeded']));
        }
        $movies = $this->counts('movie');
        $series = $this->counts('series');
        foreach ($all as $view => $count) {
            self::assertSame($count, $movies[$view] + $series[$view], $view . ': the types add up to All.');
        }
        foreach ($all as $view => $count) {
            self::assertSame(['movie' => $movies[$view], 'series' => $series[$view]], $review->page(self::viewQuery($view, 'series', $review->missingProviders(), 'title 1'))->getValue()['kinds'], $view . ': the toggle counts each kind of the whole view, whatever the type shown and the search.');
        }
        foreach ([ReviewMatchesQuery::ALL, 'movie', 'series'] as $type) {
            foreach ($this->counts($type) as $view => $count) {
                $page = $review->page(self::viewQuery($view, $type, $review->missingProviders()))->getValue();
                self::assertSame($count, $page['total'], "$view, $type: the total is the switch's count.");
                self::assertSame($count, count($page['rows']), "$view, $type: the view lists every title it counts.");
            }
        }
    }

    /** @return array<string, int> Each view of the Title Matching area with its count under the type. */
    private function counts(string $type): array
    {
        $review = $this->review();
        $counts = [];
        $views = [self::CANDIDATES, ReviewMatchesQuery::NOT_FOUND];
        foreach ($review->missingProviders() as $service) {
            $views[] = ReviewMatchesQuery::MISSING_PREFIX . $service;
        }
        foreach ([...$views, ReviewMatchesQuery::HIDDEN] as $view) {
            $counts[$view] = $review->page(self::viewQuery($view, $type, $review->missingProviders()))->getValue()['total'];
        }

        return $counts;
    }

    /**
     * The first page of a view of Title Matching by the key {@see self::counts()} gives it, with No
     * Match's two halves under keys of their own.
     *
     * @param list<string> $providers
     */
    private static function viewQuery(string $view, string $type, array $providers, string $search = ''): ReviewMatchesQuery
    {
        return match ($view) {
            self::CANDIDATES              => new ReviewMatchesQuery(ReviewMatchesQuery::NOT_FOUND, $type, 1, 100, $providers, ReviewMatchesQuery::NO_MATCH_CANDIDATES, search: $search),
            ReviewMatchesQuery::NOT_FOUND => new ReviewMatchesQuery(ReviewMatchesQuery::NOT_FOUND, $type, 1, 100, $providers, ReviewMatchesQuery::NO_MATCH_NONE, search: $search),
            default                       => new ReviewMatchesQuery($view, $type, 1, 100, $providers, search: $search),
        };
    }

    /** What waits under Title Matching, as the top bar reads it. */
    private function waiting(): int
    {
        $figures = $this->review()->titleFigures(false)->getValue();

        return $figures['toDecide'] + array_sum($figures['notFound']) + array_sum(array_column($figures['missing'], 'needed'));
    }

    /** @return array<string, list<array{int, string}>> Each view's rows under All as title and service, or title and state. */
    private function listed(MediaKind ...$kinds): array
    {
        $review = $this->review();
        $out = [];
        foreach ([self::CANDIDATES, 'missing-themoviedb', 'missing-thetvdb', 'hidden'] as $view) {
            $rows = $review->page(self::viewQuery($view, count($kinds) === 2 ? 'all' : $kinds[0]->value, $review->missingProviders()))->getValue()['rows'];
            $out[$view] = array_map(static fn(ReviewMatchRow $row): array => [$row->titleId, $view === self::CANDIDATES ? $row->service : $row->state], $rows);
            usort($out[$view], static fn(array $a, array $b): int => $a <=> $b);
        }

        return $out;
    }

    /**
     * Search Missing queues the provider's Missing pass over every library under its Update from
     * task, and no disk walk, so the payload names the preset that runs exactly that pass.
     */
    public function testAConfirmedMatchWhoseRecordTheProviderNoLongerHoldsSaysSoAndKeepsTheMatch(): void
    {
        self::assertTrue($this->decisions()->confirm(3, self::TMDB, '949')->isSuccess());
        $this->exec("INSERT INTO runtime.metadataprovider_conversion_absences (connection_id, conversion_key, asked_at) VALUES (3, 'movie:tmdb:949', 'now')");

        $tmdb = array_values(array_filter($this->review()->states(3)->getValue(), static fn(array $entry): bool => $entry['service'] === self::TMDB))[0];
        self::assertSame('record_gone', $tmdb['state']);
        self::assertSame(NameMark::fromStars('You confirmed TMDB ID 949. TMDB no longer has this record. Use *Search Match* to choose another.'), $tmdb['text']);
        self::assertTrue($tmdb['decided'], 'The match stands until the person decides again.');

        $rows = $this->review()->page(new ReviewMatchesQuery(ReviewMatchesQuery::MISSING_PREFIX . self::TMDB, 'movie', 1, 20, [self::TMDB, self::TVDB]))->getValue()['rows'];
        $row = array_values(array_filter($rows, static fn(ReviewMatchRow $row): bool => $row->titleId === 3))[0];
        self::assertSame('record_gone', $row->state);
        self::assertSame('Record Gone', $row->stateLabel());
        self::assertSame('TMDB no longer has this record.', $row->goneText(), 'The warning color covers only what happened.');
        self::assertSame(NameMark::fromStars('Use *Search Match* to choose another.'), $row->goneAdvice());
        self::assertTrue($row->decided());
    }

    /**
     * A provider's Matched view lists every movie and series it holds a fetched row for, each
     * saying whether a person confirmed it, and the overview counts it while the top bar never
     * reads it, so nothing on it waits. A confirmed match whose record is gone moves to Missing.
     */
    public function testAMatchedViewListsWhatEachProviderHoldsAndWaitsForNothing(): void
    {
        $review = $this->review();
        $waiting = $this->waiting();
        $page = static fn(string $service, string $type = ReviewMatchesQuery::ALL): array => $review->page(new ReviewMatchesQuery(ReviewMatchesQuery::MATCHED_PREFIX . $service, $type, 1, 100, $review->missingProviders()))->getValue();
        $rows = static function (array $page): array {
            self::assertIsArray($page['rows']);
            $listed = [];
            foreach ($page['rows'] as $row) {
                self::assertInstanceOf(ReviewMatchRow::class, $row);
                $listed[] = [$row->titleId, $row->service, $row->state];
            }

            return $listed;
        };

        $tmdb = $page(self::TMDB);
        self::assertSame([[2, self::TMDB, 'matched'], [4, self::TMDB, 'matched'], [8, self::TMDB, 'matched']], $rows($tmdb), 'Title 6 is confirmed but not fetched yet, so it is still missing.');
        self::assertSame([3, ['movie' => 2, 'series' => 1], 'Matched TMDB'], [$tmdb['total'], $tmdb['kinds'], $tmdb['label']]);
        self::assertSame([[3, self::TVDB, 'matched'], [6, self::TVDB, 'matched'], [8, self::TVDB, 'matched']], $rows($page(self::TVDB)));
        self::assertSame([[8, self::TMDB, 'matched']], $rows($page(self::TMDB, 'series')));
        self::assertSame([self::TMDB => 3, self::TVDB => 3], array_column($review->titleFigures()->getValue()['matched'], 'count', 'service'));
        self::assertSame([], $review->titleFigures(false)->getValue()['matched'], 'The top bar reads no Matched count.');

        self::assertTrue($this->decisions()->confirm(4, self::TMDB, '949')->isSuccess());
        self::assertSame([4, 'confirmed'], [$page(self::TMDB)['rows'][1]->titleId, $page(self::TMDB)['rows'][1]->state], 'A match a person confirmed says so.');
        $this->exec("INSERT INTO runtime.metadataprovider_conversion_absences (connection_id, conversion_key, asked_at) VALUES (3, 'movie:tmdb:949', 'now')");
        self::assertSame([2, 8], array_column($rows($page(self::TMDB)), 0), 'A confirmed match whose record is gone moves to Missing.');
        self::assertSame($waiting, $this->waiting(), 'Nothing on Matched waits.');
    }

    public function testAConfirmedMatchWhoseRowKeepsAnEarlierFetchIsListedOnceItsRecordIsGone(): void
    {
        // Title 4 holds a fetched TMDB row, which keeps it off Missing TMDB.
        self::assertTrue($this->decisions()->confirm(4, self::TMDB, '949')->isSuccess());
        $missing = new ReviewMatchesQuery(ReviewMatchesQuery::MISSING_PREFIX . self::TMDB, 'movie', 1, 20, [self::TMDB, self::TVDB]);
        self::assertNotContains(4, array_map(static fn(ReviewMatchRow $row): int => $row->titleId, $this->review()->page($missing)->getValue()['rows']));

        $this->exec("INSERT INTO runtime.metadataprovider_conversion_absences (connection_id, conversion_key, asked_at) VALUES (3, 'movie:tmdb:949', 'now')");

        $rows = array_values(array_filter($this->review()->page($missing)->getValue()['rows'], static fn(ReviewMatchRow $row): bool => $row->titleId === 4));
        self::assertCount(1, $rows);
        self::assertSame('record_gone', $rows[0]->state);
    }

    public function testAConfirmedMatchWithNoAnswerOfNotFoundReadsAsConfirmed(): void
    {
        self::assertTrue($this->decisions()->confirm(3, self::TMDB, '949')->isSuccess());
        $this->exec("INSERT INTO runtime.metadataprovider_conversion_absences (connection_id, conversion_key, asked_at) VALUES (3, 'movie:tmdb:950', 'now')");

        $tmdb = array_values(array_filter($this->review()->states(3)->getValue(), static fn(array $entry): bool => $entry['service'] === self::TMDB))[0];
        self::assertSame('matched', $tmdb['state']);
        self::assertSame('You confirmed TMDB ID 949.', $tmdb['text']);
    }

    /**
     * The record confirmed heads the box of the notice, so the notice names the title as Tabularr
     * knows it, with its year, only where that name differs from the record's, and says "this
     * title" where they are the same. A record whose name was not read heads nothing, so the
     * notice names it by its ID and names the title.
     */
    public function testTheConfirmNoticeNamesTheTitleOnlyWhereTheRecordHeadsAnotherName(): void
    {
        $this->exec("UPDATE media_titles SET title = 'Sunday Best', release_year = 2025 WHERE id = 3");
        $handler = self::createStub(TaskHandler::class);
        $handler->method('launch')->willReturn(Result::successWithArray(['job_id' => 7, 'deduplicated' => false, 'queued_only' => false]));
        $review = $this->review($this->scans($handler));

        self::assertSame(
            'Confirmed as the TMDB record of the title Tabularr knows as Sunday Best (2025). TMDB fetches this title in the background.',
            $review->confirm(3, self::TMDB, '1140848', 'Sunday Best: The Untold Story of Ed Sullivan (2023)')->getValue(),
        );
        $this->exec('DELETE FROM metadataprovider_title_choices');
        self::assertSame(
            "Confirmed as this title's TMDB record. TMDB fetches this title in the background.",
            $review->confirm(3, self::TMDB, '1140848', 'Sunday best (2025)')->getValue(),
            'A name that differs only in case is the same name.',
        );
        $this->exec('DELETE FROM metadataprovider_title_choices');
        self::assertSame('Confirmed TMDB 1140848 for Sunday Best (2025). TMDB fetches this title in the background.', $review->confirm(3, self::TMDB, '1140848')->getValue());
    }

    /**
     * Where a media server takes the title's text from the Tabularr Metadata Provider, the notice
     * says that it refreshes the title after the fetch, and the fetch is queued with the title so
     * its scan asks for that refresh. A server whose IDs name another record of the provider is
     * said to have matched another movie, which its Fix Match changes.
     */
    public function testAConfirmSaysThatPlexRefreshesTheTitleAndWhenPlexMatchedAnother(): void
    {
        $this->exec("UPDATE media_titles SET title = 'Heat', release_year = 1995 WHERE id = 3");
        $plex = new Connection(id: 'plex', name: 'Plex', type: 'plex', enabled: true, address: 'plex', port: 32400, ssl: false, baseUrl: '', apiKey: 'token', webUrl: '');
        $servers = [['connection' => $plex, 'tmdbIds' => ['949'], 'tvdbIds' => []]];
        $providerText = self::createStub(ProviderTextServers::class);
        $providerText->method('servers')->willReturnCallback(static function () use (&$servers): array {
            return $servers;
        });
        $this->providerText = $providerText;
        $launched = [];
        $handler = self::createStub(TaskHandler::class);
        $handler->method('launch')->willReturnCallback(static function (array $payload) use (&$launched): Result {
            $launched[] = $payload;

            return Result::successWithArray(['job_id' => 7, 'deduplicated' => false, 'queued_only' => false]);
        });
        $review = $this->review($this->scans($handler));

        self::assertSame(
            "Confirmed as this title's TMDB record. TMDB fetches this title in the background. Then Plex refreshes the title to take the new text.",
            $review->confirm(3, self::TMDB, '949', 'Heat (1995)')->getValue(),
        );
        self::assertSame([[3, '/media/Title 3']], $launched[0]['decided_titles'] ?? null, 'The fetch carries the title, so its scan asks Plex to refresh it.');

        $servers = [['connection' => $plex, 'tmdbIds' => ['5000'], 'tvdbIds' => []]];
        $this->exec('DELETE FROM metadataprovider_title_choices');
        self::assertSame(
            "Confirmed as this title's TMDB record. TMDB fetches this title in the background. Then Plex refreshes the title to take the new text. Plex matched another movie to this title, and Fix Match in Plex changes it.",
            $review->confirm(3, self::TMDB, '949', 'Heat (1995)')->getValue(),
        );
        $servers = [];
        $this->exec('DELETE FROM metadataprovider_title_choices');
        self::assertSame("Confirmed as this title's TMDB record. TMDB fetches this title in the background.", $review->confirm(3, self::TMDB, '949', 'Heat (1995)')->getValue(), 'Without the provider in a library that holds it, Plex is not named.');
    }

    /**
     * A provider that matched the title by searching its name offers that ID to confirm, and the
     * Confirm of the Metadata Matches dialog sends it through the confirm a candidate of Search
     * Match uses, so both write the same rows and queue the same fetch. The block then reads as
     * confirmed and offers nothing more to confirm, and a match a source gave offers nothing.
     */
    public function testASearchMatchOffersItsIdAndConfirmingItWritesWhatSearchMatchWrites(): void
    {
        $this->exec("UPDATE media_titles SET title = 'Heat', release_year = 1995 WHERE id = 3");
        $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, match_score, fetched_at, created_at, updated_at)
                     VALUES (3, 3, 'x', '949', 'search', 0.91, 'now', 'now', 'now')");
        $launched = [];
        $handler = self::createStub(TaskHandler::class);
        $handler->method('launch')->willReturnCallback(static function (array $payload) use (&$launched): Result {
            $launched[] = $payload;

            return Result::successWithArray(['job_id' => 7, 'deduplicated' => false, 'queued_only' => false]);
        });
        $review = $this->review($this->scans($handler));
        $states = fn(): array => array_column($review->states(3)->getValue(), null, 'service');
        $written = function () use (&$launched): array {
            return [
                $this->rows('SELECT media_title_id, service, provider_id, not_on_provider_at, not_on_provider_folder FROM metadataprovider_title_choices WHERE media_title_id = 3'),
                $this->rows('SELECT connection_id, state FROM runtime.metadataprovider_match_attempts WHERE media_title_id = 3'),
                array_pop($launched),
            ];
        };

        $before = $states();
        self::assertSame(['matched', 'Matched to TMDB ID 949 by Search, scored 91%.', '949'], [$before[self::TMDB]['state'], $before[self::TMDB]['text'], $before[self::TMDB]['searchMatchId']]);
        self::assertSame('', $before[self::TVDB]['searchMatchId'], 'A match a source gave holds nothing to confirm.');

        self::assertTrue($review->confirm(3, self::TMDB, $before[self::TMDB]['searchMatchId'])->isSuccess());
        $fromDialog = $written();
        $after = $states();
        self::assertSame(['matched', 'You confirmed TMDB ID 949.', true, ''], [$after[self::TMDB]['state'], $after[self::TMDB]['text'], $after[self::TMDB]['decided'], $after[self::TMDB]['searchMatchId']]);

        // The same title confirmed as Search Match's candidate 949, from where it stood before.
        $this->exec('DELETE FROM metadataprovider_title_choices WHERE media_title_id = 3');
        $this->exec("INSERT INTO runtime.metadataprovider_match_attempts (connection_id, media_title_id, inputs_hash, state, provider_id, attempted_at) VALUES (3, 3, 'h', 'not_found', '', '2026-11-03')");
        self::assertTrue($review->confirm(3, self::TMDB, '949', 'Heat (1995)')->isSuccess());

        self::assertNotSame([], $fromDialog[0]);
        self::assertNotNull($fromDialog[2], 'The Confirm queues the title\'s fetch.');
        self::assertSame($fromDialog, $written());
    }

    /**
     * A second Confirm of the same record, from a second tab that still shows the card or from a
     * second click, queues no fetch, so no media server is asked to refresh the title again, and
     * the notice says the match was already there.
     */
    public function testASecondConfirmOfTheSameRecordQueuesNothing(): void
    {
        $this->exec("UPDATE media_titles SET title = 'Heat', release_year = 1995 WHERE id = 3");
        $launched = 0;
        $handler = self::createStub(TaskHandler::class);
        $handler->method('launch')->willReturnCallback(static function () use (&$launched): Result {
            $launched++;

            return Result::successWithArray(['job_id' => 7, 'deduplicated' => false, 'queued_only' => false]);
        });
        $review = $this->review($this->scans($handler));

        self::assertTrue($review->confirm(3, self::TMDB, '949', 'Heat (1995)')->isSuccess());
        $again = $review->confirm(3, self::TMDB, '949', 'Heat (1995)');

        self::assertTrue($again->isSuccess(), $again->getMessage());
        self::assertSame('This TMDB record was already confirmed for this title, so nothing was sent again.', $again->getValue());
        self::assertSame('TMDB 949 was already confirmed for Heat (1995), so nothing was sent again.', $review->confirm(3, self::TMDB, '949')->getValue(), 'A record whose name was not read is named by its ID.');
        self::assertSame(1, $launched, 'Only the first Confirm queues the fetch that asks a media server to refresh the title.');
    }

    /**
     * A title's card marks each ID whose own provider answered it no longer holds the record,
     * from the answers a fetch recorded. A TMDB connection's answer about a TheTVDB ID says only
     * that TMDB links no record to it, so it marks nothing.
     */
    /**
     * A title that a media manager in use holds links to its page there, from the rows the
     * database holds, and a title no manager holds or whose manager is off has no link.
     */
    public function testATitleAManagerInUseHoldsLinksToItsPageThere(): void
    {
        $this->exec("INSERT INTO connections (id, config_key, name, type, web_url, enabled) VALUES (10, 'radarr', 'Radarr', 'radarr', 'http://radarr.test', 1), (11, 'radarr-old', 'Old Radarr', 'radarr', 'http://old.test', 0)");
        $this->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, slug, created_at, updated_at) VALUES (4, 10, 'radarr', 'title-4-104', 'now', 'now'), (2, 11, 'radarr', 'title-2-102', 'now', 'now')");

        $links = [];
        foreach ($this->review()->page(new ReviewMatchesQuery(ReviewMatchesQuery::MATCHED_PREFIX . self::TMDB, ReviewMatchesQuery::ALL, 1, 20, [self::TMDB, self::TVDB]))->getValue()['rows'] as $row) {
            self::assertInstanceOf(ReviewMatchRow::class, $row);
            $links[$row->titleId] = $row->managerLink;
        }

        self::assertSame([
            2 => null,
            4 => ['label' => 'Radarr', 'type' => 'radarr', 'url' => 'http://radarr.test/movie/title-4-104'],
            8 => null,
        ], $links, 'Title 2 is held only by a Radarr that is off, and no manager holds title 8.');
    }

    public function testAnIdItsOwnProviderNoLongerHoldsIsMarkedOnTheCard(): void
    {
        $this->exec('UPDATE media_titles SET tmdb_id = 139579, tvdb_id = 5555 WHERE id = 1');
        $this->exec("INSERT INTO runtime.metadataprovider_conversion_absences (connection_id, conversion_key, asked_at) VALUES (3, 'movie:tmdb:139579', 'now'), (3, 'movie:tvdb:5555', 'now')");
        $marks = function (): array {
            $marks = [];
            foreach ($this->review()->page(new ReviewMatchesQuery('review', 'movie', 1, 20, [self::TMDB, self::TVDB]))->getValue()['rows'] as $row) {
                self::assertInstanceOf(ReviewMatchRow::class, $row);
                foreach ($row->idLinks() as $link) {
                    $marks[$row->titleId . ' ' . $link['label'] . ' ' . $link['id']] = $link['gone'];
                }
            }

            return $marks;
        };

        self::assertSame(['1 TMDB 139579' => true, '1 TVDB 5555' => false], $marks());
        $this->exec("INSERT INTO runtime.metadataprovider_conversion_absences (connection_id, conversion_key, asked_at) VALUES (4, 'movie:tvdb:5555', 'now')");
        self::assertSame(['1 TMDB 139579' => true, '1 TVDB 5555' => true], $marks(), "TheTVDB's own answer marks its ID.");
    }

    public function testSearchMissingQueuesTheProvidersMissingPassOverEveryLibrary(): void
    {
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::once())->method('launch')->with([
            'task_key' => TaskKeys::scan(ScanGates::mediaServerPreset(self::TMDB)),
            'target_paths' => ['/media/movies', '/media/tv'],
            'trigger_source' => 'manual',
            'scan_gates' => 'search-missing-themoviedb',
        ])->willReturn(Result::successWithArray(['job_id' => 7, 'deduplicated' => false, 'queued_only' => false]));

        $queued = $this->review($this->scans($handler))->searchMissing(self::TMDB);

        self::assertTrue($queued->isSuccess());
        self::assertSame('Queued a search for what TMDB is missing. The counts follow when it ends.', $queued->getValue());
        self::assertEquals(ScanGates::searchMissingMetadataProvider(self::TMDB), ScanGates::fromString('search-missing-themoviedb'));
    }

    public function testASecondPressWhileOneIsQueuedSaysSo(): void
    {
        $handler = self::createStub(TaskHandler::class);
        $handler->method('launch')->willReturn(Result::successWithArray(['job_id' => 7, 'deduplicated' => true, 'queued_only' => true]));

        $repeat = $this->review($this->scans($handler))->searchMissing(self::TVDB);

        self::assertTrue($repeat->isSuccess());
        self::assertSame('A search for what TVDB is missing is already queued.', $repeat->getValue());
    }

    public function testSearchMissingRefusesAProviderWithNoUsableConnection(): void
    {
        $handler = $this->createMock(TaskHandler::class);
        $handler->expects(self::never())->method('launch');

        self::assertTrue($this->review($this->scans($handler))->searchMissing('plex')->isInvalidArgumentFailure());
    }

    public function testALaunchThatFailsSaysWhy(): void
    {
        $handler = self::createStub(TaskHandler::class);
        $handler->method('launch')->willReturn(Result::runtimeFailure('The task queue is locked.'));

        $failed = $this->review($this->scans($handler))->searchMissing(self::TMDB);

        self::assertTrue($failed->isFailure());
        self::assertSame('The search could not be queued: The task queue is locked.', $failed->getMessage());
    }

    private function scans(TaskHandler $handler): LibraryScanService
    {
        $libraries = self::createStub(LibraryRepository::class);
        $libraries->method('listActivePaths')->willReturn(Result::successWithArray(['/media/movies', '/media/tv']));
        $refresh = self::createStub(LibraryAffinityRefresh::class);
        $refresh->method('recomputeIfPathsMoved')->willReturn(Result::success());

        return new LibraryScanService($libraries, $refresh, $handler, new ResultHandler($this->logger), $this->logger, new TaskRegistry());
    }

    private function fetched(int $connectionId, int $titleId): void
    {
        $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, fetched_at, created_at, updated_at)
                     VALUES ($titleId, $connectionId, 'x', '1', 'source_id', 'now', 'now', 'now')");
    }

    private function review(?LibraryScanService $scans = null, ?\App\Core\Database\Changes\SharedCounts $counts = null, ?EpisodeOrderReview $orders = null): ProviderMatchReview
    {
        $config = self::createStub(Config::class);
        $config->method('settingString')->willReturnCallback(fn(string $key): string => $this->required[$key] ?? '');
        $config->method('settingBool')->willReturnCallback(fn(string $key): bool => $key === MetadataProviderMatching::SETTING && $this->matching);
        $config->method('getDataDir')->willReturn($this->cacheRoot);
        $tmdb = new FakeMetadataProviderTitles();
        $tvdb = new FakeMetadataProviderTitles();
        $tvdb->scheme = ExternalIdScheme::Tvdb;
        $wrong = self::createStub(WrongEpisodeReview::class);
        $wrong->method('kinds')->willReturn([ShownEpisodeKind::Another]);
        $wrong->method('hiddenCount')->willReturn(Result::successWithInt(0));
        $wrong->method('hiddenPage')->willReturn(Result::successWithArray([]));
        $wrong->method('seriesFiles')->willReturn(Result::successWithArray([]));
        $wrong->method('counts')->willReturnCallback(fn(?int $titleId = null): Result => Result::successWithArray($titleId === null ? $this->wrongKinds : ['another' => 2]));
        $wrong->method('seriesName')->willReturnCallback(static fn(int $titleId): Result => Result::successWithString($titleId === 7 ? 'Some Show (2024)' : ''));
        $wrong->method('page')->willReturnCallback(function (array $kinds, int $limit, int $offset, ?int $titleId): Result {
            $this->wrongTitle = $titleId;

            return Result::successWithArray([]);
        });

        return new ProviderMatchReview(
            new MetadataProviderMatchRepository($this->main, $this->logger, $this->factory),
            $this->decisions(),
            new MetadataProviderTitleChoiceRepository($this->main, $this->logger, $this->factory),
            new MetadataProviderTitleRepository($this->main, $this->logger, $this->factory, new MediaTitleOwedMergeRepository($this->main, $this->logger, $this->factory, new OwedWorkLedger($this->main, $this->logger, $this->factory))),
            new MetadataProviderSourceIdRepository($this->main, $this->logger, $this->factory),
            new MetadataProviderTitlesRegistry([self::TMDB => $tmdb, self::TVDB => $tvdb]),
            new MetadataProviderArtworkRegistry($this->imageHost === null ? [] : [self::TMDB => new \App\Connections\Tmdb\TmdbArtwork($this->imageHost)]),
            $this->availability(),
            $this->connections(),
            // Page and count queue nothing, so the scan service is reached only where a test passes one.
            $scans ?? (new ReflectionClass(LibraryScanService::class))->newInstanceWithoutConstructor(),
            new ArtworkCacheStore($config, $this->logger),
            new MatchEvidenceRepository($this->main, $this->logger, $this->factory),
            new TitleNameRepository($this->main, $this->logger, $this->factory),
            $this->artwork ?? \Tests\Support\Web\TitleArtworkUrlsFactory::over($this->main, self::createStub(\App\Connections\Registry\ConnectionRegistry::class)),
            $config,
            new ResultHandler($this->logger),
            $orders ?? $this->orders(),
            $wrong,
            new MetadataProviderMatching($config),
            new MetadataProviderGoneMatches(
                new MetadataProviderTitlesRegistry([self::TMDB => $tmdb, self::TVDB => $tvdb]),
                new MetadataProviderConversionAbsenceRepository($this->main, $this->logger, $this->factory),
                new ResultHandler($this->logger),
            ),
            $counts ?? $this->sharedCounts($this->main, $this->logger),
            $this->providerText ?? self::createStub(ProviderTextServers::class),
            new TitleManagerLinks($this->main, $this->logger, $this->factory, $this->enricher()),
        );
    }

    /** The links of the media table, with the real deep links of every media manager and this test's database. */
    private function enricher(): MediaRowEnricher
    {
        $container = new Container(array_merge(MediaManagerDefinitions::definitions(), MediaServerDefinitions::definitions()));
        $managers = $container->get(MediaManagerDeepLinks::class);
        $servers = $container->get(MediaServerDeepLinks::class);
        self::assertInstanceOf(MediaManagerDeepLinks::class, $managers);
        self::assertInstanceOf(MediaServerDeepLinks::class, $servers);
        $resultHandler = new ResultHandler($this->logger);

        return new MediaRowEnricher(
            $this->logger,
            $resultHandler,
            new MediaRowColumnResolver(new SystemMonotonicClock(), $this->logger, $resultHandler, self::createStub(MediaRowEnrichmentRepository::class), self::createStub(MediaManagerLookupRepository::class), new FilterConditionBuilder()),
            self::createStub(LibraryRepository::class),
            self::createStub(TaskResultRepository::class),
            $this->main,
            $this->factory,
            self::createStub(LibraryRegistry::class),
            self::createStub(Config::class),
            $managers,
            $servers,
            self::createStub(StyleWhenMatcher::class),
            self::createStub(PlexNotSentColumnResolver::class),
            self::createStub(TitleEpisodeOrderColumnResolver::class),
        );
    }

    private function orders(): EpisodeOrderReview
    {
        $orders = self::createStub(EpisodeOrderReview::class);
        $orders->method('available')->willReturn($this->orderGroups !== null);
        $orders->method('counts')->willReturn(Result::successWithArray($this->orderGroups ?? []));
        $orders->method('serverGroups')->willReturnCallback(fn(): Result => Result::successWithArray($this->serverHalves));
        $orders->method('serverPage')->willReturnCallback(function (EpisodeOrderGroup $half, array $kinds, int $limit, int $offset, ?TitleSearch $search = null, ?int $titleId = null): Result {
            $this->wrongTitle = $titleId;

            return Result::successWithArray(['rows' => [], 'total' => count(array_filter($this->serverHalves, static fn(string $group, int $id): bool => $group === $half->value && ($titleId === null || $id === $titleId), ARRAY_FILTER_USE_BOTH))]);
        });

        return $orders;
    }

    /** @return iterable<string, array{int, string, bool}> the answer's status, its body, and whether it says that there is no image */
    public static function answersWithoutAPoster(): iterable
    {
        yield 'no such image' => [404, '', true];
        yield 'refused' => [403, 'AccessDenied', true];
        yield 'a page in place of an image' => [200, '<html>', true];
        yield 'no answer' => [0, '', false];
        yield 'too many requests' => [429, '', false];
        yield 'a server error' => [503, '', false];
    }

    /**
     * A provider that answers it has no such poster is asked again after six hours, as before. One that
     * did not answer says nothing of the poster, so the poster comes back at the first look after a
     * minute, and until then no look asks for it.
     */
    #[DataProvider('answersWithoutAPoster')]
    public function testAPosterThatFailedForAMomentComesBackAndOneTheProviderHasNotStaysAway(int $status, string $body, bool $hasNone): void
    {
        $this->posterAnswers(['/a.jpg' => [$status, $body]]);
        $review = $this->review();

        self::assertSame($hasNone, $review->poster(self::TMDB, '/a.jpg')?->isMiss() ?? false);
        $this->posterAnswers(['/a.jpg' => [200, TinyImages::jpeg()]]);
        $review = $this->review();
        self::assertNull($review->poster(self::TMDB, '/a.jpg')?->image);
        self::assertSame([], $this->askedPosters, 'The next look within the minute asks for nothing.');

        $this->letTimePass(61);
        self::assertSame($hasNone ? null : TinyImages::jpeg(), $review->poster(self::TMDB, '/a.jpg')?->image?->body);
        $this->letTimePass(6 * 3600);
        self::assertSame(TinyImages::jpeg(), $review->poster(self::TMDB, '/a.jpg')?->image?->body);
        self::assertSame(['/a.jpg'], $this->askedPosters);
    }

    /**
     * One dropped request leaves the other posters of the page to come. A second one within the minute
     * is a provider that is away, so no other poster waits for it, and a poster kept before still shows.
     */
    public function testAProviderThatIsAwayCostsAPageTwoWaits(): void
    {
        $this->posterAnswers(['/kept.jpg' => [200, TinyImages::jpeg()], '/drop.jpg' => [0, ''], '/next.jpg' => [200, TinyImages::jpeg()]]);
        $review = $this->review();
        foreach (['/kept.jpg', '/drop.jpg', '/next.jpg'] as $path) {
            $review->poster(self::TMDB, $path);
        }
        self::assertSame(['/kept.jpg', '/drop.jpg', '/next.jpg'], $this->askedPosters);

        $this->posterAnswers([]);
        $review = $this->review();
        foreach (range(1, 20) as $number) {
            self::assertNull($review->poster(self::TMDB, '/away' . $number . '.jpg'));
        }
        self::assertSame(['/away1.jpg'], $this->askedPosters);
        self::assertNotNull($review->poster(self::TMDB, '/kept.jpg')?->image);

        $this->letTimePass(61);
        self::assertNull($review->poster(self::TMDB, '/away2.jpg'));
        self::assertSame(['/away1.jpg', '/away2.jpg'], $this->askedPosters);
    }

    /**
     * A page shows many posters, and a browser asks for several at once. While the provider was away a
     * moment ago, the first of them finds out whether it is back, the others wait for none of it, and
     * once it answers every poster comes.
     */
    public function testOneRequestAloneFindsOutWhetherAProviderThatWasAwayIsBack(): void
    {
        $this->posterAnswers([]);
        $review = $this->review();
        $review->poster(self::TMDB, '/away1.jpg');
        $review->poster(self::TMDB, '/away2.jpg');
        $this->letTimePass(61);

        $this->askedPosters = [];
        $this->whileAsked = fn(): ?ArtworkCacheEntry => $review->poster(self::TMDB, '/beside.jpg');
        self::assertNull($review->poster(self::TMDB, '/away3.jpg'));
        self::assertSame(['/away3.jpg'], $this->askedPosters, 'The poster beside it was not asked for.');

        $this->letTimePass(61);
        $this->posterAnswers(['/back.jpg' => [200, TinyImages::jpeg()], '/next.jpg' => [200, TinyImages::jpeg()]]);
        $this->whileAsked = null;
        $review = $this->review();
        self::assertNotNull($review->poster(self::TMDB, '/back.jpg')?->image);
        self::assertNotNull($review->poster(self::TMDB, '/next.jpg')?->image, 'The provider is back, so nothing waits.');
    }

    /** @var (\Closure(): ?ArtworkCacheEntry)|null What another request does while the image host is asked for a poster. */
    private ?\Closure $whileAsked = null;

    /** @var list<string> The posters the image host was asked for since {@see posterAnswers()}. */
    private array $askedPosters = [];

    /** @param array<string, array{int, string}> $answers The status and the body of each path, and no answer for any other. */
    private function posterAnswers(array $answers): void
    {
        $this->cacheRoot = $this->cacheRoot !== '' ? $this->cacheRoot : $this->createTemporaryDirectory('candidate-posters');
        $this->askedPosters = [];
        $http = self::createStub(\App\Core\Http\HttpClient::class);
        $http->method('get')->willReturnCallback(function (string $url) use ($answers): array {
            $path = '/' . basename($url);
            $this->askedPosters[] = $path;
            $beside = $this->whileAsked;
            $this->whileAsked = null;
            $beside?->__invoke();
            [$status, $body] = $answers[$path] ?? [0, ''];

            return ['ok' => $status >= 200 && $status < 300, 'status' => $status, 'body' => $body, 'error' => $status === 0 ? 'Connection refused' : null, 'content_type' => ''];
        });
        $this->imageHost = $http;
    }

    /** Sets the time of every record of the artwork cache back, as if so many seconds had gone by. */
    private function letTimePass(int $seconds): void
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->cacheRoot, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            self::assertInstanceOf(\SplFileInfo::class, $file);
            if ($file->getExtension() === 'miss') {
                touch($file->getPathname(), $file->getMTime() - $seconds);
            }
        }
        clearstatcache();
    }

    /**
     * On an install whose only artwork source is TMDB, every poster Title Matching, Set by You and
     * the orders a person chose show answers an image, where every poster of those lists was broken.
     */
    public function testEveryPosterOfTheMatchesListsAnswersAnImageOnAProvidersOnlyInstall(): void
    {
        self::holdProviderImages($this->db, range(1, 9));
        $this->artwork = $this->providersOnlyArtwork($this->main, $this->createTemporaryDirectory('match-posters'));
        $chosen = new \App\MetadataProvider\Models\PersonOrderChoice(8, self::TMDB, 'Title 8', '/media/Title 8', 2024, \App\MetadataProvider\Models\EpisodeOrder::Aired, '', '', 'now');
        $orders = self::createConfiguredStub(EpisodeOrderReview::class, [
            'available' => true,
            'counts' => Result::successWithArray(['chosen' => 1]),
            'chosen' => Result::successWithArray([$chosen]),
        ]);
        $review = $this->review(orders: $orders);

        $missing = $review->page(new ReviewMatchesQuery(ReviewMatchesQuery::MISSING_PREFIX . self::TMDB, 'all', 1, 100, [self::TMDB, self::TVDB]))->getValue()['rows'];
        $matched = $review->page(new ReviewMatchesQuery(ReviewMatchesQuery::MATCHED_PREFIX . self::TMDB, 'all', 1, 100, [self::TMDB, self::TVDB]))->getValue()['rows'];
        $yours = $review->page(new ReviewMatchesQuery(ReviewMatchesQuery::YOURS, 'all', 1, 100, [self::TMDB, self::TVDB]))->getValue()['yours'];
        $set = $review->page(new ReviewMatchesQuery(ReviewMatchesQuery::ORDERS, 'all', 1, 100, [self::TMDB, self::TVDB], EpisodeOrderGroup::Chosen->value))->getValue()['chosen'];

        self::assertNotSame([], $missing);
        self::assertNotSame([], $matched);
        self::assertNotSame([], $yours);
        self::assertCount(1, $set);
        $this->assertEveryAddressAnswersAnImage([
            ...array_map(static fn(ReviewMatchRow $row): string => $row->poster, [...$missing, ...$matched]),
            ...array_map(static fn(\App\Web\Presenters\YourMatchRow $row): string => $row->poster, $yours),
            ...array_map(static fn(array $line): string => $line['poster'], $set),
        ]);
    }

    /**
     * While neither TMDB nor TVDB has a usable connection, every group of Episode Matching lists and
     * counts no series, as the Matches list and the overview count none, and reads none of the
     * series stored in it, which stay in the database for when a provider is usable again. With a
     * provider usable a group lists the series stored in it as before.
     */
    public function testWhileNeitherProviderIsUsableEveryEpisodeMatchingGroupListsNoSeries(): void
    {
        $row = new EpisodeOrderReviewRow(5, 'Title 5', 2024, '/media/Title 5', 'continuing', EpisodeOrderGroup::Switch, [1 => 2], [], '', '', '', true, null);
        $on = self::createConfiguredStub(EpisodeOrderReview::class, [
            'available' => true,
            'counts' => Result::successWithArray(['switch' => 1]),
            'page' => Result::successWithArray([$row]),
        ]);

        $listed = $this->review(orders: $on)->page(new ReviewMatchesQuery(ReviewMatchesQuery::ORDERS, group: EpisodeOrderGroup::Switch->value))->getValue();

        self::assertSame([[$row], ['switch' => 1], 1, true], [$listed['orders'], $listed['groups'], $listed['total'], $listed['episodes']]);

        $off = $this->createMock(EpisodeOrderReview::class);
        $off->method('available')->willReturn(false);
        foreach (['counts', 'searchedCount', 'page', 'changes', 'chosen'] as $read) {
            $off->expects(self::never())->method($read);
        }
        foreach (EpisodeOrderGroup::cases() as $group) {
            foreach (['', 'title 5'] as $search) {
                $page = $this->review(orders: $off)->page(new ReviewMatchesQuery(ReviewMatchesQuery::ORDERS, group: $group->value, search: $search))->getValue();

                self::assertSame(
                    [[], [], [], [], 0, 1, false],
                    [$page['orders'], $page['changes'], $page['chosen'], $page['groups'], $page['total'], $page['pages'], $page['episodes']],
                    $group->value . ($search === '' ? '' : ' searched') . ' lists and counts no series while neither provider is usable.',
                );
            }
        }
    }

    /**
     * One reading of the figures, of a page, or of the top bar's counts looks each provider's
     * connection up once, however many counts it takes, because each count asks the same two
     * providers.
     */
    public function testOneReadingLooksEachProvidersConnectionUpOnce(): void
    {
        $review = $this->review();
        $providers = [self::TMDB, self::TVDB];
        $readings = [
            'The figures' => static fn(): Result => $review->titleFigures(),
            "The top bar's counts" => static fn(): Result => $review->titleFigures(false),
            'A page of Missing TMDB' => static fn(): Result => $review->page(new ReviewMatchesQuery(ReviewMatchesQuery::MISSING_PREFIX . self::TMDB, 'all', 1, 100, $providers)),
            'A page of Hidden' => static fn(): Result => $review->page(new ReviewMatchesQuery(ReviewMatchesQuery::HIDDEN, 'all', 1, 100, $providers)),
        ];

        foreach ($readings as $name => $reading) {
            $this->lookupLog->entries = [];
            self::assertTrue($reading()->isSuccess());
            $lookups = array_filter($this->lookupLog->entries, static fn(array $entry): bool => is_string($entry['message']) && str_starts_with($entry['message'], 'getIdByConfigKey:'));
            self::assertCount(2, $lookups, $name . ' asks about TMDB and TVDB once each.');
        }
    }

    /**
     * While matching is off, no search fills No Match, so what waits under Title Matching is
     * Moved and the titles that lack a match their kind needs, and never what an earlier
     * search left. With matching on, the top bar reads no Missing count, because a search fills it.
     */
    public function testWhileMatchingIsOffTheTitlesThatLackANeededMatchWaitAndToDecideNever(): void
    {
        $on = $this->review()->titleFigures(false)->getValue();
        $this->matching = false;

        $off = $this->review()->titleFigures(false)->getValue();

        self::assertSame([2, ['TMDB' => 1, 'TVDB' => 0], []], [$on['toDecide'], $on['notFound'], $on['missing']]);
        self::assertSame(0, $off['toDecide']);
        self::assertSame([], $off['notFound']);
        self::assertSame(['themoviedb' => 2, 'thetvdb' => 2], array_column($off['missing'], 'needed', 'service'), 'Movies 1 and 3 lack TMDB, and series 5 and 7 lack TVDB.');
        $this->assertAgreement();
    }

    /**
     * Not Found lists the titles a provider found nothing for that need it and are not decided,
     * and the Series Matching setting alone decides which providers both halves of No Match and
     * the top bar ask about a series, so a series needs no TMDB match while Episode Matching is on,
     * because Episode Matching compares the orders of whichever provider a series is matched on.
     */
    public function testNotFoundListsTheUndecidedTitlesAProviderFoundNothingForAndEpisodeMatchingAsksForNoTmdbMatch(): void
    {
        self::assertTrue($this->review()->setHidden(5, self::TMDB, false)->isSuccess());
        $before = $this->listedOf(ReviewMatchesQuery::NOT_FOUND);
        $toDecide = $this->listed(MediaKind::Movie, MediaKind::Series)[self::CANDIDATES];
        $missing = $this->review()->titleFigures()->getValue()['missing'];
        $this->orderGroups = [];

        self::assertSame([3], $before, 'Movie 3 was not found on TMDB. Movie 2 needs no TVDB match, and series 7 is marked not on TVDB.');
        self::assertSame([[1, self::TMDB], [5, self::TVDB]], $toDecide);
        self::assertSame($before, $this->listedOf(ReviewMatchesQuery::NOT_FOUND), 'Series 7 needs no TMDB match while Episode Matching is on.');
        self::assertSame($toDecide, $this->listed(MediaKind::Movie, MediaKind::Series)[self::CANDIDATES], 'Series 5 waits on TVDB alone while Episode Matching is on.');
        self::assertSame($missing, $this->review()->titleFigures()->getValue()['missing'], 'Missing TMDB counts no series as needed while Episode Matching is on.');
        self::assertSame(['missing-themoviedb' => 'movie', 'missing-thetvdb' => 'series'], $this->review()->startTypes());
        $this->assertAgreement();
    }

    /** @return list<int> The titles a view lists under All. */
    private function listedOf(string $view): array
    {
        $review = $this->review();
        $ids = array_unique(array_map(static fn(ReviewMatchRow $row): int => $row->titleId, $review->page(self::viewQuery($view, 'all', $review->missingProviders()))->getValue()['rows']));
        sort($ids);

        return $ids;
    }

    /** Missing TheTVDB starts on series and Missing TMDB on movies, because a movie needs no TheTVDB match and a series no TMDB match under the default setting. */
    public function testEachMissingViewStartsOnTheKindThatNeedsItsProvider(): void
    {
        self::assertSame(['missing-themoviedb' => 'movie', 'missing-thetvdb' => 'series'], $this->review()->startTypes());

        $this->required = [RequiredProviders::KEYS['movie'] => 'both', RequiredProviders::KEYS['series'] => 'tvdb'];

        self::assertSame(['missing-themoviedb' => 'movie', 'missing-thetvdb' => 'all'], $this->review()->startTypes());
    }

    /**
     * Media Server: No Match narrowed to one series counts the series alone in its halves and names
     * it, and counts every series of the page for the count beside its name, as the Matches list does.
     */
    public function testMediaServerNoMatchOfOneSeriesCountsAndNamesItAlone(): void
    {
        $this->serverHalves = [7 => 'switch', 9 => 'switch', 4 => 'needs'];

        $page = $this->review()->page(new ReviewMatchesQuery('wrong', titleId: 7))->getValue();
        self::assertSame(['Some Show (2024)', ['switch' => 1, 'needs' => 0], 3, 1, 7], [$page['series'], $page['groups'], $page['whole'], $page['total'], $this->wrongTitle]);

        self::assertSame('A series that is gone', $this->review()->page(new ReviewMatchesQuery('wrong', group: 'needs', titleId: 8))->getValue()['series']);
        $all = $this->review()->page(new ReviewMatchesQuery('wrong', group: 'needs'))->getValue();
        self::assertSame(['', ['switch' => 2, 'needs' => 1], 3, 1], [$all['series'], $all['groups'], $all['whole'], $all['total']]);
        self::assertNull($this->wrongTitle);
    }

    /** Each series is listed on the half of Media Server: No Match its media servers' orders put it in, and a series no server shows wrong on none. */
    public function testEachSeriesIsListedOnTheHalfItsServersOrdersPutItIn(): void
    {
        $this->serverHalves = [7 => 'switch', 4 => 'needs'];

        self::assertSame(['switch', 'needs', ''], [$this->review()->serverHalfOf(7), $this->review()->serverHalfOf(4), $this->review()->serverHalfOf(8)]);
    }

    /**
     * An address that names a view that is not there opens No Match, and the page says which view
     * it named and why: the Missing or Matched view of a provider that is turned off says so, and
     * any other name is a view Metadata Matches does not have, the old address of Title: Potential
     * Match included.
     */
    public function testAViewTheAddressNamesThatIsNotThereSaysWhy(): void
    {
        $this->usable = [self::TMDB];
        $absent = fn(string $view): string => $this->review()->page(new ReviewMatchesQuery($view, providers: [self::TMDB]))->getValue()['absent'];
        $unknown = NameMark::fromStars('The address names a view that *Metadata Matches* does not have, so Title: No Match is shown in its place.');

        self::assertSame(NameMark::fromStars('The address names the *Title*: Missing TVDB view, which is not there while TVDB is turned off, so Title: No Match is shown in its place.'), $absent('missing-thetvdb'));
        self::assertSame(NameMark::fromStars('The address names the *Title*: Matched TVDB view, which is not there while TVDB is turned off, so Title: No Match is shown in its place.'), $absent('matched-thetvdb'));
        self::assertSame($unknown, $absent('nothing'));
        self::assertSame($unknown, $absent('missing-plex'));
        self::assertSame($unknown, $absent('missing-nothing'));
        self::assertSame($unknown, $absent('review'));
        self::assertSame('', $absent('missing-themoviedb'));
    }

    /**
     * No Match counts each of its halves of the whole library for its switch, as the Matches list
     * counts them, counts the half not on screen for the line that points to it, and opens on the
     * half with candidates unless that half holds nothing and the other holds a title.
     */
    public function testNoMatchCountsEachHalfAndOpensOnTheHalfThatHoldsTitles(): void
    {
        $page = $this->review()->page(new ReviewMatchesQuery(ReviewMatchesQuery::NOT_FOUND, providers: [self::TMDB, self::TVDB], group: ReviewMatchesQuery::NO_MATCH_CANDIDATES))->getValue();

        self::assertSame([ReviewMatchesQuery::NO_MATCH_CANDIDATES => 2, ReviewMatchesQuery::NO_MATCH_NONE => 1], $page['groups']);
        self::assertSame([2, 1], [$page['total'], $page['elsewhere'] ?? null], 'The half on screen lists 2 titles, and the other holds 1.');
        self::assertSame(ReviewMatchesQuery::NO_MATCH_CANDIDATES, $this->review()->noMatchGroup());

        self::assertTrue((new MetadataProviderMatchRepository($this->main, $this->logger, $this->factory))->deleteReviewBefore('2099-01-01')->isSuccess());

        self::assertSame(ReviewMatchesQuery::NO_MATCH_NONE, $this->review()->noMatchGroup(), 'No title has candidates, so the page opens on the title that has none.');
    }

    /** Unhide says where the title is listed again, by the names the views have. */
    public function testUnhideNamesTheViewsATitleIsListedOnAgain(): void
    {
        $this->exec("INSERT INTO metadataprovider_title_choices (media_title_id, service, hidden_at) VALUES (1, '" . self::TMDB . "', 'now')");

        $notice = $this->review()->setHidden(1, self::TMDB, false)->getValue();

        self::assertSame(NameMark::fromStars('Unhidden. It is listed under *Title*: No *Match* or *Title*: Missing TMDB again.'), $notice);
    }

    /** @return iterable<string, array{string}> */
    public static function searches(): iterable
    {
        foreach (['title 1', 'TITLE', '1993', '199', 'other folder', 'lab show', 'media', '%', '_', 'nothing like it', 'title 1993', '1993 title', 'folder title'] as $text) {
            yield $text => [$text];
        }
    }

    /**
     * A search keeps, in every view and type, exactly the rows of the whole view whose title holds
     * each word of the text in its name, its year, or its folder name, as a slow, simple answer in
     * PHP finds them, so the words of one search may each be found in another of the three. The
     * total and the pages count what it keeps, and the view switch keeps each whole view's count.
     */
    #[DataProvider('searches')]
    public function testASearchKeepsTheRowsASimpleAnswerKeepsInEveryView(string $text): void
    {
        $this->exec("UPDATE media_titles SET release_year = 1990 + id");
        $this->exec("UPDATE media_titles SET title_path = '/media/Other Folder' WHERE id = 3");
        $review = $this->review();
        $titles = [];
        foreach ($this->rows('SELECT id, title, release_year, title_path FROM media_titles') as $row) {
            $titles[RowCast::int($row['id'] ?? null)] = [RowCast::string($row['title'] ?? null), (string) RowCast::nullableInt($row['release_year'] ?? null), basename(RowCast::string($row['title_path'] ?? null))];
        }
        $words = preg_split('/\s+/', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $holds = static fn(int $id): bool => array_filter(
            $words,
            static fn(string $word): bool => array_filter($titles[$id], static fn(string $value): bool => str_contains(strtolower($value), strtolower($word))) === [],
        ) === [];

        foreach ([ReviewMatchesQuery::ALL, 'movie', 'series'] as $type) {
            $views = $this->counts($type);
            foreach (array_keys($views) as $view) {
                $whole = $review->page(self::viewQuery($view, $type, $review->missingProviders()))->getValue();
                $searched = $review->page(self::viewQuery($view, $type, $review->missingProviders(), $text))->getValue();
                $expected = array_values(array_filter([
                    ...array_map(static fn(ReviewMatchRow $row): int => $row->titleId, $whole['rows']),
                ], static fn(int $id): bool => $holds($id)));
                $kept = [
                    ...array_map(static fn(ReviewMatchRow $row): int => $row->titleId, $searched['rows']),
                ];

                self::assertSame($expected, $kept, "$view, $type: the search keeps the rows the simple answer keeps.");
                self::assertSame(count($expected), $searched['total'], "$view, $type: the total counts what the search keeps.");
                self::assertSame(max(1, (int) ceil(count($expected) / 100)), $searched['pages'], "$view, $type: the pages follow the search.");
            }
        }
    }

    public function testASearchPagesThroughWhatItKeeps(): void
    {
        $review = $this->review();
        $missing = 'missing-' . self::TMDB;

        $first = $review->page(new ReviewMatchesQuery($missing, 'all', 1, 20, $review->missingProviders(), search: 'title'))->getValue();
        $beyond = $review->page(new ReviewMatchesQuery($missing, 'all', 9, 20, $review->missingProviders(), search: 'title 7'))->getValue();

        self::assertSame(4, $first['total']);
        self::assertSame([1, 1, 1], [$beyond['total'], $beyond['page'], $beyond['pages']], 'A page past the last reads as the last.');
        self::assertSame([7], array_map(static fn(ReviewMatchRow $row): int => $row->titleId, $beyond['rows']));
    }

    private function decisions(): MetadataProviderMatchDecisions
    {
        $tvdb = new FakeMetadataProviderTitles();
        $tvdb->scheme = ExternalIdScheme::Tvdb;

        return new MetadataProviderMatchDecisions(
            $this->availability(),
            $this->connections(),
            new MetadataProviderTitlesRegistry([self::TMDB => new FakeMetadataProviderTitles(), self::TVDB => $tvdb]),
            new MetadataProviderSourceIdRepository($this->main, $this->logger, $this->factory),
            new MetadataProviderTitleChoiceRepository($this->main, $this->logger, $this->factory),
            new MetadataProviderMatchRepository($this->main, $this->logger, $this->factory),
            new MetadataProviderTitleRepository($this->main, $this->logger, $this->factory, new MediaTitleOwedMergeRepository($this->main, $this->logger, $this->factory, new OwedWorkLedger($this->main, $this->logger, $this->factory))),
            new PeopleRepository($this->main, $this->factory, $this->logger),
            new MatchEvidenceRepository($this->main, $this->logger, $this->factory),
            new MetadataProviderMatcher(),
            self::createStub(Config::class),
            new ResultHandler($this->logger),
        );
    }

    private function availability(): ProviderAvailability
    {
        return new ProviderAvailability(StubConnectionRegistry::of(array_map(static fn(string $type): Connection => StubConnectionRegistry::connection($type), $this->usable)));
    }

    private function connections(): ConnectionRepository
    {
        return new ConnectionRepository($this->main, $this->factory, $this->lookupLog, self::createStub(ConnectionTypeChangePurge::class), self::createStub(\App\Connections\Registry\ConnectionDataClearRepository::class));
    }
}
