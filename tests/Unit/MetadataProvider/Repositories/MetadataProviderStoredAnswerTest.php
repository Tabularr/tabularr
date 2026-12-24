<?php

declare(strict_types=1);

namespace Tests\Unit\MetadataProvider\Repositories;

use App\Config\Model\MediaKind;
use App\Connections\Tmdb\TmdbTitleMapper;
use App\Connections\Tvdb\TvdbCountries;
use App\Connections\Tvdb\TvdbTitleMapper;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Library\Merge\MediaTitleOwedMergeRepository;
use App\Library\Owed\OwedWorkLedger;
use App\MetadataProvider\Details\MetadataProviderTitleDetails;
use App\MetadataProvider\Details\ProviderRelease;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\MetadataProvider\Models\MetadataProviderAnchor;
use App\MetadataProvider\Models\MetadataProviderCompanyRole;
use App\MetadataProvider\Models\MetadataProviderLocale;
use App\MetadataProvider\Models\MetadataProviderMatchKind;
use App\MetadataProvider\Models\MetadataProviderTitle;
use App\MetadataProvider\Models\MetadataProviderTitleLinks;
use App\MetadataProvider\Models\MetadataProviderTitleWrite;
use App\MetadataProvider\Models\SeriesType;
use App\MetadataProvider\Repositories\MetadataProviderDetailRepository;
use App\MetadataProvider\Repositories\MetadataProviderTitleRepository;
use App\MetadataProvider\Support\MetadataProviderDetailLinks;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Contracts\ContractFixture;
use Tests\Support\Contracts\ContractFixtureLibrary;
use Tests\Support\LibraryMutationDatabaseTest;
use Tests\Support\MainDatabaseWrites;

/**
 * What the database holds after a recorded TMDB or TheTVDB answer goes through its mapper and the
 * repositories, compared field by field with a second, plain reading of the same recorded answer.
 *
 * The plain reading in this class takes each stored fact straight from the place the provider's
 * documentation names, without the mappers' helpers, so a field that a mapper or a statement moves
 * to another column, reads as 0 where the provider answered nothing, or drops shows as a
 * difference. The rest of the class covers what the stored rows of two titles share: a lookup row
 * that two different provider records name by one id, the Detailed rows of a row whose answer a
 * failed fetch cleared, and a name that no title holds any more.
 */
final class MetadataProviderStoredAnswerTest extends LibraryMutationDatabaseTest
{
    private const int TMDB = 3;
    private const int TVDB = 4;

    private MetadataProviderTitleRepository $titles;
    private MetadataProviderDetailRepository $details;

    protected function setUp(): void
    {
        parent::setUp();
        $this->exec('PRAGMA foreign_keys = ON');
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (3, 'tmdb-3', 'TMDB', 'themoviedb'), (4, 'tvdb-4', 'TheTVDB', 'thetvdb')");
        foreach ([1, 2] as $id) {
            $this->exec("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES ({$id}, '/library/T{$id}', 'movie', '2026-01-01', '2026-01-01')");
        }
        $this->titles = new MetadataProviderTitleRepository($this->main, $this->logger, $this->factory, new MediaTitleOwedMergeRepository($this->main, $this->logger, $this->factory, new OwedWorkLedger($this->main, $this->logger, $this->factory)));
        $this->details = new MetadataProviderDetailRepository($this->main, $this->logger, $this->factory);
    }

    /** @return iterable<string, array{string, string, MediaKind}> */
    public static function recordedTitles(): iterable
    {
        foreach (['themoviedb', 'thetvdb'] as $product) {
            foreach (glob(dirname(__DIR__, 3) . '/Fixtures/Contracts/' . $product . '/title-*.json') ?: [] as $file) {
                $case = basename($file, '.json');
                yield $product . ' ' . $case => [$product, $case, str_contains($case, 'movie') ? MediaKind::Movie : MediaKind::Series];
            }
        }
    }

