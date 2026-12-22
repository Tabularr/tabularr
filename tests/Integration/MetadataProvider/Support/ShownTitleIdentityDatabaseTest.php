<?php

declare(strict_types=1);

namespace Tests\Integration\MetadataProvider\Support;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Utils\Cast;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\MetadataProvider\Support\ShownTitleIdentity;
use App\Web\Config\GeneralSearchTypeCatalog;
use App\Web\Models\MediaQueryState;
use App\Web\Query\MediaTableQueryBuilder;
use App\Web\Query\MediaTableSearchCandidates;
use App\Web\Query\MediaTableSearchCondition;
use App\Web\Query\SearchQueryParser;
use App\Web\Query\TitleColumnValues;
use App\Web\Repositories\DistinctFilterValueRepository;
use App\Web\Repositories\TitleDetailsRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Web\SearchDatabaseTest;

/**
 * Pins the year and the release date a person sees and the IDs a search finds a title by, over the
 * migrated schema: the title's own year, date, and IDs, else its winning provider row's, as a match
 * TMDB or TheTVDB found by searching the title's name holds them before a person confirms it.
 */
final class ShownTitleIdentityDatabaseTest extends SearchDatabaseTest
{
    private const int TMDB = 1;
    private const int TVDB = 2;

    protected function setUp(): void
    {
        parent::setUp();
        $this->insert('connections', ['id' => self::TMDB, 'config_key' => 'tmdb', 'name' => 'TMDB', 'type' => 'themoviedb', 'enabled' => 1]);
        $this->insert('connections', ['id' => self::TVDB, 'config_key' => 'tvdb', 'name' => 'TVDB', 'type' => 'thetvdb', 'enabled' => 1]);

        // A title Sonarr dates keeps its own year and IDs, whatever a provider guessed.
        $this->title(1, 'Own Year', ['release_year' => 1999, 'tmdb_id' => 111, 'tvdb_id' => 211, 'imdb_id' => 'tt0000111']);
        $this->provider(1, self::TMDB, ['year' => 2005, 'tmdb_id' => 9111]);
        // Both providers matched by search: TheTVDB's row answers first, in the catalog's order.
        $this->title(2, 'Both Providers');
        $this->provider(2, self::TMDB, ['year' => 2023, 'tmdb_id' => 230272, 'tvdb_id' => 437130, 'imdb_id' => 'tt28304310']);
        $this->provider(2, self::TVDB, ['year' => 2022, 'tmdb_id' => 230272, 'tvdb_id' => 437130, 'imdb_id' => 'tt28304310']);
        // Only TheTVDB knows the year.
        $this->title(3, 'TVDB Only');
        $this->provider(3, self::TMDB, ['year' => null, 'tmdb_id' => 333]);
        $this->provider(3, self::TVDB, ['year' => 2011, 'tvdb_id' => 433]);
        // No source knows a year.
        $this->title(4, 'No Year');
        $this->insert('media_title_details', ['media_title_id' => 4]);

        // The dates: title 1 has its own, and the others take the date beside the year they show.
        $this->insert('media_title_details', ['media_title_id' => 1, 'release_date' => '1999-05-01']);
        $this->db->exec("UPDATE metadataprovider_titles SET release_date = year || '-03-01' WHERE year IS NOT NULL");
        // A year of its own and no date: TheTVDB's other year gives no date, TMDB's same year does.
        $this->title(5, 'Own Year No Date', ['release_year' => 2010]);
        $this->insert('media_title_details', ['media_title_id' => 5]);
        $this->provider(5, self::TVDB, ['year' => 2012, 'release_date' => '2012-01-01', 'tvdb_id' => 455]);
        $this->provider(5, self::TMDB, ['year' => 2010, 'release_date' => '2010-02-02', 'tmdb_id' => 355]);
        // A year of its own that no provider shares gives no date.
        $this->title(6, 'Own Year Other Dates', ['release_year' => 2000]);
        $this->provider(6, self::TVDB, ['year' => 2001, 'release_date' => '2001-01-01', 'tvdb_id' => 466]);
        // The first provider with a year holds no date, so the date is empty rather than the next provider's.
        $this->title(7, 'Year Without Date');
        $this->provider(7, self::TVDB, ['year' => 2015, 'tvdb_id' => 477]);
        $this->provider(7, self::TMDB, ['year' => 2016, 'release_date' => '2016-07-07', 'tmdb_id' => 377]);
        // Every title has a details row, as a new title gets one with its title row and the schema
        // step gives every older title one. Each of these holds no date of its own.
        $this->db->exec('INSERT INTO media_title_details (media_title_id) SELECT id FROM media_titles mt WHERE NOT EXISTS (SELECT 1 FROM media_title_details d WHERE d.media_title_id = mt.id)');
    }

    public function testTheYearIsTheTitlesOwnElseItsFirstProvidersThatHoldsOne(): void
    {
        self::assertSame([1 => 1999, 2 => 2022, 3 => 2011, 4 => null, 5 => 2010, 6 => 2000, 7 => 2015], $this->years());
    }

    /** A connection that is off gives the title nothing, so the next provider's year answers. */
    public function testAConnectionThatIsOffGivesNoYear(): void
    {
        $this->db->exec('UPDATE connections SET enabled = 0 WHERE id = ' . self::TVDB);

        self::assertSame([1 => 1999, 2 => 2023, 3 => null, 4 => null, 5 => 2010, 6 => 2000, 7 => 2016], $this->years());
    }

    /**
     * The Year field's own order in Metadata Priority decides which provider's year a title without
     * one of its own shows, and the date beside it follows the same provider.
     */
    public function testTheYearFollowsTheYearFieldsOwnOrderInMetadataPriority(): void
    {
        $this->setting('metadata.field_precedence', '{"release_year":["servarr","nfo","plex","jellyfin","emby","themoviedb","thetvdb","mediainfo"]}');

        self::assertSame([1 => 1999, 2 => 2023, 3 => 2011, 4 => null, 5 => 2010, 6 => 2000, 7 => 2016], $this->years());
        self::assertSame([1 => '1999-05-01', 2 => '2023-03-01', 3 => '2011-03-01', 4 => null, 5 => '2010-02-02', 6 => null, 7 => '2016-07-07'], $this->dates());
    }

    /** A Year field with no order of its own follows the main order of Metadata Priority. */
    public function testTheYearFollowsTheMainOrderWhileTheYearFieldHasNoneOfItsOwn(): void
    {
        $this->setting('metadata.field_precedence', '{"release_date":["themoviedb","thetvdb"]}');
        $this->setting('metadata.source_precedence', '["servarr","nfo","themoviedb","plex","jellyfin","emby","mediainfo"]');

        self::assertSame([1 => 1999, 2 => 2023, 3 => 2011, 4 => null, 5 => 2010, 6 => 2000, 7 => 2016], $this->years());
    }

    /** A provider the Year field does not use gives no year and no date, even where it is the only one with a year. */
    public function testAProviderTheYearFieldDoesNotUseGivesNoYear(): void
    {
        $this->setting('metadata.field_precedence', '{"release_year":["servarr","nfo","plex","jellyfin","emby","themoviedb","mediainfo","-","thetvdb"]}');

        self::assertSame([1 => 1999, 2 => 2023, 3 => null, 4 => null, 5 => 2010, 6 => 2000, 7 => 2016], $this->years());
        self::assertSame([1 => '1999-05-01', 2 => '2023-03-01', 3 => null, 4 => null, 5 => '2010-02-02', 6 => null, 7 => '2016-07-07'], $this->dates());
    }