    #[DataProvider('recordedTitles')]
    public function testEveryStoredFactIsTheOneTheRecordedAnswerHolds(string $product, string $case, MediaKind $kind): void
    {
        $answer = self::answer($product, $case);
        $tmdb = $product === 'themoviedb';
        $connection = $tmdb ? self::TMDB : self::TVDB;
        $title = $tmdb
            ? TmdbTitleMapper::title($answer, $kind, 'US', true)
            : TvdbTitleMapper::title(Cast::toStringKeyedArray($answer['data'] ?? null), $kind, 'eng', 'usa', false, true);
        $this->save(1, $connection, $product, $title);

        $expected = $tmdb ? self::plainTmdbFacts($answer, $kind) : self::plainTvdbFacts(Cast::toStringKeyedArray($answer['data'] ?? null), $kind);
        $stored = $this->rows('SELECT ' . implode(', ', array_keys($expected)) . " FROM metadataprovider_titles WHERE media_title_id = 1 AND connection_id = {$connection}")[0] ?? [];

        self::assertSame($expected, $stored);
    }

    #[DataProvider('recordedTitles')]
    public function testEveryListedKeywordCompanyRatingAndLinkOfTheRecordedAnswerIsStored(string $product, string $case, MediaKind $kind): void
    {
        $answer = self::answer($product, $case);
        $tmdb = $product === 'themoviedb';
        $connection = $tmdb ? self::TMDB : self::TVDB;
        $record = $tmdb ? $answer : Cast::toStringKeyedArray($answer['data'] ?? null);
        $title = $tmdb
            ? TmdbTitleMapper::title($answer, $kind, 'US', true)
            : TvdbTitleMapper::title($record, $kind, 'eng', 'usa', false, true);
        $this->save(1, $connection, $product, $title);
        self::assertNotNull($title->details);
        self::assertSucceeded($this->details->replace(1, $connection, $title->details));

        $expected = $tmdb ? self::plainTmdbLists($record, $kind) : self::plainTvdbLists($record, $kind);

        self::assertSame($expected['keywords'], $this->column("SELECT k.name FROM metadataprovider_title_keywords l JOIN metadataprovider_keywords k ON k.id = l.keyword_id WHERE l.connection_id = {$connection} ORDER BY l.position"));
        self::assertSame($expected['companies'], $this->column("SELECT c.name || ' as ' || l.role FROM metadataprovider_title_companies l JOIN metadataprovider_companies c ON c.id = l.company_id WHERE l.connection_id = {$connection} ORDER BY l.position"));
        self::assertSame($expected['ratings'], $this->column("SELECT r.label FROM metadataprovider_title_ratings l JOIN metadataprovider_ratings r ON r.id = l.rating_id WHERE l.connection_id = {$connection} ORDER BY r.label"));
        self::assertSame($expected['lists'], $this->column("SELECT s.name FROM metadataprovider_title_lists l JOIN metadataprovider_lists s ON s.id = l.list_id WHERE l.connection_id = {$connection} ORDER BY l.position"));
        $links = $this->rows('SELECT official_site, facebook, instagram, twitter, youtube, reddit, tiktok FROM metadataprovider_links')[0] ?? [];
        self::assertSame($expected['sites'], array_keys(array_filter($links, static fn(mixed $link): bool => $link !== null)));
        self::assertSame($expected['releases'], Cast::toInt($this->column('SELECT COUNT(*) FROM metadataprovider_releases')[0] ?? null));
    }

    public function testATmdbNetworkAndATmdbCompanyWithTheSameNumberKeepTheirOwnNames(): void
    {
        // TMDB numbers its networks and its companies apart, so network 49 and company 49 are two records.
        $series = TmdbTitleMapper::title([
            'id'                   => 1399,
            'name'                 => 'Series',
            'networks'             => [['id' => 49, 'name' => 'The Network', 'origin_country' => 'US']],
            'production_companies' => [['id' => 7, 'name' => 'Series Studio', 'origin_country' => 'US']],
        ], MediaKind::Series, 'US', true);
        $movie = TmdbTitleMapper::title([
            'id'                   => 550,
            'title'                => 'Movie',
            'production_companies' => [['id' => 49, 'name' => 'Another Company', 'origin_country' => 'GB']],
        ], MediaKind::Movie, 'US', true);

        $this->save(1, self::TMDB, 'themoviedb', $series);
        $this->save(2, self::TMDB, 'themoviedb', $movie);

        self::assertSame(['Series Studio', 'The Network'], $this->companiesOf(1));
        self::assertSame(['Another Company'], $this->companiesOf(2));
    }