    /**
     * A statement whose order was worked out before it was built gives each title the same year and
     * date as the one that reads the order itself, and it reads the saved settings no more.
     *
     * @param array<string, string|null> $settings each setting's saved value, or null for none
     */
    #[DataProvider('yearOrders')]
    public function testAStatementInTheSavedOrderGivesTheSameYearsAndDates(array $settings, ?int $yearOfBoth): void
    {
        foreach ($settings as $key => $value) {
            $this->db->exec("DELETE FROM app_settings WHERE setting_key = '" . $key . "'");
            if ($value !== null) {
                $this->setting($key, $value);
            }
        }
        $sql = 'SELECT mt.id, ' . ShownTitleIdentity::titleYearSql() . ' AS y, ' . ShownTitleIdentity::titleDateSql()
            . ' AS d FROM media_titles mt LEFT JOIN media_title_details mtd ON mtd.media_title_id = mt.id ORDER BY mt.id';
        self::assertTrue(ShownTitleIdentity::readsYearOrder($sql));

        $inOrder = ShownTitleIdentity::inSavedOrder($sql, Cast::toInt($this->query(ShownTitleIdentity::savedOrderSql())[0]['year_order']));

        $rows = $this->query($sql);
        self::assertSame($yearOfBoth, $rows[1]['y'], 'The title both providers match.');
        self::assertSame($rows, $this->query($inOrder));
        self::assertFalse(ShownTitleIdentity::readsYearOrder($inOrder));
        self::assertStringNotContainsString('app_settings', $inOrder);
        self::assertLessThan(strlen($sql) / 3, strlen($inOrder), 'The statement holds the one order and not the others.');
    }

    /** @return iterable<string, array{array<string, string|null>, int|null}> */
    public static function yearOrders(): iterable
    {
        $main = 'metadata.source_precedence';
        $fields = 'metadata.field_precedence';
        yield 'the shipped order' => [[], 2022];
        yield 'no saved setting' => [[$main => null, $fields => null], 2022];
        yield 'a main order with TMDB first' => [[$main => '["themoviedb","servarr","thetvdb"]', $fields => '{}'], 2023];
        yield 'a main order with TheTVDB first' => [[$main => '["thetvdb","servarr","themoviedb"]', $fields => '{}'], 2022];
        yield 'an order of its own over the main one' => [[$main => '["thetvdb","themoviedb"]', $fields => '{"release_year":["themoviedb","thetvdb"]}'], 2023];
        yield 'TheTVDB left out' => [[$fields => '{"release_year":["servarr","themoviedb","-","thetvdb"]}'], 2023];
        yield 'TMDB left out' => [[$fields => '{"release_year":["servarr","thetvdb","-","themoviedb"]}'], 2022];
        yield 'both left out' => [[$fields => '{"release_year":["servarr","-","thetvdb","themoviedb"]}'], null];
        yield 'settings no rule reads' => [[$main => 'not a list', $fields => 'not a map'], 2022];
    }

    /** A statement that shows neither the year nor the date stays as it is. */
    public function testAStatementWithNoYearStaysAsItIs(): void
    {
        self::assertFalse(ShownTitleIdentity::readsYearOrder('SELECT mt.release_year FROM media_titles mt'));
        self::assertSame('SELECT mt.release_year FROM media_titles mt', ShownTitleIdentity::inSavedOrder('SELECT mt.release_year FROM media_titles mt', 1));
    }

    /**
     * The TVDB ID and TMDB ID columns, and the detail panel, show the title's own ID, else the ID of
     * the provider row a search found, which stands on an ID of that kind and was fetched. A row of a
     * connection that is off shows nothing.
     */
    public function testTheIdColumnsShowTheIdOfAProviderMatchASearchFound(): void
    {
        // A row whose fetch answered names an ID the provider holds.
        $this->db->exec("UPDATE metadataprovider_titles SET fetched_at = '2026-01-01 00:00:00'");
        $expressions = MediaColumnReferenceCatalog::sqlSelectExpressionsForKeys(['title.tvdb_id', 'title.tmdb_id']);
        $rows = $this->query('SELECT mt.id, ' . implode(', ', $expressions) . ' FROM media_titles mt ORDER BY mt.id');
        $ids = array_map(static fn(array $row): array => array_values(array_slice($row, 1)), $rows);

        self::assertSame([[211, 111], [437130, 230272], [433, 333], [null, null], [455, 355], [466, null], [477, 377]], $ids);

        $this->db->exec('UPDATE connections SET enabled = 0 WHERE id = ' . self::TVDB);
        $rows = $this->query('SELECT mt.id, ' . ShownTitleIdentity::idSql(ExternalIdScheme::Tvdb, 'mt.id', 'mt.tvdb_id') . ' AS tvdb FROM media_titles mt ORDER BY mt.id');
        self::assertSame([211, null, null, null, null, null, null], array_column($rows, 'tvdb'));
    }

    /** The Year column, its filters, sorts and comparisons read the field through the catalog. */
    public function testTheYearColumnReadsTheYearAPersonSees(): void
    {
        $sql = MediaColumnReferenceCatalog::fieldValueSql('title', 'release_year', 'mt."release_year"');
        $rows = $this->query('SELECT mt.id, ' . $sql . ' AS y FROM media_titles mt ORDER BY mt.id');

        self::assertSame([1999, 2022, 2011, null, 2010, 2000, 2015], array_column($rows, 'y'));
        self::assertSame('(SELECT 1)', MediaColumnReferenceCatalog::fieldValueSql('title', 'release_year', '(SELECT 1)'), 'An expression that is no column of a table reads as it is.');
    }

    /**
     * A Year filter binds its value as text, as a person typed it, and finds a title whose year
     * only a provider holds, as the column's own integer affinity would compare it.
     *
     * @param list<int> $expected
     */
    #[DataProvider('yearFilters')]
    public function testAYearFilterFindsTheYearAPersonSees(string $operator, string $value, array $expected): void
    {
        $state = MediaQueryState::forFilterRules([['source' => 'title', 'field' => 'release_year', 'operator' => $operator, 'values' => [$value], 'enabled' => true]]);
        $state->perPage = 100;
        $state->mode = 'virtual';
        $state->view = 'flat';
        $state->sort = 'title.release_year';
        $state->dir = 'asc';
        $query = (new MediaTableQueryBuilder())->buildAllIdsQuery($state);

        $found = array_map(Cast::toInt(...), array_column($this->rows(new SqlFragment($query->sql, $query->bindings)), 'id'));
        sort($found);

        self::assertSame($expected, $found);
    }

    /** @return iterable<string, array{string, string, list<int>}> */
    public static function yearFilters(): iterable
    {
        yield 'a provider\'s year' => ['eq', '2022', [2]];
        yield 'the title\'s own year' => ['eq', '1999', [1]];
        yield 'a year the title\'s own replaces' => ['eq', '2005', []];
        yield 'a range' => ['gte', '2000', [2, 3, 5, 6, 7]];
    }

    /**
     * The Year filter's list of values offers every year the column shows, a provider's included,
     * because the list reads the column by its table's quoted name rather than an alias.
     */
    public function testTheYearFiltersValuesAreTheYearsAPersonSees(): void
    {
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $result = (new DistinctFilterValueRepository($main, new SpyLogger(), new SqliteRunnerFactory()))->fetchDistinctFilterValues('title', 'release_year');
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $values = $result->getValue()['values'] ?? null;
        self::assertIsArray($values);

        self::assertSame(['1999', '2000', '2010', '2011', '2015', '2022'], array_values(array_map(Cast::toString(...), $values)));
        self::assertStringContainsString(
            '"media_titles".id',
            MediaColumnReferenceCatalog::fieldValueSql('title', 'release_year', '"media_titles"."release_year"'),
            'A column named by its quoted table reads the year of that table\'s title.',
        );
    }

    /** The Posters view sorts by the value the Year column gives each title. */
    public function testThePostersViewSortsByTheYearAPersonSees(): void
    {
        $sql = TitleColumnValues::rowsSql('title.release_year');
        self::assertIsString($sql);
        $rows = $this->query($sql . ' ORDER BY 1');

        self::assertSame([1999, 2022, 2011, null, 2010, 2000, 2015], array_map(static fn(array $row): mixed => $row['v'], $rows));
    }