    public function testAFailedFetchThatClearsARowsAnswerDeletesItsDetailedRows(): void
    {
        $this->save(1, self::TMDB, 'themoviedb', new MetadataProviderTitle('550', MediaKind::Movie, 'Movie', 'Movie', 1999, 'en', links: new MetadataProviderTitleLinks(
            [['id' => '1', 'name' => 'keyword', 'category' => '']],
        )));
        self::assertSucceeded($this->details->replace(1, self::TMDB, new MetadataProviderTitleDetails(
            releases: [new ProviderRelease('US', '1999-10-15')],
            links: ['facebook' => 'https://www.facebook.com/movie'],
        )));

        // The title now stands on another record, and the fetch of that record fails.
        $this->saveFailure(1, self::TMDB, 'themoviedb', '551');

        self::assertSame([null], $this->column('SELECT fetched_at FROM metadataprovider_titles WHERE media_title_id = 1'));
        self::assertSame([0, 0, 0], array_map(Cast::toInt(...), $this->column(
            'SELECT COUNT(*) FROM metadataprovider_title_keywords UNION ALL SELECT COUNT(*) FROM metadataprovider_releases UNION ALL SELECT COUNT(*) FROM metadataprovider_links',
        )));
    }

    /**
     * The credits are part of the answer the failed fetch cleared, so they go in the same
     * transaction, with each person only they named. A person another title credits, or one Plex
     * knows by a key, stays, and so do the credits of another connection.
     */
    public function testAFailedFetchThatClearsARowsAnswerDeletesItsProviderCredits(): void
    {
        $this->save(1, self::TMDB, 'themoviedb', new MetadataProviderTitle('550', MediaKind::Movie, 'Movie', 'Movie', 1999, 'en'));
        $this->exec("INSERT INTO people (id, name, mediaserver_person_key, created_at, updated_at) VALUES
            (1, 'Only The Provider', NULL, '2026-01-01', '2026-01-01'), (2, 'Known To Plex', 'plex-2', '2026-01-01', '2026-01-01'),
            (3, 'Credited Elsewhere', NULL, '2026-01-01', '2026-01-01'), (4, 'Of Another Connection', NULL, '2026-01-01', '2026-01-01')");
        $this->exec("INSERT INTO media_title_people (media_title_id, person_id, role_kind, created_at, updated_at, provider_connection_id) VALUES
            (1, 1, 'actor', '2026-01-01', '2026-01-01', 3), (1, 2, 'actor', '2026-01-01', '2026-01-01', 3),
            (1, 3, 'director', '2026-01-01', '2026-01-01', 3), (2, 3, 'director', '2026-01-01', '2026-01-01', NULL),
            (1, 4, 'actor', '2026-01-01', '2026-01-01', 4)");

        $this->saveFailure(1, self::TMDB, 'themoviedb', '551');

        self::assertSame([], $this->column('SELECT person_id FROM media_title_people WHERE provider_connection_id = 3'));
        self::assertSame([2, 3, 4], array_map(Cast::toInt(...), $this->column('SELECT id FROM people ORDER BY id')));
        self::assertSame([4], array_map(Cast::toInt(...), $this->column('SELECT person_id FROM media_title_people WHERE media_title_id = 1')));
    }

    public function testAFailedFetchOfTheSameRecordKeepsItsProviderCredits(): void
    {
        $this->save(1, self::TMDB, 'themoviedb', new MetadataProviderTitle('550', MediaKind::Movie, 'Movie', 'Movie', 1999, 'en'));
        $this->exec("INSERT INTO people (id, name, created_at, updated_at) VALUES (1, 'Actor', '2026-01-01', '2026-01-01')");
        $this->exec("INSERT INTO media_title_people (media_title_id, person_id, role_kind, created_at, updated_at, provider_connection_id) VALUES (1, 1, 'actor', '2026-01-01', '2026-01-01', 3)");

        $this->saveFailure(1, self::TMDB, 'themoviedb', '550');

        self::assertSame([1], array_map(Cast::toInt(...), $this->column('SELECT person_id FROM media_title_people')));
    }

    public function testAnAnswerOfAnotherRecordDeletesTheDetailedRowsOfTheRecordBefore(): void
    {
        $this->save(1, self::TMDB, 'themoviedb', new MetadataProviderTitle('550', MediaKind::Movie, 'Movie', 'Movie', 1999, 'en'));
        self::assertSucceeded($this->details->replace(1, self::TMDB, new MetadataProviderTitleDetails(releases: [new ProviderRelease('US', '1999-10-15')])));

        // The row is written in one transaction and the Detailed rows after it, so a process that
        // ends between the two must not leave the new record with the releases of the old one.
        $this->save(1, self::TMDB, 'themoviedb', new MetadataProviderTitle('551', MediaKind::Movie, 'Another', 'Another', 2001, 'en'));

        self::assertSame([0], array_map(Cast::toInt(...), $this->column('SELECT COUNT(*) FROM metadataprovider_releases')));
    }

    public function testAnAnswerOfTheSameRecordLeavesItsDetailedRowsToTheWriteThatFollows(): void
    {
        $this->save(1, self::TMDB, 'themoviedb', new MetadataProviderTitle('550', MediaKind::Movie, 'Movie', 'Movie', 1999, 'en'));
        self::assertSucceeded($this->details->replace(1, self::TMDB, new MetadataProviderTitleDetails(releases: [new ProviderRelease('US', '1999-10-15')])));

        $this->save(1, self::TMDB, 'themoviedb', new MetadataProviderTitle('550', MediaKind::Movie, 'Movie', 'Movie', 1999, 'en'));

        self::assertSame([1], array_map(Cast::toInt(...), $this->column('SELECT COUNT(*) FROM metadataprovider_releases')));
    }

    public function testAFailedFetchOfTheSameRecordKeepsItsDetailedRows(): void
    {
        $this->save(1, self::TMDB, 'themoviedb', new MetadataProviderTitle('550', MediaKind::Movie, 'Movie', 'Movie', 1999, 'en'));
        self::assertSucceeded($this->details->replace(1, self::TMDB, new MetadataProviderTitleDetails(releases: [new ProviderRelease('US', '1999-10-15')])));

        $this->saveFailure(1, self::TMDB, 'themoviedb', '550');

        self::assertSame([1], array_map(Cast::toInt(...), $this->column('SELECT COUNT(*) FROM metadataprovider_releases')));
    }

    public function testAFiltersValueListOffersNoNameThatNoTitleHoldsAnyMore(): void
    {
        $with = static fn(string $keyword): MetadataProviderTitle => new MetadataProviderTitle('550', MediaKind::Movie, 'Movie', 'Movie', 1999, 'en', links: new MetadataProviderTitleLinks(
            [['id' => $keyword === 'kept' ? '1' : '2', 'name' => $keyword, 'category' => '']],
            [['id' => $keyword === 'kept' ? '1' : '2', 'name' => $keyword . ' company', 'country' => '', 'role' => MetadataProviderCompanyRole::Production]],
        ));
        $this->save(1, self::TMDB, 'themoviedb', $with('dropped'));
        // The next answer of the same title names another keyword and another company.
        $this->save(1, self::TMDB, 'themoviedb', $with('kept'));

        foreach (['keywords' => ['kept'], 'companies' => ['kept company']] as $field => $offered) {
            $sql = MetadataProviderDetailLinks::distinctValuesSql($field, false, 50);
            self::assertNotNull($sql);
            self::assertSame($offered, $this->column(str_replace(':service', "'themoviedb'", $sql)));
        }
    }

    /** @return iterable<string, array{array<string, string>, array<string, string>}> */
    public static function ratingsThatJoinAlike(): iterable
    {
        $rating = static fn(string $country, string $rating, string $description): array => ['country' => $country, 'rating' => $rating, 'description' => $description];
        yield 'the sign in the rating' => [$rating('US', 'TV-14|V', 'L'), $rating('US', 'TV-14', 'V|L')];
        yield 'the sign at the end of the rating' => [$rating('US', 'TV-14|', 'V'), $rating('US', 'TV-14', '|V')];
    }

    /**
     * Two ratings whose values would read alike once joined with a sign between them are two answers,
     * so the new one takes the place of the stored one, and a title that has both keeps both and is
     * written once.
     *
     * @param array{country: string, rating: string, description: string} $stored
     * @param array{country: string, rating: string, description: string} $answered
     */
    #[DataProvider('ratingsThatJoinAlike')]
    public function testAnswersAreComparedValueByValue(array $stored, array $answered): void
    {
        $with = static fn(MetadataProviderTitleLinks $links): MetadataProviderTitle => new MetadataProviderTitle('550', MediaKind::Movie, 'Movie', 'Movie', 1999, 'en', links: $links);
        $both = $with(new MetadataProviderTitleLinks(ratings: [$stored, $answered]));
        $held = "SELECT r.rating || ' and ' || r.description FROM metadataprovider_title_ratings l JOIN metadataprovider_ratings r ON r.id = l.rating_id ORDER BY r.id";
        $this->save(1, self::TMDB, 'themoviedb', $with(new MetadataProviderTitleLinks(ratings: [$stored])));
        $this->save(1, self::TMDB, 'themoviedb', $with(new MetadataProviderTitleLinks(ratings: [$answered])), recheck: true);
        self::assertSame([$answered['rating'] . ' and ' . $answered['description']], $this->column($held));

        $this->save(1, self::TMDB, 'themoviedb', $both);
        self::assertCount(2, $this->column($held));
        $writes = MainDatabaseWrites::count($this->db);
        $this->save(1, self::TMDB, 'themoviedb', $both, recheck: true);
        self::assertSame([], $writes->byTable(), 'The same two ratings write nothing.');
    }

    /** A recheck that gets the recorded answer of a provider again writes no row, whichever values it holds. */
    #[DataProvider('recordedTitles')]
    public function testARecheckOfARecordedAnswerWritesNothing(string $product, string $case, MediaKind $kind): void
    {
        $answer = self::answer($product, $case);
        $tmdb = $product === 'themoviedb';
        $connection = $tmdb ? self::TMDB : self::TVDB;
        $title = $tmdb
            ? TmdbTitleMapper::title($answer, $kind, 'US', true)
            : TvdbTitleMapper::title(Cast::toStringKeyedArray($answer['data'] ?? null), $kind, 'eng', 'usa', false, true);
        $this->save(1, $connection, $product, $title);

        $writes = MainDatabaseWrites::count($this->db);
        $this->save(1, $connection, $product, $title, recheck: true);

        self::assertSame([], $writes->byTable());
    }

    private function save(int $titleId, int $connection, string $service, MetadataProviderTitle $title, bool $recheck = false): void
    {
        self::assertSucceeded($this->titles->saveMany([new MetadataProviderTitleWrite(
            $titleId,
            $connection,
            $service,
            new MetadataProviderAnchor($title->providerId, MetadataProviderMatchKind::SourceId, 'servarr', ExternalIdScheme::Tmdb),
            null,
            $title,
            new MetadataProviderLocale('en-US', 'US'),
            true,
            recheck: $recheck,
        )]));
    }

    private function saveFailure(int $titleId, int $connection, string $service, string $providerId): void
    {
        self::assertSucceeded($this->titles->saveMany([new MetadataProviderTitleWrite(
            $titleId,
            $connection,
            $service,
            new MetadataProviderAnchor($providerId, MetadataProviderMatchKind::SourceId, 'servarr', ExternalIdScheme::Tmdb),
            null,
            null,
            new MetadataProviderLocale('en-US', 'US'),
            true,
            failure: 'The provider did not answer.',
        )]));
    }

    /** @return list<string> */
    private function companiesOf(int $titleId): array
    {
        return array_map(Cast::toString(...), $this->column("SELECT c.name FROM metadataprovider_title_companies l JOIN metadataprovider_companies c ON c.id = l.company_id WHERE l.media_title_id = {$titleId} ORDER BY c.name"));
    }

    /** @return list<mixed> The first column of every row. */
    private function column(string $sql): array
    {
        return array_map(static fn(array $row): mixed => array_values($row)[0] ?? null, $this->rows($sql));
    }

    /** @return array<string, mixed> */
    private static function answer(string $product, string $case): array
    {
        $recorded = ContractFixtureLibrary::load($product, $case);
        self::assertInstanceOf(ContractFixture::class, $recorded, is_string($recorded) ? $recorded : '');

        return Cast::toStringKeyedArray($recorded->bodyArray());
    }

    /**
     * The fact columns of a TMDB answer, read plainly. TMDB answers 0 for a budget or a revenue it
     * does not hold, and a vote count of 0 is a count.
     *
     * @param array<string, mixed> $answer
     * @return array<string, mixed>
     */
    private static function plainTmdbFacts(array $answer, MediaKind $kind): array
    {
        $series = $kind === MediaKind::Series;
        $next = is_array($answer['next_episode_to_air'] ?? null) ? $answer['next_episode_to_air'] : [];
        $ids = is_array($answer['external_ids'] ?? null) ? $answer['external_ids'] : [];
        $collection = is_array($answer['belongs_to_collection'] ?? null) ? $answer['belongs_to_collection'] : [];
        $names = static fn(mixed $list, string $key): ?string => self::jsonList(array_column(is_array($list) ? $list : [], $key));
        $kinds = array_flip(array_map(strtolower(...), SeriesType::labels()));

        return [
            'networks_json'             => $series ? $names($answer['networks'] ?? null, 'name') : null,
            'vote_count'                => $answer['vote_count'] ?? null,
            'wikidata_id'               => $ids['wikidata_id'] ?? null,
            'eidr_id'                   => null,
            'season_count'              => $series ? ($answer['number_of_seasons'] ?? null) : null,
            'series_kind'               => $series ? ($kinds[strtolower(Cast::toString($answer['type'] ?? null))] ?? null) : null,
            'in_production'             => $series ? self::bit($answer['in_production'] ?? null) : null,
            'last_air_date'             => $series ? ($answer['last_air_date'] ?? null) : null,
            'next_air_date'             => $next['air_date'] ?? null,
            'next_season_number'        => $next['season_number'] ?? null,
            'next_episode_number'       => $next['episode_number'] ?? null,
            'production_countries_json' => $names($answer['production_countries'] ?? null, 'iso_3166_1'),
            'homepage'                  => ($answer['homepage'] ?? '') === '' ? null : $answer['homepage'],
            'adult'                     => self::bit($answer['adult'] ?? null),
            'softcore'                  => $series ? self::bit($answer['softcore'] ?? null) : null,
            'collection_id'             => $collection['id'] ?? null,
            'budget'                    => $series || ($answer['budget'] ?? 0) === 0 ? null : $answer['budget'],
            'box_office'                => $series || ($answer['revenue'] ?? 0) === 0 ? null : $answer['revenue'],
            'box_office_us'             => null,
            'video'                     => $series ? null : self::bit($answer['video'] ?? null),
            'default_order_kind'        => null,
            'order_randomized'          => null,
            'slug'                      => null,
            'airs_days_json'            => null,
            'airs_time'                 => null,
        ];
    }

    /**
     * The fact columns of a TheTVDB record, read plainly. TheTVDB answers money as text with cents
     * and '' for none, and names a remote id by its source.
     *
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    private static function plainTvdbFacts(array $record, MediaKind $kind): array
    {
        $series = $kind === MediaKind::Series;
        $remote = [];
        foreach (self::objects($record['remoteIds'] ?? null) as $entry) {
            $remote[Cast::toString($entry['sourceName'] ?? null)] ??= $entry['id'] ?? null;
        }
        $networks = [];
        foreach (['originalNetwork', 'latestNetwork'] as $key) {
            $name = Cast::toString(Cast::toStringKeyedArray($record[$key] ?? null)['name'] ?? null);
            if ($series && $name !== '' && !in_array($name, $networks, true)) {
                $networks[] = $name;
            }
        }
        $days = [];
        foreach (is_array($record['airsDays'] ?? null) ? $record['airsDays'] : [] as $day => $airs) {
            if ($airs === true) {
                $days[] = ucfirst(Cast::toString($day));
            }
        }
        $countries = [];
        foreach (self::objects($record['production_countries'] ?? null) as $entry) {
            $countries[] = TvdbCountries::alpha2(Cast::toString($entry['country'] ?? null));
        }
        $money = static fn(mixed $amount): ?int => is_numeric($amount) && (float) $amount >= 1.0 ? (int) round((float) $amount) : null;
        $date = static fn(mixed $day): ?string => is_string($day) && $day !== '' ? $day : null;

        return [
            'networks_json'             => self::jsonList($networks),
            'vote_count'                => null,
            'wikidata_id'               => $remote['Wikidata'] ?? null,
            'eidr_id'                   => $remote['EIDR'] ?? null,
            'season_count'              => null,
            'series_kind'               => null,
            'in_production'             => null,
            // TheTVDB lists an episode that has not aired yet as the last one, which is no last air date.
            'last_air_date'             => $series && $date($record['lastAired'] ?? null) <= gmdate('Y-m-d') ? $date($record['lastAired'] ?? null) : null,
            'next_air_date'             => $series ? $date($record['nextAired'] ?? null) : null,
            'next_season_number'        => null,
            'next_episode_number'       => null,
            'production_countries_json' => self::jsonList($countries),
            'homepage'                  => null,
            'adult'                     => null,
            'softcore'                  => null,
            'collection_id'             => null,
            'budget'                    => $series ? null : $money($record['budget'] ?? null),
            'box_office'                => $series ? null : $money($record['boxOffice'] ?? null),
            'box_office_us'             => $series ? null : $money($record['boxOfficeUS'] ?? null),
            'video'                     => null,
            'default_order_kind'        => $series ? ($record['defaultSeasonType'] ?? null) : null,
            'order_randomized'          => $series ? self::bit($record['isOrderRandomized'] ?? null) : null,
            'slug'                      => $record['slug'] ?? null,
            'airs_days_json'            => self::jsonList($days),
            'airs_time'                 => $series ? $date($record['airsTime'] ?? null) : null,
        ];
    }

    /**
     * The lists of a TMDB answer, read plainly: its keywords, its networks and companies with
     * their roles, the labels of its ratings, the sites `external_ids` names, and how many
     * releases a movie lists with a date.
     *
     * @param array<string, mixed> $answer
     * @return array{keywords: list<string>, companies: list<string>, ratings: list<string>, lists: list<string>, sites: list<string>, releases: int}
     */
    private static function plainTmdbLists(array $answer, MediaKind $kind): array
    {
        $series = $kind === MediaKind::Series;
        $keywords = Cast::toStringKeyedArray($answer['keywords'] ?? null);
        $companies = [];
        foreach ($series ? ['networks' => 'network', 'production_companies' => 'production'] : ['production_companies' => 'production'] as $key => $role) {
            foreach (self::objects($answer[$key] ?? null) as $company) {
                $companies[] = Cast::toString($company['name'] ?? null) . ' as ' . $role;
            }
        }
        $ratings = [];
        $releases = 0;
        foreach (self::objects(Cast::toStringKeyedArray($answer[$series ? 'content_ratings' : 'release_dates'] ?? null)['results'] ?? null) as $entry) {
            $country = Cast::toString($entry['iso_3166_1'] ?? null);
            foreach ($series ? [$entry] : self::objects($entry['release_dates'] ?? null) as $release) {
                $rating = Cast::toString($release[$series ? 'rating' : 'certification'] ?? null);
                $releases += $series ? 0 : 1;
                if ($rating !== '') {
                    $ratings[$rating . ' (' . $country . ')'] = true;
                }
            }
        }
        $ratings = array_keys($ratings);
        sort($ratings);
        $ids = Cast::toStringKeyedArray($answer['external_ids'] ?? null);
        $sites = [];
        foreach (['facebook' => 'facebook_id', 'instagram' => 'instagram_id', 'twitter' => 'twitter_id'] as $site => $key) {
            if (Cast::toString($ids[$key] ?? null) !== '') {
                $sites[] = $site;
            }
        }

        return [
            'keywords'  => array_map(Cast::toString(...), array_column(Cast::toList($keywords[$series ? 'results' : 'keywords'] ?? null), 'name')),
            'companies' => $companies,
            'ratings'   => $ratings,
            'lists'     => [],
            'sites'     => $sites,
            'releases'  => $releases,
        ];
    }

    /**
     * The lists of a TheTVDB record, read plainly: its tags, its companies with their roles, the
     * labels of its ratings, its official lists, the sites `remoteIds` names, and how many
     * releases a movie lists.
     *
     * @param array<string, mixed> $record
     * @return array{keywords: list<string>, companies: list<string>, ratings: list<string>, lists: list<string>, sites: list<string>, releases: int}
     */
    private static function plainTvdbLists(array $record, MediaKind $kind): array
    {
        $series = $kind === MediaKind::Series;
        $roles = ['Network' => 'network', 'Production Company' => 'production', 'Studio' => 'studio', 'Distributor' => 'distributor', 'Special Effects' => 'special_effects'];
        $companies = [];
        foreach (is_array($record['companies'] ?? null) ? $record['companies'] : [] as $key => $entry) {
            foreach ($series ? self::objects([$entry]) : self::objects($entry) as $company) {
                $role = $series ? ($roles[Cast::toString(Cast::toStringKeyedArray($company['companyType'] ?? null)['companyTypeName'] ?? null)] ?? '') : Cast::toString($key);
                $companies[Cast::toString($company['name'] ?? null) . ' as ' . $role] = true;
            }
        }
        $ratings = [];
        foreach (self::objects($record['contentRatings'] ?? null) as $rating) {
            $ratings[Cast::toString($rating['name'] ?? null) . ' (' . TvdbCountries::alpha2(Cast::toString($rating['country'] ?? null)) . ')'] = true;
        }
        $ratings = array_keys($ratings);
        sort($ratings);
        $lists = [];
        foreach (self::objects($record['lists'] ?? null) as $list) {
            if (($list['isOfficial'] ?? false) === true) {
                $lists[] = Cast::toString($list['name'] ?? null);
            }
        }
        // The columns of metadataprovider_links, in their order, with the source names TheTVDB gives each.
        $sources = [
            'official_site' => ['Official Website'],
            'facebook'      => ['Facebook'],
            'instagram'     => ['Instagram'],
            'twitter'       => ['Twitter', 'X (Twitter)'],
            'youtube'       => ['Youtube', 'YouTube'],
            'reddit'        => ['Reddit'],
            'tiktok'        => ['TikTok'],
        ];
        $named = array_map(Cast::toString(...), array_column(is_array($record['remoteIds'] ?? null) ? $record['remoteIds'] : [], 'sourceName'));
        $sites = [];
        foreach ($sources as $site => $names) {
            if (array_intersect($names, $named) !== []) {
                $sites[] = $site;
            }
        }

        return [
            'keywords'  => array_map(Cast::toString(...), array_column(is_array($record[$series ? 'tags' : 'tagOptions'] ?? null) ? $record[$series ? 'tags' : 'tagOptions'] : [], 'name')),
            'companies' => array_keys($companies),
            'ratings'   => $ratings,
            'lists'     => $lists,
            'sites'     => $sites,
            'releases'  => $series ? 0 : count(is_array($record['releases'] ?? null) ? $record['releases'] : []),
        ];
    }

    /**
     * The objects of a list in the answer, each as its fields, and nothing for anything else.
     *
     * @return list<array<string, mixed>>
     */
    private static function objects(mixed $list): array
    {
        return array_map(Cast::toStringKeyedArray(...), array_values(array_filter(is_array($list) ? $list : [], is_array(...))));
    }

    /** A flag as the column stores it, or null where the provider answered none. */
    private static function bit(mixed $flag): ?int
    {
        return is_bool($flag) ? (int) $flag : null;
    }

    /**
     * A list as its JSON column stores it, each name once, or null for an empty list.
     *
     * @param array<array-key, mixed> $names
     */
    private static function jsonList(array $names): ?string
    {
        $names = array_values(array_unique(array_filter(array_map(Cast::toString(...), $names), static fn(string $name): bool => $name !== '')));

        return $names === [] ? null : Json::encodeValue($names);
    }
}