    /**
     * @param list<int> $expected the titles the media table's search finds
     */
    #[DataProvider('searches')]
    public function testTheMediaTablesSearchFindsATitleByItsProvidersYearAndIds(string $raw, array $expected): void
    {
        $parsed = (new SearchQueryParser())->parse($raw);
        $alloc = new SqlPlaceholderAllocator();
        $condition = MediaTableSearchCondition::buildParsedSearchCondition($parsed, $raw, ['mf.filename'], 'mf.filename', $alloc);
        $candidates = MediaTableSearchCandidates::of($parsed, $raw, $alloc);

        self::assertSame($expected, array_map(Cast::toInt(...), array_column($this->rows($condition, true), 'id')));
        self::assertSame($expected, array_map(Cast::toInt(...), array_column($this->rows(SqlFragment::merge(' AND ', $condition, ...$candidates), true), 'id')));
    }

    /** @return iterable<string, array{string, list<int>}> */
    public static function searches(): iterable
    {
        yield 'the first provider\'s year' => ['both 2022', [2]];
        yield 'a later provider\'s year the first replaces' => ['both 2023', []];
        yield 'the only provider\'s year' => ['tvdb 2011', [3]];
        yield 'a provider\'s year the title\'s own replaces' => ['own 2005', []];
        yield 'the title\'s own year' => ['own 1999', [1]];
        yield 'a TMDB ID a provider holds' => ['230272', [2]];
        yield 'a TheTVDB ID a provider holds' => ['437130', [2]];
        yield 'a TMDB operator' => ['tmdb:230272', [2]];
        yield 'a TheTVDB operator' => ['tvdb:433', [3]];
        yield 'an IMDb ID' => ['tt28304310', [2]];
        yield 'an IMDb operator' => ['imdb:tt28304310', [2]];
        yield 'the title\'s own TMDB ID' => ['tmdb:111', [1]];
        yield 'a provider ID the title\'s own replaces is still the provider\'s' => ['tmdb:9111', [1]];
    }

    /** The top search finds a title by a TMDB, TheTVDB, or IMDb ID only its provider holds. */
    #[DataProvider('topSearches')]
    public function testTheTopSearchFindsATitleByItsProvidersIds(string $query): void
    {
        $found = $this->searchRepository()->search($query, GeneralSearchTypeCatalog::all(), 20);
        self::assertTrue($found->isSuccess(), $found->getMessage());

        self::assertContains('movie:2', self::keys($found->getValue()['items']));
    }

    /** @return iterable<string, array{string}> */
    public static function topSearches(): iterable
    {
        yield 'a bare TMDB ID' => ['230272'];
        yield 'a TMDB operator' => ['tmdb:230272'];
        yield 'a TheTVDB operator' => ['tvdb:437130'];
        yield 'an IMDb ID' => ['tt28304310'];
    }

    /** The top search shows a title's year and finds it by the year a person sees. */
    public function testTheTopSearchShowsAndFiltersByTheYearAPersonSees(): void
    {
        $found = $this->searchRepository()->search('both 2022', GeneralSearchTypeCatalog::all(), 20);
        self::assertTrue($found->isSuccess(), $found->getMessage());
        $hits = array_values(array_filter($found->getValue()['items'], static fn($hit): bool => $hit->entityId === 2));

        self::assertCount(1, $hits);
        self::assertSame(2022, $hits[0]->releaseYear);
    }

    public function testTheDateIsTheTitlesOwnElseTheDateBesideTheYearItShows(): void
    {
        self::assertSame([1 => '1999-05-01', 2 => '2022-03-01', 3 => '2011-03-01', 4 => null, 5 => '2010-02-02', 6 => null, 7 => null], $this->dates());
    }

    /** A connection that is off gives no date, so the date beside the next provider's year answers. */
    public function testAConnectionThatIsOffGivesNoDate(): void
    {
        $this->db->exec('UPDATE connections SET enabled = 0 WHERE id = ' . self::TVDB);

        self::assertSame([1 => '1999-05-01', 2 => '2023-03-01', 3 => null, 4 => null, 5 => '2010-02-02', 6 => null, 7 => '2016-07-07'], $this->dates());
    }

    /**
     * The Release Date column, its filters, sorts, comparisons, and styles read the field through
     * the catalog, beside the title alias or the table named in quotes.
     */
    public function testTheReleaseDateColumnReadsTheDateAPersonSees(): void
    {
        $sql = MediaColumnReferenceCatalog::fieldValueSql('title', 'release_date', 'mtd."release_date"');
        $rows = $this->query('SELECT mt.id, ' . $sql . ' AS d FROM media_titles mt LEFT JOIN media_title_details mtd ON mtd.media_title_id = mt.id ORDER BY mt.id');
        self::assertSame(['1999-05-01', '2022-03-01', '2011-03-01', null, '2010-02-02', null, null], array_column($rows, 'd'));

        $quoted = MediaColumnReferenceCatalog::fieldValueSql('title', 'release_date', '"media_title_details"."release_date"');
        $rows = $this->query('SELECT media_title_id, ' . $quoted . ' AS d FROM media_title_details ORDER BY media_title_id');
        self::assertSame(['1999-05-01', '2022-03-01', '2011-03-01', null, '2010-02-02', null, null], array_column($rows, 'd'), 'Every title has a details row, read from the table alone.');

        self::assertSame('x.release_date', MediaColumnReferenceCatalog::fieldValueSql('title', 'release_date', 'x.release_date'), 'A column of no side alias reads as it is.');
        self::assertSame('mme.release_date', MediaColumnReferenceCatalog::fieldValueSql('entry', 'release_date', 'mme.release_date'), 'An episode\'s date is its own.');
    }

    /**
     * A Release Date filter finds the date a person sees, a title whose details row holds no date included,
     * because the filter's search over titles joins the title beside its details.
     *
     * @param list<string> $values
     * @param list<int> $expected
     */
    #[DataProvider('dateFilters')]
    public function testADateFilterFindsTheDateAPersonSees(string $operator, array $values, array $expected): void
    {
        $state = MediaQueryState::forFilterRules([['source' => 'title', 'field' => 'release_date', 'operator' => $operator, 'values' => $values, 'enabled' => true]]);
        $state->perPage = 100;
        $state->mode = 'virtual';
        $state->view = 'flat';
        $state->sort = 'title.release_date';
        $state->dir = 'asc';
        $query = (new MediaTableQueryBuilder())->buildAllIdsQuery($state);

        $found = array_map(Cast::toInt(...), array_column($this->rows(new SqlFragment($query->sql, $query->bindings)), 'id'));
        sort($found);

        self::assertSame($expected, $found);
    }

    /** @return iterable<string, array{string, list<string>, list<int>}> */
    public static function dateFilters(): iterable
    {
        yield 'a provider\'s date' => ['eq', ['2022-03-01'], [2]];
        yield 'a provider\'s date for a title whose details row holds none' => ['eq', ['2011-03-01'], [3]];
        yield 'a date the year a person sees replaces' => ['eq', ['2023-03-01'], []];
        yield 'the date beside the title\'s own year' => ['eq', ['2010-02-02'], [5]];
        yield 'the title\'s own date' => ['eq', ['1999-05-01'], [1]];
        yield 'a range from a date' => ['gte', ['2011-01-01'], [2, 3]];
        yield 'a range up to a date' => ['lt', ['2011-01-01'], [1, 5]];
        yield 'a range ending on a provider\'s date' => ['lte', ['2011-03-01'], [1, 3, 5]];
        yield 'a year in the text' => ['contains', ['2011'], [3]];
        yield 'another date, a title with none included' => ['neq', ['2022-03-01'], [1, 3, 4, 5, 6, 7]];
        yield 'empty' => ['is_null', [], [4, 6, 7]];
        yield 'not empty' => ['is_not_null', [], [1, 2, 3, 5]];
    }

    /** The media table sorts by the date a person sees. */
    public function testTheMediaTableSortsByTheDateAPersonSees(): void
    {
        $state = MediaQueryState::forFilterRules([['source' => 'title', 'field' => 'release_date', 'operator' => 'is_not_null', 'values' => [], 'enabled' => true]]);
        $state->perPage = 100;
        $state->mode = 'virtual';
        $state->view = 'flat';
        $state->sort = 'title.release_date';
        $state->dir = 'desc';
        $query = (new MediaTableQueryBuilder())->buildOrderedIdsQuery($state);

        self::assertSame([2, 3, 5, 1], array_map(Cast::toInt(...), array_column($this->rows(new SqlFragment($query->sql, $query->bindings)), 'id')));
    }

    /** The Posters, Tree, and Folder views read a title's Release Date from the table's own projection. */
    public function testThePostersViewReadsTheDateAPersonSees(): void
    {
        $sql = TitleColumnValues::sql('title.release_date', '(' . TitleColumnValues::countedFilesSql() . ')');
        self::assertIsString($sql);
        $rows = $this->query($sql . ' ORDER BY 1');

        self::assertSame(['1999-05-01', '2022-03-01', '2011-03-01', null, '2010-02-02', null, null], array_map(static fn(array $row): mixed => $row['v'], $rows));
    }

    /** The title page and the detail panel's title section show the year and the date a person sees. */
    public function testTheTitlePageShowsTheDateAPersonSees(): void
    {
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $repository = new TitleDetailsRepository($main, new SpyLogger(), new SqliteRunnerFactory());
        $shown = [];
        foreach ([1, 2, 3, 6] as $titleId) {
            $summary = $repository->fetchSummary($titleId);
            self::assertTrue($summary->isSuccess(), $summary->getMessage());
            $shown[$titleId] = [$summary->getValue()->releaseYear, $summary->getValue()->releaseDate];
        }

        self::assertSame([1 => ['1999', '1999-05-01'], 2 => ['2022', '2022-03-01'], 3 => ['2011', '2011-03-01'], 6 => ['2000', '']], $shown);
    }

    /** @return array<int, string|null> */
    private function dates(): array
    {
        $dates = [];
        foreach ($this->query('SELECT mt.id, ' . ShownTitleIdentity::titleDateSql() . ' AS d FROM media_titles mt LEFT JOIN media_title_details mtd ON mtd.media_title_id = mt.id ORDER BY mt.id') as $row) {
            $dates[Cast::toInt($row['id'])] = $row['d'] === null ? null : Cast::toString($row['d']);
        }

        return $dates;
    }

    /** @return array<int, int|null> */
    private function years(): array
    {
        $years = [];
        foreach ($this->query('SELECT mt.id, ' . ShownTitleIdentity::titleYearSql() . ' AS y FROM media_titles mt ORDER BY mt.id') as $row) {
            $years[Cast::toInt($row['id'])] = $row['y'] === null ? null : Cast::toInt($row['y']);
        }

        return $years;
    }

    /** @param array<string, int|string|null> $values */
    private function provider(int $titleId, int $connectionId, array $values): void
    {
        $this->insert('metadataprovider_titles', $values + [
            'media_title_id' => $titleId,
            'connection_id' => $connectionId,
            'service' => $connectionId === self::TMDB ? 'themoviedb' : 'thetvdb',
            'provider_id' => (string) ($values[$connectionId === self::TMDB ? 'tmdb_id' : 'tvdb_id'] ?? $titleId),
            'match_kind' => 'search',
            'created_at' => '2026-01-01 00:00:00',
            'updated_at' => '2026-01-01 00:00:00',
        ]);
    }

    private function setting(string $key, string $value): void
    {
        $this->db->exec("DELETE FROM app_settings WHERE setting_key = '" . $key . "'");
        $this->insert('app_settings', ['setting_key' => $key, 'setting_value' => $value, 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00']);
    }

    /** @return list<array<string, mixed>> */
    private function query(string $sql): array
    {
        $result = $this->db->query($sql);
        self::assertNotFalse($result, $this->db->lastErrorMsg());
        $rows = [];
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $rows[] = $row;
        }

        return $rows;
    }
}
