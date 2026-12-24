<?php

declare(strict_types=1);

namespace Tests\Unit\MetadataProvider;

use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Config\Model\Library;
use App\Config\Model\LibraryPath;
use App\Config\Model\MediaKind;
use App\Config\Registry\LibraryRegistry;
use App\Config\SettingsRegistry;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionHealthLedger;
use App\Connections\Registry\ConnectionOutage;
use App\Connections\Registry\ConnectionRepository;
use App\Connections\Registry\ConnectionTypeChangePurge;
use App\Connections\Registry\DetailsKept;
use App\Connections\Tmdb\TmdbAddress;
use App\Connections\Tmdb\TmdbClient;
use App\Connections\Tmdb\TmdbModule;
use App\Connections\Tmdb\TmdbTitleMapper;
use App\Connections\Tmdb\TmdbTitles;
use App\Core\Cache\CachePaths;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Progress\LineChangeListener;
use App\Core\Progress\NullWorkProgress;
use App\Core\Progress\ProgressCount;
use App\Core\Progress\WorkProgressListener;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\Json;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\ImageCache\ArtworkCacheStore;
use App\Library\Identity\PeopleRepository;
use App\Library\Merge\MediaTitleOwedMergeRepository;
use App\Library\Merge\MetadataSourcePrecedence;
use App\Library\MetadataChoices\MetadataChoiceResolver;
use App\Library\MetadataChoices\TitleMetadataChoiceRepository;
use App\Library\Models\ArtworkFlags;
use App\Library\Owed\OwedWorkLedger;
use App\Library\TitleNames\TitleName;
use App\Library\TitleNames\TitleNameKind;
use App\Library\TitleNames\TitleNameRepository;
use App\MediaServer\MediaServerHeldFolders;
use App\MediaServer\Repositories\MediaServerTitleAbsenceRepository;
use App\MetadataProvider\Details\DetailRole;
use App\MetadataProvider\Details\MetadataProviderDetailRows;
use App\MetadataProvider\Details\MetadataProviderTitleDetails;
use App\MetadataProvider\Details\ProviderRelease;
use App\MetadataProvider\Details\ReleaseType;
use App\MetadataProvider\EpisodeMap\EpisodeIdConversions;
use App\MetadataProvider\EpisodeMap\EpisodeMapBuilder;
use App\MetadataProvider\EpisodeMap\EpisodeMapRepository;
use App\MetadataProvider\EpisodeOrderChain;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderLists;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderRepository;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderUpkeep;
use App\MetadataProvider\Matching\MetadataProviderMatcher;
use App\MetadataProvider\MetadataProviderAnchorCheck;
use App\MetadataProvider\MetadataProviderAnchors;
use App\MetadataProvider\MetadataProviderCredits;
use App\MetadataProvider\MetadataProviderEpisodeIdsRegistry;
use App\MetadataProvider\MetadataProviderEpisodesRegistry;
use App\MetadataProvider\MetadataProviderFailure;
use App\MetadataProvider\MetadataProviderMatching;
use App\MetadataProvider\MetadataProviderMatchReadiness;
use App\MetadataProvider\MetadataProviderMatchStep;
use App\MetadataProvider\MetadataProviderRateLimiters;
use App\MetadataProvider\MetadataProviderRequests;
use App\MetadataProvider\MetadataProviderSyncStats;
use App\MetadataProvider\MetadataProviderTitlesRegistry;
use App\MetadataProvider\MetadataProviderTitleSync;
use App\MetadataProvider\Models\EpisodeOrder;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\MetadataProvider\Models\FinaleType;
use App\MetadataProvider\Models\MetadataProviderCandidate;
use App\MetadataProvider\Models\MetadataProviderCompanyRole;
use App\MetadataProvider\Models\MetadataProviderCredit;
use App\MetadataProvider\Models\MetadataProviderEpisode;
use App\MetadataProvider\Models\MetadataProviderEpisodeFacts;
use App\MetadataProvider\Models\MetadataProviderEpisodeOrder;
use App\MetadataProvider\Models\MetadataProviderPassKind;
use App\MetadataProvider\Models\MetadataProviderTitle;
use App\MetadataProvider\Models\MetadataProviderTitleFacts;
use App\MetadataProvider\Models\MetadataProviderTitleLinks;
use App\MetadataProvider\Models\SeriesType;
use App\MetadataProvider\Models\TvdbSeasonType;
use App\MetadataProvider\NfoIds\NfoIdSources;
use App\MetadataProvider\NfoIds\NfoRecordIds;
use App\MetadataProvider\NfoIds\NfoUnheldIds;
use App\MetadataProvider\Repositories\MatchEvidenceRepository;
use App\MetadataProvider\Repositories\MetadataProviderConversionAbsenceRepository;
use App\MetadataProvider\Repositories\MetadataProviderDetailRepository;
use App\MetadataProvider\Repositories\MetadataProviderEpisodeRepository;
use App\MetadataProvider\Repositories\MetadataProviderMatchRepository;
use App\MetadataProvider\Repositories\MetadataProviderOwedFetchRepository;
use App\MetadataProvider\Repositories\MetadataProviderPassRepository;
use App\MetadataProvider\Repositories\MetadataProviderSourceIdRepository;
use App\MetadataProvider\Repositories\MetadataProviderTitleChoiceRepository;
use App\MetadataProvider\Repositories\MetadataProviderTitleRepository;
use App\Nfo\Storage\NfoTitleIdRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Clock\UnbrokenTimes;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\Contracts\ContractFixtureLibrary;
use Tests\Support\Contracts\ReplayHttpClient;
use Tests\Support\Database\EpisodeMapRows;
use Tests\Support\LibraryMutationDatabaseTest;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\MainDatabaseWrites;
use Tests\Support\MetadataProvider\FakeMetadataProviderEpisodes;
use Tests\Support\MetadataProvider\FakeMetadataProviderTitles;
use Tests\Support\RecordingSleeper;
use Tests\Support\RecordingWorkProgress;
use Tests\Support\StubConnectionRegistry;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\ThrowingOperation;

/**
 * A metadata provider pass over a real schema: how a title finds its provider id, when it is
 * fetched, what the pass writes, and the change feed refresh.
 */
final class MetadataProviderTitleSyncTest extends LibraryMutationDatabaseTest
{
    use CreatesTemporaryDirectories;
    private DetailsKept $detailsKept = DetailsKept::Standard;

    private const string NOW = '2026-11-13 12:00:00';

    private FakeMetadataProviderTitles $provider;

    /** Whether the read of the titles fetched before a day fails. */
    private bool $heldTitlesUnread = false;

    private FakeMetadataProviderEpisodes $episodes;

    private string $libraryOrder = '';

    /** Whether the library paths read their NFO files. */
    private bool $readsNfo = true;

    /** The library path the registry answers for every title path, null for none. */
    private ?LibraryPath $libraryPath = null;

    private string $language = 'en-US';

    /** Match Titles by Name, which a test turns off to see that no pass searches. */
    private bool $matching = true;

    private string $country = 'US';

    /** The connection's own API key, '' for the build's. */
    private string $apiKey = '';

    /** @var list<Connection> The connections the registry holds, which readiness reads. */
    private array $registryConnections = [];

    /** @var array<string, ConnectionOutage> */
    private array $outages = [];

    /** The run watch the sync reports to, as a scan's is, or null outside a scan. */
    private ?\App\Connections\Registry\ConnectionRunWatch $runWatch = null;

    /** @var array<string, list<string>|null> Each media server's library folders, null for a server that cannot say. */
    private array $serverFolders = [];

    protected function setUp(): void
    {
        parent::setUp();
        \Tests\Support\OwedProviderFetchesView::create($this->db);
        $this->exec("ATTACH DATABASE ':memory:' AS runtime");
        foreach ([...RuntimeSchema::metadataProviderOwedFetchStatements(), ...RuntimeSchema::metadataProviderPassStatements(), ...RuntimeSchema::metadataProviderMatchStatements(), ...RuntimeSchema::metadataProviderConversionAbsenceStatements(), ...RuntimeSchema::mediaServerTitleAbsenceStatements()] as $sql) {
            $this->exec($sql);
        }
        $this->provider = new FakeMetadataProviderTitles();
        $this->episodes = new FakeMetadataProviderEpisodes();
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'sonarr-1', 'Sonarr', 'sonarr'), (2, 'plex-2', 'Plex', 'plex'), (3, 'tmdb-3', 'TMDB', 'themoviedb')");
    }

    public function testASourceHoldingTheProvidersIdAnchorsTheTitleAndItsAnswerIsWritten(): void
    {
        $this->title(1, '/tv/A Secret in Prague');
        $this->sonarr(1, ['tmdb_id' => 306666, 'original_language' => 'English']);
        $answer = new MetadataProviderTitle('306666', MediaKind::Series, 'A Secret in Prague', 'Lihim sa Prague', 2026, 'tl', ['PH'], ['en', 'tl'], ['Secret of Prague'], ['tmdb' => '306666', 'tvdb' => '476744'], '2026-04-27', 'ended', 2700.0, 'TV-14', ['Drama'], 'Viu', 7.5);
        $this->provider->titles['series:306666'] = $answer;

        $stats = $this->sync([1]);

        self::assertSame(1, $stats->fetched);
        $row = $this->row(1);
        self::assertSame('306666', $row['provider_id']);
        self::assertSame('source_id', $row['match_kind']);
        self::assertSame('servarr', $row['match_source']);
        self::assertSame('Tagalog', $row['original_language']);
        self::assertSame('tl', $row['original_language_code']);
        self::assertSame('["PH"]', $row['origin_countries_json']);
        self::assertSame(476744, $row['tvdb_id']);
        self::assertSame('TV-14', $row['certification']);
        self::assertSame('en-US', $this->provider->locale?->language);
        self::assertSame(
            [['original', 'Lihim sa Prague'], ['alternate', 'Secret of Prague']],
            array_map(static fn(array $name): array => [$name['kind'], $name['name']], $this->rows('SELECT kind, name FROM media_title_names WHERE connection_id = 3 ORDER BY id')),
        );
    }

    public function testAnIdTheProviderHoldsNoTitleUnderIsNotAskedAgainUntilItAgesOrChanges(): void
    {
        $this->title(1, '/tv/Show');
        $this->plex(1, ['tvdb_id' => 476744]);

        $this->sync([1]);
        $this->sync([1]);
        self::assertSame(['series:tvdb:476744'], $this->provider->converted, 'The second pass reads the recorded miss.');

        $aged = gmdate('Y-m-d H:i:s', time() - (SettingsRegistry::METADATA_PROVIDER_REFETCH_AGE_DAYS + 1) * 86400);
        $this->exec("UPDATE runtime.metadataprovider_conversion_absences SET asked_at = '{$aged}'");
        $this->sync([1]);
        self::assertSame(['series:tvdb:476744', 'series:tvdb:476744'], $this->provider->converted, 'A miss older than the refetch age is asked again.');

        $this->exec('UPDATE mediaserver_titles SET tvdb_id = 476745 WHERE media_title_id = 1');
        $this->sync([1]);
        self::assertSame('series:tvdb:476745', $this->provider->converted[2] ?? null, 'A changed id is asked at once.');
    }

    public function testAnotherSchemesIdIsConvertedOnceAndReusedWhileItHoldsStill(): void
    {
        $this->title(1, '/tv/Show');
        $this->plex(1, ['tvdb_id' => 476744]);
        $this->provider->conversions['series:tvdb:476744'] = '306666';
        $this->provider->titles['series:306666'] = FakeMetadataProviderTitles::title('306666', MediaKind::Series, 'Show', links: ['tvdb' => '476744']);

        $this->sync([1]);
        $this->sync([1]);

        $row = $this->row(1);
        self::assertSame('converted_id', $row['match_kind']);
        self::assertSame('plex', $row['match_source']);
        self::assertSame('tvdb', $row['match_scheme']);
        self::assertSame('476744', $row['match_external_id']);
        self::assertSame(['series:tvdb:476744'], $this->provider->converted, 'The second pass reuses the stored conversion.');
        self::assertSame(['series:306666'], $this->provider->fetched, 'An unchanged title is not fetched again.');
    }

    public function testTheFolderTokenAnchorsATitleNoSourceNames(): void
    {
        $this->title(1, '/movies/Film (2020) {tmdb-550}', 'movie');
        $this->provider->titles['movie:550'] = FakeMetadataProviderTitles::title('550', MediaKind::Movie, 'Film');

        $this->sync([1]);

        $row = $this->row(1);
        self::assertSame('folder_id', $row['match_kind']);
        self::assertSame('folder', $row['match_source']);
        self::assertSame('550', $row['provider_id']);
    }

    public function testAnNfoFilesOwnIdAnchorsATitleNoSourceNames(): void
    {
        $this->title(1, '/movies/Film', 'movie');
        $this->nfo(1, ['tmdb_id' => 550, 'imdb_id' => 'tt0137523']);
        $this->provider->titles['movie:550'] = FakeMetadataProviderTitles::title('550', MediaKind::Movie, 'Film');

        self::assertSame(1, $this->sync([1])->requests);
        $this->sync([1]);

        self::assertSame([['movie:550'], [], ['1 source_id nfo tmdb 550 0']], $this->anchors(), 'The second pass reads the stored row.');
    }

    public function testAnNfoFilesOtherIdIsConverted(): void
    {
        $this->title(1, '/movies/Film', 'movie');
        $this->nfo(1, ['imdb_id' => 'tt0137523']);
        $this->provider->conversions['movie:imdb:tt0137523'] = '550';
        $this->provider->titles['movie:550'] = FakeMetadataProviderTitles::title('550', MediaKind::Movie, 'Film', links: ['imdb' => 'tt0137523']);

        $this->sync([1]);
        $this->sync([1]);

        self::assertSame([['movie:550'], ['movie:imdb:tt0137523'], ['1 converted_id nfo imdb 550 0']], $this->anchors());
    }

    public function testAnNfoFilesIdIsReadOnlyWhereItsPathReadsThem(): void
    {
        $this->readsNfo = false;
        $this->title(1, '/movies/Film', 'movie');
        $this->nfo(1, ['tmdb_id' => 550]);
        $this->provider->titles['movie:550'] = FakeMetadataProviderTitles::title('550', MediaKind::Movie, 'Film');

        $this->sync([1]);

        self::assertSame([[], [], []], $this->anchors());
    }

    public function testAnNfoFilesIdComesAfterEverySourcesAndItsConversions(): void
    {
        $this->title(1, '/tv/Show');
        $this->plex(1, ['tvdb_id' => 5]);
        $this->nfo(1, ['tmdb_id' => 20]);
        $this->provider->conversions['series:tvdb:5'] = '10';
        $this->provider->titles['series:10'] = FakeMetadataProviderTitles::title('10', MediaKind::Series, 'Show', links: ['tvdb' => '5']);

        $this->sync([1]);

        self::assertSame([['series:10'], ['series:tvdb:5'], ['1 converted_id plex tvdb 10 0']], $this->anchors());
    }

    public function testTheFoldersTokenComesBeforeAnNfoFilesIdAndAnotherOfItsKindRaisesTheFlag(): void
    {
        $this->title(1, '/movies/Film {tmdb-550}', 'movie');
        $this->title(2, '/movies/Other {tvdb-9}', 'movie');
        $this->title(3, '/movies/Third {imdb-tt0000003}', 'movie');
        $this->nfo(1, ['tmdb_id' => 551]);
        $this->nfo(2, ['tmdb_id' => 552]);
        $this->nfo(3, ['tmdb_id' => 553, 'imdb_id' => 'tt0000004']);
        $this->provider->conversions['movie:imdb:tt0000003'] = '560';
        $links = ['560' => ['imdb' => 'tt0000003']];
        foreach (['550', '551', '552', '553', '560'] as $id) {
            $this->provider->titles['movie:' . $id] = FakeMetadataProviderTitles::title($id, MediaKind::Movie, 'Film', links: $links[$id] ?? []);
        }

        $this->sync([1, 2, 3]);
        $this->sync([1, 2, 3]);

        self::assertSame([
            ['movie:550', 'movie:552', 'movie:560'],
            ['movie:tvdb:9', 'movie:imdb:tt0000003'],
            ['1 folder_id folder tmdb 550 1', '2 source_id nfo tmdb 552 0', '3 folder_id folder imdb 560 1'],
        ], $this->anchors(), 'The second pass reads the stored rows.');
    }

    public function testADeadFoldersTokenLeadsOnToTheNfoFileThatDisagrees(): void
    {
        $this->title(1, '/movies/Film {tmdb-550}', 'movie');
        $this->nfo(1, ['tmdb_id' => 551]);
        $this->provider->titles['movie:551'] = FakeMetadataProviderTitles::title('551', MediaKind::Movie, 'Film');

        $this->sync([1]);
        self::assertSame([['movie:550', 'movie:551'], [], ['1 source_id nfo tmdb 551 0']], $this->anchors());
        $this->sync([1]);

        self::assertSame([['movie:550', 'movie:551'], [], ['1 source_id nfo tmdb 551 0']], $this->anchors(), 'The id TMDB holds nothing under is not asked again.');
    }

    /** The answer that TMDB holds nothing under a file's id owes the titles that name it a merge, and so does the answer that it does. */
    public function testEachAnswerToAnNfoFilesIdOwesItsTitlesAMerge(): void
    {
        $owed = function (): array {
            $titles = array_map(static fn(array $row): array => [$row['media_title_id'], $row['data_went']], $this->rows('SELECT media_title_id, data_went FROM owed_title_merges ORDER BY media_title_id'));
            $this->exec('DELETE FROM owed_title_merges');

            return $titles;
        };
        $this->title(1, '/movies/Film', 'movie');
        $this->title(2, '/movies/Film copied', 'movie');
        $this->title(3, '/tv/Show');
        $this->nfo(1, ['tmdb_id' => 551]);
        $this->nfo(3, ['tmdb_id' => 551]);

        $this->provider->failures['movie:551'] = MetadataProviderFailure::Unreachable;
        $this->sync([1]);
        self::assertSame([], $owed(), 'A provider that was not reached proves nothing.');
        self::assertSame([], $this->rows('SELECT * FROM runtime.metadataprovider_conversion_absences'));

        unset($this->provider->failures['movie:551']);
        $this->exec("CREATE TRIGGER away BEFORE INSERT ON scan_owed_work_items WHEN NEW.reason = 'title-merge' BEGIN SELECT RAISE(ABORT, 'away'); END");
        $this->sync([1]);
        self::assertSame([], $this->rows('SELECT * FROM runtime.metadataprovider_conversion_absences'), 'An answer whose merges were not owed is asked for again.');
        $this->exec('DROP TRIGGER away');
        $this->sync([1]);
        self::assertSame([[1, 0]], $owed(), 'Not the show, whose number is another.');
        self::assertSame(['movie:tmdb:551'], array_column($this->rows('SELECT conversion_key FROM runtime.metadataprovider_conversion_absences'), 'conversion_key'));

        $this->sync([1]);
        self::assertSame([], $owed(), 'The recorded answer is read again, and owes nothing.');

        $aged = gmdate('Y-m-d H:i:s', time() - (SettingsRegistry::METADATA_PROVIDER_REFETCH_AGE_DAYS + 1) * 86400);
        $this->exec("UPDATE runtime.metadataprovider_conversion_absences SET asked_at = '{$aged}'");
        $this->provider->titles['movie:551'] = FakeMetadataProviderTitles::title('551', MediaKind::Movie, 'Film');
        $this->exec('DELETE FROM metadataprovider_titles');
        $this->exec('DELETE FROM owed_provider_fetches');
        $this->refresh();
        self::assertSame([], $this->rows('SELECT * FROM runtime.metadataprovider_conversion_absences'), 'The refresh asks again before the answer expires.');
        self::assertContains([1, 0], $owed());
        self::assertSame(['1 source_id nfo tmdb 551 0'], $this->anchors()[2]);
    }

    public function testAnNfoFilesDeadIdRaisesNoFlagOnTheFoldersToken(): void
    {
        $this->title(1, '/movies/Film {tmdb-550}', 'movie');
        $this->title(2, '/movies/Dead', 'movie');
        $this->plex(2, ['tmdb_id' => 551]);
        $this->nfo(1, ['tmdb_id' => 551]);
        $this->provider->titles['movie:550'] = FakeMetadataProviderTitles::title('550', MediaKind::Movie, 'Film');

        $this->sync([2]);
        $this->sync([1]);

        self::assertContains('1 folder_id folder tmdb 550 0', $this->anchors()[2]);
    }

    public function testAnIdTwoNfoFilesNameRaisesNoFlagOnTheFoldersToken(): void
    {
        $this->title(1, '/movies/Film {tmdb-550}', 'movie');
        $this->title(2, '/movies/Film copied', 'movie');
        $this->nfo(1, ['tmdb_id' => 551]);
        $this->nfo(2, ['tmdb_id' => 551]);
        $this->provider->titles['movie:550'] = FakeMetadataProviderTitles::title('550', MediaKind::Movie, 'Film');

        $this->sync([1]);

        self::assertSame(['1 folder_id folder tmdb 550 0'], $this->anchors()[2]);
    }

    public function testTheFoldersTokenIsTriedBeforeTheNfoFileOnceEverySourcesIdIsGone(): void
    {
        $this->title(1, '/movies/Own id gone {tmdb-30}', 'movie');
        $this->plex(1, ['tmdb_id' => 9]);
        $this->nfo(1, ['imdb_id' => 'tt0000001']);
        $this->title(2, '/movies/Conversion gone {tmdb-31}', 'movie');
        $this->plex(2, ['tvdb_id' => 8]);
        $this->nfo(2, ['tmdb_id' => 21]);
        $this->title(3, '/movies/In agreement {tmdb-32}', 'movie');
        $this->plex(3, ['tvdb_id' => 7]);
        $this->nfo(3, ['tmdb_id' => 32, 'imdb_id' => 'tt0000003']);
        $this->title(4, '/movies/Converted {imdb-tt0000004}', 'movie');
        $this->plex(4, ['tmdb_id' => 9]);
        $this->nfo(4, ['imdb_id' => 'tt0000005']);
        $this->title(5, '/movies/Own id gone, conversion live {tmdb-33}', 'movie');
        $this->plex(5, ['tmdb_id' => 9, 'tvdb_id' => 6]);
        $this->nfo(5, ['imdb_id' => 'tt0000006']);
        $this->provider->conversions = [
            'movie:imdb:tt0000001' => '40', 'movie:tvdb:8' => '10', 'movie:tvdb:7' => '11', 'movie:imdb:tt0000003' => '22',
            'movie:imdb:tt0000004' => '41', 'movie:imdb:tt0000005' => '42', 'movie:tvdb:6' => '12', 'movie:imdb:tt0000006' => '43',
        ];
        $links = ['22' => ['imdb' => 'tt0000003'], '40' => ['imdb' => 'tt0000001'], '41' => ['imdb' => 'tt0000004'], '42' => ['imdb' => 'tt0000005'], '12' => ['tvdb' => '6'], '43' => ['imdb' => 'tt0000006']];
        foreach ($links + ['30' => [], '31' => [], '32' => [], '33' => [], '21' => []] as $id => $links) {
            $this->provider->titles['movie:' . $id] = FakeMetadataProviderTitles::title((string) $id, MediaKind::Movie, 'Film', links: $links);
        }

        $this->sync([1, 2, 3, 4, 5]);

        self::assertSame(
            ['1 folder_id folder tmdb 30 1', '2 folder_id folder tmdb 31 1', '3 converted_id nfo imdb 22 0', '4 folder_id folder imdb 41 1', '5 folder_id folder tmdb 33 1'],
            $this->anchors()[2],
            'Where the two agree the pass tries what it always tried.',
        );

        $this->sync([5]);

        self::assertContains('5 folder_id folder tmdb 33 0', $this->anchors()[2], 'A file changes nothing for a title that has a token.');
    }

    public function testARecordThatDoesNotLinkTheFoldersTokenIsStillTheOneTheNfoFileNames(): void
    {
        $this->title(1, '/tv/Show {tvdb-5}');
        $this->nfo(1, ['tmdb_id' => 20]);
        $this->provider->conversions['series:tvdb:5'] = '20';
        $this->provider->titles['series:20'] = FakeMetadataProviderTitles::title('20', MediaKind::Series, 'Show', links: ['tvdb' => '6']);

        $this->sync([1]);

        self::assertSame([['series:20'], ['series:tvdb:5'], ['1 source_id nfo tmdb 20 0']], $this->anchors(), 'One record is fetched once.');
    }

    public function testTheFoldersTokenAnswersFirstWhereTheNfoFileAgreesWithIt(): void
    {
        $this->title(1, '/tv/Show {tvdb-5}');
        $this->title(2, '/tv/Other {tvdb-6}');
        $this->nfo(1, ['tvdb_id' => 5, 'tmdb_id' => 20]);
        $this->nfo(2, ['tvdb_id' => 6, 'tmdb_id' => 30]);
        $this->provider->conversions['series:tvdb:5'] = '20';
        $this->provider->titles['series:20'] = FakeMetadataProviderTitles::title('20', MediaKind::Series, 'Show', links: ['tvdb' => '5']);
        $this->provider->titles['series:30'] = FakeMetadataProviderTitles::title('30', MediaKind::Series, 'Other');

        $this->sync([1, 2]);

        self::assertSame(['1 folder_id folder tvdb 20 0', '2 source_id nfo tmdb 30 0'], $this->anchors()[2], 'The file answers where the token leads nowhere.');
    }

    public function testAnNfoFileThatContradictsTheManagerChangesNothing(): void
    {
        $this->title(1, '/tv/Show');
        $this->title(2, '/tv/Other');
        $this->sonarr(1, ['tvdb_id' => 5, 'tmdb_id' => 10]);
        $this->sonarr(2, ['tvdb_id' => 6, 'remote_id' => '2']);
        $this->provider->titles['series:10'] = FakeMetadataProviderTitles::title('10', MediaKind::Series, 'Show', links: ['tvdb' => '5']);
        $this->sync([1, 2]);
        $before = $this->rows('SELECT * FROM metadataprovider_titles');
        $this->nfo(1, ['tvdb_id' => 5, 'tmdb_id' => 11]);
        $this->nfo(2, ['tvdb_id' => 7, 'tmdb_id' => 12, 'imdb_id' => 'tt0000012']);
        $this->provider->titles['series:11'] = FakeMetadataProviderTitles::title('11', MediaKind::Series, 'Show');
        $this->provider->titles['series:12'] = FakeMetadataProviderTitles::title('12', MediaKind::Series, 'Other');

        $this->sync([1, 2]);

        self::assertSame($before, $this->rows('SELECT * FROM metadataprovider_titles'), 'Title 2 has no TMDB id, and its file names another work.');
        self::assertSame(['series:10'], $this->provider->fetched);
        self::assertSame(['series:tvdb:6'], $this->provider->converted);
    }

    public function testAnNfoFileThatContradictsAServerChangesNothing(): void
    {
        $this->title(1, '/tv/Show');
        $this->plex(1, ['tvdb_id' => 5]);
        $this->nfo(1, ['tvdb_id' => 6, 'tmdb_id' => 11]);
        $this->provider->titles['series:11'] = FakeMetadataProviderTitles::title('11', MediaKind::Series, 'Show');

        $this->sync([1]);

        self::assertSame([[], ['series:tvdb:5'], []], $this->anchors());
    }

    public function testAnNfoFileThatAgreesInOneKindGivesTheKindsThatDoNotDiffer(): void
    {
        $this->title(1, '/movies/Film', 'movie');
        $this->satellite('mediamanager_titles', 1, 1, 'radarr', ['imdb_id' => 'tt0000001', 'tvdb_id' => 8]);
        $this->nfo(1, ['imdb_id' => 'tt0000001', 'tvdb_id' => 9, 'tmdb_id' => 11]);
        $this->provider->titles['movie:11'] = FakeMetadataProviderTitles::title('11', MediaKind::Movie, 'Film', links: ['imdb' => 'tt0000001']);

        $this->sync([1]);

        self::assertSame(['1 source_id nfo tmdb 11 0'], $this->anchors()[2]);
    }

    public function testAnIdInAnAddressIsNoTitlesIdentity(): void
    {
        $this->title(1, '/movies/Film', 'movie');
        $this->nfo(1, ['tmdb_id' => 550, 'imdb_id' => 'tt0137523', 'address_ids_json' => '["tmdb"]']);
        $this->provider->titles['movie:550'] = FakeMetadataProviderTitles::title('550', MediaKind::Movie, 'Film');

        $this->sync([1]);

        self::assertSame([[], ['movie:imdb:tt0137523'], []], $this->anchors(), 'The id an element names is asked.');
    }

    public function testAnIdTwoNfoFilesNameIsNeitherTitles(): void
    {
        $this->title(1, '/movies/Film', 'movie');
        $this->title(2, '/movies/Film copied', 'movie');
        $this->title(3, '/tv/Show');
        $this->title(4, '/movies/By address', 'movie');
        $this->nfo(1, ['tmdb_id' => 550, 'imdb_id' => 'tt0000001']);
        $this->nfo(2, ['tmdb_id' => 550]);
        $this->nfo(3, ['tmdb_id' => 550, 'imdb_id' => 'tt0000001']);
        $this->nfo(4, ['tmdb_id' => 560]);
        $this->provider->titles['movie:550'] = FakeMetadataProviderTitles::title('550', MediaKind::Movie, 'Film');
        $this->provider->titles['series:550'] = FakeMetadataProviderTitles::title('550', MediaKind::Series, 'Show');
        $this->provider->titles['movie:560'] = FakeMetadataProviderTitles::title('560', MediaKind::Movie, 'By address');

        $this->sync([1, 3]);

        self::assertSame([['series:550'], [], ['3 source_id nfo tmdb 550 0']], $this->anchors(), 'TMDB numbers movies and shows apart, and an IMDb id names one work of either kind.');
    }

    public function testAnIdAnotherFileNamesByAnAddressOrInAPathThatReadsNoneIsNotRepeated(): void
    {
        $this->title(1, '/movies/Film', 'movie');
        $this->title(2, '/movies/By address', 'movie');
        $this->title(3, '/elsewhere/Film', 'movie');
        $this->nfo(1, ['tmdb_id' => 550]);
        $this->nfo(2, ['tmdb_id' => 550, 'address_ids_json' => '["tmdb"]']);
        $this->nfo(3, ['tmdb_id' => 550]);
        $this->provider->titles['movie:550'] = FakeMetadataProviderTitles::title('550', MediaKind::Movie, 'Film');

        $this->sync([1, 2, 3]);

        self::assertSame(['1 source_id nfo tmdb 550 0'], $this->anchors()[2]);
    }

    public function testADeadNfoIdGivesWayToTheSearchAndIsNotAskedAgain(): void
    {
        $this->title(1, '/movies/Film (2020)', 'movie');
        $this->nfo(1, ['tmdb_id' => 550]);
        $this->provider->searchAnswers['movie|Film|2020'] = [new MetadataProviderCandidate('77', MediaKind::Movie, 'Film', 'Film', 2020, 'en')];
        $this->provider->titles['movie:77'] = FakeMetadataProviderTitles::title('77', MediaKind::Movie, 'Film', 'en', 2020);

        $this->sync([1], search: true, found: [1]);
        self::assertSame(['1 search - - 77 0'], $this->anchors()[2]);
        $asked = $this->provider->fetched;

        $this->sync([1], search: true);
        self::assertSame($asked, $this->provider->fetched);
    }

    public function testATitleWhoseFileNamesAnIdNoLongerLosesItsRow(): void
    {
        $this->title(1, '/movies/Film', 'movie');
        $this->nfo(1, ['tmdb_id' => 550]);
        $this->provider->titles['movie:550'] = FakeMetadataProviderTitles::title('550', MediaKind::Movie, 'Film');
        $this->sync([1], search: true);
        self::assertSame(['1 source_id nfo tmdb 550 0'], $this->anchors()[2]);

        $this->readsNfo = false;
        $this->sync([1], search: true);

        self::assertSame([], $this->anchors()[2], 'The search found nothing, and the row stood on the file alone.');
    }

    public function testAFileOfAnotherKindOrTheAppsOwnNamesNoId(): void
    {
        $this->title(1, '/movies/Film', 'movie');
        $this->title(2, '/movies/Written', 'movie');
        $this->title(3, '/movies/Written, then changed', 'movie');
        $this->nfo(1, ['tmdb_id' => 1], 'series');
        $this->nfo(2, ['tmdb_id' => 2]);
        $this->nfo(3, ['tmdb_id' => 3]);
        $this->exec("UPDATE nfo_files SET written_hash = x'01' WHERE id = 2");
        $this->exec("UPDATE nfo_files SET written_hash = x'02' WHERE id = 3");
        $this->provider->titles['movie:3'] = FakeMetadataProviderTitles::title('3', MediaKind::Movie, 'Film');

        $this->sync([1, 2, 3]);

        self::assertSame([['movie:3'], [], ['3 source_id nfo tmdb 3 0']], $this->anchors());
    }

    public function testAFileThatIsGoneOrDoesNotSpeakForItsTitleNamesNoId(): void
    {
        $this->title(1, '/movies/Film', 'movie');
        $this->title(2, '/movies/Other', 'movie');
        $this->nfo(1, ['tmdb_id' => 1]);
        $this->nfo(2, ['tmdb_id' => 2, 'is_winner' => 0]);
        $this->exec("UPDATE nfo_files SET deleted_at = '" . self::NOW . "' WHERE id = 1");

        $this->sync([1, 2]);

        self::assertSame([[], [], []], $this->anchors());
    }

    public function testAPersonsMatchOutranksAnNfoFile(): void
    {
        $this->title(1, '/movies/Film', 'movie');
        $this->nfo(1, ['tmdb_id' => 550]);
        $this->exec("INSERT INTO metadataprovider_title_choices (media_title_id, service, provider_id, confirmed_at) VALUES (1, 'themoviedb', '3', '" . self::NOW . "')");
        $this->provider->titles['movie:3'] = FakeMetadataProviderTitles::title('3', MediaKind::Movie, 'Confirmed');

        $this->sync([1]);

        self::assertSame([['movie:3'], []], array_slice($this->anchors(), 0, 2));
    }

    public function testAnNfoIdReplacesASearchMatch(): void
    {
        $this->title(1, '/movies/Film (2020)', 'movie');
        $this->provider->searchAnswers['movie|Film|2020'] = [new MetadataProviderCandidate('77', MediaKind::Movie, 'Film', 'Film', 2020, 'en')];
        $this->provider->titles['movie:77'] = FakeMetadataProviderTitles::title('77', MediaKind::Movie, 'Film', 'en', 2020);
        $this->provider->titles['movie:550'] = FakeMetadataProviderTitles::title('550', MediaKind::Movie, 'Film');
        $this->sync([1], search: true);
        self::assertSame(['1 search - - 77 0'], $this->anchors()[2]);
        $this->nfo(1, ['tmdb_id' => 550]);

        $this->sync([1]);

        self::assertSame(['1 source_id nfo tmdb 550 0'], $this->anchors()[2]);
    }

    public function testARecordOfAnNfoIdWhoseLinksContradictTheManagerIsRefused(): void
    {
        $this->title(1, '/tv/Show');
        $this->sonarr(1, ['tvdb_id' => 5, 'title' => 'Show']);
        $this->nfo(1, ['tmdb_id' => 20]);
        $this->provider->titles['series:20'] = FakeMetadataProviderTitles::title('20', MediaKind::Series, 'Another Show', links: ['tvdb' => '6']);

        self::assertSame(1, $this->sync([1])->refused);
        $this->sync([1]);

        self::assertSame(['series:20'], $this->provider->fetched, 'The refusal is recorded.');
        self::assertNull($this->row(1)['title']);
    }

    public function testARecordOfAnNfoIdWhoseLinksContradictAServerIsRefused(): void
    {
        $this->title(1, '/tv/Show');
        $this->plex(1, ['tvdb_id' => 5]);
        $this->nfo(1, ['tmdb_id' => 20]);
        $this->provider->titles['series:20'] = FakeMetadataProviderTitles::title('20', MediaKind::Series, 'Show', links: ['tvdb' => '6']);

        self::assertSame(1, $this->sync([1])->refused);
    }

    public function testARecordWhoseLinksContradictTheFilesOtherIdsGivesWayToOneTheyConfirm(): void
    {
        $this->title(1, '/tv/Show');
        $this->nfo(1, ['tmdb_id' => 1255, 'tvdb_id' => 5, 'imdb_id' => 'tt0000005']);
        $this->provider->titles['series:1255'] = FakeMetadataProviderTitles::title('1255', MediaKind::Series, 'Another', links: ['tvdb' => '6', 'imdb' => 'tt0000006']);
        $this->provider->conversions['series:tvdb:5'] = '12558';
        $this->provider->titles['series:12558'] = FakeMetadataProviderTitles::title('12558', MediaKind::Series, 'Show', links: ['tvdb' => '5', 'imdb' => 'tt0000005']);
        $this->title(2, '/tv/Agrees in one');
        $this->nfo(2, ['tmdb_id' => 30, 'tvdb_id' => 7, 'imdb_id' => 'tt0000007']);
        $this->provider->titles['series:30'] = FakeMetadataProviderTitles::title('30', MediaKind::Series, 'Held', links: ['tvdb' => '7', 'imdb' => 'tt0000070']);

        $this->sync([1, 2]);
        $this->sync([1, 2]);

        self::assertSame(['1 converted_id nfo tvdb 12558 0', '2 source_id nfo tmdb 30 0'], $this->anchors()[2]);
        self::assertSame(['series:1255', 'series:30', 'series:12558'], $this->provider->fetched, 'The refusal is recorded.');
    }

    public function testARecordTheFileContradictsIsTheOneTheFoldersTokenLeadsTo(): void
    {
        $this->title(1, '/tv/Magic {tvdb-249464}');
        $this->nfo(1, ['tmdb_id' => 61021, 'tvdb_id' => 83343]);
        $this->provider->conversions['series:tvdb:249464'] = '61021';
        $this->provider->titles['series:61021'] = FakeMetadataProviderTitles::title('61021', MediaKind::Series, 'Magic', links: ['tvdb' => '249464']);

        $this->sync([1]);
        $this->sync([1]);

        self::assertSame(['1 folder_id folder tvdb 61021 1'], $this->anchors()[2]);
        self::assertSame(['series:61021'], $this->provider->fetched, 'One record is fetched once.');
    }

    public function testAnNfoIdIsTriedWhereAConversionConfirmsNothingAndNeverWhereASourceNamesTheProvidersOwn(): void
    {
        $this->title(1, '/tv/Show');
        $this->sonarr(1, ['tvdb_id' => 5, 'imdb_id' => 'tt0000001']);
        $this->nfo(1, ['tmdb_id' => 20]);
        $this->provider->conversions['series:imdb:tt0000001'] = '10';
        $this->provider->titles['series:10'] = FakeMetadataProviderTitles::title('10', MediaKind::Series, 'Other', links: ['imdb' => 'tt0000001', 'tvdb' => '6']);
        $this->provider->titles['series:20'] = FakeMetadataProviderTitles::title('20', MediaKind::Series, 'Show', links: ['tvdb' => '5']);
        $this->title(2, '/tv/Held');
        $this->satellite('mediamanager_titles', 2, 1, 'sonarr', ['tvdb_id' => 7, 'tmdb_id' => 30]);
        $this->nfo(2, ['tvdb_id' => 7, 'imdb_id' => 'tt0000002']);
        $this->provider->conversions['series:imdb:tt0000002'] = '40';
        $this->provider->titles['series:30'] = FakeMetadataProviderTitles::title('30', MediaKind::Series, 'Held');
        $this->provider->titles['series:40'] = FakeMetadataProviderTitles::title('40', MediaKind::Series, 'Held', links: ['tvdb' => '7']);

        $this->sync([1, 2]);

        self::assertSame(['1 source_id nfo tmdb 20 0', '2 source_id servarr tmdb 30 0'], $this->anchors()[2]);
        self::assertNotContains('series:40', $this->provider->fetched);
    }

    public function testAServersItemTheAppJudgedAnotherWorkWitnessesNothingAgainstAFile(): void
    {
        $this->title(1, '/movies/Film', 'movie');
        $this->plex(1, ['tmdb_id' => 9, 'matched_another_work' => 1]);
        $this->nfo(1, ['tmdb_id' => 550]);
        $this->provider->titles['movie:550'] = FakeMetadataProviderTitles::title('550', MediaKind::Movie, 'Film');

        $this->sync([1]);

        self::assertSame(['1 source_id nfo tmdb 550 0'], $this->anchors()[2]);
    }

    public function testAConfirmedMatchWinsOverEverySourceAndSurvivesALaterOne(): void
    {
        $this->title(1, '/tv/Show {tmdb-1}');
        $this->sonarr(1, ['tmdb_id' => 2]);
        $this->exec("INSERT INTO metadataprovider_title_choices (media_title_id, service, provider_id, confirmed_at) VALUES (1, 'themoviedb', '3', '" . self::NOW . "')");
        $this->provider->titles['series:3'] = FakeMetadataProviderTitles::title('3', MediaKind::Series, 'Confirmed');

        $this->sync([1]);
        $this->exec('UPDATE mediamanager_titles SET tmdb_id = 4 WHERE media_title_id = 1');
        $this->sync([1]);

        self::assertSame('user', $this->row(1)['match_kind']);
        self::assertSame('3', $this->row(1)['provider_id']);
        self::assertSame(['series:3'], $this->provider->fetched);
    }

    public function testTwoSourcesThatDisagreeKeepTheFirstAndRaiseTheConflictFlag(): void
    {
        $this->title(1, '/tv/Show');
        $this->sonarr(1, ['tmdb_id' => 10]);
        $this->plex(1, ['tmdb_id' => 20]);
        $this->provider->titles['series:10'] = FakeMetadataProviderTitles::title('10', MediaKind::Series, 'Show');

        $this->sync([1]);

        self::assertSame('10', $this->row(1)['provider_id']);
        self::assertSame(1, $this->row(1)['id_conflict']);
    }

    public function testARecordTheManagersIdsContradictGivesWayToAnotherSourcesIdTheyConfirm(): void
    {
        $this->title(1, '/tv/My Treasure');
        $this->sonarr(1, ['tvdb_id' => 1, 'tmdb_id' => 10]);
        $this->plex(1, ['tmdb_id' => 20]);
        $this->provider->titles['series:10'] = FakeMetadataProviderTitles::title('10', MediaKind::Series, 'Other Show', links: ['tvdb' => '99']);
        $this->provider->titles['series:20'] = FakeMetadataProviderTitles::title('20', MediaKind::Series, 'My Treasure', links: ['tvdb' => '1']);

        $this->sync([1]);
        $this->sync([1]);

        $row = $this->row(1);
        self::assertSame('20', $row['provider_id']);
        self::assertSame('plex', $row['match_source']);
        self::assertSame(0, $row['id_conflict']);
        self::assertSame(['series:10', 'series:20'], $this->provider->fetched, 'The confirmed record holds on the next pass with no fetch.');
    }

    public function testARecordNoSourceConfirmsKeepsTheManagersIdAndRaisesTheConflictFlag(): void
    {
        $this->title(1, '/tv/Show');
        $this->sonarr(1, ['tvdb_id' => 1, 'tmdb_id' => 10]);
        $this->plex(1, ['tmdb_id' => 20]);
        $this->provider->titles['series:10'] = FakeMetadataProviderTitles::title('10', MediaKind::Series, 'Show', links: ['tvdb' => '99']);
        $this->provider->titles['series:20'] = FakeMetadataProviderTitles::title('20', MediaKind::Series, 'Show', links: ['tvdb' => '98']);

        $this->sync([1]);
        $this->sync([1]);

        $row = $this->row(1);
        self::assertSame('10', $row['provider_id']);
        self::assertSame('servarr', $row['match_source']);
        self::assertSame(1, $row['id_conflict']);
        self::assertSame(['series:10', 'series:20'], $this->provider->fetched, 'The flagged record holds on the next pass with no fetch.');
    }

    public function testARecordThatConfirmsTheManagerClearsTheFlagTheSourcesRaise(): void
    {
        $this->title(1, '/tv/Show');
        $this->sonarr(1, ['tvdb_id' => 1, 'tmdb_id' => 10]);
        $this->plex(1, ['tmdb_id' => 20]);
        $this->provider->titles['series:10'] = FakeMetadataProviderTitles::title('10', MediaKind::Series, 'Show', links: ['tvdb' => '1']);

        $this->sync([1]);

        self::assertSame('10', $this->row(1)['provider_id']);
        self::assertSame(0, $this->row(1)['id_conflict']);
        self::assertSame(['series:10'], $this->provider->fetched);
    }

    public function testAnIdTheProviderNoLongerHoldsFallsBackToTheImdbIdAndIsNotAskedAgain(): void
    {
        $this->title(1, '/movies/Film (2020)', 'movie');
        $this->sonarr(1, ['tmdb_id' => 10, 'imdb_id' => 'tt0000001']);
        $this->provider->conversions['movie:imdb:tt0000001'] = '11';
        $this->provider->titles['movie:11'] = FakeMetadataProviderTitles::title('11', MediaKind::Movie, 'Film', links: ['imdb' => 'tt0000001']);

        $this->sync([1]);
        $this->sync([1]);

        $row = $this->row(1);
        self::assertSame('11', $row['provider_id']);
        self::assertSame('converted_id', $row['match_kind']);
        self::assertSame('imdb', $row['match_scheme']);
        self::assertSame(['movie:10', 'movie:11'], $this->provider->fetched, 'The gone id is not asked again.');
        self::assertSame(['movie:imdb:tt0000001'], $this->provider->converted);
    }

    public function testAConvertedRecordThatDoesNotLinkItsIdIsNotKeptAndIsNotAskedAgain(): void
    {
        $this->title(1, '/tv/Show');
        $this->plex(1, ['tvdb_id' => 5]);
        $this->provider->conversions['series:tvdb:5'] = '30';
        $this->provider->titles['series:30'] = FakeMetadataProviderTitles::title('30', MediaKind::Series, 'Show', links: ['tvdb' => '6']);

        $this->sync([1]);
        $this->sync([1]);

        self::assertSame([], $this->rows("SELECT provider_id FROM metadataprovider_titles WHERE media_title_id = 1 AND fetched_at IS NOT NULL AND failed_at IS NULL"));
        self::assertSame(['series:tvdb:5'], $this->provider->converted, 'The miss is recorded and read on the next pass.');
        self::assertSame(['series:30'], $this->provider->fetched);
    }

    public function testARecordOnAMediaServersIdThatTheManagerContradictsAndThatNamesAnotherFilmIsRefusedAndSearchedFor(): void
    {
        $this->provider->scheme = ExternalIdScheme::Tvdb;
        $this->title(1, '/movies/Kite (1998)', 'movie');
        $this->sonarr(1, ['tmdb_id' => 18881, 'imdb_id' => 'tt0167137', 'title' => 'Kite', 'year' => 1998]);
        $this->plex(1, ['tvdb_id' => 39261]);
        $this->provider->titles['movie:39261'] = FakeMetadataProviderTitles::title('39261', MediaKind::Movie, 'The Longest Nite', 'en', 1998, ['tmdb' => '25247']);

        $stats = $this->sync([1], search: true, found: [1]);

        self::assertSame(1, $stats->refused);
        self::assertSame([], $this->rows('SELECT provider_id FROM metadataprovider_titles'), 'Another film\'s record is not the title\'s.');
        self::assertSame(['not_found'], array_column($this->rows('SELECT state FROM runtime.metadataprovider_match_attempts'), 'state'), 'The title falls to the matcher in the same pass.');
        self::assertContains('movie|Kite|1998', $this->provider->searched);
        self::assertSame([], $this->owed());

        $this->provider->fetched = [];
        $this->provider->converted = [];
        $this->sync([1], search: true, found: [1]);
        self::assertSame([], $this->provider->fetched, 'The refused id is not fetched again for the title.');
        self::assertSame([], $this->provider->converted);
    }

    public function testARecordOnAMediaServersIdThatCarriesTheManagersNameAndYearIsKeptAndFlagged(): void
    {
        $this->provider->scheme = ExternalIdScheme::Tvdb;
        $this->title(1, '/movies/Shark (2021)', 'movie');
        $this->sonarr(1, ['tmdb_id' => 828716, 'title' => 'Shark', 'year' => 2021]);
        $this->plex(1, ['tvdb_id' => 355334]);
        $this->provider->titles['movie:355334'] = FakeMetadataProviderTitles::title('355334', MediaKind::Movie, 'Shark', 'en', 2021, ['tmdb' => '999']);

        $stats = $this->sync([1], search: true);

        self::assertSame(0, $stats->refused);
        self::assertSame('355334', $this->row(1)['provider_id']);
        self::assertSame(1, $this->row(1)['id_conflict']);
    }

    public function testAMoviesMediaServerTmdbIdIsCheckedAgainstTheManagersImdbIdOnceTheManagersIdIsGone(): void
    {
        $this->title(1, '/movies/Megan (2018)', 'movie');
        $this->sonarr(1, ['tmdb_id' => 536628, 'imdb_id' => 'tt8000001', 'title' => 'Megan', 'year' => 2018]);
        $this->plex(1, ['tmdb_id' => 53662]);
        $this->provider->titles['movie:53662'] = FakeMetadataProviderTitles::title('53662', MediaKind::Movie, 'The Flirt', 'en', 1917, ['imdb' => 'tt0008001']);
        $this->title(2, '/movies/Akshardham (2025)', 'movie');
        $this->sonarr(2, ['tmdb_id' => 1515437, 'imdb_id' => 'tt3000001', 'title' => 'Akshardham', 'year' => 2025]);
        $this->plex(2, ['tmdb_id' => 845861]);
        $this->provider->titles['movie:845861'] = FakeMetadataProviderTitles::title('845861', MediaKind::Movie, 'Akshardham', 'en', 2025, ['imdb' => 'tt3000001']);

        $stats = $this->sync([1, 2], search: true);

        self::assertSame(1, $stats->refused);
        self::assertSame([], $this->rows('SELECT provider_id FROM metadataprovider_titles WHERE media_title_id = 1'), 'The record on Emby\'s cut id is another film.');
        $row = $this->row(2);
        self::assertSame('845861', $row['provider_id'], 'TMDB merged a duplicate, and the IMDb id confirms the surviving one.');
        self::assertSame(0, $row['id_conflict']);
    }

    public function testAConvertedRecordWhoseOtherLinkDiffersAndThatNamesAnotherFilmIsRefused(): void
    {
        $this->provider->scheme = ExternalIdScheme::Tvdb;
        $this->title(1, '/movies/Men with Guns (1998)', 'movie');
        $this->sonarr(1, ['tmdb_id' => 44641, 'imdb_id' => 'tt0119657', 'title' => 'Men with Guns', 'year' => 1997]);
        $this->provider->conversions['movie:tmdb:44641'] = '19164';
        $this->provider->titles['movie:19164'] = FakeMetadataProviderTitles::title('19164', MediaKind::Movie, 'This Is England', 'en', 2006, ['tmdb' => '44641', 'imdb' => 'tt0480025']);
        $this->title(2, '/movies/Good Girl Jane (2024)', 'movie');
        $this->sonarr(2, ['tmdb_id' => 964978, 'imdb_id' => 'tt15427340', 'title' => 'Good Girl Jane', 'year' => 2024]);
        $this->provider->conversions['movie:tmdb:964978'] = '371310';
        $this->provider->titles['movie:371310'] = FakeMetadataProviderTitles::title('371310', MediaKind::Movie, 'Good Girl Jane', 'en', 2022, ['tmdb' => '964978', 'imdb' => 'tt1542734']);
        $this->title(3, '/movies/Little Tragedies (1980)', 'movie');
        $this->sonarr(3, ['tmdb_id' => 139579, 'imdb_id' => 'tt0078648', 'title' => 'Little Tragedies', 'year' => 1980]);
        $this->provider->conversions['movie:tmdb:139579'] = '76306';
        $this->provider->titles['movie:76306'] = FakeMetadataProviderTitles::title('76306', MediaKind::Movie, 'Little Tragedies', 'en', 1980, ['tmdb' => '139579', 'imdb' => 'tt5958980']);

        $stats = $this->sync([1, 2, 3], search: true);

        self::assertSame(2, $stats->refused);
        self::assertSame([], $this->rows('SELECT provider_id FROM metadataprovider_titles WHERE media_title_id = 1'));
        self::assertSame([], $this->rows('SELECT provider_id FROM metadataprovider_titles WHERE media_title_id = 2'), 'An IMDb id cut by its last digit is another id, and 2022 is not 2024.');
        self::assertSame('76306', $this->row(3)['provider_id'], 'A record with the manager\'s name and year stays.');

        $this->provider->converted = [];
        $this->provider->fetched = [];
        $this->sync([1], search: true, found: [1]);
        self::assertSame([], $this->provider->fetched, 'The refused conversion is not fetched again for the title.');
    }

    public function testASearchMatchOnARecordATitleTheManagerTellsApartHoldsOnItsServersIdIsRefused(): void
    {
        $this->provider->scheme = ExternalIdScheme::Tvdb;
        $this->title(1, '/movies/Payback (2021)', 'movie');
        $this->sonarr(1, ['tmdb_id' => 604782, 'title' => 'Payback', 'year' => 2021]);
        $this->plex(1, ['tvdb_id' => 151523]);
        $this->title(2, '/filipino/Payback (2021)', 'movie');
        $this->sonarr(2, ['tmdb_id' => 878979, 'title' => 'Payback', 'year' => 2021]);
        $this->provider->titles['movie:151523'] = FakeMetadataProviderTitles::title('151523', MediaKind::Movie, 'Payback', 'en', 2021, ['tmdb' => '']);
        $this->provider->searchAnswers['movie|Payback|2021'] = [new MetadataProviderCandidate('151523', MediaKind::Movie, 'Payback', 'Payback', 2021, 'en')];

        $stats = $this->sync([1, 2], search: true);

        self::assertSame(1, $stats->refused);
        self::assertSame('151523', $this->row(1)['provider_id']);
        self::assertSame([], $this->rows('SELECT provider_id FROM metadataprovider_titles WHERE media_title_id = 2'));
        self::assertSame(['not_found'], array_column($this->rows('SELECT state FROM runtime.metadataprovider_match_attempts WHERE media_title_id = 2'), 'state'));
    }

    public function testAStoredRecordAStrongerAnchorNowHoldsForAnotherTitleIsDisplacedInTheSamePass(): void
    {
        $this->provider->scheme = ExternalIdScheme::Tvdb;
        $this->title(2, '/movies/The Odyssey (2026)', 'movie');
        $this->sonarr(2, ['tmdb_id' => 1698863, 'title' => 'The Odyssey', 'year' => 2026]);
        $this->plex(2, ['tvdb_id' => 362547]);
        $this->provider->titles['movie:362547'] = FakeMetadataProviderTitles::title('362547', MediaKind::Movie, 'The Odyssey', 'en', 2026, ['tmdb' => '1700000']);
        $this->sync([2], search: true);
        self::assertSame(1, $this->row(2)['id_conflict'], 'Kept and flagged while nothing holds the record more firmly.');

        $this->title(1, '/movies/The Odyssey (2025)', 'movie');
        $this->sonarr(1, ['tmdb_id' => 1700000, 'title' => 'The Odyssey', 'year' => 2026]);
        $this->provider->conversions['movie:tmdb:1700000'] = '362547';
        $stats = $this->sync([1], search: true, found: [1]);

        self::assertSame(1, $stats->refused);
        self::assertSame('362547', $this->row(1)['provider_id']);
        self::assertSame([], $this->rows('SELECT provider_id FROM metadataprovider_titles WHERE media_title_id = 2'), 'The weaker holder is worked again and falls to the matcher.');
        self::assertSame(['not_found'], array_column($this->rows('SELECT state FROM runtime.metadataprovider_match_attempts WHERE media_title_id = 2'), 'state'));
        self::assertSame([], $this->owed());
    }

    public function testAConvertedTheTvdbMovieRecordOneYearOffTheManagersCarriesTheManagersYear(): void
    {
        $this->provider->scheme = ExternalIdScheme::Tvdb;
        $this->title(1, '/movies/Drone (2014)', 'movie');
        $this->sonarr(1, ['tmdb_id' => 297859, 'imdb_id' => 'tt3100001', 'title' => 'Drone', 'year' => 2014]);
        $this->provider->conversions['movie:tmdb:297859'] = '159179';
        $this->provider->titles['movie:159179'] = FakeMetadataProviderTitles::title('159179', MediaKind::Movie, 'Drone', 'en', 2015, ['tmdb' => '297859', 'imdb' => 'tt3200002']);
        $this->title(2, '/movies/Pure O (2024)', 'movie');
        $this->sonarr(2, ['tmdb_id' => 655354, 'imdb_id' => 'tt3300003', 'title' => 'Pure O', 'year' => 2024]);
        $this->provider->conversions['movie:tmdb:655354'] = '312469';
        $this->provider->titles['movie:312469'] = FakeMetadataProviderTitles::title('312469', MediaKind::Movie, 'Pure O', 'en', 2022, ['tmdb' => '655354', 'imdb' => 'tt3400004']);

        $stats = $this->sync([1, 2], search: true);

        self::assertSame(1, $stats->refused);
        self::assertSame('159179', $this->row(1)['provider_id'], 'A year one off with the manager\'s name is the manager\'s year.');
        self::assertSame([], $this->rows('SELECT provider_id FROM metadataprovider_titles WHERE media_title_id = 2'), 'Two years off is another year.');
    }

    public function testARecordTwoTitlesTheManagerTellsApartEachConfirmByALinkGoesToNeither(): void
    {
        $this->provider->scheme = ExternalIdScheme::Tvdb;
        $this->title(1, '/filipino/Kita Kita (2017)', 'movie');
        $this->sonarr(1, ['tmdb_id' => 467113, 'imdb_id' => 'tt6900001', 'title' => 'Kita Kita', 'year' => 2017]);
        $this->plex(1, ['tvdb_id' => 108282]);
        $this->provider->titles['movie:108282'] = FakeMetadataProviderTitles::title('108282', MediaKind::Movie, 'I See You', 'en', 2017, ['tmdb' => '681483', 'imdb' => 'tt6900001']);
        $this->sync([1], search: true);
        self::assertSame('108282', $this->row(1)['provider_id'], 'Kept while no other title holds the record.');

        $this->title(2, '/movies/I See You (2017)', 'movie');
        $this->sonarr(2, ['tmdb_id' => 681483, 'imdb_id' => 'tt7000002', 'title' => 'I See You', 'year' => 2017]);
        $this->provider->conversions['movie:tmdb:681483'] = '108282';
        $stats = $this->sync([2], search: true, found: [2]);

        self::assertSame(2, $stats->refused, 'A conversion outranks a media server\'s id, and still neither title keeps the record.');
        self::assertSame([], $this->rows('SELECT media_title_id FROM metadataprovider_titles'));
        self::assertSame([], $this->owed());
    }

    public function testOneFilmInTwoManagerInstancesKeepsItsRecordInBoth(): void
    {
        $this->provider->scheme = ExternalIdScheme::Tvdb;
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (4, 'radarr-4k', 'Radarr 4K', 'radarr')");
        $this->title(1, '/movies/Arrival (2016)', 'movie');
        $this->sonarr(1, ['tmdb_id' => 329865, 'imdb_id' => 'tt2543164', 'title' => 'Arrival', 'year' => 2016]);
        $this->title(2, '/movies-4k/Arrival (2016)', 'movie');
        $this->satellite('mediamanager_titles', 2, 4, 'radarr', ['tmdb_id' => 329865, 'imdb_id' => 'tt2543164', 'title' => 'Arrival', 'year' => 2016]);
        $this->plex(2, ['tvdb_id' => 5000]);
        $this->provider->conversions['movie:tmdb:329865'] = '5000';
        $this->provider->titles['movie:5000'] = FakeMetadataProviderTitles::title('5000', MediaKind::Movie, 'Arrival', 'en', 2016, ['tmdb' => '329865', 'imdb' => 'tt2543164']);

        $stats = $this->sync([1, 2], search: true);

        self::assertSame(0, $stats->refused);
        self::assertSame('5000', $this->row(1)['provider_id']);
        self::assertSame('5000', $this->row(2)['provider_id'], 'Two instances that name the same ids hold one work, not two.');
    }

    public function testASeriesSearchMatchWhoseRecordContradictsTheManagerIsDroppedAndReadsNotFound(): void
    {
        $this->title(1, '/tv/Shorts (2013)');
        $this->sonarr(1, ['tvdb_id' => 274308, 'imdb_id' => 'tt3189976']);
        $this->provider->searchAnswers['series|Shorts|2013'] = [new MetadataProviderCandidate('40075', MediaKind::Series, 'Shorts', 'Shorts', 2013, 'en')];
        $this->provider->titles['series:40075'] = FakeMetadataProviderTitles::title('40075', MediaKind::Series, 'Shorts', 'en', 2013, ['tvdb' => '259972']);
        $this->title(2, '/tv/Romantic Sleeping Guide (2020)');
        $this->sonarr(2, ['tvdb_id' => 380000]);
        $this->provider->searchAnswers['series|Romantic Sleeping Guide|2020'] = [new MetadataProviderCandidate('90001', MediaKind::Series, 'Romantic Sleeping Guide', 'Romantic Sleeping Guide', 2020, 'zh')];
        $this->provider->titles['series:90001'] = FakeMetadataProviderTitles::title('90001', MediaKind::Series, 'Romantic Sleeping Guide', 'zh', 2020);

        $stats = $this->sync([1, 2], search: true);

        self::assertSame(1, $stats->refused);
        self::assertSame([], $this->rows('SELECT provider_id FROM metadataprovider_titles WHERE media_title_id = 1'));
        self::assertSame(['not_found'], array_column($this->rows('SELECT state FROM runtime.metadataprovider_match_attempts WHERE media_title_id = 1'), 'state'));
        self::assertSame('90001', $this->row(2)['provider_id'], 'A record that links nothing stays.');

        $this->provider->fetched = [];
        $this->provider->searched = [];
        $this->sync([1], search: true, found: [1]);
        self::assertSame([], $this->provider->fetched, 'The refused match is not searched or fetched again.');
        self::assertSame([], $this->provider->searched);
    }

    public function testANewTitleWhoseOnlyIdIsGoneIsSearchedInItsFirstScanAndKeepsNoFailedRow(): void
    {
        $this->title(1, '/movies/Shelter (2016)', 'movie');
        $this->sonarr(1, ['tmdb_id' => 400000, 'title' => 'Shelter', 'year' => 2016]);
        $this->provider->searchAnswers['movie|Shelter|2016'] = [
            new MetadataProviderCandidate('500', MediaKind::Movie, 'Shelter', 'Shelter', 2016, 'en'),
            new MetadataProviderCandidate('501', MediaKind::Movie, 'Shelter', 'Shelter', 2016, 'en'),
        ];

        $stats = $this->sync([1], search: true, found: [1]);

        self::assertSame(1, $stats->review);
        self::assertSame([], $this->rows('SELECT provider_id FROM metadataprovider_titles'), 'The title reads to review, not failed and to review.');
        self::assertSame(['review'], array_column($this->rows('SELECT state FROM runtime.metadataprovider_match_attempts'), 'state'));
        self::assertSame([], $this->owed());
        self::assertSame(['movie:400000'], array_values(array_filter($this->provider->fetched, static fn(string $key): bool => $key === 'movie:400000')));
    }

    public function testAFailedRowGoesOnceTheMatcherHasAnsweredForTheTitle(): void
    {
        $this->title(1, '/movies/Visitors (2009)', 'movie');
        $this->sonarr(1, ['tmdb_id' => 400001, 'title' => 'Visitors', 'year' => 2009]);
        $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, match_source, match_scheme, match_external_id, fetched_at, failed_at, failure, created_at, updated_at) VALUES (1, 3, 'themoviedb', '400001', 'source_id', 'servarr', 'tmdb', '400001', '" . self::NOW . "', '" . self::NOW . "', 'gone', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO runtime.metadataprovider_conversion_absences (connection_id, conversion_key, asked_at) VALUES (3, 'movie:tmdb:400001', '" . DbClock::now() . "')");

        $this->sync([1], search: true, found: [1]);

        self::assertSame([], $this->rows('SELECT provider_id FROM metadataprovider_titles'));
        self::assertSame(['not_found'], array_column($this->rows('SELECT state FROM runtime.metadataprovider_match_attempts'), 'state'));
        self::assertSame([], $this->provider->fetched, 'The gone id is not asked again.');
    }

    public function testALaterSourceReplacesASearchMatchAndRefetches(): void
    {
        $this->title(1, '/tv/Show');
        $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, title, fetched_at, episode_order_request, episodes_fetched_at, created_at, updated_at) VALUES (1, 3, 'themoviedb', '999', 'search', 'Wrong', '" . self::NOW . "', 'aired', '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");
        $this->askedAsNow();
        $this->provider->titles['series:999'] = FakeMetadataProviderTitles::title('999', MediaKind::Series, 'Wrong');
        $this->provider->titles['series:306666'] = FakeMetadataProviderTitles::title('306666', MediaKind::Series, 'Right');

        $this->sync([1]);
        self::assertSame([], $this->provider->fetched, 'A search match no source contradicts stays as it is.');

        $this->sonarr(1, ['tmdb_id' => 306666]);
        $this->sync([1]);

        self::assertSame('source_id', $this->row(1)['match_kind']);
        self::assertSame('306666', $this->row(1)['provider_id']);
        self::assertSame('Right', $this->row(1)['title']);
    }

    public function testAnExactNameAndYearIsAcceptedAsASearchMatchWithItsScore(): void
    {
        $this->title(1, '/movies/Heat (1995)', 'movie');
        $this->provider->searchAnswers['movie|Heat|1995'] = [
            new MetadataProviderCandidate('949', MediaKind::Movie, 'Heat', 'Heat', 1995, 'en'),
            new MetadataProviderCandidate('1', MediaKind::Movie, 'Heated', 'Heated', 1986, 'en'),
        ];
        $this->provider->titles['movie:949'] = FakeMetadataProviderTitles::title('949', MediaKind::Movie, 'Heat', 'en', 1995);
        $this->provider->titles['movie:1'] = FakeMetadataProviderTitles::title('1', MediaKind::Movie, 'Heated', 'en', 1986);

        $stats = $this->sync([1], search: true);

        self::assertSame(1, $stats->accepted);
        $row = $this->row(1);
        self::assertSame('search', $row['match_kind']);
        self::assertSame('949', $row['provider_id']);
        self::assertGreaterThanOrEqual(SettingsRegistry::METADATA_PROVIDER_MATCH_ACCEPT_SCORE, $row['match_score']);
        self::assertSame('Heat', $row['title']);
        self::assertSame([['accepted', '949']], array_map(static fn(array $r): array => [$r['state'], $r['provider_id']], $this->rows('SELECT state, provider_id FROM runtime.metadataprovider_match_attempts')));
    }

    public function testASearchMatchWhoseRecordTheProviderNoLongerHoldsIsSearchedAgain(): void
    {
        $this->title(1, '/movies/Heat (1995)', 'movie');
        $this->provider->searchAnswers['movie|Heat|1995'] = [new MetadataProviderCandidate('949', MediaKind::Movie, 'Heat', 'Heat', 1995, 'en')];
        $this->provider->titles['movie:949'] = FakeMetadataProviderTitles::title('949', MediaKind::Movie, 'Heat', 'en', 1995);
        $this->sync([1], search: true);
        self::assertSame('949', $this->row(1)['provider_id']);

        // The provider merges the record into another one, and its search still lists the old one first.
        unset($this->provider->titles['movie:949']);
        $this->provider->searchAnswers['movie|Heat|1995'][] = new MetadataProviderCandidate('950', MediaKind::Movie, 'Heat', 'Heat', 1995, 'en');
        $this->provider->titles['movie:950'] = FakeMetadataProviderTitles::title('950', MediaKind::Movie, 'Heat', 'en', 1995);
        $this->sync([1], forceFetch: true, search: true);

        $row = $this->row(1);
        self::assertSame('950', $row['provider_id'], 'The title moves to the record the provider holds now.');
        self::assertNull($row['failed_at']);
        self::assertSame([['accepted', '950']], array_map(static fn(array $r): array => [$r['state'], $r['provider_id']], $this->rows('SELECT state, provider_id FROM runtime.metadataprovider_match_attempts')));

        $this->provider->fetched = [];
        $this->provider->searched = [];
        $this->sync([1], search: true);
        self::assertSame([], $this->provider->fetched, 'The settled title is not asked about again.');
        self::assertSame([], $this->provider->searched);
    }

    public function testASearchMatchWhoseRecordIsGoneAndThatNothingElseFitsLosesItsRowAndReadsNotFound(): void
    {
        $this->title(1, '/movies/Heat (1995)', 'movie');
        $this->provider->searchAnswers['movie|Heat|1995'] = [new MetadataProviderCandidate('949', MediaKind::Movie, 'Heat', 'Heat', 1995, 'en')];
        $this->provider->titles['movie:949'] = FakeMetadataProviderTitles::title('949', MediaKind::Movie, 'Heat', 'en', 1995);
        $this->sync([1], search: true);

        unset($this->provider->titles['movie:949']);
        $this->sync([1], forceFetch: true, search: true);

        self::assertSame([], $this->rows('SELECT provider_id FROM metadataprovider_titles'), 'A row on a record that is gone shows facts of a title the provider no longer holds.');
        self::assertSame(['not_found'], array_column($this->rows('SELECT state FROM runtime.metadataprovider_match_attempts'), 'state'));
        self::assertSame([], $this->owed());

        $this->provider->fetched = [];
        $this->provider->searched = [];
        $this->sync([1], search: true);
        self::assertSame([], $this->provider->fetched, 'The gone record is not asked for again while the title holds still.');
        self::assertSame([], $this->provider->searched);
    }

    public function testASearchMatchWhoseRecordIsGoneStaysOwedThroughAPassThatCannotSearch(): void
    {
        $this->title(1, '/movies/Heat (1995)', 'movie');
        $this->provider->searchAnswers['movie|Heat|1995'] = [new MetadataProviderCandidate('949', MediaKind::Movie, 'Heat', 'Heat', 1995, 'en')];
        $this->provider->titles['movie:949'] = FakeMetadataProviderTitles::title('949', MediaKind::Movie, 'Heat', 'en', 1995);
        $this->sync([1], search: true);

        unset($this->provider->titles['movie:949']);
        $this->provider->searchAnswers['movie|Heat|1995'] = [new MetadataProviderCandidate('950', MediaKind::Movie, 'Heat', 'Heat', 1995, 'en')];
        $this->provider->titles['movie:950'] = FakeMetadataProviderTitles::title('950', MediaKind::Movie, 'Heat', 'en', 1995);
        $this->sync([1], forceFetch: true);
        self::assertSame([1], $this->owed(), 'The next scan of any kind searches the title again.');

        $this->sync([], search: true);
        self::assertSame('950', $this->row(1)['provider_id']);
        self::assertSame([], $this->owed());
    }

    public function testAMovieOnAProviderThatDoesNotStandOnItsIdsAcceptsTheCandidateWhoseLinksAgree(): void
    {
        $this->provider->scheme = ExternalIdScheme::Tvdb;
        $this->title(1, '/movies/Heat (1995)', 'movie');
        $this->sonarr(1, ['tmdb_id' => 949, 'imdb_id' => 'tt0113277']);
        $this->provider->searchAnswers['movie|Heat|1995'] = [
            new MetadataProviderCandidate('500', MediaKind::Movie, 'Heat', 'Heat', 1995, 'en'),
            new MetadataProviderCandidate('600', MediaKind::Movie, 'Heat', 'Heat', 1995, 'en'),
        ];
        $this->provider->titles['movie:500'] = FakeMetadataProviderTitles::title('500', MediaKind::Movie, 'Heat', 'en', 1995, ['tmdb' => '']);
        $this->provider->titles['movie:600'] = FakeMetadataProviderTitles::title('600', MediaKind::Movie, 'Heat', 'en', 1995, ['tmdb' => '', 'imdb' => 'tt0113277']);

        $stats = $this->sync([1], search: true);

        self::assertSame(1, $stats->accepted);
        self::assertSame(0, $stats->review);
        self::assertSame('600', $this->row(1)['provider_id']);
        self::assertSame('search', $this->row(1)['match_kind']);
    }

    public function testAMovieWhoseCandidatesLinksNeverAgreeHasNoMatchAndNoReviewRow(): void
    {
        $this->provider->scheme = ExternalIdScheme::Tvdb;
        $this->title(1, '/movies/Heat (1995)', 'movie');
        $this->sonarr(1, ['tmdb_id' => 949, 'imdb_id' => 'tt0113277', 'title' => 'Heat', 'year' => 1995]);
        $this->provider->searchAnswers['movie|Heat|1995'] = [
            new MetadataProviderCandidate('500', MediaKind::Movie, 'Heat', 'Heat', 1995, 'en'),
            new MetadataProviderCandidate('1', MediaKind::Movie, 'Heated', 'Heated', 1986, 'en'),
        ];
        $this->provider->titles['movie:500'] = FakeMetadataProviderTitles::title('500', MediaKind::Movie, 'Heat', 'en', 1995, ['tmdb' => '12345']);
        $this->provider->titles['movie:1'] = FakeMetadataProviderTitles::title('1', MediaKind::Movie, 'Heated', 'en', 1986, ['tmdb' => '']);

        $stats = $this->sync([1], search: true);

        self::assertSame(0, $stats->accepted);
        self::assertSame(0, $stats->review);
        self::assertSame(1, $stats->notFound);
        self::assertSame([], $this->rows('SELECT provider_id FROM metadataprovider_titles'));
        self::assertSame(['not_found'], array_column($this->rows('SELECT state FROM runtime.metadataprovider_match_attempts'), 'state'));
        self::assertSame(0, $this->reviewCount([3]));
    }

    public function testAMovieWhoseCandidateLinksNothingIsAcceptedWhenItsNameAndYearAreTheManagers(): void
    {
        $this->provider->scheme = ExternalIdScheme::Tvdb;
        $this->title(1, '/movies/Stop Thieves (2019)', 'movie');
        $this->sonarr(1, ['tmdb_id' => 647095, 'title' => 'Stop! Thieves', 'year' => 2019]);
        $this->provider->searchAnswers['movie|Stop Thieves|2019'] = [
            new MetadataProviderCandidate('132105', MediaKind::Movie, 'Stop!Thieves', 'Stop!Thieves', 2019, 'en'),
        ];
        $this->provider->titles['movie:132105'] = FakeMetadataProviderTitles::title('132105', MediaKind::Movie, 'Stop!Thieves', 'en', 2019, ['tmdb' => '', 'imdb' => 'tt11599302']);

        $stats = $this->sync([1], search: true);

        self::assertSame(1, $stats->accepted);
        self::assertSame('132105', $this->row(1)['provider_id']);
        self::assertSame('search', $this->row(1)['match_kind']);
    }

    public function testAMovieWhoseLinklessCandidateHasAnotherYearHasNoMatch(): void
    {
        $this->provider->scheme = ExternalIdScheme::Tvdb;
        $this->title(1, '/movies/Bowie The Final Act (2025)', 'movie');
        $this->sonarr(1, ['tmdb_id' => 1571485, 'imdb_id' => 'tt38796013', 'title' => 'Bowie: The Final Act', 'year' => 2025]);
        $this->provider->searchAnswers['movie|Bowie The Final Act|2025'] = [
            new MetadataProviderCandidate('372499', MediaKind::Movie, 'Bowie: The Final Act', 'Bowie: The Final Act', 2026, 'en'),
        ];
        $this->provider->titles['movie:372499'] = FakeMetadataProviderTitles::title('372499', MediaKind::Movie, 'Bowie: The Final Act', 'en', 2026, ['tmdb' => '']);

        $stats = $this->sync([1], search: true);

        self::assertSame(0, $stats->accepted);
        self::assertSame(1, $stats->notFound);
        self::assertSame(0, $this->reviewCount([3]));
    }

    public function testAnEarlierSearchMatchWhoseRecordLinksAnotherFilmIsDroppedWhenTheLinksDecide(): void
    {
        $this->provider->scheme = ExternalIdScheme::Tvdb;
        $this->title(1, '/movies/Heat (1995)', 'movie');
        $this->sonarr(1, ['tmdb_id' => 949, 'imdb_id' => 'tt0113277', 'title' => 'Heat', 'year' => 1995]);
        $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, match_score, title, tmdb_id, fetched_at, created_at, updated_at) VALUES (1, 3, 'themoviedb', '500', 'search', 0.9, 'Heat', 12345, '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO media_title_names (media_title_id, connection_id, kind, name, name_normalized) VALUES (1, 3, 'alternate', 'Heat Wave', 'heat wave')");
        $this->exec("INSERT INTO runtime.metadataprovider_match_attempts (connection_id, media_title_id, inputs_hash, state, provider_id, score, attempted_at) VALUES (3, 1, 'an earlier matcher', 'accepted', '500', 0.9, '" . self::NOW . "')");
        $this->provider->searchAnswers['movie|Heat|1995'] = [
            new MetadataProviderCandidate('500', MediaKind::Movie, 'Heat', 'Heat', 1995, 'en'),
        ];
        $this->provider->titles['movie:500'] = FakeMetadataProviderTitles::title('500', MediaKind::Movie, 'Heat', 'en', 1995, ['tmdb' => '12345']);

        $stats = $this->sync([1], search: true);

        self::assertSame(1, $stats->notFound);
        self::assertSame([], $this->rows('SELECT provider_id FROM metadataprovider_titles'), 'A record whose links name another film is never the title\'s match.');
        self::assertSame([], $this->rows('SELECT name FROM media_title_names WHERE connection_id = 3'));
        self::assertSame(['not_found'], array_column($this->rows('SELECT state FROM runtime.metadataprovider_match_attempts'), 'state'));
        self::assertSame(0, $this->reviewCount([3]));
        self::assertSame([], $this->owed());

        $this->provider->fetched = [];
        $this->sync([1], search: true);
        self::assertSame([], $this->provider->fetched, 'The next pass asks nothing again.');
        self::assertSame([], $this->rows('SELECT provider_id FROM metadataprovider_titles'));
    }

    public function testAnEarlierSearchMatchWithItsAttemptLostIsDecidedByTheLinksAgain(): void
    {
        $this->provider->scheme = ExternalIdScheme::Tvdb;
        $this->title(1, '/movies/Heat (1995)', 'movie');
        $this->sonarr(1, ['tmdb_id' => 949, 'title' => 'Heat', 'year' => 1995]);
        $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, match_score, title, tmdb_id, fetched_at, created_at, updated_at) VALUES (1, 3, 'themoviedb', '500', 'search', 0.9, 'Heat', 12345, '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");
        $this->provider->searchAnswers['movie|Heat|1995'] = [
            new MetadataProviderCandidate('500', MediaKind::Movie, 'Heat', 'Heat', 1995, 'en'),
        ];
        $this->provider->titles['movie:500'] = FakeMetadataProviderTitles::title('500', MediaKind::Movie, 'Heat', 'en', 1995, ['tmdb' => '12345']);

        $this->sync([1], search: true);

        self::assertSame([], $this->rows('SELECT provider_id FROM metadataprovider_titles'), 'With runtime.db lost, the links still decide the match.');
    }

    public function testAnEarlierSearchMatchTheLinksStillPickStays(): void
    {
        $this->provider->scheme = ExternalIdScheme::Tvdb;
        $this->title(1, '/movies/Heat (1995)', 'movie');
        $this->sonarr(1, ['tmdb_id' => 949, 'imdb_id' => 'tt0113277', 'title' => 'Heat', 'year' => 1995]);
        $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, match_score, title, tmdb_id, fetched_at, created_at, updated_at) VALUES (1, 3, 'themoviedb', '600', 'search', 0.9, 'Heat', 949, '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO runtime.metadataprovider_match_attempts (connection_id, media_title_id, inputs_hash, state, provider_id, score, attempted_at) VALUES (3, 1, 'an earlier matcher', 'accepted', '600', 0.9, '" . self::NOW . "')");
        $this->provider->searchAnswers['movie|Heat|1995'] = [
            new MetadataProviderCandidate('600', MediaKind::Movie, 'Heat', 'Heat', 1995, 'en'),
        ];
        $this->provider->titles['movie:600'] = FakeMetadataProviderTitles::title('600', MediaKind::Movie, 'Heat', 'en', 1995, ['tmdb' => '949']);

        $stats = $this->sync([1], search: true);

        self::assertSame(1, $stats->accepted);
        self::assertSame('600', $this->row(1)['provider_id']);
        self::assertSame('search', $this->row(1)['match_kind']);
    }

    public function testAMovieWhoseManagerNameOrYearChangesIsDecidedAgain(): void
    {
        $this->provider->scheme = ExternalIdScheme::Tvdb;
        $this->title(1, '/movies/Bowie The Final Act (2025)', 'movie');
        $this->sonarr(1, ['tmdb_id' => 1571485, 'title' => 'Bowie: The Final Act', 'year' => 2025]);
        $this->provider->searchAnswers['movie|Bowie The Final Act|2025'] = [
            new MetadataProviderCandidate('372499', MediaKind::Movie, 'Bowie: The Final Act', 'Bowie: The Final Act', 2026, 'en'),
        ];
        $this->provider->titles['movie:372499'] = FakeMetadataProviderTitles::title('372499', MediaKind::Movie, 'Bowie: The Final Act', 'en', 2026, ['tmdb' => '']);
        self::assertSame(1, $this->sync([1], search: true)->notFound);

        $this->exec('UPDATE mediamanager_titles SET year = 2026 WHERE media_title_id = 1');
        $stats = $this->sync([1], search: true);

        self::assertSame(1, $stats->accepted, 'The year the verdict compared changed, so the title is searched again.');
        self::assertSame('372499', $this->row(1)['provider_id']);
    }

    public function testAMovieOnAProviderThatStandsOnItsTmdbIdIsStillDecidedByScore(): void
    {
        $this->title(1, '/movies/Heat (1995)', 'movie');
        $this->sonarr(1, ['imdb_id' => 'tt0113277']);
        $this->provider->searchAnswers['movie|Heat|1995'] = [
            new MetadataProviderCandidate('949', MediaKind::Movie, 'Heat', 'Heat', 1995, 'en'),
            new MetadataProviderCandidate('1', MediaKind::Movie, 'Heated', 'Heated', 1986, 'en'),
        ];
        $this->provider->titles['movie:949'] = FakeMetadataProviderTitles::title('949', MediaKind::Movie, 'Heat', 'en', 1995);
        $this->provider->titles['movie:1'] = FakeMetadataProviderTitles::title('1', MediaKind::Movie, 'Heated', 'en', 1986);

        $stats = $this->sync([1], search: true);

        self::assertSame(1, $stats->accepted);
        self::assertSame('949', $this->row(1)['provider_id']);
    }

    public function testThePassCountsTheMatchersSearchesAndReadsAsRequests(): void
    {
        $this->title(1, '/movies/Heat (1995)', 'movie');
        $this->title(2, '/movies/Nowhere Film (2001)', 'movie');
        $this->provider->searchAnswers['movie|Heat|1995'] = [
            new MetadataProviderCandidate('949', MediaKind::Movie, 'Heat', 'Heat', 1995, 'en'),
            new MetadataProviderCandidate('1', MediaKind::Movie, 'Heated', 'Heated', 1986, 'en'),
        ];
        $this->provider->titles['movie:949'] = FakeMetadataProviderTitles::title('949', MediaKind::Movie, 'Heat', 'en', 1995);
        $this->provider->titles['movie:1'] = FakeMetadataProviderTitles::title('1', MediaKind::Movie, 'Heated', 'en', 1986);

        $stats = $this->sync([1, 2], search: true);

        self::assertGreaterThan(2, count($this->provider->searched), 'The film found nowhere is searched again without its year and in its retried forms.');
        self::assertSame(count($this->provider->searched) + count($this->provider->fetched), $stats->requests, 'Every search, detail read and fetch the pass sent is counted.');
        self::assertStringContainsString(CountFormatter::withNoun($stats->requests, 'request', 'requests'), $stats->summary('TMDB'));
    }

    public function testThePassCountsEachConversionAsARequest(): void
    {
        $this->title(1, '/movies/Film', 'movie');
        $this->plex(1, ['imdb_id' => 'tt0113277']);
        $this->provider->conversions['movie:imdb:tt0113277'] = '949';
        $this->provider->titles['movie:949'] = FakeMetadataProviderTitles::title('949', MediaKind::Movie, 'Film', links: ['imdb' => 'tt0113277']);

        $stats = $this->sync([1]);

        self::assertSame(['movie:imdb:tt0113277'], $this->provider->converted);
        self::assertSame(2, $stats->requests, 'The conversion and the fetch.');
    }

    public function testAnotherAnchorsConversionAndFetchAreCountedAsRequests(): void
    {
        $this->provider->scheme = ExternalIdScheme::Tvdb;
        $this->title(1, '/movies/Kite (2014)', 'movie');
        $this->sonarr(1, ['tmdb_id' => 949]);
        $this->plex(1, ['tvdb_id' => 10]);
        $this->provider->titles['movie:10'] = FakeMetadataProviderTitles::title('10', MediaKind::Movie, 'Another Kite', links: ['tmdb' => '1']);
        $this->provider->conversions['movie:tmdb:949'] = '20';
        $this->provider->titles['movie:20'] = FakeMetadataProviderTitles::title('20', MediaKind::Movie, 'Kite', links: ['tmdb' => '949']);

        $stats = $this->sync([1]);

        self::assertSame('20', $this->row(1)['provider_id']);
        self::assertSame(3, $stats->requests, 'The first fetch, the conversion and the confirmed fetch.');
    }

    public function testAClosePairWaitsInReviewWithItsCandidatesAndWritesNoRow(): void
    {
        $this->title(1, '/tv/The Office (2005)');
        $this->provider->searchAnswers['series|The Office|2005'] = [
            new MetadataProviderCandidate('2316', MediaKind::Series, 'The Office', 'The Office', 2005, 'en', '/a.jpg', 'Dunder Mifflin.'),
            new MetadataProviderCandidate('9999', MediaKind::Series, 'The Office', 'The Office', 2005, 'en'),
        ];

        $stats = $this->sync([1], search: true);

        self::assertSame(1, $stats->review);
        self::assertSame([], $this->rows('SELECT * FROM metadataprovider_titles'));
        self::assertSame('review', $this->rows('SELECT state FROM runtime.metadataprovider_match_attempts')[0]['state']);
        $candidates = $this->rows('SELECT provider_id, poster_path, overview FROM runtime.metadataprovider_match_candidates ORDER BY rank');
        self::assertCount(2, $candidates);
        self::assertContains(['provider_id' => '2316', 'poster_path' => '/a.jpg', 'overview' => 'Dunder Mifflin.'], $candidates);
    }

    public function testATitleASourceIdentifiesAfterItWentToReviewLeavesReviewMatches(): void
    {
        $this->title(1, '/tv/The Office (2005)');
        $this->provider->searchAnswers['series|The Office|2005'] = [
            new MetadataProviderCandidate('2316', MediaKind::Series, 'The Office', 'The Office', 2005, 'en'),
            new MetadataProviderCandidate('9999', MediaKind::Series, 'The Office', 'The Office', 2005, 'en'),
        ];
        $this->sync([1], search: true);
        self::assertSame(1, $this->reviewCount([3]));

        $this->sonarr(1, ['tmdb_id' => 2316]);
        $this->provider->titles['series:2316'] = FakeMetadataProviderTitles::title('2316', MediaKind::Series, 'The Office', 'en', 2005);
        $this->sync([1], search: true);

        self::assertSame('2316', $this->row(1)['provider_id']);
        self::assertSame([], $this->rows('SELECT * FROM runtime.metadataprovider_match_attempts'), 'Sonarr names the id, so the attempt is forgotten.');
        self::assertSame([], $this->rows('SELECT * FROM runtime.metadataprovider_match_candidates'));
        self::assertSame(0, $this->reviewCount([3]));
    }

    public function testReviewMatchesCountsOnlyTheGivenConnectionsAndNoTitleTheyHoldAFetchedRowFor(): void
    {
        $this->title(1, '/tv/Waiting');
        $this->title(2, '/tv/Matched Earlier');
        $this->title(3, '/tv/On A Connection That Is Off');
        $this->exec("INSERT INTO runtime.metadataprovider_match_attempts (connection_id, media_title_id, inputs_hash, state, provider_id, attempted_at) VALUES (3, 1, 'h', 'review', '', '" . self::NOW . "'), (3, 2, 'h', 'review', '', '" . self::NOW . "'), (4, 3, 'h', 'review', '', '" . self::NOW . "')");
        $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, fetched_at, created_at, updated_at) VALUES (2, 3, 'themoviedb', '20', 'search', '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");
        $matches = new MetadataProviderMatchRepository($this->main, $this->logger, $this->factory);

        self::assertSame(1, $this->reviewCount([3]), 'A title an earlier search still anchors does not wait.');
        self::assertSame([1], array_column($matches->reviewPage(self::everyKind([3]), 10, 0)->getValue(), 'mediaTitleId'));
        self::assertSame(2, $this->reviewCount([3, 4]));
        self::assertSame(0, $this->reviewCount([]), 'With no usable connection, nothing waits.');
    }

    public function testAnUnchangedTitleIsNotSearchedTwiceAndAChangedFolderIsSearchedAgain(): void
    {
        $this->title(1, '/tv/Moone Boy (2012)');

        $this->sync([1], search: true);
        $this->sync([1], search: true);
        self::assertSame(['series|Moone Boy|2012', 'series|Moone Boy|'], $this->provider->searched, 'The second pass searches nothing.');

        $this->exec("UPDATE media_titles SET title_path = '/tv/Moone Boy (2013)' WHERE id = 1");
        $this->sync([1], search: true);
        self::assertContains('series|Moone Boy|2013', $this->provider->searched);
    }

    public function testEveryPassButTheRefreshSearches(): void
    {
        self::assertTrue(MetadataProviderPassKind::Changed->searches(), 'A plain scan fills in what it finds.');
        self::assertTrue(MetadataProviderPassKind::Missing->searches());
        self::assertTrue(MetadataProviderPassKind::Every->searches());
        self::assertFalse(MetadataProviderPassKind::Refresh->searches());
    }

    public function testAPlainScanSearchesATitleItFoundWithNoId(): void
    {
        $this->title(1, '/movies/Heat (1995)', 'movie');
        $this->provider->searchAnswers['movie|Heat|1995'] = [new MetadataProviderCandidate('949', MediaKind::Movie, 'Heat', 'Heat', 1995, 'en')];
        $this->provider->titles['movie:949'] = FakeMetadataProviderTitles::title('949', MediaKind::Movie, 'Heat', 'en', 1995);

        $stats = $this->sync([1], search: MetadataProviderPassKind::Changed->searches(), found: [1]);

        self::assertSame(1, $stats->accepted);
        self::assertSame('949', $this->row(1)['provider_id']);
        self::assertSame([], $this->owed());
    }

    public function testADetailReadThatGotNoAnswerLeavesTheTitleOwedWithNoAttempt(): void
    {
        $this->title(1, '/movies/Heat (1995)', 'movie');
        $this->provider->searchAnswers['movie|Heat|1995'] = [new MetadataProviderCandidate('949', MediaKind::Movie, 'Heat', 'Heat', 1995, 'en')];
        $this->provider->failures['movie:949'] = MetadataProviderFailure::Unreachable;

        $stats = $this->sync([1], search: true, found: [1]);

        self::assertSame(0, $stats->accepted);
        self::assertSame(0, $stats->searched, 'A verdict scored without its details is no verdict.');
        self::assertSame([], $this->rows('SELECT * FROM runtime.metadataprovider_match_attempts'));
        self::assertSame([1], $this->owed(), 'The next pass searches it again.');
    }

    public function testATitleThePassDoesNotSearchStaysOwed(): void
    {
        $this->title(1, '/tv/Moone Boy (2012)');
        $this->exec("INSERT INTO owed_provider_fetches (connection_id, media_title_id, owed_at) VALUES (3, 1, '" . self::NOW . "')");

        $stats = $this->sync([]);

        self::assertSame([], $this->provider->searched);
        self::assertSame(1, $stats->withoutId);
        self::assertSame([1], $this->owed(), 'Only a pass that searches answers for a title no source names.');
    }

    public function testACoveredPathIsNotSearchedWhileItsMediaManagerHasNotAnswered(): void
    {
        $this->title(1, '/tv/Moone Boy (2012)');
        $this->libraryPath = new LibraryPath('/tv', 'tv', 1, 'sonarr-1', false);
        $this->registryConnections = [new Connection('sonarr-1', 'Sonarr', 'sonarr', true, 'localhost', 8989, false, '', 'key', '')];

        $stats = $this->sync([1], search: true, found: [1]);
        self::assertSame([], $this->provider->searched);
        self::assertSame(1, $stats->waiting);
        self::assertSame([1], $this->owed(), 'A title waiting on a source is owed its search.');

        $this->exec("INSERT INTO mediamanager_title_absences (media_title_id, probed_at) VALUES (1, '" . self::NOW . "')");
        $this->sync([], search: true);
        self::assertSame('series|Moone Boy|2012', $this->provider->searched[0] ?? null, 'A probe that found nothing is the answer, and the owed title is searched.');
        self::assertSame([], $this->owed());
    }

    public function testAMediaServerWhoseLibrariesDoNotHoldTheTitleIsNotWaitedOn(): void
    {
        $this->title(1, '/tv/Moone Boy (2012)');
        $this->libraryPath = new LibraryPath('/tv', 'tv', 1, null, false, mediaServers: ['plex-2']);
        $this->registryConnections = [new Connection('plex-2', 'Plex', 'plex', true, 'localhost', 32400, false, '', 'key', '')];

        $this->serverFolders = ['plex-2' => ['/tv/Anime']];
        $this->sync([1], search: true, found: [1]);
        self::assertSame(['series|Moone Boy|2012', 'series|Moone Boy|'], $this->provider->searched, 'Plex holds another folder of the path, so it never answers for this title.');

        $this->exec('DELETE FROM runtime.metadataprovider_match_attempts');
        $this->provider->searched = [];
        $this->serverFolders = ['plex-2' => ['/tv']];
        $stats = $this->sync([1], search: true, found: [1]);
        self::assertSame([], $this->provider->searched);
        self::assertSame(1, $stats->waiting);

        $this->serverFolders = ['plex-2' => null];
        $stats = $this->sync([1], search: true, found: [1]);
        self::assertSame(1, $stats->waiting, 'A server that cannot say which folders it holds is waited on.');
    }

    /**
     * SF4. A server that scanned its library twice without listing a title's changed file has
     * answered that it does not hold the title, so the title no longer waits on it and is
     * searched.
     */
    public function testATitleAServerAnsweredItDoesNotHoldIsSearched(): void
    {
        $this->title(1, '/tv/Moone Boy (2012)');
        $this->libraryPath = new LibraryPath('/tv', 'tv', 1, null, false, mediaServers: ['plex-2']);
        $this->registryConnections = [new Connection('plex-2', 'Plex', 'plex', true, 'localhost', 32400, false, '', 'key', '')];
        $this->serverFolders = ['plex-2' => ['/tv']];
        self::assertSame(1, $this->sync([1], search: true, found: [1])->waiting);

        $this->exec("INSERT INTO runtime.mediaserver_title_absences (connection_id, media_title_id, answered_at) VALUES (2, 1, '" . self::NOW . "')");
        $stats = $this->sync([1], search: true, found: [1]);

        self::assertSame(0, $stats->waiting);
        self::assertContains('series|Moone Boy|2012', $this->provider->searched);
    }

    /**
     * A new series Plex has not listed yet waits on Plex and is owed. A later plain scan that
     * finds nothing new reads Plex once its library has scanned, and the provider pass of that
     * same scan fetches the series by the ids Plex wrote, with no search.
     */
    public function testATitleWaitingOnAServerIsFetchedByItsIdsOnTheScanThatReadsTheServer(): void
    {
        $this->title(1, '/tv/Moone Boy (2012)');
        $this->libraryPath = new LibraryPath('/tv', 'tv', 1, null, false, mediaServers: ['plex-2']);
        $this->registryConnections = [new Connection('plex-2', 'Plex', 'plex', true, 'localhost', 32400, false, '', 'key', '')];
        $this->serverFolders = ['plex-2' => ['/tv']];

        $stats = $this->sync([1], search: true, found: [1]);
        self::assertSame(1, $stats->waiting);
        self::assertSame([1], $this->owed());

        $this->plex(1, ['tmdb_id' => 10]);
        $this->provider->titles['series:10'] = FakeMetadataProviderTitles::title('10', MediaKind::Series, 'Moone Boy');
        $this->sync([], search: true);

        self::assertSame(['series:10'], $this->provider->fetched);
        self::assertSame([], $this->provider->searched);
        self::assertSame([], $this->owed());
    }

    public function testATitleMarkedNotOnTheProviderIsSearchedOnlyOnceItsFolderChanges(): void
    {
        $this->title(1, '/movies/Home Video (2001)', 'movie');
        $this->exec("INSERT INTO metadataprovider_title_choices (media_title_id, service, not_on_provider_at, not_on_provider_folder) VALUES (1, 'themoviedb', '" . self::NOW . "', 'Home Video (2001)')");

        $stats = $this->sync([1], search: true);
        self::assertSame([], $this->provider->searched);
        self::assertSame(1, $stats->notOnProvider);

        $this->exec("UPDATE media_titles SET title_path = '/movies/Home Video (2002)' WHERE id = 1");
        $this->sync([1], search: true);
        self::assertContains('movie|Home Video|2002', $this->provider->searched);
    }

    /**
     * @return iterable<string, array{string, string, \Closure(self): void}>
     */
    public static function sourcesNamingAnId(): iterable
    {
        yield 'Sonarr' => ['series', '/tv/Heat', static fn(self $test) => $test->sonarr(1, ['tmdb_id' => 10])];
        yield 'Radarr' => ['movie', '/movies/Heat (1995)', static function (self $test): void {
            $test->exec("INSERT INTO connections (id, config_key, name, type) VALUES (4, 'radarr-4', 'Radarr', 'radarr')");
            $test->satellite('mediamanager_titles', 1, 4, 'radarr', ['tmdb_id' => 10, 'title' => 'Heat', 'year' => 1995]);
        }];
        yield 'an NFO file' => ['movie', '/movies/Heat (1995)', static fn(self $test) => $test->nfo(1, ['tmdb_id' => 10])];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('sourcesNamingAnId')]
    public function testATitleMarkedNotOnTheProviderIsNotFetchedForAnIdASourceNames(string $kind, string $path, \Closure $source): void
    {
        $this->title(1, $path, $kind);
        $source($this);
        $this->provider->titles[$kind . ':10'] = FakeMetadataProviderTitles::title('10', MediaKind::from($kind), 'Heat');
        $this->sync([1]);
        self::assertSame([$kind . ':10'], $this->provider->fetched, 'The source anchors the title before the decision.');
        $this->exec("INSERT INTO metadataprovider_title_choices (media_title_id, service, not_on_provider_at, not_on_provider_folder) VALUES (1, 'themoviedb', '" . self::NOW . "', '" . basename($path) . "')");

        $stats = $this->sync([1], forceFetch: true, search: true);

        self::assertSame([$kind . ':10'], $this->provider->fetched, 'Nothing is fetched once a person marked the title as not on the provider.');
        self::assertSame([], $this->rows('SELECT provider_id FROM metadataprovider_titles WHERE media_title_id = 1'), 'The row the source fetched before the decision goes.');
        self::assertSame(1, $stats->notOnProvider);
        self::assertSame([], $this->owed());
    }

    public function testAFailedFetchIsAskedAgainAndAnUnchangedFetchedTitleIsNot(): void
    {
        $this->title(1, '/tv/Show');
        $this->sonarr(1, ['tmdb_id' => 10]);
        $this->provider->failures['series:10'] = MetadataProviderFailure::Unreachable;

        $first = $this->sync([1]);
        self::assertSame(1, $first->failed);
        self::assertNotNull($this->row(1)['failed_at']);

        unset($this->provider->failures['series:10']);
        $this->provider->titles['series:10'] = FakeMetadataProviderTitles::title('10', MediaKind::Series, 'Show');
        $this->sync([1]);
        $this->sync([1]);

        self::assertNull($this->row(1)['failed_at']);
        self::assertSame(['series:10', 'series:10'], $this->provider->fetched);
    }

    /**
     * The sixth purge's provider lanes counted 264 failed titles and named none of them. Each one
     * is named in the task log with its folder, the id that was asked, and the reason, and the
     * pass writes one warning that counts them, so the Events page shows one row per pass.
     */
    public function testEachTitleThePassCouldNotLookUpIsNamedInTheTaskLogAndThePassWarnsOnce(): void
    {
        $this->logger = $spy = new SpyLogger();
        foreach ([1 => '/movies/Fight Club (1999)', 2 => '/movies/Gone (2001)', 3 => '/movies/Broken (2002)', 4 => '/movies/Away (2003)'] as $id => $path) {
            $this->title($id, $path, 'movie');
        }
        $this->confirmed([1 => '550', 2 => '551', 3 => '552']);
        $this->plex(4, ['imdb_id' => 'tt0000004']);
        $this->provider->titles['movie:550'] = FakeMetadataProviderTitles::title('550', MediaKind::Movie, 'Fight Club');
        $this->provider->failures['movie:552'] = MetadataProviderFailure::BadAnswer;
        $this->provider->conversionFailures['movie:imdb:tt0000004'] = MetadataProviderFailure::BadAnswer;

        $stats = $this->sync([1, 2, 3, 4], found: [1, 2, 3, 4]);

        self::assertSame(3, $stats->failed);
        $lines = $spy->messagesAt(LogLevel::Verbose);
        sort($lines);
        self::assertCount(3, $lines, implode("\n", $lines));
        self::assertStringStartsWith('TMDB could not look up the title in the folder "/movies/Away (2003)" under the IMDb ID tt0000004, because TMDB gave an answer Tabularr cannot read', $lines[0]);
        self::assertStringEndsWith('(The fake provider answered BadAnswer). It stays owed, so a later scan asks for it again after a wait, until TMDB has failed it 4 times.', $lines[0]);
        self::assertStringStartsWith('TMDB could not look up the title in the folder "/movies/Broken (2002)" under the TMDB ID 552, because TMDB gave an answer Tabularr cannot read', $lines[1]);
        self::assertStringStartsWith('TMDB could not look up the title in the folder "/movies/Gone (2001)" under the TMDB ID 551, because TMDB holds nothing under that ID.', $lines[2]);
        self::assertStringEndsWith(NameMark::fromStars('A plain scan does not ask for it again, but *Scan & Update* does.'), $lines[2]);
        $warnings = $spy->messagesAt(LogLevel::Warning);
        self::assertCount(1, $warnings, implode("\n", $warnings));
        self::assertStringStartsWith('TMDB could not look up 3 titles in this pass: "/movies/Away (2003)" (an answer Tabularr cannot read), "/movies/Gone (2001)" (not found), and "/movies/Broken (2002)" (an answer Tabularr cannot read).', $warnings[0]);
    }

    /**
     * A provider that answers every title with a server error ends the pass after the registry's run
     * of them, and the titles it failed in that run stay owed with no failure counted, as the titles
     * the pass never asked do, because the provider failed rather than any title.
     */
    public function testARunOfServerErrorsThatEndsThePassCountsAFailureAgainstNoTitle(): void
    {
        $titles = range(1, 30);
        $confirmed = [];
        foreach ($titles as $id) {
            $this->title($id, sprintf('/movies/Film %02d (2001)', $id), 'movie');
            $confirmed[$id] = (string) (700 + $id);
            $this->provider->failures['movie:' . (700 + $id)] = MetadataProviderFailure::BadAnswer;
        }
        $this->confirmed($confirmed);

        $stats = $this->sync($titles, found: $titles);

        self::assertSame(MetadataProviderFailure::Unreachable, $stats->endedBy);
        self::assertSame($titles, $this->owed());
        self::assertSame([0], array_values(array_unique(array_map($this->failures(...), $titles))), 'No title counts a failure.');
    }

    /** A run of server errors that an answer breaks counts a failure against each title it failed. */
    public function testARunOfServerErrorsThatAnAnswerBreaksCountsItsFailures(): void
    {
        foreach ([1 => '801', 2 => '802', 3 => '803'] as $id => $providerId) {
            $this->title($id, "/movies/Film {$id} (2001)", 'movie');
        }
        $this->confirmed([1 => '801', 2 => '802', 3 => '803']);
        $this->provider->failures['movie:801'] = MetadataProviderFailure::BadAnswer;
        $this->provider->failures['movie:802'] = MetadataProviderFailure::BadAnswer;
        $this->provider->titles['movie:803'] = FakeMetadataProviderTitles::title('803', MediaKind::Movie, 'Film 3');

        $stats = $this->sync([1, 2, 3], found: [1, 2, 3]);

        self::assertNull($stats->endedBy);
        self::assertSame([1, 1], [$this->failures(1), $this->failures(2)]);
    }

    /** A conversion that fails while the pass tries a title's other ids ends that search, and fetches nothing under it. */
    public function testAFailedConversionAmongATitlesOtherIdsEndsTheirSearch(): void
    {
        $this->title(1, '/movies/Gone (2001)', 'movie');
        $this->sonarr(1, ['tmdb_id' => 551]);
        $this->plex(1, ['imdb_id' => 'tt0000001']);
        $this->provider->conversionFailures['movie:imdb:tt0000001'] = MetadataProviderFailure::BadAnswer;

        $this->sync([1], found: [1]);

        self::assertSame(['movie:551'], $this->provider->fetched);
        self::assertSame(['movie:imdb:tt0000001'], $this->provider->converted);
    }

    public function testThePassWarningNamesTheFirstFiveTitlesAndCountsTheRest(): void
    {
        $this->logger = $spy = new SpyLogger();
        $confirmed = [];
        for ($id = 1; $id <= 7; $id++) {
            $this->title($id, '/movies/Gone ' . $id, 'movie');
            $confirmed[$id] = (string) (600 + $id);
        }
        $this->confirmed($confirmed);

        $this->sync(array_keys($confirmed));

        $warnings = $spy->messagesAt(LogLevel::Warning);
        self::assertCount(1, $warnings);
        self::assertStringContainsString('could not look up 7 titles in this pass: "/movies/Gone 1" (not found), ', $warnings[0]);
        self::assertStringContainsString('"/movies/Gone 5" (not found), and 2 more.', $warnings[0]);
        self::assertStringNotContainsString('Gone 6', $warnings[0]);
        self::assertCount(7, $spy->messagesAt(LogLevel::Verbose), 'The task log names every one.');
    }

    public function testAPassWithNoFailureWritesNoWarning(): void
    {
        $this->logger = $spy = new SpyLogger();
        $this->title(1, '/movies/Fight Club (1999)', 'movie');
        $this->confirmed([1 => '550']);
        $this->provider->titles['movie:550'] = FakeMetadataProviderTitles::title('550', MediaKind::Movie, 'Fight Club');

        $this->sync([1]);

        self::assertSame([], $spy->messagesAt(LogLevel::Warning));
        self::assertSame([], $spy->messagesAt(LogLevel::Verbose));
    }

    /**
     * TMDB's recorded answer for a movie, and the 404, the 500, and the missing answer its client
     * turns into failures, replayed through the real adapter. A title the provider holds nothing
     * under is settled, so a plain scan does not ask again and Scan & Update does. A title whose
     * answer could not be read, or that got none, stays owed even when the pass did not find it,
     * so a plain scan asks again: at once after no answer, and after a wait after a bad answer.
     */
    public function testANotFoundAnswerIsSettledAndAPassingFailureIsAskedAgainByTheNextPlainScan(): void
    {
        $this->logger = $spy = new SpyLogger();
        $this->apiKey = 'aaaa.bbbb.cccc';
        $http = new ReplayHttpClient(ContractFixtureLibrary::replayable(TmdbModule::TYPE));
        $clock = new RecordingSleeper();
        $this->provider->answering = new TmdbTitles(new TmdbClient($http, new MetadataProviderRequests(new MetadataProviderRateLimiters($clock->now(...), $clock->sleep(...)), new SpyLogger()), new TmdbAddress(null, ContractFixtureLibrary::baseUrl(TmdbModule::TYPE))));
        foreach ([1 => '/movies/Fight Club (1999)', 2 => '/movies/Gone (2001)', 3 => '/movies/Broken (2002)', 4 => '/movies/Away (2003)'] as $id => $path) {
            $this->title($id, $path, 'movie');
        }
        $this->confirmed([1 => '550', 2 => '551', 3 => '552', 4 => '553']);
        self::cannedMovie($http, '551', 404, '{"success":false,"status_code":34,"status_message":"The resource you requested could not be found."}');
        self::cannedMovie($http, '552', 500, '{"success":false,"status_code":11,"status_message":"Internal error."}');
        self::cannedMovie($http, '553', 0);

        // The first scan finds three titles, and only the recorded one is fetched.
        $first = $this->sync([1, 2, 3], found: [1, 2, 3]);
        self::assertSame([1, 2], [$first->fetched, $first->failed]);
        self::assertSame('550', $this->row(1)['provider_id']);
        self::assertSame([3], $this->owed(), 'The bad answer stays owed and the not found answer is settled.');
        self::assertSame(1, $this->failures(3));
        self::assertNotNull($this->row(2)['failed_at']);
        self::assertSame(['TMDB could not look up 2 titles in this pass: "/movies/Gone (2001)" (not found) and "/movies/Broken (2002)" (an answer Tabularr cannot read). The task log names each title with the ID that was asked and whether a later scan asks for it again.'], $spy->messagesAt(LogLevel::Warning), 'The 500 draws no warning of its own beside the pass warning.');
        self::assertContains('TMDB could not look up the title in the folder "/movies/Broken (2002)" under the TMDB ID 552, because TMDB gave an answer Tabularr cannot read (TMDB answered /movie/552 with HTTP 500 and an error). It stays owed, so a later scan asks for it again after a wait, until TMDB has failed it 4 times.', $spy->messagesAt(LogLevel::Verbose));

        // The next plain scan finds nothing changed: the bad answer waits, and nothing else is asked.
        $this->provider->fetched = [];
        $this->sync([], found: []);
        self::assertSame([], $this->provider->fetched);

        // After the wait, a plain scan asks for the bad answer again, and never for the not found one.
        $this->exec("UPDATE owed_provider_fetches SET next_try_at = '2000-01-01 00:00:00'");
        $this->sync([], found: []);
        $this->sync([], found: []);
        self::assertSame(['movie:552'], $this->provider->fetched);
        self::assertSame(2, $this->failures(3));

        // Scan & Update asks for every title whose last fetch failed, the not found one too.
        $this->provider->fetched = [];
        $this->exec("UPDATE owed_provider_fetches SET next_try_at = '2000-01-01 00:00:00'");
        $this->sync([1, 2, 3], found: []);
        self::assertSame(['movie:551', 'movie:552'], $this->provider->fetched);

        // A Scan & Update that did not find the titles still leaves those with no answer or a bad one owed.
        $this->exec('DELETE FROM owed_provider_fetches');
        $this->provider->fetched = [];
        $this->sync([3, 4], found: []);
        self::assertSame([3, 4], $this->owed(), 'A title that got no answer or a bad one stays owed.');
        $this->exec("UPDATE owed_provider_fetches SET next_try_at = '2000-01-01 00:00:00'");
        $this->provider->fetched = [];
        $this->sync([], found: []);
        self::assertContains('movie:553', $this->provider->fetched, 'The next plain scan asks again.');
        self::assertSame([], $http->unmatchedRequests());
    }

    /** Answers TMDB's movie request for the id with the status, with and without credits. */
    private static function cannedMovie(ReplayHttpClient $http, string $id, int $status, string $body = ''): void
    {
        foreach ([false, true] as $credits) {
            $http->canned('GET', ContractFixtureLibrary::baseUrl(TmdbModule::TYPE) . '/movie/' . $id . '?' . http_build_query(['append_to_response' => TmdbTitleMapper::appendsFor(MediaKind::Movie, $credits), 'language' => 'en-US']), $status, $body);
        }
    }

    /** @param array<int, string> $ids A person's confirmed TMDB id of each title. */
    private function confirmed(array $ids): void
    {
        foreach ($ids as $titleId => $providerId) {
            $this->exec("INSERT INTO metadataprovider_title_choices (media_title_id, service, provider_id, confirmed_at) VALUES ({$titleId}, 'themoviedb', '{$providerId}', '" . self::NOW . "')");
        }
    }

    public function testAConfirmedMatchTheProviderAnswersItNoLongerHoldsIsKeptAndRecordedAsGone(): void
    {
        $this->title(1, '/movies/Heat (1995)', 'movie');
        $this->confirmed([1 => '949']);
        $this->provider->failures['movie:949'] = MetadataProviderFailure::NotFound;

        $this->sync([1], search: true);

        self::assertSame('user', $this->row(1)['match_kind'], 'The match a person confirmed stands.');
        self::assertSame('949', $this->row(1)['provider_id']);
        self::assertSame([], $this->provider->searched, 'Nothing replaces it by itself.');
        self::assertSame(['movie:tmdb:949'], array_column($this->rows('SELECT conversion_key FROM runtime.metadataprovider_conversion_absences'), 'conversion_key'));

        unset($this->provider->failures['movie:949']);
        $this->provider->titles['movie:949'] = FakeMetadataProviderTitles::title('949', MediaKind::Movie, 'Heat');
        $this->exec("UPDATE runtime.metadataprovider_conversion_absences SET asked_at = '2000-01-01 00:00:00'");
        $this->sync([1]);

        self::assertSame([], $this->rows('SELECT * FROM runtime.metadataprovider_conversion_absences'), 'A record the provider answers for again is no longer gone.');
    }

    /** @return iterable<string, array{MetadataProviderFailure}> */
    public static function failuresThatAreNoAnswer(): iterable
    {
        yield 'unreachable' => [MetadataProviderFailure::Unreachable];
        yield 'key refused' => [MetadataProviderFailure::KeyRefused];
        yield 'rate limited' => [MetadataProviderFailure::RateLimited];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('failuresThatAreNoAnswer')]
    public function testAConfirmedMatchWhoseFetchGotNoAnswerIsNotRecordedAsGone(MetadataProviderFailure $failure): void
    {
        $this->title(1, '/movies/Heat (1995)', 'movie');
        $this->confirmed([1 => '949']);
        $this->provider->failures['movie:949'] = $failure;

        $this->sync([1]);

        self::assertSame([], $this->rows('SELECT * FROM runtime.metadataprovider_conversion_absences'));
    }

    public function testAForcedPassFetchesATitleWhoseRowIsCurrent(): void
    {
        $this->title(1, '/tv/Show');
        $this->sonarr(1, ['tmdb_id' => 10]);
        $this->provider->titles['series:10'] = FakeMetadataProviderTitles::title('10', MediaKind::Series, 'Show');

        $this->sync([1]);
        $this->sync([1], forceFetch: true);

        self::assertSame(['series:10', 'series:10'], $this->provider->fetched);
    }

    public function testARefetchOfTheSameAnswerIsNoChangeAndADifferentAnswerIs(): void
    {
        $this->title(1, '/movies/Heat {tmdb-949}', 'movie');
        $this->title(2, '/movies/Ronin {tmdb-8195}', 'movie');
        $this->provider->titles['movie:949'] = FakeMetadataProviderTitles::title('949', MediaKind::Movie, 'Heat', 'en', 1995);
        $this->provider->titles['movie:8195'] = FakeMetadataProviderTitles::title('8195', MediaKind::Movie, 'Ronin', 'en', 1998);

        self::assertSame(2, $this->sync([1, 2])->changed(), 'A first answer is a change.');

        $same = $this->sync([1, 2], forceFetch: true);
        self::assertSame(2, $same->fetched);
        self::assertSame(0, $same->changed(), 'The same answers fetched again change nothing.');

        $this->provider->titles['movie:8195'] = FakeMetadataProviderTitles::title('8195', MediaKind::Movie, 'Ronin', 'fr', 1998);
        self::assertSame(1, $this->sync([1, 2], forceFetch: true)->changed(), 'Only the title whose answer differs changed.');
    }

    public function testASeriesWhoseOnlyNewDataIsAnEpisodeChanged(): void
    {
        $this->title(1, '/tv/Show');
        $this->sonarr(1, ['tmdb_id' => 10, 'episode_order' => 'dvd', 'episode_order_name' => 'DVD Order']);
        $this->provider->titles['series:10'] = self::seriesWithOrders('10');
        $this->episodes->episodes['10|dvd|g-dvd'] = [FakeMetadataProviderEpisodes::episode(1, 1, 'Serenity')];

        self::assertSame(1, $this->sync([1])->changed());
        self::assertSame(0, $this->sync([1], forceFetch: true)->changed(), 'The same title and episodes change nothing.');

        $this->episodes->episodes['10|dvd|g-dvd'][] = FakeMetadataProviderEpisodes::episode(1, 2, 'The Train Job');
        self::assertSame(1, $this->sync([1], forceFetch: true)->changed(), 'A new episode is a change.');
    }

    public function testTwoTitlesHoldingOneProviderIdAreFetchedOnceAndBothWritten(): void
    {
        $this->title(1, '/tv/Show');
        $this->title(2, '/tv2/Show');
        $this->sonarr(1, ['tmdb_id' => 10]);
        $this->sonarr(2, ['tmdb_id' => 10]);
        $this->provider->titles['series:10'] = FakeMetadataProviderTitles::title('10', MediaKind::Series, 'Show');

        $stats = $this->sync([1, 2]);

        self::assertSame(['series:10'], $this->provider->fetched);
        self::assertSame([1, 2], $stats->writtenTitleIds());
        self::assertSame('Show', $this->row(2)['title']);
    }

    /**
     * Title 1 has no credits, so its request asks for them and they are written as the
     * provider's. Title 2 holds a Plex credit, so its request asks for none and it keeps Plex's.
     */
    public function testCreditsAreAskedAndWrittenOnlyForATitleNoOtherSourceCredits(): void
    {
        $this->title(1, '/tv/One');
        $this->title(2, '/tv/Two');
        $this->sonarr(1, ['tmdb_id' => 10]);
        $this->sonarr(2, ['tmdb_id' => 20]);
        $this->exec("INSERT INTO people (id, name, mediaserver_person_key, created_at, updated_at) VALUES (7, 'Plex Actor', 'plex-7', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO media_title_people (media_title_id, person_id, role_kind, sort_order, created_at, updated_at) VALUES (2, 7, 'actor', 0, '" . self::NOW . "', '" . self::NOW . "')");
        $credits = [new MetadataProviderCredit('81', 'Provider Actor', 'actor', 'Lead', '/actor.jpg')];
        $this->provider->titles['series:10'] = new MetadataProviderTitle('10', MediaKind::Series, 'One', 'One', 2020, 'en', posterPath: '/one.jpg', credits: $credits, bannerPath: '/one-banner.jpg');
        $this->provider->titles['series:20'] = new MetadataProviderTitle('20', MediaKind::Series, 'Two', 'Two', 2020, 'en', credits: $credits);

        $this->sync([1, 2]);

        self::assertSame(['series:10'], $this->provider->creditRequests);
        self::assertSame(
            [['media_title_id' => 1, 'name' => 'Provider Actor', 'character_name' => 'Lead', 'provider_connection_id' => 3, 'provider_photo_path' => '/actor.jpg'],
                ['media_title_id' => 2, 'name' => 'Plex Actor', 'character_name' => null, 'provider_connection_id' => null, 'provider_photo_path' => null]],
            $this->rows('SELECT m.media_title_id, p.name, m.character_name, m.provider_connection_id, m.provider_photo_path FROM media_title_people m JOIN people p ON p.id = m.person_id ORDER BY m.media_title_id'),
        );
        self::assertSame(['/one.jpg', '/one-banner.jpg'], [$this->row(1)['poster_path'], $this->row(1)['banner_path']]);
        self::assertSame(ArtworkFlags::POSTER | ArtworkFlags::BANNER, $this->row(1)['artwork_flags']);
        self::assertSame(0, $this->row(2)['artwork_flags']);
    }

    /**
     * A connection that keeps Detailed writes the title's releases, gives its other names their
     * country and type, and adds its creators to the credits it takes. Once it keeps Standard, its
     * next fetch empties the rows, keeps the names plain, and credits the cast alone.
     */
    public function testADetailedConnectionKeepsTheDetailedRowsAndAStandardFetchEmptiesThem(): void
    {
        $this->title(1, '/movies/One');
        $this->sonarr(1, ['tmdb_id' => 10]);
        $credits = [new MetadataProviderCredit('81', 'Provider Actor', 'actor', 'Lead', '/actor.jpg')];
        $details = new MetadataProviderTitleDetails(
            releases: [new ProviderRelease('US', '1999-10-15', ReleaseType::Theatrical, '', 'R')],
            otherNames: [new TitleName(TitleNameKind::Alternate, 'Alt Name', null, 'AR,MX', 'working title')],
            people: [new MetadataProviderCredit('90', 'A Creator', DetailRole::Creator->value, '', '')],
        );
        $this->provider->titles['series:10'] = new MetadataProviderTitle('10', MediaKind::Series, 'One', 'One', 2020, 'en', alternateTitles: ['Alt Name'], credits: $credits, details: $details);
        $this->detailsKept = DetailsKept::Detailed;

        $this->sync([1]);

        self::assertSame(['US'], array_column($this->rows('SELECT country FROM metadataprovider_releases'), 'country'));
        self::assertSame([['name' => 'Alt Name', 'country' => 'AR,MX', 'name_kind' => 'working title']], $this->rows('SELECT name, country, name_kind FROM media_title_names WHERE connection_id = 3'));
        self::assertSame(['actor Provider Actor', 'creator A Creator'], array_column($this->rows("SELECT m.role_kind || ' ' || p.name AS credit FROM media_title_people m JOIN people p ON p.id = m.person_id ORDER BY m.role_kind"), 'credit'));

        $this->detailsKept = DetailsKept::Standard;
        $this->sync([1], forceFetch: true);

        self::assertSame([], $this->rows('SELECT country FROM metadataprovider_releases'));
        self::assertSame([['name' => 'Alt Name', 'country' => null, 'name_kind' => null]], $this->rows('SELECT name, country, name_kind FROM media_title_names WHERE connection_id = 3'));
        self::assertSame(['actor Provider Actor'], array_column($this->rows("SELECT m.role_kind || ' ' || p.name AS credit FROM media_title_people m JOIN people p ON p.id = m.person_id ORDER BY m.role_kind"), 'credit'));
    }

    /**
     * A title whose current answer asked no credits, because a media server cast stood, is
     * fetched again with credits once the merge owes it them. A plain debt of a current answer
     * fetches nothing.
     */
    public function testATitleOwedCreditsIsFetchedWithThemThoughItsAnswerIsCurrent(): void
    {
        $this->title(2, '/tv/Two');
        $this->sonarr(2, ['tmdb_id' => 20]);
        $this->exec("INSERT INTO people (id, name, mediaserver_person_key, created_at, updated_at) VALUES (7, 'Plex Actor', 'plex-7', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO media_title_people (media_title_id, person_id, role_kind, sort_order, created_at, updated_at) VALUES (2, 7, 'actor', 0, '" . self::NOW . "', '" . self::NOW . "')");
        $credits = [new MetadataProviderCredit('81', 'Provider Actor', 'actor', 'Lead', '/actor.jpg')];
        $this->provider->titles['series:20'] = new MetadataProviderTitle('20', MediaKind::Series, 'Two', 'Two', 2020, 'en', credits: $credits);
        $this->sync([2]);
        self::assertSame([], $this->provider->creditRequests);
        $this->exec('DELETE FROM media_title_people');

        $this->exec("INSERT INTO owed_provider_fetches (connection_id, media_title_id, owed_at) VALUES (3, 2, '" . self::NOW . "')");
        $this->sync([]);
        self::assertSame(['series:20'], $this->provider->fetched, 'A plain debt of a current answer fetches nothing.');

        $this->exec("INSERT INTO owed_provider_fetches (connection_id, media_title_id, owed_at, credits) VALUES (3, 2, '" . self::NOW . "', 1)");
        $this->sync([]);

        self::assertSame(['series:20'], $this->provider->creditRequests);
        self::assertSame(['Provider Actor'], array_column($this->rows('SELECT p.name FROM media_title_people m JOIN people p ON p.id = m.person_id'), 'name'));
        self::assertSame([], $this->owed());
    }

    public function testAPassWithNothingChangedAndNothingOwedMakesNoProviderCall(): void
    {
        $this->title(1, '/tv/Show');
        $this->sonarr(1, ['tmdb_id' => 10]);

        $stats = $this->sync([]);

        self::assertSame(0, $stats->titles);
        self::assertSame([], $this->provider->fetched);
        self::assertSame([], $this->provider->converted);
    }

    public function testAnOwedTitleIsFetchedAndItsRowSettled(): void
    {
        $this->title(1, '/tv/Show');
        $this->sonarr(1, ['tmdb_id' => 10]);
        $this->exec("INSERT INTO owed_provider_fetches (connection_id, media_title_id, owed_at) VALUES (3, 1, '" . self::NOW . "')");
        $this->provider->titles['series:10'] = FakeMetadataProviderTitles::title('10', MediaKind::Series, 'Show');

        $this->sync([]);

        self::assertSame(['series:10'], $this->provider->fetched);
        self::assertSame([], $this->rows('SELECT * FROM owed_provider_fetches'));
    }

    /**
     * A provider turned on for a large library owes it every title, and a plain scan's pass takes
     * only the oldest of them up to the bound, so the scan ends in minutes, and the rest stay owed
     * for the next scans or for Get Latest, whose pass covers every title and takes them all.
     */
    public function testAScanPassThatDoesNotFetchEveryTitleTakesABoundedShareOfTheOwedList(): void
    {
        $bound = SettingsRegistry::METADATA_PROVIDER_OWED_TITLES_PER_PASS;
        for ($id = 1; $id <= $bound + 2; $id++) {
            $this->title($id, '/tv/Show ' . $id);
            $this->sonarr($id, ['tmdb_id' => 10_000 + $id]);
            $owedAt = $id > $bound ? '2026-12-03 12:00:00' : self::NOW;
            $this->exec("INSERT INTO owed_provider_fetches (connection_id, media_title_id, owed_at) VALUES (3, {$id}, '{$owedAt}')");
            $this->provider->titles['series:' . (10_000 + $id)] = FakeMetadataProviderTitles::title((string) (10_000 + $id), MediaKind::Series, 'Show ' . $id);
        }

        // A plain scan of the whole library, whose pass covers every title but fetches only the due ones.
        $result = $this->service()->syncTitles($this->connection(), [], false, true, new NullWorkProgress(), true);
        self::assertTrue($result->isSuccess(), $result->getMessage());

        self::assertCount($bound, $this->provider->fetched);
        self::assertSame([$bound + 1, $bound + 2], $this->owed(), 'The youngest owed titles wait for the next pass.');

        $result = $this->service()->syncTitles($this->connection(), [], true, true, new NullWorkProgress());
        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([], $this->owed(), 'A pass that fetches every title, as Get Latest does, takes the whole owed list.');
    }

    /**
     * A scan's provider lane that does not fetch every title takes the same share across its rounds,
     * also once its saved rounds are resumed in another process.
     */
    public function testALaneTakesABoundedShareOfTheOwedListAcrossItsRounds(): void
    {
        $bound = SettingsRegistry::METADATA_PROVIDER_OWED_TITLES_PER_PASS;
        for ($id = 1; $id <= $bound + 5; $id++) {
            $this->title($id, '/tv/Show ' . $id);
            $this->sonarr($id, ['tmdb_id' => 10_000 + $id]);
            $this->exec("INSERT INTO owed_provider_fetches (connection_id, media_title_id, owed_at) VALUES (3, {$id}, '" . self::NOW . "')");
            $this->provider->titles['series:' . (10_000 + $id)] = FakeMetadataProviderTitles::title((string) (10_000 + $id), MediaKind::Series, 'Show ' . $id);
        }
        $service = $this->service();
        $lane = $service->openRounds($this->connection(), [], true, null, false, true);
        self::assertInstanceOf(\App\MetadataProvider\MetadataProviderSyncContext::class, $lane);

        $service->workRound($lane, [], true, true, new NullWorkProgress());
        $resumed = $service->resumeRounds($this->connection(), $lane->toSaved());
        self::assertInstanceOf(\App\MetadataProvider\MetadataProviderSyncContext::class, $resumed);
        $service->workRound($resumed, [], true, true, new NullWorkProgress());

        self::assertCount($bound, array_unique($this->provider->fetched));
        self::assertCount(5, $this->owed(), 'The rest stay owed for the next scan.');
    }

    /**
     * A title no source names stays owed through a pass that cannot search, so a bounded pass that
     * took it and left it owed puts it at the back of the owed list. The owed list is otherwise worked
     * oldest first, and a thousand such titles at its front would be the whole share of every later
     * plain scan, which would then never reach a title behind them that it could answer.
     */
    public function testAnOwedTitleABoundedPassCouldNotAnswerGoesToTheBackOfTheOwedList(): void
    {
        $bound = SettingsRegistry::METADATA_PROVIDER_OWED_TITLES_PER_PASS;
        for ($id = 1; $id <= $bound; $id++) {
            // No source names these titles, so a pass that does not search leaves each one owed.
            $this->title($id, '/tv/Nameless ' . $id);
            $this->exec("INSERT INTO owed_provider_fetches (connection_id, media_title_id, owed_at) VALUES (3, {$id}, '2026-12-01 00:00:00')");
        }
        foreach ([$bound + 1, $bound + 2] as $id) {
            $this->title($id, '/tv/Show ' . $id);
            $this->sonarr($id, ['tmdb_id' => 10_000 + $id]);
            $this->exec("INSERT INTO owed_provider_fetches (connection_id, media_title_id, owed_at) VALUES (3, {$id}, '2026-12-02 00:00:00')");
            $this->provider->titles['series:' . (10_000 + $id)] = FakeMetadataProviderTitles::title((string) (10_000 + $id), MediaKind::Series, 'Show ' . $id);
        }

        foreach ([1, 2] as $scan) {
            $result = $this->service()->syncTitles($this->connection(), [], false, true, new NullWorkProgress());
            self::assertTrue($result->isSuccess(), 'Scan ' . $scan . ': ' . $result->getMessage());
        }

        self::assertSame(['series:' . (10_000 + $bound + 1), 'series:' . (10_000 + $bound + 2)], array_values(array_unique($this->provider->fetched)), 'The second plain scan reaches the titles behind the ones the first could not answer.');
        self::assertCount($bound, $this->owed(), 'The titles no source names stay owed.');
    }

    public function testAnOwedTitleWhoseFetchFailedStaysOwed(): void
    {
        $this->title(1, '/tv/Show');
        $this->sonarr(1, ['tmdb_id' => 10]);
        $this->exec("INSERT INTO owed_provider_fetches (connection_id, media_title_id, owed_at) VALUES (3, 1, '" . self::NOW . "')");
        $this->provider->failures['series:10'] = MetadataProviderFailure::Unreachable;

        $this->sync([]);

        self::assertCount(1, $this->rows('SELECT * FROM owed_provider_fetches'));
    }

    public function testAFoundTitleWhoseFetchFailedIsOwedAndANotFoundAnswerIsNot(): void
    {
        $this->title(1, '/tv/Show');
        $this->sonarr(1, ['tmdb_id' => 10]);
        $this->title(2, '/tv/Gone');
        $this->sonarr(2, ['tmdb_id' => 20]);
        $this->provider->failures['series:10'] = MetadataProviderFailure::Unreachable;
        $this->provider->failures['series:20'] = MetadataProviderFailure::NotFound;

        $this->sync([1, 2], found: [1, 2], search: true);
        self::assertSame([1], $this->owed(), 'The gone id leaves the title to the search, which answers it.');

        unset($this->provider->failures['series:10']);
        $this->provider->titles['series:10'] = FakeMetadataProviderTitles::title('10', MediaKind::Series, 'Show');
        $this->sync([]);
        self::assertSame([], $this->owed(), 'The next pass of any kind fetches it.');
    }

    public function testATitleWhoseIdIsGoneStaysOwedThroughAPassThatCannotSearchIt(): void
    {
        $this->title(2, '/tv/Gone');
        $this->sonarr(2, ['tmdb_id' => 20]);
        $this->provider->failures['series:20'] = MetadataProviderFailure::NotFound;

        $this->sync([2], found: [2]);
        self::assertSame([2], $this->owed(), 'The refresh never searches, so the next scan does.');
        self::assertSame(['series:20'], $this->provider->fetched);

        $this->sync([]);
        self::assertSame([2], $this->owed());
        self::assertSame(['series:20'], $this->provider->fetched, 'The gone id is not asked again.');

        $this->sync([], search: true);
        self::assertSame([], $this->owed());
        self::assertSame(['series|Gone|'], $this->provider->searched);
    }

    /**
     * SF1: a pass that stops partway, killed, restarted or canceled, leaves every found title it
     * had not answered for owed, so the next plain scan fetches it.
     */
    public function testAPassThatStopsPartwayLeavesTheFoundTitlesItHadNotAnsweredOwed(): void
    {
        $this->title(1, '/tv/Show');
        $this->sonarr(1, ['tmdb_id' => 10]);
        $this->title(2, '/tv/Other');
        $this->sonarr(2, ['tmdb_id' => 20]);
        $this->provider->titles['series:10'] = FakeMetadataProviderTitles::title('10', MediaKind::Series, 'Show');
        $this->provider->dieOn = 'series:20';
        $this->expectException(\RuntimeException::class);

        // `finally`, because the stand-in's throw is the process stopping and has to end the pass.
        try {
            $this->service()->syncTitles($this->connection(), [1, 2], false, false, new NullWorkProgress(), false, [1, 2])
                ->log(new ResultHandler(self::createStub(\App\Core\Logging\LoggerInterface::class)), __METHOD__);
        } finally {
            self::assertSame([1, 2], $this->owed(), 'Neither answer was written, so both titles are still owed.');

            $this->provider->dieOn = null;
            $this->provider->titles['series:20'] = FakeMetadataProviderTitles::title('20', MediaKind::Series, 'Other');
            $this->sync([]);
            self::assertSame([], $this->owed(), 'The next pass with nothing found fetches both.');
        }
    }

    /**
     * SF5: a fetch the provider answers with a failure every time is asked again only once its
     * wait has passed, and the failure that reaches the limit settles it. An outage is no answer
     * and counts nothing.
     */
    public function testAFetchThatFailsTheSameWayEveryTimeWaitsLongerAndIsThenSettled(): void
    {
        $this->title(1, '/tv/Show');
        $this->sonarr(1, ['tmdb_id' => 10]);
        $this->exec("INSERT INTO owed_provider_fetches (connection_id, media_title_id, owed_at) VALUES (3, 1, '" . self::NOW . "')");
        $this->provider->failures['series:10'] = MetadataProviderFailure::Unreachable;

        $this->sync([]);
        self::assertSame(0, $this->failures(1), 'An outage is no answer from the provider.');

        $this->provider->failures['series:10'] = MetadataProviderFailure::BadAnswer;
        $this->provider->fetched = [];
        $this->sync([]);
        $this->sync([]);
        self::assertSame(['series:10'], $this->provider->fetched, 'The second plain scan waits for the retry time.');
        self::assertSame(1, $this->failures(1));

        for ($failure = 2; $failure <= SettingsRegistry::METADATA_PROVIDER_OWED_FETCH_FAILURE_LIMIT; $failure++) {
            $this->exec("UPDATE owed_provider_fetches SET next_try_at = '2000-01-01 00:00:00'");
            $this->sync([]);
        }

        self::assertSame([], $this->owed(), 'The last failure settles the fetch.');
        self::assertCount(SettingsRegistry::METADATA_PROVIDER_OWED_FETCH_FAILURE_LIMIT, $this->provider->fetched);
        self::assertNotNull($this->row(1)['failed_at'], 'The failed row records the title for Scan & Update.');
    }

    public function testAnOwedRowBelongsToItsConnection(): void
    {
        $this->title(1, '/tv/Show');
        $this->sonarr(1, ['tmdb_id' => 10]);
        $this->exec("INSERT INTO owed_provider_fetches (connection_id, media_title_id, owed_at) VALUES (4, 1, '" . self::NOW . "')");

        $this->sync([]);

        self::assertSame([], $this->provider->fetched, 'Another connection owes this title.');
        self::assertCount(1, $this->rows('SELECT * FROM owed_provider_fetches WHERE connection_id = 4'));
    }

    public function testAProviderTheMonitorHoldsUnavailableIsSkippedWithoutARequest(): void
    {
        $this->title(1, '/tv/Show');
        $this->sonarr(1, ['tmdb_id' => 10]);
        $this->outages = ['tmdb-3' => new ConnectionOutage(self::NOW, 'TMDB could not be reached.')];

        $stats = $this->sync([1], found: [1]);

        self::assertStringContainsString('unavailable', $stats->skipped);
        self::assertSame([], $this->provider->fetched);
        self::assertSame([1], $this->owed(), 'The titles the scan found wait for the provider to come back.');
    }

    /** Inside a scan, the provider the pass left out is named in the scan's watch with since when and why. */
    public function testAProviderHeldInAScanIsNamedInTheScansWatch(): void
    {
        $this->title(1, '/tv/Show');
        $this->sonarr(1, ['tmdb_id' => 10]);
        $this->outages = ['tmdb-3' => new ConnectionOutage(self::NOW, 'TMDB could not be reached.')];
        $this->runWatch = $watch = new \App\Connections\Registry\ConnectionRunWatch(
            \Tests\Support\Connections\ConnectionReaches::with(self::createStub(\App\Connections\Registry\ConnectionHealthLedger::class), self::createStub(\App\Config\Config::class), []),
            self::createStub(\App\Connections\Registry\ConnectionRegistry::class),
        );
        $watch->begin();

        $this->sync([1], found: [1]);

        self::assertSame(
            'TMDB was left out, so nothing was read from it, because it has been unavailable since ' . UnbrokenTimes::in(self::NOW) . '. TMDB could not be reached.',
            $watch->sentences('nothing was read from it', 'nothing was read from them'),
        );
    }

    /** Inside a scan, a provider that did not answer is named in the scan's watch with why. */
    public function testAProviderThatDidNotAnswerInAScanIsNamedInTheScansWatch(): void
    {
        $this->title(1, '/tv/Show');
        $this->sonarr(1, ['tmdb_id' => 10]);
        $this->provider->failures['series:10'] = \App\MetadataProvider\MetadataProviderFailure::Unreachable;
        $this->runWatch = $watch = new \App\Connections\Registry\ConnectionRunWatch(
            \Tests\Support\Connections\ConnectionReaches::with(self::createStub(\App\Connections\Registry\ConnectionHealthLedger::class), self::createStub(\App\Config\Config::class), []),
            self::createStub(\App\Connections\Registry\ConnectionRegistry::class),
        );
        $watch->begin();

        $this->sync([1]);

        self::assertStringStartsWith('TMDB did not answer, so nothing was read from it.', $watch->sentences('nothing was read from it', 'nothing was read from them'));
    }

    public function testAPassRecordsItsAnswersAndTheRetried429s(): void
    {
        $this->title(1, '/tv/Show');
        $this->sonarr(1, ['tmdb_id' => 10]);
        $this->provider->titles['series:10'] = FakeMetadataProviderTitles::title('10', MediaKind::Series, 'Show');
        $this->provider->statuses['series:10'] = [429, 429];

        $this->sync([1]);

        self::assertSame(
            [['connection_id' => 3, 'outcome_kind' => 'finished', 'answers' => 3, 'throttled_answers' => 2]],
            $this->rows('SELECT connection_id, outcome_kind, answers, throttled_answers FROM runtime.metadataprovider_passes'),
        );
        self::assertSame(
            ConnectionHealthLedger::fingerprint($this->connection()),
            $this->rows('SELECT fingerprint FROM runtime.metadataprovider_passes')[0]['fingerprint'],
        );
    }

    public function testAPassThatRateLimitsEndIsRecordedAsRateLimited(): void
    {
        foreach ([1, 2, 3, 4] as $id) {
            $this->title($id, '/tv/Show ' . $id);
            $this->sonarr($id, ['tmdb_id' => 10 + $id]);
            $this->provider->failures['series:' . (10 + $id)] = MetadataProviderFailure::RateLimited;
            $this->provider->statuses['series:' . (10 + $id)] = [429, 429, 429];
        }

        $stats = $this->sync([1, 2, 3, 4]);

        self::assertSame(MetadataProviderFailure::RateLimited, $stats->endedBy);
        self::assertSame(
            [['outcome_kind' => 'rate_limited', 'answers' => 12, 'throttled_answers' => 12]],
            $this->rows('SELECT outcome_kind, answers, throttled_answers FROM runtime.metadataprovider_passes'),
        );
    }

    /**
     * A recheck that the provider rate-limits partway keeps every answer it holds: a title the
     * provider refused keeps its values and its fetch time, a title the pass never reached is not
     * written at all, and the pass says that the next Deep Scan & Update checks what it left,
     * because no other scan rechecks a title that already holds an answer.
     */
    public function testARecheckThatTheProviderRateLimitsKeepsEveryStoredAnswer(): void
    {
        foreach ([1, 2, 3, 4] as $id) {
            $this->title($id, '/tv/Show ' . $id);
            $this->sonarr($id, ['tmdb_id' => 10 + $id]);
            $this->provider->titles['series:' . (10 + $id)] = new MetadataProviderTitle((string) (10 + $id), MediaKind::Series, 'Show ' . $id, 'Show ' . $id, 2001, 'en', externalIds: ['tmdb' => (string) (10 + $id)]);
        }
        $this->sync([1, 2, 3, 4]);
        $before = $this->rows('SELECT media_title_id, title, fetched_at, refetch_due_by, failed_at, failure FROM metadataprovider_titles ORDER BY media_title_id');
        self::assertCount(4, $before);
        foreach ([1, 2, 3, 4] as $id) {
            $this->provider->failures['series:' . (10 + $id)] = MetadataProviderFailure::RateLimited;
            $this->provider->statuses['series:' . (10 + $id)] = [429, 429, 429];
        }

        $stats = $this->sync([1, 2, 3, 4], forceFetch: true, recheck: true);

        self::assertSame(MetadataProviderFailure::RateLimited, $stats->endedBy);
        self::assertSame($before, $this->rows('SELECT media_title_id, title, fetched_at, refetch_due_by, failed_at, failure FROM metadataprovider_titles ORDER BY media_title_id'));
        self::assertStringContainsString(NameMark::fromStars('The next *Deep Scan & Update* checks the titles it did not reach.'), $stats->endMessage);
    }

    /** @return iterable<string, array{bool}> Whether the pass rechecks, as Deep Scan & Update does. */
    public static function passesThatAskEveryTitle(): iterable
    {
        yield 'Deep Scan & Update' => [true];
        yield 'Get Latest' => [false];
    }

    /**
     * GET-LATEST-GOES-ON-WHERE-IT-STOPPED: a pass that the provider ends early keeps the last title it was
     * answered for, and the next one starts after it and goes round to the first title, so the last titles
     * of a large library get their turn. A pass that reached every title begins at the first one again.
     */
    #[DataProvider('passesThatAskEveryTitle')]
    public function testAPassTheProviderEndedGoesOnFromThereAndRoundToTheFirstTitle(bool $recheck): void
    {
        $this->sixSeries();

        self::assertSame([[1, 2, 3, 4, 5], 2], $this->askUntilLimitedAt([3, 4, 5], $recheck));
        self::assertSame([[3, 4, 5, 6, 1], 4], $this->askUntilLimitedAt([5, 6, 1], $recheck));
        self::assertSame([[5, 6, 1, 2, 3, 4], null], $this->askUntilLimitedAt([], $recheck));
        self::assertSame([[1, 2, 3, 4, 5, 6], null], $this->askUntilLimitedAt([], $recheck));
    }

    /**
     * A pass that got no answer at all keeps the place it started from. One over some titles, as a run of
     * one folder makes, has a place of its own, which goes on in its folder and never moves the place of the
     * passes over the whole library, so a run of one folder every day cannot keep the titles behind it from
     * their turn.
     */
    #[DataProvider('passesThatAskEveryTitle')]
    public function testAPassMovesItsPlaceOnlyByTheTitlesItWasAnsweredFor(bool $recheck): void
    {
        $this->sixSeries();
        $this->askUntilLimitedAt([4, 5, 6], $recheck);

        self::assertSame([[4, 5, 6], 3], $this->askUntilLimitedAt([4, 5, 6], $recheck));
        self::assertSame([[1, 2, 5, 6], 1], $this->askUntilLimitedAt([2, 5, 6], $recheck, [1, 2, 5, 6]));
        self::assertSame([[2, 5, 6, 1], 1], $this->askUntilLimitedAt([], $recheck, [1, 2, 5, 6]), 'The next run of the folder goes on in it.');
        self::assertSame([[4, 5, 6, 1, 2, 3], null], $this->askUntilLimitedAt([], $recheck), 'The runs over the whole library go on where they were.');
    }

    /** Titles come and go between two passes: the title the place names is deleted or merged, and a new one is asked in its turn. */
    #[DataProvider('passesThatAskEveryTitle')]
    public function testThePlaceHoldsWhenItsTitleIsGoneAndATitleIsAdded(bool $recheck): void
    {
        $this->sixSeries();
        $this->askUntilLimitedAt([4, 5, 6], $recheck);
        $this->series(7);

        $this->limitedAt([]);
        $this->provider->fetched = [];
        self::assertTrue($this->service()->syncTitles($this->connection(), [1, 2, 4, 5, 6, 7], true, true, new NullWorkProgress(), recheck: $recheck)->isSuccess());

        self::assertSame([14, 15, 16, 17, 11, 12], array_map(static fn(string $asked): int => (int) substr($asked, strlen('series:')), $this->provider->fetched));
    }

    /**
     * A run that a person stops, or that a restart ends, may be killed before its pass closes, so the place
     * is kept between two chunks, and the next run asks first about the titles the stopped one did not reach.
     */
    #[DataProvider('passesThatAskEveryTitle')]
    public function testARunThatIsKilledKeepsThePlaceItCameTo(bool $recheck): void
    {
        $this->sixSeries();
        // The titles after the place and those before it are two chunks.
        $this->askUntilLimitedAt([4, 5, 6], $recheck);
        $this->limitedAt([]);
        $killed = self::createStub(\App\Core\Progress\WorkProgressListener::class);
        $killed->method('advance')->willThrowException(new \RuntimeException('The process was killed.'));

        $stopped = null;
        try {
            $stopped = $this->service()->syncTitles($this->connection(), range(1, 6), true, true, $killed, recheck: $recheck)->getMessage();
        } catch (\RuntimeException $e) {
            $stopped = Result::runtimeFailure($e->getMessage())->getMessage();
        }
        self::assertSame('The process was killed.', $stopped);
        self::assertSame(6, $this->place($recheck), 'The pass was never closed.');
        self::assertSame([[1, 2, 3, 4, 5, 6], null], $this->askUntilLimitedAt([], $recheck));
    }

    /** Two runs that overlap: the one that reached every title leaves nothing to go on with, also where the other stored its place meanwhile. */
    public function testAPassThatReachedEveryTitleClearsThePlaceAnotherStoredMeanwhile(): void
    {
        $this->sixSeries();
        $service = $this->service();
        $whole = $service->openRounds($this->connection(), [], true);
        self::assertInstanceOf(\App\MetadataProvider\MetadataProviderSyncContext::class, $whole);
        self::assertSame(2, $this->askUntilLimitedAt([3, 4, 5], false)[1]);

        $this->limitedAt([]);
        $service->workRound($whole, array_fill_keys(range(1, 6), true), true, false, new NullWorkProgress());
        self::assertTrue($service->closeRounds($whole, true)->isSuccess());

        self::assertNull($this->place(false));
    }

    /**
     * The place goes with the pass of a scan's lane that ends its process to wait, and Get Latest, Deep Scan
     * & Update, and a scan's own pass leave each other's alone.
     */
    public function testThePlaceIsKeptOverAWaitAndLeftAloneByOtherPasses(): void
    {
        $this->sixSeries();
        $this->askUntilLimitedAt([3, 4, 5], true);
        self::assertSame([[1, 2, 3, 4, 5, 6], 3], $this->askUntilLimitedAt([4, 5, 6], false), 'Get Latest begins at the first title.');
        self::assertSame(2, $this->place(true));
        $this->limitedAt([]);
        $this->sync(range(1, 6));
        self::assertSame([2, 3], [$this->place(true), $this->place(false)], 'A scan asks about its own titles alone.');

        $service = $this->service();
        $lane = $service->openRounds($this->connection(), [], true, recheck: true);
        self::assertInstanceOf(\App\MetadataProvider\MetadataProviderSyncContext::class, $lane);
        $this->limitedAt([5, 6, 1]);
        $this->provider->fetched = [];
        $service->workRound($lane, array_fill_keys(range(1, 6), true), true, false, new NullWorkProgress());
        self::assertSame(['series:13', 'series:14', 'series:15', 'series:16', 'series:11'], $this->provider->fetched);
        $again = $service->resumeRounds($this->connection(), $lane->toSaved());
        self::assertInstanceOf(\App\MetadataProvider\MetadataProviderSyncContext::class, $again);
        self::assertTrue($service->closeRounds($again, true)->isSuccess());
        self::assertSame(4, $this->place(true));
    }

    private function sixSeries(): void
    {
        array_map($this->series(...), range(1, 6));
        $this->sync(range(1, 6));
    }

    private function series(int $id): void
    {
        $this->title($id, '/tv/Show ' . $id);
        $this->sonarr($id, ['tmdb_id' => 10 + $id]);
        $this->provider->titles['series:' . (10 + $id)] = new MetadataProviderTitle((string) (10 + $id), MediaKind::Series, 'Show ' . $id, 'Show ' . $id, 2001, 'en', externalIds: ['tmdb' => (string) (10 + $id)]);
    }

    /** @param list<int> $titleIds The titles whose fetch the provider answers with 429 after every retry. */
    private function limitedAt(array $titleIds): void
    {
        $this->provider->failures = [];
        $this->provider->statuses = [];
        foreach ($titleIds as $id) {
            $this->provider->failures['series:' . (10 + $id)] = MetadataProviderFailure::RateLimited;
            $this->provider->statuses['series:' . (10 + $id)] = [429, 429, 429];
        }
    }

    /**
     * @param list<int> $limited See {@see limitedAt()}.
     * @param list<int>|null $only The titles of a pass that does not cover every title.
     * @return array{list<int>, int|null} The titles asked, in order, and the place kept afterwards.
     */
    private function askUntilLimitedAt(array $limited, bool $recheck, ?array $only = null): array
    {
        $this->limitedAt($limited);
        $this->provider->fetched = [];
        $result = $this->service()->syncTitles($this->connection(), $only ?? range(1, 6), true, $only === null, new NullWorkProgress(), insideFence: $only, recheck: $recheck);
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return [array_map(static fn(string $asked): int => (int) substr($asked, strlen('series:')) - 10, $this->provider->fetched), $this->place($recheck, $only === null)];
    }

    /** Where the passes of this kind go on, as the connection keeps it. */
    private function place(bool $recheck, bool $everyTitle = true): ?int
    {
        $rows = $this->rows("SELECT json_extract(properties_json, '$." . \App\MetadataProvider\Repositories\MetadataProviderTitleRepository::placeKey($recheck, $everyTitle) . "') AS place FROM connections WHERE id = 3");

        return isset($rows[0]['place']) ? Cast::toInt($rows[0]['place']) : null;
    }

    public function testARefusedKeyIsRecordedAndAFinishedPassReplacesIt(): void
    {
        $this->title(1, '/tv/Show');
        $this->sonarr(1, ['tmdb_id' => 10]);
        $this->provider->failures['series:10'] = MetadataProviderFailure::KeyRefused;

        $this->sync([1]);
        self::assertSame([['outcome_kind' => 'key_refused']], $this->rows('SELECT outcome_kind FROM runtime.metadataprovider_passes'));

        unset($this->provider->failures['series:10']);
        $this->provider->titles['series:10'] = FakeMetadataProviderTitles::title('10', MediaKind::Series, 'Show');
        $this->sync([1]);

        self::assertSame(
            [['outcome_kind' => 'finished', 'answers' => 1, 'throttled_answers' => 0]],
            $this->rows('SELECT outcome_kind, answers, throttled_answers FROM runtime.metadataprovider_passes'),
        );
    }

    /**
     * TMDB answers 401 to every request a pass sends at once when it refuses the key, replayed through
     * TMDB's own adapter, so each title of the batch hears that the key was refused before the pass
     * ends. The key says nothing of a title, so no title is marked failed, a title fetched over 180
     * days ago keeps the answer it holds rather than lose it as a title whose fetch failed does, and
     * each stays owed for the next pass.
     */
    public function testARefusedKeyMarksNoTitleFailedAndTakesNoTitlesAnswer(): void
    {
        $this->apiKey = 'aaaa.bbbb.cccc';
        $http = new ReplayHttpClient(ContractFixtureLibrary::replayable(TmdbModule::TYPE));
        $clock = new RecordingSleeper();
        $this->provider->answering = new TmdbTitles(new TmdbClient($http, new MetadataProviderRequests(new MetadataProviderRateLimiters($clock->now(...), $clock->sleep(...)), new SpyLogger()), new TmdbAddress(null, ContractFixtureLibrary::baseUrl(TmdbModule::TYPE))));
        $old = '2026-01-01 00:00:00';
        foreach ([1 => ['/movies/Fight Club (1999)', '550'], 2 => ['/movies/Gone (2001)', '551'], 3 => ['/movies/Broken (2002)', '552']] as $id => [$path, $tmdbId]) {
            $this->title($id, $path, 'movie');
            self::cannedMovie($http, $tmdbId, 401, '{"success":false,"status_code":7,"status_message":"Invalid API key: You must be granted a valid key."}');
        }
        $this->confirmed([1 => '550', 2 => '551', 3 => '552']);
        $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, title, fetched_at, created_at, updated_at)
            VALUES (1, 3, 'themoviedb', '550', 'user', 'Fight Club', '{$old}', '{$old}', '{$old}')");

        $stats = $this->sync([1, 2, 3], forceFetch: true);

        self::assertSame(MetadataProviderFailure::KeyRefused, $stats->endedBy);
        self::assertSame(3, count($this->provider->fetched), 'The three requests went out at once.');
        self::assertSame([], $this->rows('SELECT media_title_id FROM metadataprovider_titles WHERE failed_at IS NOT NULL OR failure IS NOT NULL'), 'No title is marked failed.');
        self::assertSame(['Fight Club', $old], [$this->row(1)['title'], $this->row(1)['fetched_at']], 'The title keeps the answer it holds.');
        self::assertSame([], $this->rows('SELECT media_title_id FROM metadataprovider_titles WHERE media_title_id <> 1'), 'A title that held no answer gets no row.');
        self::assertSame([1, 2, 3], $this->owed());
    }

    public function testAPassThatGotNoAnswerKeepsTheLastRecord(): void
    {
        $this->exec("INSERT INTO runtime.metadataprovider_passes (connection_id, fingerprint, ended_at, outcome_kind, answers, throttled_answers) VALUES (3, 'f', '" . self::NOW . "', 'rate_limited', 9, 9)");

        $this->sync([]);

        self::assertSame([['outcome_kind' => 'rate_limited']], $this->rows('SELECT outcome_kind FROM runtime.metadataprovider_passes'));
    }

    public function testAMusicTitleIsNeverInScope(): void
    {
        $this->title(1, '/music/Album {tmdb-10}', 'album');

        $stats = $this->sync([1]);

        self::assertSame(0, $stats->titles);
        self::assertSame([], $this->provider->fetched);
    }

    public function testTheRefreshFetchesTheTitlesTheFeedNamesAndRecordsItsCoverage(): void
    {
        $this->title(1, '/tv/Changed');
        $this->title(2, '/tv/Unchanged');
        // Title 1 was fetched before the mark, so the feed's days since then can name it. Title 2 was fetched today.
        $fetched = [1 => gmdate('Y-m-d H:i:s', time() - 2 * 86400), 2 => gmdate('Y-m-d H:i:s')];
        foreach ([1 => '10', 2 => '20'] as $titleId => $providerId) {
            $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, fetched_at, created_at, updated_at) VALUES ({$titleId}, 3, 'themoviedb', '{$providerId}', 'source_id', '" . $fetched[$titleId] . "', '" . self::NOW . "', '" . self::NOW . "')");
            $this->askedAsNow();
            $this->sonarr($titleId, ['tmdb_id' => (int) $providerId]);
        }
        $yesterday = gmdate('Y-m-d', time() - 86400);
        $this->exec("UPDATE connections SET properties_json = '{\"change_feed_through\":\"" . $yesterday . " 00:00:00\"}' WHERE id = 3");
        $this->provider->changes['series:' . $yesterday] = ['10', '777'];
        $this->provider->titles['series:10'] = FakeMetadataProviderTitles::title('10', MediaKind::Series, 'Changed');

        $stats = $this->refresh();

        self::assertSame(['series:10'], $this->provider->fetched);
        self::assertSame(1, $stats->fetched);
        self::assertContains('movie:' . gmdate('Y-m-d'), $this->provider->feedReads);
        self::assertNotSame($yesterday . ' 00:00:00', $this->coveredThrough(), 'A refresh that finished moves the coverage forward.');
    }

    /**
     * A refresh that stops partway marks no feed day as read, so the next one reads the same days
     * again. A title the stopped run fetched after the day that names it ended holds that day's
     * change already, so the next run fetches only the titles the stopped run did not write,
     * rather than every title of the feed again.
     */
    public function testARefreshAfterAStoppedOneFetchesOnlyTheTitlesTheStoppedOneDidNotWrite(): void
    {
        $chunk = SettingsRegistry::METADATA_PROVIDER_TITLE_CHUNK;
        $count = $chunk + 40;
        $yesterday = gmdate('Y-m-d', time() - 86400);
        $before = gmdate('Y-m-d H:i:s', time() - 2 * 86400);
        foreach (range(1, $count) as $titleId) {
            $this->heldMovie($titleId, $before);
            $this->provider->titles['movie:' . (100 + $titleId)] = FakeMetadataProviderTitles::title((string) (100 + $titleId), MediaKind::Movie, 'Film ' . $titleId);
        }
        $this->markCovered($yesterday . ' 00:00:00');
        $this->provider->changes['movie:' . $yesterday] = array_map(static fn(int $titleId): string => (string) (100 + $titleId), range(1, $count));
        // The process stops on the second fetch of the second chunk, after the first chunk's answers are written.
        $this->provider->dieAfter = $chunk + 1;
        $this->expectException(\RuntimeException::class);

        // `finally`, because the stand-in's throw is the process stopping and has to end the run.
        try {
            $this->service()->refreshChanged($this->connection(), new NullWorkProgress())
                ->log(new ResultHandler(self::createStub(\App\Core\Logging\LoggerInterface::class)), __METHOD__);
        } finally {
            $this->assertTheNextRunFetchesWhatTheStoppedOneDidNotWrite($chunk, $count, $before, $yesterday);
        }
    }

    /**
     * A refresh that stops after it wrote a series' title row and before it wrote the series'
     * episodes has not taken in the episodes the feed's day changed, so the next refresh fetches
     * that series again although its title row was fetched after the day ended.
     */
    public function testARefreshThatStoppedBeforeASeriesEpisodesWereWrittenFetchesThemNextTime(): void
    {
        $this->title(1, '/tv/Show');
        $this->sonarr(1, ['tmdb_id' => 10]);
        $this->provider->titles['series:10'] = self::seriesWithOrders('10');
        $this->episodes->episodes['10|aired|'] = [FakeMetadataProviderEpisodes::episode(1, 1, 'One')];
        $this->sync([1]);
        $before = gmdate('Y-m-d H:i:s', time() - 2 * 86400);
        $this->exec("UPDATE metadataprovider_titles SET fetched_at = '{$before}', episodes_fetched_at = '{$before}'");
        $yesterday = gmdate('Y-m-d', time() - 86400);
        $this->markCovered($yesterday . ' 00:00:00');
        $this->provider->changes['series:' . $yesterday] = ['10'];
        $this->episodes->episodes['10|aired|'][] = FakeMetadataProviderEpisodes::episode(1, 2, 'Two');
        // The process stops when the series' episodes are asked for, after its title row was written.
        $this->episodes->beforeEachCall = static function (): void {
            (new ThrowingOperation())();
        };
        $this->expectException(\RuntimeException::class);

        // `finally`, because the stand-in's throw is the process stopping and has to end the run.
        try {
            $this->service()->refreshChanged($this->connection(), new NullWorkProgress())
                ->log(new ResultHandler(self::createStub(\App\Core\Logging\LoggerInterface::class)), __METHOD__);
        } finally {
            $this->assertTheNextRunFetchesTheEpisodesTheStoppedOneDidNotWrite($yesterday);
        }
    }

    private function assertTheNextRunFetchesTheEpisodesTheStoppedOneDidNotWrite(string $yesterday): void
    {
        self::assertSame([['written' => 1]], $this->rows("SELECT COUNT(*) AS written FROM metadataprovider_titles WHERE fetched_at > '{$yesterday} 23:59:59'"), 'The stopped run wrote the title row after the day ended.');
        $this->episodes->beforeEachCall = null;
        $this->episodes->asked = [];

        $this->refresh();

        self::assertContains('10|aired|', $this->episodes->asked, 'The next refresh asks for the episodes the stopped one did not write.');
    }

    private function assertTheNextRunFetchesWhatTheStoppedOneDidNotWrite(int $chunk, int $count, string $before, string $yesterday): void
    {
        $firstFetches = count($this->provider->fetched);
        $firstFeedPages = count($this->provider->feedReads);
        $written = array_map(static fn(array $row): string => 'movie:' . Cast::toString($row['provider_id']), $this->rows("SELECT provider_id FROM metadataprovider_titles WHERE fetched_at > '" . $before . "' ORDER BY provider_id"));
        self::assertSame($chunk + 1, $firstFetches, 'The stopped run fetched the first chunk and one title of the second.');
        self::assertCount($chunk, $written, 'The first chunk\'s answers were written before the stop.');
        self::assertSame($yesterday . ' 00:00:00', $this->coveredThrough(), 'A stopped refresh marks no day as read.');

        $this->provider->dieAfter = null;
        $this->provider->fetched = [];
        $this->provider->feedReads = [];
        $stats = $this->refresh();

        $all = array_map(static fn(int $titleId): string => 'movie:' . (100 + $titleId), range(1, $count));
        self::assertSame($this->sorted(array_values(array_diff($all, $written))), $this->sorted($this->provider->fetched), 'The second run fetches only the 40 titles the first did not write.');
        self::assertSame(40, $stats->fetched);
        self::assertSame($firstFeedPages, count($this->provider->feedReads), 'Both runs read the same feed days, two kinds on two days.');
        self::assertSame(40 + $firstFeedPages, $stats->requests, 'The second run sends 40 fetches and its feed pages.');
        self::assertNotSame($yesterday . ' 00:00:00', $this->coveredThrough(), 'The finished run marks the feed as read.');
    }

    public function testTheRefreshCountsEveryPageOfTheFeedAsARequest(): void
    {
        $today = gmdate('Y-m-d');
        $this->heldMovie(1, $today . ' 00:00:01');
        $this->markCovered($today . ' 00:00:00');
        $this->provider->changePages['movie:' . $today] = 5;

        $stats = $this->refresh();

        self::assertSame(1, $stats->feedDays);
        self::assertSame(6, $stats->requests, 'Five pages of movie changes and one of series changes.');
    }

    public function testAFeedNeverReadRefetchesTheTitlesFetchedBeforeTheWindow(): void
    {
        $this->title(1, '/tv/Old');
        $this->title(2, '/tv/Recent');
        $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, fetched_at, created_at, updated_at) VALUES (1, 3, 'themoviedb', '10', 'source_id', '2026-01-01 00:00:00', '" . self::NOW . "', '" . self::NOW . "'), (2, 3, 'themoviedb', '20', 'source_id', '" . gmdate('Y-m-d H:i:s') . "', '" . self::NOW . "', '" . self::NOW . "')");
        $this->askedAsNow();
        $this->sonarr(1, ['tmdb_id' => 10]);
        $this->sonarr(2, ['tmdb_id' => 20]);
        $this->provider->titles['series:10'] = FakeMetadataProviderTitles::title('10', MediaKind::Series, 'Old');

        $this->refresh();

        self::assertSame(['series:10'], $this->provider->fetched);
    }

    /**
     * A day of series changes the provider cannot list in full costs only series: each series
     * fetched before the day ended is asked of its own change list for that day, and only the ones
     * that changed, and the ones whose answer failed, are fetched again. No movie is asked or
     * fetched for it.
     */
    public function testADaySeriesCannotBeListedAsksEachSeriesAndFetchesOnlyTheOnesThatChanged(): void
    {
        $yesterday = gmdate('Y-m-d', time() - 86400);
        $before = $yesterday . ' 00:00:01';
        foreach ([1, 2, 3] as $titleId) {
            $this->heldSeries($titleId, $before);
            $this->provider->titles['series:' . (100 + $titleId)] = FakeMetadataProviderTitles::title((string) (100 + $titleId), MediaKind::Series, 'Show ' . $titleId);
        }
        $this->heldMovie(4, $before);
        $this->markCovered($yesterday . ' 00:00:00');
        $this->provider->changes['series:' . $yesterday] = null;
        $this->provider->dayChanges['series:101'] = true;
        $this->provider->dayChanges['series:103'] = MetadataProviderFailure::BadAnswer;
        $this->logger = $spy = new SpyLogger();
        $progress = new RecordingWorkProgress();

        $result = $this->service()->refreshChanged($this->connection(), $progress);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $window = $yesterday . '..' . $yesterday;
        self::assertSame(['series:101:' . $window, 'series:102:' . $window, 'series:103:' . $window], $this->sorted($this->provider->dayChecks), 'Each series is asked once, and no movie.');
        self::assertSame(['series:101', 'series:103'], $this->sorted($this->provider->fetched), 'The series that changed and the series whose answer failed are fetched, and the movie is not.');
        self::assertSame(3, $result->getValue()->unlistedDayChecks);
        self::assertSame(2, $result->getValue()->unlistedDayTitles);
        self::assertStringContainsString('Days too long to list: 3 titles asked whether they changed, and 2 titles fetched again.', $result->getValue()->summary('TMDB'));
        $day = (new \DateTimeImmutable($yesterday))->format('M j, Y');
        $warnings = $spy->messagesAt(LogLevel::Warning);
        self::assertCount(1, $warnings, implode("\n", $warnings));
        self::assertStringStartsWith('TMDB listed too many series changes on ' . $day . ' to read them all, so Tabularr asks the 3 series it fetched before that day ended whether each changed that day.', $warnings[0]);
        self::assertContains('Checking 0 of 3 series for ' . $day, $progress->lines, 'The line says why before the first series is asked.');
        self::assertContains('Checking 3 of 3 series for ' . $day, $progress->lines);
        self::assertContains('reading the list of changes for ' . $day, $progress->lines);
        self::assertContains('fetching the titles that changed and the titles due to be fetched again', $progress->lines, 'The line says the run fetches titles rather than reads a day.');
    }

    /**
     * A movie's fetch is one request, as an ask of its change list is, so the days the provider
     * cannot list movies fetch each movie fetched before the last of them ended again once, with no
     * ask, however many such days the gap holds. A movie fetched after the last such day ended holds
     * their changes already, and no series is fetched for them.
     */
    public function testDaysMoviesCannotBeListedFetchEachMovieOnceWithNoAsk(): void
    {
        $from = gmdate('Y-m-d', time() - 21 * 86400);
        $this->heldMovie(1, $from . ' 00:00:01');
        $this->heldMovie(2, gmdate('Y-m-d', time() - 10 * 86400) . ' 12:00:00');
        $this->heldMovie(3, gmdate('Y-m-d', time() - 86400) . ' 12:00:00');
        foreach ([1, 2, 3] as $titleId) {
            $this->provider->titles['movie:' . (100 + $titleId)] = FakeMetadataProviderTitles::title((string) (100 + $titleId), MediaKind::Movie, 'Film ' . $titleId);
        }
        $this->heldSeries(4, $from . ' 00:00:01');
        $this->markCovered($from . ' 00:00:00');
        $days = [];
        for ($ago = 20; $ago >= 2; $ago -= 3) {
            $days[] = gmdate('Y-m-d', time() - $ago * 86400);
            $this->provider->changes['movie:' . end($days)] = null;
        }
        $this->logger = $spy = new SpyLogger();
        $progress = new RecordingWorkProgress();

        $result = $this->service()->refreshChanged($this->connection(), $progress);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $stats = $result->getValue();
        self::assertCount(7, $days);
        self::assertSame([], $this->provider->dayChecks, 'No movie is asked.');
        self::assertSame(['movie:101', 'movie:102'], $this->sorted($this->provider->fetched), 'Each movie fetched before the last such day ended is fetched once, and the movie fetched after it and the series are not.');
        self::assertSame(count($this->provider->feedReads) + 2, $stats->requests, 'The feed pages and one fetch a movie.');
        self::assertSame(0, $stats->unlistedDayChecks);
        self::assertSame(2, $stats->unlistedDayTitles);
        self::assertStringContainsString('Days too long to list: 2 titles fetched again.', $stats->summary('TMDB'));
        $first = (new \DateTimeImmutable($days[0]))->format('M j, Y');
        $last = (new \DateTimeImmutable($days[6]))->format('M j, Y');
        $warnings = $spy->messagesAt(LogLevel::Warning);
        self::assertCount(1, $warnings, implode("\n", $warnings));
        self::assertStringStartsWith('TMDB listed too many movie changes on 7 days from ' . $first . ' to ' . $last . ' to read them all, so Tabularr fetches again the 2 movies it fetched before the last of those days ended.', $warnings[0]);
        self::assertSame([], array_values(array_filter($progress->lines, static fn(string $line): bool => str_starts_with($line, 'Checking'))), 'No line counts movies asked.');
    }

    /**
     * The days the provider cannot list series ask each series once over them, in windows of as many
     * days as one ask of its change list takes, from the first such day that ended after the series'
     * fetch, and the next window starts at the first such day past the last. A series that changed,
     * or whose answer failed, is fetched again and asked no more, and the others are not fetched.
     */
    public function testDaysSeriesCannotBeListedAskEachSeriesOnceAWindow(): void
    {
        $day = static fn(int $ago): string => gmdate('Y-m-d', time() - $ago * 86400);
        $from = $day(21);
        $this->heldSeries(1, $from . ' 00:00:01');
        $this->heldSeries(2, $day(14) . ' 12:00:00');
        $this->heldSeries(3, $from . ' 00:00:01');
        $this->heldSeries(4, $from . ' 00:00:01');
        $this->heldSeries(5, $day(1) . ' 12:00:00');
        foreach ([1, 2, 3, 4, 5] as $titleId) {
            $this->provider->titles['series:' . (100 + $titleId)] = FakeMetadataProviderTitles::title((string) (100 + $titleId), MediaKind::Series, 'Show ' . $titleId);
        }
        $this->heldMovie(6, $from . ' 00:00:01');
        $this->markCovered($from . ' 00:00:00');
        foreach ([20, 17, 14, 11, 8, 5, 2] as $ago) {
            $this->provider->changes['series:' . $day($ago)] = null;
        }
        $this->provider->dayChanges['series:103'] = true;
        $this->provider->dayChanges['series:104:' . $day(20) . '..' . $day(8)] = MetadataProviderFailure::BadAnswer;
        $progress = new RecordingWorkProgress();

        $result = $this->service()->refreshChanged($this->connection(), $progress);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame($this->sorted([
            'series:101:' . $day(20) . '..' . $day(8),
            'series:101:' . $day(5) . '..' . $day(2),
            'series:102:' . $day(14) . '..' . $day(2),
            'series:103:' . $day(20) . '..' . $day(8),
            'series:104:' . $day(20) . '..' . $day(8),
        ]), $this->sorted($this->provider->dayChecks), 'Series 1 takes two windows; series 2, fetched on the third such day, one from that day; series 3 and 4 are asked no more once fetched; series 5, fetched after the last such day, none.');
        self::assertSame(['series:103', 'series:104'], $this->sorted($this->provider->fetched));
        self::assertSame(4, $result->getValue()->unlistedDayChecks, 'Four series were asked.');
        self::assertSame(2, $result->getValue()->unlistedDayTitles);
        $span = (new \DateTimeImmutable($day(20)))->format('M j, Y') . ' to ' . (new \DateTimeImmutable($day(2)))->format('M j, Y');
        self::assertContains('Checking 0 of 4 series for ' . $span, $progress->lines);
        self::assertContains('Checking 4 of 4 series for ' . $span, $progress->lines);
    }

    /**
     * A day that has not ended can still change, so a refresh that cannot list it leaves its titles
     * to the refresh that reads the day after it ended. A schedule that runs each hour would
     * otherwise fetch every movie and ask every series again at each run of that day, because no
     * title is fetched after a day that has not ended.
     */
    public function testTodayThatCannotBeListedFetchesAndAsksNoTitleUntilItEnded(): void
    {
        $today = gmdate('Y-m-d');
        $before = gmdate('Y-m-d', time() - 86400) . ' 12:00:00';
        foreach ([1, 2, 3] as $titleId) {
            $this->heldMovie($titleId, $before);
            $this->provider->titles['movie:' . (100 + $titleId)] = FakeMetadataProviderTitles::title((string) (100 + $titleId), MediaKind::Movie, 'Film ' . $titleId);
        }
        $this->heldSeries(4, $before);
        $this->markCovered($today . ' 00:00:00');
        $this->provider->changes['movie:' . $today] = null;
        $this->provider->changes['series:' . $today] = null;
        $this->logger = $spy = new SpyLogger();

        foreach (range(1, 24) as $hour) {
            $stats = $this->refresh();
            self::assertSame(2, $stats->requests, 'Run ' . $hour . ' reads the two lists and sends nothing else.');
        }

        self::assertSame([], $this->provider->fetched, 'No movie is fetched for a day that has not ended.');
        self::assertSame([], $this->provider->dayChecks, 'No series is asked about it either.');
        self::assertSame($today, substr($this->coveredThrough(), 0, 10), 'The next refresh starts at this day, so it reads the day again once it ended.');
        self::assertSame([], $spy->messagesAt(LogLevel::Warning), 'Nothing went wrong, so the Events page gets no row an hour.');
        $day = (new \DateTimeImmutable($today))->format('M j, Y');
        self::assertStringContainsString('TMDB listed too many movie changes on ' . $day . ' to read them all. The day has not ended, so the first refresh after it ends, at midnight UTC, finds the movies that changed.', implode("\n", $spy->messagesAt(LogLevel::Info)));
    }

    /**
     * A refresh that starts after such a day ended fetches each movie fetched before its end once,
     * and the refreshes after it fetch none of them again. A movie the provider no longer has is
     * asked for once too.
     */
    public function testTheRefreshesAfterAnUnlistedDayFetchItsMoviesOnce(): void
    {
        $yesterday = gmdate('Y-m-d', time() - 86400);
        $this->heldMovie(1, $yesterday . ' 12:00:00');
        $this->heldMovie(2, $yesterday . ' 12:00:00');
        $this->provider->titles['movie:101'] = FakeMetadataProviderTitles::title('101', MediaKind::Movie, 'Film 1');
        $this->markCovered($yesterday . ' 15:00:00');
        $this->provider->changes['movie:' . $yesterday] = null;

        $this->refresh();
        self::assertSame(['movie:101', 'movie:102'], $this->sorted($this->provider->fetched));

        $this->provider->fetched = [];
        $this->refresh();
        $this->refresh();
        self::assertSame([], $this->provider->fetched, 'The day is covered, so neither movie is fetched for it again, the one TMDB no longer has included.');
    }

    /**
     * A pass the provider's rate limits end between a series' two windows leaves the days unread, and
     * a series counts as asked only once both were, so the next refresh asks each over both windows
     * again and misses no change. The series the first window found is fetched already, so it is asked no more.
     */
    public function testAPassThatEndsBetweenTwoWindowsLeavesTheDaysUnreadAndTheNextAsksAgain(): void
    {
        $day = static fn(int $ago): string => gmdate('Y-m-d', time() - $ago * 86400);
        $limit = SettingsRegistry::METADATA_PROVIDER_RATE_LIMITED_REQUEST_LIMIT;
        $series = range(1, $limit + 1);
        foreach ($series as $titleId) {
            $this->heldSeries($titleId, $day(21) . ' 00:00:01');
            $this->provider->titles['series:' . (100 + $titleId)] = FakeMetadataProviderTitles::title((string) (100 + $titleId), MediaKind::Series, 'Show ' . $titleId);
        }
        $covered = $day(21) . ' 00:00:00';
        $this->markCovered($covered);
        $this->provider->changes['series:' . $day(20)] = null;
        $this->provider->changes['series:' . $day(3)] = null;
        $first = $day(20) . '..' . $day(20);
        $second = $day(3) . '..' . $day(3);
        $this->provider->dayChanges['series:101:' . $first] = true;
        $this->provider->dayChanges['series:102:' . $second] = true;
        $limited = [];
        foreach (array_slice($series, 1) as $titleId) {
            $limited['series:' . (100 + $titleId) . ':' . $second] = MetadataProviderFailure::RateLimited;
        }
        $answers = $this->provider->dayChanges;
        $this->provider->dayChanges = [...$answers, ...$limited];

        $stats = $this->refresh();

        self::assertSame(MetadataProviderFailure::RateLimited, $stats->endedBy);
        self::assertSame(['series:101'], $this->provider->fetched, 'The series the first window found was fetched before the second was asked.');
        self::assertSame($covered, $this->coveredThrough(), 'The days stay unread.');

        $this->provider->dayChanges = $answers;
        $this->provider->dayChecks = [];
        $this->refresh();

        self::assertCount(2 * (count($series) - 1), $this->provider->dayChecks, 'Every series but the one fetched is asked over both windows again.');
        self::assertSame(['series:101', 'series:102'], $this->sorted($this->provider->fetched), 'The change of the first window and the one of the second alone are both fetched.');
        self::assertNotSame($covered, $this->coveredThrough());
    }

    /**
     * The series each chunk of asks found are fetched before the next chunk is asked, so a refresh
     * that ends while it asks keeps them, and the next one asks about them no more.
     */
    public function testARefreshThatEndsWhileItAsksKeepsWhatEachChunkFound(): void
    {
        $yesterday = gmdate('Y-m-d', time() - 86400);
        $chunk = SettingsRegistry::METADATA_PROVIDER_TITLE_CHUNK;
        $count = $chunk + SettingsRegistry::METADATA_PROVIDER_RATE_LIMITED_REQUEST_LIMIT;
        foreach (range(1, $count) as $titleId) {
            $this->heldSeries($titleId, $yesterday . ' 00:00:01');
            $this->provider->titles['series:' . (100 + $titleId)] = FakeMetadataProviderTitles::title((string) (100 + $titleId), MediaKind::Series, 'Show ' . $titleId);
        }
        $covered = $yesterday . ' 00:00:00';
        $this->markCovered($covered);
        $this->provider->changes['series:' . $yesterday] = null;
        $answers = ['series:101' => true, 'series:' . (100 + $count) => true];
        $limited = [];
        foreach (range($chunk + 1, $count) as $titleId) {
            $limited['series:' . (100 + $titleId)] = MetadataProviderFailure::RateLimited;
        }
        $this->provider->dayChanges = [...$answers, ...$limited];

        $stats = $this->refresh();

        self::assertSame(MetadataProviderFailure::RateLimited, $stats->endedBy);
        self::assertSame(['series:101'], $this->provider->fetched, 'The first chunk\'s change was fetched before the second chunk was asked.');
        self::assertSame($covered, $this->coveredThrough(), 'The day stays unread.');

        $this->provider->dayChanges = $answers;
        $this->provider->dayChecks = [];
        $this->provider->fetched = [];
        $stats = $this->refresh();

        self::assertSame(
            array_map(static fn(int $titleId): string => 'series:' . (100 + $titleId) . ':' . $yesterday . '..' . $yesterday, range($chunk + 1, $count)),
            $this->provider->dayChecks,
            'The next refresh goes on after the last series the first one asked.',
        );
        self::assertSame(['series:' . (100 + $count)], $this->provider->fetched);
        self::assertSame(1, $stats->fetched);
        self::assertNotSame($covered, $this->coveredThrough());
    }

    /**
     * A refresh that ends while it asks goes on after the last series it asked, so a library whose
     * asking fits in no one refresh reaches its last series. The days count as read only then, and
     * every change is fetched.
     */
    public function testARefreshEndedTwiceGoesOnToTheLastSeriesAndThenCountsTheDaysAsRead(): void
    {
        $day = static fn(int $ago): string => gmdate('Y-m-d', time() - $ago * 86400);
        $this->seriesHeldSince(range(1, 30), $day(4) . ' 00:00:01');
        $covered = $day(4) . ' 00:00:00';
        $this->markCovered($covered);
        $this->provider->changes['series:' . $day(3)] = null;
        $this->provider->changes['series:' . $day(1)] = null;
        $window = ':' . $day(3) . '..' . $day(1);
        $answers = ['series:102' => true, 'series:115' => true, 'series:130' => true];

        self::assertSame(range(1, 13), $this->askedUntilLimited(10, $answers), 'Three answers of 429 end it.');
        self::assertSame($covered, $this->coveredThrough());
        self::assertSame(range(11, 23), $this->askedUntilLimited(20, $answers), 'It goes on after the last series that answered.');
        self::assertSame($covered, $this->coveredThrough(), 'The last series was not asked, so the days stay unread.');
        self::assertSame(range(21, 30), $this->askedUntilLimited(null, $answers));

        self::assertStringEndsWith($window, $this->provider->dayChecks[0]);
        self::assertSame(['series:102', 'series:115', 'series:130'], $this->sorted($this->provider->fetched), 'No change is missed.');
        self::assertGreaterThan($covered, $this->coveredThrough());
        self::assertNull($this->keptAsks(), 'Nothing is left to go on with.');
        $this->provider->dayChecks = [];
        $this->refresh();
        self::assertSame([], $this->provider->dayChecks);
    }

    /**
     * A day that came after a refresh ended is asked of the series that refresh had asked as well,
     * about that day alone, and the series it did not reach are asked about every day. Once those were
     * asked, the days the first refresh asked about count as read, even when this one ends later.
     */
    public function testASeriesAskedBeforeTheStopIsAskedAboutTheDaysThatCameAfter(): void
    {
        $day = static fn(int $ago): string => gmdate('Y-m-d', time() - $ago * 86400);
        $this->seriesHeldSince(range(1, 12), $day(5) . ' 00:00:01');
        // Two days ago a refresh asked the first six about the day before and ended.
        $this->markCovered($day(5) . ' 00:00:00', ['last_title' => 6, 'through' => $day(3)]);
        foreach ([3, 2, 1] as $ago) {
            $this->provider->changes['series:' . $day($ago)] = null;
        }
        $later = ':' . $day(2) . '..' . $day(1);
        $every = ':' . $day(3) . '..' . $day(1);
        $this->logger = $spy = new SpyLogger();

        self::assertSame([7, 8, 9, 10, 11, 12, 1, 2, 3, 4, 5], $this->askedUntilLimited(2, ['series:101' . $later => true, 'series:109' => true]));

        self::assertSame('series:107' . $every, $this->provider->dayChecks[0]);
        self::assertSame('series:101' . $later, $this->provider->dayChecks[6]);
        self::assertStringContainsString('so Tabularr asks the 12 series it has not asked yet whether each changed in those days.', implode("\n", $spy->messagesAt(LogLevel::Warning)));
        self::assertSame($day(2) . ' 00:00:00', $this->coveredThrough(), 'Every series was asked through the third day back, so it is read.');
        self::assertSame(['last_title' => 2, 'through' => $day(1), 'changed' => [1]], $this->keptAsks());

        // The first is fetched with no other ask, and the ones past the second are asked about the two days that are left.
        $asked = $this->askedUntilLimited(null, ['series:106' . $later => true]);
        self::assertSame([3, 4, 5, 6, 7, 8, 10, 11, 12], $asked);
        self::assertSame('series:103' . $later, $this->provider->dayChecks[0]);
        self::assertSame(['series:101', 'series:106', 'series:109'], $this->sorted($this->provider->fetched));
        self::assertNull($this->keptAsks());
    }

    /**
     * A day whose list failed is asked about by nobody, so a series asked about a later day does not
     * count as asked through it, and the next refresh asks every series about the day that failed.
     */
    public function testAsksPastADayWhoseListFailedAreNotKeptThroughIt(): void
    {
        $day = static fn(int $ago): string => gmdate('Y-m-d', time() - $ago * 86400);
        $this->seriesHeldSince(range(1, 9), $day(5) . ' 00:00:01');
        $this->markCovered($day(5) . ' 00:00:00');
        $this->provider->changes['series:' . $day(4)] = null;
        $this->provider->changeFailures['series:' . $day(3)] = MetadataProviderFailure::BadAnswer;
        $this->provider->changes['series:' . $day(1)] = null;

        self::assertSame(range(1, 8), $this->askedUntilLimited(5, []));
        self::assertSame(['last_title' => 5, 'through' => $day(4), 'changed' => []], $this->keptAsks());

        unset($this->provider->changeFailures['series:' . $day(3)]);
        $this->provider->changes['series:' . $day(3)] = null;
        self::assertSame([6, 7, 8, 9, 1, 2, 3, 4, 5], $this->askedUntilLimited(null, ['series:101:' . $day(3) . '..' . $day(1) => true]));
        self::assertSame(['series:101'], $this->provider->fetched, 'The change of the day that failed is fetched.');
    }

    /**
     * A refresh that ends among the asks of one chunk fetches none that the chunk found. They are kept,
     * so the next refresh fetches them before its first ask, and a library whose every refresh ends
     * within one chunk still reaches its last series.
     */
    public function testTheSeriesFoundAsTheRefreshEndsAreFetchedByTheNextWithNoOtherAsk(): void
    {
        $yesterday = gmdate('Y-m-d', time() - 86400);
        $this->seriesHeldSince(range(1, 9), $yesterday . ' 00:00:01');
        $this->markCovered($yesterday . ' 00:00:00');
        $this->provider->changes['series:' . $yesterday] = null;

        self::assertSame(range(1, 6), $this->askedUntilLimited(3, ['series:102' => true]));
        self::assertSame([], $this->provider->fetched);
        self::assertSame(['last_title' => 3, 'through' => $yesterday, 'changed' => [2]], $this->keptAsks());

        // The next one ends at the first series it asks, which leaves the place where it was.
        self::assertSame([4, 5, 6], $this->askedUntilLimited(3, []));
        self::assertSame(['series:102'], $this->provider->fetched);
        self::assertSame(3, $this->keptAsks()['last_title'] ?? null);

        self::assertSame(range(4, 9), $this->askedUntilLimited(null, []));
        self::assertSame(['series:102'], $this->provider->fetched, 'It is fetched once.');
        self::assertNull($this->keptAsks());
    }

    /**
     * After a gap longer than the feed's window, the titles fetched before the window are fetched
     * before the first ask, so the days the asks count as read leave none of them behind.
     */
    public function testTheTitlesFetchedBeforeTheWindowAreFetchedBeforeTheFirstAsk(): void
    {
        $day = static fn(int $ago): string => gmdate('Y-m-d', time() - $ago * 86400);
        $window = SettingsRegistry::METADATA_PROVIDER_CHANGE_FEED_WINDOW_DAYS;
        $this->seriesHeldSince([1], $day($window + 5) . ' 00:00:01');
        $this->seriesHeldSince(range(2, 9), $day(10) . ' 00:00:01');
        $this->markCovered($day($window + 5) . ' 00:00:00');
        $this->provider->changes['series:' . $day(3)] = null;

        self::assertSame(range(2, 8), $this->askedUntilLimited(5, []));
        self::assertSame(['series:101'], $this->provider->fetched);

        $stats = $this->refresh();
        self::assertSame(0, $stats->staleTitles, 'It is not fetched again.');
        self::assertSame(['series:101'], $this->provider->fetched);
    }

    /**
     * The titles the lists named, and the movies of a day the provider cannot list, are fetched
     * before the first series is asked, so a refresh that ends while it asks keeps them too.
     */
    public function testTheTitlesFoundBeforeTheAsksAreFetchedBeforeTheFirstAsk(): void
    {
        $day = static fn(int $ago): string => gmdate('Y-m-d', time() - $ago * 86400);
        $limit = SettingsRegistry::METADATA_PROVIDER_RATE_LIMITED_REQUEST_LIMIT;
        foreach (range(1, $limit + 1) as $titleId) {
            $this->heldSeries($titleId, $day(2) . ' 00:00:01');
            $this->provider->titles['series:' . (100 + $titleId)] = FakeMetadataProviderTitles::title((string) (100 + $titleId), MediaKind::Series, 'Show ' . $titleId);
            $this->provider->dayChanges['series:' . (100 + $titleId)] = MetadataProviderFailure::RateLimited;
        }
        $this->heldMovie(50, $day(2) . ' 00:00:01');
        $this->provider->titles['movie:150'] = FakeMetadataProviderTitles::title('150', MediaKind::Movie, 'Film 50');
        $this->markCovered($day(2) . ' 00:00:00');
        $this->provider->changes['series:' . $day(1)] = ['101'];
        $this->provider->changes['series:' . $day(2)] = null;
        $this->provider->changes['movie:' . $day(1)] = null;
        $progress = new RecordingWorkProgress();

        $result = $this->service()->refreshChanged($this->connection(), $progress);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(MetadataProviderFailure::RateLimited, $result->getValue()->endedBy);
        self::assertSame(['movie:150', 'series:101'], $this->sorted($this->provider->fetched), 'The listed series and the movie were fetched before the asks ended the pass.');
        self::assertContains('Fetching 0 of 2 titles that changed', $progress->lines);
        self::assertContains('Fetching 2 of 2 titles that changed', $progress->lines);
    }

    /** The titles fetched before the days cannot be read, so nothing was asked and the days stay unread for the next refresh. */
    public function testDaysWhoseTitlesCannotBeReadStayUnread(): void
    {
        $day = static fn(int $ago): string => gmdate('Y-m-d', time() - $ago * 86400);
        $this->heldSeries(1, $day(8) . ' 00:00:01');
        $this->provider->titles['series:101'] = FakeMetadataProviderTitles::title('101', MediaKind::Series, 'Show 1');
        $this->markCovered($day(8) . ' 00:00:00');
        $this->provider->changes['series:' . $day(6)] = null;
        $this->provider->changes['series:' . $day(3)] = null;
        $this->heldTitlesUnread = true;

        $this->refresh();

        self::assertSame([], $this->provider->dayChecks);
        self::assertSame($day(6), substr($this->coveredThrough(), 0, 10), 'The next refresh starts at the first of the days.');

        $this->heldTitlesUnread = false;
        $this->refresh();

        self::assertSame(['series:101:' . $day(6) . '..' . $day(3)], $this->provider->dayChecks);
    }

    /** The titles of the providers, or a repository whose read of the titles fetched before a day fails. */
    private function titleRows(MediaTitleOwedMergeRepository $owedMerges): MetadataProviderTitleRepository
    {
        if (!$this->heldTitlesUnread) {
            return new MetadataProviderTitleRepository($this->main, $this->logger, $this->factory, $owedMerges);
        }

        return new class ($this->main, $this->logger, $this->factory, $owedMerges) extends MetadataProviderTitleRepository {
            #[\Override]
            public function providerIdsFetchedBefore(int $connectionId, MediaKind $kind, string $instant): Result
            {
                return Result::databaseFailure('The titles could not be read.');
            }
        };
    }

    /** A Stop ends the process between two windows, and the next refresh asks from the start of the days again. */
    public function testAStopBetweenTwoWindowsLeavesTheDaysUnread(): void
    {
        $day = static fn(int $ago): string => gmdate('Y-m-d', time() - $ago * 86400);
        $this->heldSeries(1, $day(21) . ' 00:00:01');
        $this->provider->titles['series:101'] = FakeMetadataProviderTitles::title('101', MediaKind::Series, 'Show 1');
        $covered = $day(21) . ' 00:00:00';
        $this->markCovered($covered);
        $this->provider->changes['series:' . $day(20)] = null;
        $this->provider->changes['series:' . $day(3)] = null;
        $this->provider->dayChanges['series:101:' . $day(3) . '..' . $day(3)] = true;
        $stop = new class implements WorkProgressListener {
            private int $checks = 0;

            public function advance(int $done, int $total, string $detail = ''): void {}

            public function note(string $detail, float $unitFraction = 0.0, ?ProgressCount $count = null): void
            {
                if (str_starts_with($detail, 'Checking') && ++$this->checks === 2) {
                    (new ThrowingOperation())();
                }
            }
        };
        $this->expectException(\RuntimeException::class);

        // `finally`, because the listener's throw is the process stopping and has to end the run.
        try {
            $this->service()->refreshChanged($this->connection(), $stop)
                ->log(new ResultHandler(self::createStub(\App\Core\Logging\LoggerInterface::class)), __METHOD__);
        } finally {
            self::assertCount(1, $this->provider->dayChecks, 'The stop came after the first window.');
            self::assertSame($covered, $this->coveredThrough());
            $this->provider->dayChecks = [];
            $this->refresh();
            self::assertCount(2, $this->provider->dayChecks);
            self::assertSame(['series:101'], $this->provider->fetched, 'The change in the second window alone is fetched.');
        }
    }

    /** A series whose episodes were fetched before its title holds the days since its episodes' fetch as unread. */
    public function testASeriesIsAskedFromTheEarlierOfItsTwoFetches(): void
    {
        $day = static fn(int $ago): string => gmdate('Y-m-d', time() - $ago * 86400);
        $this->heldSeries(1, $day(2) . ' 12:00:00');
        $this->heldSeries(2, $day(2) . ' 12:00:00');
        $this->exec("UPDATE metadataprovider_titles SET episodes_fetched_at = '" . $day(9) . " 12:00:00' WHERE media_title_id = 1");
        $this->markCovered($day(10) . ' 00:00:00');
        $this->provider->changes['series:' . $day(8)] = null;
        $this->provider->changes['series:' . $day(5)] = null;

        $this->refresh();

        self::assertSame(['series:101:' . $day(8) . '..' . $day(5)], $this->provider->dayChecks);
    }

    /**
     * A series whose answer failed may have changed, so its episode orders are fetched again too, as
     * a changed series' are, because the days count as read afterwards and no later refresh asks.
     */
    public function testASeriesWhoseAnswerFailedHasItsOrdersFetchedAgain(): void
    {
        $this->seriesInTwoSeasons();
        $this->episodes->episodes['10|aired|'] = [
            new MetadataProviderEpisode(1, 1, null, '41', 'The Amber Gate', '2026-01-01', null),
            new MetadataProviderEpisode(2, 1, null, '42', 'Salt and Copper', '2026-01-02', null),
        ];
        $this->sync([1]);
        $yesterday = gmdate('Y-m-d', time() - 86400);
        $this->exec("UPDATE metadataprovider_titles SET fetched_at = '" . gmdate('Y-m-d H:i:s', time() - 2 * 86400) . "'");
        $this->askedAsNow();
        $this->markCovered($yesterday . ' 00:00:00');
        $this->episodes->asked = [];
        $this->provider->changes['series:' . $yesterday] = null;
        $this->provider->dayChanges['series:10'] = MetadataProviderFailure::BadAnswer;

        $this->refresh();

        $orders = ['10|absolute|', '10|dvd|g-dvd', '10|alternate|g-arc'];
        self::assertSame($orders, array_values(array_intersect($this->episodes->asked, $orders)));
    }

    /**
     * The line that says the refresh reads a day's list, the line that says it checks each title,
     * and the line that says it fetches, are each written at once, because the work after each calls no listener for a while, and a line
     * given within a few tenths of a second of the one before would wait until then.
     */
    public function testEachLineThatChangesTheWorkIsWrittenAtOnce(): void
    {
        $yesterday = gmdate('Y-m-d', time() - 86400);
        $this->heldSeries(1, $yesterday . ' 00:00:01');
        $this->markCovered($yesterday . ' 00:00:00');
        $this->provider->changes['series:' . $yesterday] = null;
        $progress = new class implements WorkProgressListener, LineChangeListener {
            /** @var list<string> */
            public array $events = [];

            public function advance(int $done, int $total, string $detail = ''): void
            {
                $this->events[] = $detail;
            }

            public function note(string $detail, float $unitFraction = 0.0, ?ProgressCount $count = null): void
            {
                $this->events[] = $detail;
            }

            public function writeNextLine(): void
            {
                $this->events[] = 'write the next line at once';
            }
        };

        $result = $this->service()->refreshChanged($this->connection(), $progress);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $day = (new \DateTimeImmutable($yesterday))->format('M j, Y');
        $check = array_search('Checking 0 of 1 series for ' . $day, $progress->events, true);
        $fetch = array_search('fetching the titles that changed and the titles due to be fetched again', $progress->events, true);
        $read = array_search('reading the list of changes for ' . $day, $progress->events, true);
        self::assertIsInt($check);
        self::assertIsInt($fetch);
        self::assertIsInt($read);
        self::assertSame('write the next line at once', $progress->events[$check - 1]);
        self::assertSame('write the next line at once', $progress->events[$fetch - 1]);
        self::assertSame('write the next line at once', $progress->events[$read - 1], 'A day is read in requests that call no listener until it is read.');
    }

    /**
     * A window holds at most as many days as one ask takes, so two such days 14 days apart, a span
     * of 15 days, are asked in two windows, and the series that changed on neither is not fetched.
     */
    public function testTwoUnlistedDaysFourteenDaysApartAreAskedInTwoWindows(): void
    {
        $day = static fn(int $ago): string => gmdate('Y-m-d', time() - $ago * 86400);
        $this->heldSeries(1, $day(21) . ' 00:00:01');
        $this->markCovered($day(21) . ' 00:00:00');
        $this->provider->changes['series:' . $day(20)] = null;
        $this->provider->changes['series:' . $day(6)] = null;

        $this->refresh();

        self::assertSame(['series:101:' . $day(20) . '..' . $day(20), 'series:101:' . $day(6) . '..' . $day(6)], $this->provider->dayChecks);
        self::assertSame([], $this->provider->fetched);
    }

    /** A series fetched after the unlisted day ended holds its change already, so it is not asked about the day. */
    public function testASeriesFetchedAfterTheUnlistedDayEndedIsNotAsked(): void
    {
        $yesterday = gmdate('Y-m-d', time() - 86400);
        $this->heldSeries(1, $yesterday . ' 10:00:00');
        $this->heldSeries(2, gmdate('Y-m-d') . ' 00:00:01');
        $this->markCovered($yesterday . ' 00:00:00');
        $this->provider->changes['series:' . $yesterday] = null;

        $this->refresh();

        self::assertSame(['series:101:' . $yesterday . '..' . $yesterday], $this->provider->dayChecks);
        self::assertSame([], $this->provider->fetched);
    }

    /**
     * From a provider that keeps no change list per title, as TheTVDB, a day it cannot list in
     * full fetches again every title of that day's kind fetched before it ended, and no title of
     * the other kind.
     */
    public function testADayAProviderWithoutTitleChangeListsCannotListFetchesOnlyItsOwnKind(): void
    {
        $yesterday = gmdate('Y-m-d', time() - 86400);
        $this->heldSeries(1, $yesterday . ' 00:00:01');
        $this->provider->titles['series:101'] = FakeMetadataProviderTitles::title('101', MediaKind::Series, 'Show 1');
        $this->heldMovie(2, $yesterday . ' 00:00:01');
        $this->markCovered($yesterday . ' 00:00:00');
        $this->provider->keepsTitleChanges = false;
        $this->provider->changes['series:' . $yesterday] = null;
        $this->logger = $spy = new SpyLogger();

        $stats = $this->refresh();

        self::assertSame(['series:101'], $this->provider->fetched);
        self::assertSame([], $this->provider->dayChecks);
        self::assertSame(1, $stats->unlistedDayTitles);
        self::assertStringContainsString('Days too long to list: 1 title fetched again.', $stats->summary('TMDB'));
        self::assertStringContainsString('so Tabularr fetches again the 1 series it fetched before that day ended.', implode("\n", $spy->messagesAt(LogLevel::Warning)));
    }

    public function testAPassWhoseAnswersCannotBeWrittenAsksTheProviderForNoFurtherChunk(): void
    {
        $count = SettingsRegistry::METADATA_PROVIDER_TITLE_CHUNK + 40;
        $ids = range(1, $count);
        foreach ($ids as $titleId) {
            $this->title($titleId, '/movies/Film ' . $titleId, 'movie');
            $this->sonarr($titleId, ['tmdb_id' => 1000 + $titleId]);
            $this->provider->titles['movie:' . (1000 + $titleId)] = FakeMetadataProviderTitles::title((string) (1000 + $titleId), MediaKind::Movie, 'Film ' . $titleId);
        }
        // A full disk fails every write of an answer, and the reads still work.
        $this->exec("CREATE TEMP TRIGGER disk_is_full BEFORE INSERT ON main.metadataprovider_titles BEGIN SELECT RAISE(FAIL, 'database or disk is full'); END");

        $stats = $this->sync($ids, found: $ids);

        self::assertCount(SettingsRegistry::METADATA_PROVIDER_TITLE_CHUNK, $this->provider->fetched, 'The chunk whose answers were lost is the last one the provider is asked for.');
        self::assertSame($ids, $this->owed(), 'Every title stays owed, so the next scan asks for it.');
        self::assertSame([], $this->rows('SELECT connection_id FROM runtime.metadataprovider_passes'), 'A write that failed says nothing about the provider.');
        self::assertNull($stats->endedBy);
    }

    public function testEpisodeListsThatCannotBeWrittenStopThePassAndLeaveTheirSeriesOwed(): void
    {
        $count = 2 * SettingsRegistry::METADATA_PROVIDER_EPISODE_SLICE + 1;
        $ids = range(1, $count);
        foreach ($ids as $titleId) {
            $this->title($titleId, '/tv/Show ' . $titleId);
            $this->sonarr($titleId, ['tmdb_id' => 1000 + $titleId]);
            $this->provider->titles['series:' . (1000 + $titleId)] = FakeMetadataProviderTitles::title((string) (1000 + $titleId), MediaKind::Series, 'Show ' . $titleId);
        }
        // The titles' own answers are written, and then the disk fills before the first episode list is.
        $this->exec("CREATE TEMP TRIGGER disk_is_full BEFORE UPDATE OF episodes_fetched_at ON main.metadataprovider_titles BEGIN SELECT RAISE(FAIL, 'database or disk is full'); END");

        $this->sync($ids, found: $ids);

        self::assertCount(SettingsRegistry::METADATA_PROVIDER_EPISODE_SLICE, $this->episodes->asked, 'The slice whose lists were lost is the last one asked for.');
        self::assertSame($ids, $this->owed(), 'Every series stays owed its episodes.');
    }

    public function testADayTheProviderAnsweredWithAnErrorStaysUnreadAndRefetchesNoTitle(): void
    {
        $today = gmdate('Y-m-d');
        $this->title(1, '/movies/Film', 'movie');
        $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, fetched_at, created_at, updated_at) VALUES (1, 3, 'themoviedb', '10', 'source_id', '" . $today . " 00:00:01', '" . self::NOW . "', '" . self::NOW . "')");
        $this->askedAsNow();
        $this->sonarr(1, ['tmdb_id' => 10]);
        $this->markCovered($today . ' 00:00:00');
        // A 500 or a page that is no JSON is a bad answer, which says nothing about how long the day's list is.
        $this->provider->changeFailures['movie:' . $today] = MetadataProviderFailure::BadAnswer;
        $this->provider->titles['movie:10'] = FakeMetadataProviderTitles::title('10', MediaKind::Movie, 'Film');

        $stats = $this->refresh();

        self::assertSame([], $this->provider->fetched, 'One failed page of the feed does not fetch the whole library again.');
        self::assertSame(0, $stats->staleTitles);
        self::assertSame($today . ' 00:00:00', $this->coveredThrough(), 'The next refresh reads the day again.');
    }

    public function testADayWhoseReadTimedOutStaysUnreadAndTheFeedIsCoveredOnlyThroughItsStart(): void
    {
        $first = gmdate('Y-m-d', time() - 2 * 86400);
        $second = gmdate('Y-m-d', time() - 86400);
        $this->title(1, '/tv/Third Day');
        $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, fetched_at, created_at, updated_at) VALUES (1, 3, 'themoviedb', '10', 'source_id', '" . gmdate('Y-m-d H:i:s', time() - 3 * 86400) . "', '" . self::NOW . "', '" . self::NOW . "')");
        $this->askedAsNow();
        $this->sonarr(1, ['tmdb_id' => 10]);
        $this->exec("UPDATE connections SET properties_json = '{\"change_feed_through\":\"" . $first . " 00:00:00\"}' WHERE id = 3");
        $this->provider->changeFailures['series:' . $second] = MetadataProviderFailure::Unreachable;
        $this->provider->changes['series:' . gmdate('Y-m-d')] = ['10'];
        $this->provider->titles['series:10'] = FakeMetadataProviderTitles::title('10', MediaKind::Series, 'Third Day');

        $stats = $this->refresh();

        self::assertNull($stats->endedBy, 'One timed out page does not end the pass.');
        self::assertSame(['series:10'], $this->provider->fetched, 'The days after the unread one are still read.');
        self::assertContains('series:' . gmdate('Y-m-d'), $this->provider->feedReads);
        self::assertSame($second . ' 00:00:00', $this->coveredThrough(), 'The next refresh reads the unread day again.');
    }

    public function testTheRefreshFetchesEveryTitlePastTheAgeLimitAtOnce(): void
    {
        $today = gmdate('Y-m-d');
        foreach ([1, 2, 3] as $titleId) {
            $this->heldMovie($titleId, gmdate('Y-m-d H:i:s', time() - (SettingsRegistry::METADATA_PROVIDER_REFETCH_AGE_DAYS + $titleId) * 86400));
        }
        $this->heldMovie(4, $today . ' 00:00:01');
        $this->markCovered($today . ' 00:00:00');

        $stats = $this->refresh();

        self::assertSame(['movie:101', 'movie:102', 'movie:103'], $this->sorted($this->provider->fetched), 'A feed that names no title still refetches every one past the limit, and none fetched today.');
        self::assertSame(3, $stats->staleTitles);
        self::assertSame(0, $stats->agedTitles);
    }

    public function testTheRefreshTakesTheDaysSliceOfTheOldestTitlesAheadOfTheAgeLimit(): void
    {
        $today = gmdate('Y-m-d');
        $day = gmdate('Y-m-d', time() - 140 * 86400);
        for ($titleId = 1; $titleId <= 22; $titleId++) {
            $this->heldMovie($titleId, $day . sprintf(' 00:00:%02d', 23 - $titleId));
        }
        $this->heldMovie(23, $today . ' 00:00:01');
        $this->markCovered($today . ' 00:00:00');

        $stats = $this->refresh();

        self::assertSame(['movie:121', 'movie:122'], $this->sorted($this->provider->fetched), '22 titles with 11 refreshes left before the limit take 2 a day, the oldest first.');
        self::assertSame(2, $stats->agedTitles);
        self::assertSame(0, $stats->staleTitles);
    }

    public function testTheRefreshTakesTheDaysSliceOfTheTitlesMarkedForTheFactsTabularrStartedKeeping(): void
    {
        $today = gmdate('Y-m-d');
        for ($titleId = 1; $titleId <= 30; $titleId++) {
            $this->heldMovie($titleId, $today . ' 00:00:01');
        }
        $this->exec("UPDATE metadataprovider_titles SET refetch_due_by = '" . gmdate('Y-m-d', time() + 14 * 86400) . "'");
        $this->markCovered($today . ' 00:00:00');

        $stats = $this->refresh();

        self::assertSame(['movie:101', 'movie:102'], $this->sorted($this->provider->fetched), '30 titles due in 14 days, with 15 refreshes left, take 2 a day, the lowest title first.');
        self::assertSame(2, $stats->factTitles);
        self::assertSame(0, $stats->agedTitles);
        self::assertSame([['marked' => 30]], $this->rows('SELECT COUNT(*) AS marked FROM metadataprovider_titles WHERE refetch_due_by IS NOT NULL'), 'The fake answers no title, so a failed fetch keeps the mark for the next refresh.');
    }

    public function testATitleWhoseMarkIsDueTodayOrPastIsFetchedTodayAndItsAnswerClearsTheMark(): void
    {
        $today = gmdate('Y-m-d');
        $this->heldMovie(1, $today . ' 00:00:01');
        $this->heldMovie(2, $today . ' 00:00:01');
        $this->heldMovie(3, $today . ' 00:00:01');
        $this->exec("UPDATE metadataprovider_titles SET refetch_due_by = '" . gmdate('Y-m-d', time() - 86400) . "' WHERE media_title_id IN (1, 2)");
        $this->markCovered($today . ' 00:00:00');
        foreach ([101, 102] as $id) {
            $this->provider->titles['movie:' . $id] = new MetadataProviderTitle((string) $id, MediaKind::Movie, 'Film', 'Film', 2026, 'en', externalIds: ['tmdb' => (string) $id], facts: new MetadataProviderTitleFacts(voteCount: 12, budget: 5000000, productionCountries: ['US', 'GB']));
        }

        $stats = $this->refresh();

        self::assertSame(['movie:101', 'movie:102'], $this->sorted($this->provider->fetched), 'A title past its due day has one refresh left, so every such title is fetched.');
        self::assertSame(2, $stats->factTitles);
        self::assertSame(
            [
                ['media_title_id' => 1, 'refetch_due_by' => null, 'vote_count' => 12, 'budget' => 5000000, 'production_countries_json' => '["US","GB"]'],
                ['media_title_id' => 2, 'refetch_due_by' => null, 'vote_count' => 12, 'budget' => 5000000, 'production_countries_json' => '["US","GB"]'],
                ['media_title_id' => 3, 'refetch_due_by' => null, 'vote_count' => null, 'budget' => null, 'production_countries_json' => null],
            ],
            $this->rows('SELECT media_title_id, refetch_due_by, vote_count, budget, production_countries_json FROM metadataprovider_titles ORDER BY media_title_id'),
        );
    }

    public function testATitleFurtherFromTheAgeLimitThanTheLookAheadIsLeftToTheFeed(): void
    {
        $lookAhead = SettingsRegistry::METADATA_PROVIDER_REFETCH_AGE_DAYS - SettingsRegistry::METADATA_PROVIDER_REFETCH_SPREAD_DAYS;
        $this->heldMovie(1, gmdate('Y-m-d', time() - ($lookAhead - 1) * 86400) . ' 00:00:00');
        $this->heldMovie(2, gmdate('Y-m-d', time() - ($lookAhead + 1) * 86400) . ' 00:00:00');
        $this->markCovered(gmdate('Y-m-d') . ' 00:00:00');

        $stats = $this->refresh();

        self::assertSame(['movie:102'], $this->provider->fetched, 'Only the title within the look-ahead of the limit is in the slice.');
        self::assertSame(1, $stats->agedTitles);
    }

    public function testTheRefreshDoesNotAskATitleNoFetchEverAnswered(): void
    {
        $today = gmdate('Y-m-d');
        $this->title(1, '/movies/Unknown', 'movie');
        $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, failed_at, failure, created_at, updated_at) VALUES (1, 3, 'themoviedb', '101', 'source_id', '" . gmdate('Y-m-d H:i:s', time() - 400 * 86400) . "', 'TMDB holds nothing at /movie/101.', '" . self::NOW . "', '" . self::NOW . "')");
        $this->sonarr(1, ['tmdb_id' => 101]);
        $this->markCovered($today . ' 00:00:00');

        $stats = $this->refresh();

        self::assertSame([], $this->provider->fetched, 'A not found answer is settled, so the daily refresh leaves it to the owed list and Scan & Update.');
        self::assertSame(0, $stats->staleTitles);
    }

    public function testAFeedNeverReadStartsAtTheOldestFetchRatherThanTheWindow(): void
    {
        $first = gmdate('Y-m-d', time() - 3 * 86400);
        $this->heldMovie(1, $first . ' 08:00:00');
        $this->heldMovie(2, gmdate('Y-m-d H:i:s'));

        $stats = $this->refresh();

        self::assertSame('movie:' . $first, $this->provider->feedReads[0], 'Each held title holds the data as it stood at its fetch, so no earlier day is read.');
        self::assertSame(4, $stats->feedDays);
        self::assertSame(0, $stats->staleTitles);
    }

    public function testACoverageGapInsideTheWindowIsReadFromTheFeedRatherThanRefetched(): void
    {
        $covered = gmdate('Y-m-d', time() - 45 * 86400);
        $this->heldMovie(1, gmdate('Y-m-d H:i:s', time() - 50 * 86400));
        $this->markCovered($covered . ' 00:00:00');

        $stats = $this->refresh();

        self::assertGreaterThan(45, SettingsRegistry::METADATA_PROVIDER_CHANGE_FEED_WINDOW_DAYS);
        self::assertSame('movie:' . $covered, $this->provider->feedReads[0]);
        self::assertSame(46, $stats->feedDays);
        self::assertSame(0, $stats->staleTitles, 'A refresh 45 days late reads 46 days of feed and refetches no title for the gap.');
    }

    public function testAFailedFetchClearsDataOlderThanTheKeepLimitAndKeepsYoungerData(): void
    {
        $expired = gmdate('Y-m-d H:i:s', time() - (SettingsRegistry::METADATA_PROVIDER_KEEP_DAYS + 1) * 86400);
        $kept = gmdate('Y-m-d H:i:s', time() - 86400);
        $this->title(1, '/tv/Expired');
        $this->title(2, '/tv/Kept');
        $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, title, poster_path, backdrop_path, artwork_flags, fetched_at, created_at, updated_at) VALUES (1, 3, 'themoviedb', '10', 'source_id', 'Expired', '/p.jpg', '/b.jpg', 5, '{$expired}', '" . self::NOW . "', '" . self::NOW . "'), (2, 3, 'themoviedb', '20', 'source_id', 'Kept', '/p.jpg', '/b.jpg', 5, '{$kept}', '" . self::NOW . "', '" . self::NOW . "')");
        $this->sonarr(1, ['tmdb_id' => 10]);
        $this->sonarr(2, ['tmdb_id' => 20]);
        $this->exec(EpisodeMapRows::set(['episodes_fit' => 1, 'episodes_at_number' => 5, 'episodes_at_another' => 0, 'episodes_without_match' => 0, 'episodes_to_review' => 0, 'newest_episode_fits' => 1, 'episode_map_key' => 'key']));
        $this->provider->failures['series:10'] = MetadataProviderFailure::NotFound;
        $this->provider->failures['series:20'] = MetadataProviderFailure::NotFound;
        foreach ([1, 2] as $titleId) {
            $this->exec("INSERT INTO media_title_names (media_title_id, connection_id, kind, language, name, name_normalized) VALUES ({$titleId}, 3, 'alternate', 'en', 'Name', 'name')");
        }

        $stats = $this->sync([1, 2], forceFetch: true);

        self::assertNull($this->row(1)['title']);
        self::assertNull($this->row(1)['fetched_at']);
        self::assertSame([null, null, null], [$this->row(1)['poster_path'], $this->row(1)['backdrop_path'], $this->row(1)['artwork_flags']], 'A cleared row keeps no artwork.');
        self::assertSame([null, null, null, null], [$this->row(1)['episodes_fit'], $this->row(1)['episodes_at_number'], $this->row(1)['newest_episode_fits'], $this->row(1)['episode_map_key']], 'A cleared row counts no file.');
        self::assertSame(5, $this->row(2)['episodes_at_number']);
        self::assertSame(['/p.jpg', '/b.jpg', 5], [$this->row(2)['poster_path'], $this->row(2)['backdrop_path'], $this->row(2)['artwork_flags']]);
        self::assertSame([], $this->rows('SELECT id FROM media_title_names WHERE media_title_id = 1'), 'A cleared row takes its names with it.');
        self::assertSame('Kept', $this->row(2)['title']);
        self::assertSame($kept, $this->row(2)['fetched_at']);
        self::assertNotNull($this->row(2)['failed_at']);
        self::assertCount(1, $this->rows('SELECT id FROM media_title_names WHERE media_title_id = 2'));
        self::assertEqualsCanonicalizing([1, 2], $stats->failedTitleIds(), 'Both failed titles are merged again after the pass.');
        self::assertSame([['media_title_id' => 1]], $this->rows('SELECT media_title_id FROM owed_title_merges'), 'The cleared title owes its merge in the database.');
    }

    public function testASeriesIsFetchedWithItsSeasonsAndEpisodesInSonarrsOrder(): void
    {
        $this->title(1, '/tv/Show');
        $this->sonarr(1, ['tmdb_id' => 10, 'episode_order' => 'dvd', 'episode_order_name' => 'DVD Order']);
        $this->provider->titles['series:10'] = self::seriesWithOrders('10');
        $this->episodes->episodes['10|dvd|g-dvd'] = [FakeMetadataProviderEpisodes::episode(1, 1, 'Serenity'), FakeMetadataProviderEpisodes::episode(1, 2, 'The Train Job')];

        $stats = $this->sync([1]);

        self::assertSame(['10|dvd|g-dvd', '10|absolute|', '10|dvd|g-dvd', '10|alternate|g-arc'], $this->episodes->asked, 'The first DVD group TMDB offers, then the orders of the new series but Aired.');
        self::assertSame(1, $stats->episodeTitles);
        $row = $this->row(1);
        self::assertSame(['dvd', 'DVD Order', 'dvd', 'media_manager', 0], [$row['episode_order'], $row['episode_order_name'], $row['episode_order_request'], $row['episode_order_source'], $row['episode_order_fell_back']]);
        self::assertNotNull($row['episodes_fetched_at']);
        self::assertSame([['season_number' => 1, 'episode_number' => 1, 'name' => 'Serenity'], ['season_number' => 1, 'episode_number' => 2, 'name' => 'The Train Job']], $this->episodeRows());
        self::assertSame([['season_number' => 1, 'poster_path' => '/season-1.jpg']], $this->rows('SELECT season_number, poster_path FROM metadataprovider_volumes'), 'A season keeps its poster.');
        self::assertSame(['/still-1-1.jpg', '/still-1-2.jpg'], array_column($this->rows('SELECT still_path FROM metadataprovider_entries ORDER BY episode_number'), 'still_path'), 'An episode keeps its still.');
        self::assertCount(4, Json::decodeArrayOrEmpty(Cast::toString($row['episode_orders_json'] ?? null)), 'The orders TMDB offers are kept for the detail panel.');

        $this->sync([1]);

        self::assertSame(['series:10'], $this->provider->fetched, 'A series whose episodes hold its order is not fetched again.');
    }

    public function testAPersonsChoiceWinsAndChangingTheOrderReplacesTheSeasonRows(): void
    {
        $this->title(1, '/tv/Show');
        $this->sonarr(1, ['tmdb_id' => 10]);
        $this->provider->titles['series:10'] = self::seriesWithOrders('10');
        $this->episodes->episodes['10|aired|'] = [FakeMetadataProviderEpisodes::episode(1, 1, 'Aired One'), FakeMetadataProviderEpisodes::episode(2, 1, 'Aired Two')];
        $this->episodes->episodes['10|alternate|g-arc'] = [FakeMetadataProviderEpisodes::episode(1, 1, 'Arc One')];
        $this->sync([1]);
        self::assertSame(['aired', 'default'], [$this->row(1)['episode_order'], $this->row(1)['episode_order_source']]);

        self::assertTrue((new MetadataProviderTitleChoiceRepository($this->main, $this->logger, $this->factory))
            ->chooseOrder(1, FakeMetadataProviderTitles::TYPE, new MetadataProviderEpisodeOrder(EpisodeOrder::Alternate, 'Story Arcs', 'g-arc'))->isSuccess());
        $this->sync([1]);

        self::assertSame(['10|aired|', '10|absolute|', '10|dvd|g-dvd', '10|alternate|g-arc', '10|alternate|g-arc'], $this->episodes->asked);
        self::assertSame(['alternate', 'Story Arcs', 'id:g-arc', 'user'], [$this->row(1)['episode_order'], $this->row(1)['episode_order_name'], $this->row(1)['episode_order_request'], $this->row(1)['episode_order_source']]);
        self::assertSame([['season_number' => 1, 'episode_number' => 1, 'name' => 'Arc One']], $this->episodeRows(), 'The aired rows are gone.');
        self::assertSame([['season_number' => 1]], $this->rows('SELECT season_number FROM metadataprovider_volumes'));
    }

    public function testAPersonsChoiceOfTheOrderTheEpisodesHoldIsRecordedWithoutAFetch(): void
    {
        $this->title(1, '/tv/Show');
        $this->sonarr(1, ['tmdb_id' => 10]);
        $this->provider->titles['series:10'] = self::seriesWithOrders('10');
        $this->episodes->episodes['10|aired|'] = [FakeMetadataProviderEpisodes::episode(1, 1, 'Aired One')];
        $this->sync([1]);
        self::assertSame(['aired', 'aired', 'default'], [$this->row(1)['episode_order'], $this->row(1)['episode_order_request'], $this->row(1)['episode_order_source']]);
        $choices = new MetadataProviderTitleChoiceRepository($this->main, $this->logger, $this->factory);

        self::assertTrue($choices->chooseOrder(1, FakeMetadataProviderTitles::TYPE, new MetadataProviderEpisodeOrder(EpisodeOrder::Aired, ''))->isSuccess());
        $stats = $this->sync([1]);

        self::assertSame(['10|aired|', '10|absolute|', '10|dvd|g-dvd', '10|alternate|g-arc'], $this->episodes->asked, 'The episodes are held in Aired already, so nothing is asked again after the first pass.');
        self::assertSame(['series:10'], $this->provider->fetched);
        self::assertSame(['aired', 'aired', 'user'], [$this->row(1)['episode_order'], $this->row(1)['episode_order_request'], $this->row(1)['episode_order_source']], 'The row records the person as the source, which the numbering reads.');
        self::assertSame([1], $stats->writtenTitleIds(), 'The title owes its merge.');
        self::assertSame([1], $stats->changedTitleIds());

        self::assertTrue($choices->chooseOrder(1, FakeMetadataProviderTitles::TYPE, null)->isSuccess());
        $this->sync([1]);

        self::assertSame(['10|aired|', '10|absolute|', '10|dvd|g-dvd', '10|alternate|g-arc'], $this->episodes->asked);
        self::assertSame('default', $this->row(1)['episode_order_source'], 'Clearing the choice records the default again, still without a fetch.');
        self::assertSame([], $this->sync([1])->writtenTitleIds(), 'A row that records its source already is not written.');
    }

    public function testAnOrderTheProviderDoesNotOfferFallsToAiredWithARecordAndIsNotAskedAgain(): void
    {
        $this->title(1, '/tv/Show');
        $this->sonarr(1, ['tmdb_id' => 10, 'episode_order' => 'alternate', 'episode_order_name' => '2009 Series']);
        $this->provider->titles['series:10'] = self::seriesWithOrders('10');
        $this->episodes->episodes['10|aired|'] = [FakeMetadataProviderEpisodes::episode(1, 1, 'Aired One')];

        $stats = $this->sync([1]);
        $this->sync([1]);

        self::assertSame(['10|aired|', '10|absolute|', '10|dvd|g-dvd', '10|alternate|g-arc'], $this->episodes->asked);
        self::assertSame(1, $stats->episodeFellBack);
        $row = $this->row(1);
        self::assertSame(['aired', 'alternate:2009 Series', 1], [$row['episode_order'], $row['episode_order_request'], $row['episode_order_fell_back']]);
        self::assertSame(['series:10'], $this->provider->fetched);
    }

    public function testAnOfferedGroupTheProviderNoLongerHoldsFallsToAired(): void
    {
        $this->title(1, '/tv/Show');
        $this->sonarr(1, ['tmdb_id' => 10]);
        $this->provider->titles['series:10'] = self::seriesWithOrders('10');
        self::assertTrue((new MetadataProviderTitleChoiceRepository($this->main, $this->logger, $this->factory))
            ->chooseOrder(1, FakeMetadataProviderTitles::TYPE, new MetadataProviderEpisodeOrder(EpisodeOrder::Alternate, 'Story Arcs', 'g-arc'))->isSuccess());
        $this->episodes->failures['10|alternate|g-arc'] = MetadataProviderFailure::NotFound;
        $this->episodes->episodes['10|aired|'] = [FakeMetadataProviderEpisodes::episode(1, 1, 'Aired One')];

        $this->sync([1]);

        self::assertSame(['10|alternate|g-arc', '10|aired|', '10|absolute|', '10|dvd|g-dvd', '10|alternate|g-arc'], $this->episodes->asked);
        self::assertSame(['aired', 1, 'user'], [$this->row(1)['episode_order'], $this->row(1)['episode_order_fell_back'], $this->row(1)['episode_order_source']]);
        self::assertSame([['season_number' => 1, 'episode_number' => 1, 'name' => 'Aired One']], $this->episodeRows());
    }

    public function testAFailedEpisodeFetchKeepsTheEpisodesOfTheSameOrder(): void
    {
        $this->title(1, '/tv/Show');
        $this->sonarr(1, ['tmdb_id' => 10]);
        $this->provider->titles['series:10'] = self::seriesWithOrders('10');
        $this->episodes->episodes['10|aired|'] = [FakeMetadataProviderEpisodes::episode(1, 1, 'Aired One')];
        $this->sync([1]);

        $this->episodes->failures['10|aired|'] = MetadataProviderFailure::Unreachable;
        $stats = $this->sync([1], forceFetch: true);

        self::assertSame(1, $stats->episodeFailed);
        self::assertSame([['season_number' => 1, 'episode_number' => 1, 'name' => 'Aired One']], $this->episodeRows());
        self::assertNotNull($this->row(1)['episodes_failure']);
        self::assertNotNull($this->row(1)['episodes_fetched_at']);
    }

    /** A migration that marks a title for a refetch leaves no request, and a failed refetch keeps its rows and the mark. */
    public function testAFailedEpisodeFetchKeepsEpisodesAMigrationMarkedForARefetch(): void
    {
        $this->title(1, '/tv/Show');
        $this->sonarr(1, ['tmdb_id' => 10, 'episode_order' => 'dvd']);
        $this->provider->titles['series:10'] = self::seriesWithOrders('10');
        $this->episodes->episodes['10|dvd|g-dvd'] = [FakeMetadataProviderEpisodes::episode(1, 1, 'DVD One')];
        $this->sync([1]);
        $this->exec('UPDATE metadataprovider_titles SET episode_order_request = NULL');

        $this->episodes->failures['10|dvd|g-dvd'] = MetadataProviderFailure::Unreachable;
        $this->sync([1]);
        self::assertSame([['season_number' => 1, 'episode_number' => 1, 'name' => 'DVD One']], $this->episodeRows());
        self::assertNull($this->row(1)['episode_order_request']);

        unset($this->episodes->failures['10|dvd|g-dvd']);
        $this->sync([1]);
        self::assertSame('dvd', $this->row(1)['episode_order_request']);
        self::assertSame(['10|dvd|g-dvd', '10|absolute|', '10|dvd|g-dvd', '10|alternate|g-arc', '10|dvd|g-dvd', '10|dvd|g-dvd'], $this->episodes->asked, 'The first pass asks for the orders of the new series but Aired, and the later ones for its episodes alone.');
    }

    /** A group set in Plex is numbered by season as Plex numbers it, so an absolute group joins by season and number. */
    public function testAnAbsoluteGroupSetInAMediaServerIsStoredByItsSeasonNumbers(): void
    {
        $this->title(1, '/tv/Show');
        $this->plex(1, ['tmdb_id' => 10, 'episode_order' => 'alternate', 'episode_order_group' => 'g-dvd', 'remote_episode_order' => 'tmdbGroup-g-dvd', 'remote_episode_order_name' => 'The Movie Database (DVD Order)']);
        $this->provider->titles['series:10'] = self::seriesWithOrders('10');
        $this->episodes->episodes['10|alternate|g-dvd'] = [FakeMetadataProviderEpisodes::episode(1, 1, 'DVD One')];

        $this->sync([1]);

        self::assertSame(['10|alternate|g-dvd', '10|absolute|', '10|dvd|g-dvd', '10|alternate|g-arc'], $this->episodes->asked);
        $row = $this->row(1);
        self::assertSame(['alternate', 'DVD Order', 'id:g-dvd', 'media_server', 0], [$row['episode_order'], $row['episode_order_name'], $row['episode_order_request'], $row['episode_order_source'], $row['episode_order_fell_back']]);
    }

    /** A group the provider does not offer leaves the rest of the chain to answer. */
    public function testAGroupTheProviderDoesNotOfferFallsToSonarrsOrderWithARecord(): void
    {
        $this->title(1, '/tv/Show');
        $this->sonarr(1, ['tmdb_id' => 10, 'episode_order' => 'dvd']);
        $this->plex(1, ['tmdb_id' => 10, 'episode_order' => 'alternate', 'episode_order_group' => 'g-gone', 'remote_episode_order' => 'tmdbGroup-g-gone', 'remote_episode_order_name' => 'The Movie Database (Gone)']);
        $this->provider->titles['series:10'] = self::seriesWithOrders('10');
        $this->episodes->episodes['10|dvd|g-dvd'] = [FakeMetadataProviderEpisodes::episode(1, 1, 'DVD One')];

        $this->sync([1]);
        $this->sync([1]);

        self::assertSame(['10|dvd|g-dvd', '10|absolute|', '10|dvd|g-dvd', '10|alternate|g-arc'], $this->episodes->asked);
        $row = $this->row(1);
        self::assertSame(['dvd', 'id:g-gone', 1], [$row['episode_order'], $row['episode_order_request'], $row['episode_order_fell_back']]);
    }

    /** A new series whose files do not fit the Aired order has every order fetched by the pass that finds it. */
    public function testASeriesThatDoesNotFitHasItsOrdersFetchedOnceByThePassThatFetchesIt(): void
    {
        $this->seriesInTwoSeasons();

        $this->sync([1]);
        self::assertSame(['10|aired|', '10|aired|', '10|absolute|', '10|dvd|g-dvd', '10|alternate|g-arc'], $this->episodes->asked);
        self::assertSame(
            [['episode_order' => 'aired', 'at_number' => 1, 'at_another' => 1], ['episode_order' => 'alternate', 'at_number' => 2, 'at_another' => 0]],
            $this->rows('SELECT episode_order, at_number, at_another FROM metadataprovider_episode_orders ORDER BY episode_order'),
        );
        self::assertSame([], $this->owed());

        $this->sync([1]);
        self::assertCount(5, $this->episodes->asked, 'A current series asks for nothing.');
    }

    /**
     * A media server set to an order that has none of the series' files at their own numbers does
     * not move the series to it in any pass that covers the series, so the episodes stay in the
     * order they are stored in and are not fetched again. Once the files fit that order, it answers.
     */
    public function testAPassDoesNotMoveASeriesToAServersOrderWithNoFileAtItsNumber(): void
    {
        $this->seriesInTwoSeasons();
        $this->episodes->episodes['10|absolute|'] = [
            new MetadataProviderEpisode(1, 2, null, '41', 'The Amber Gate', '2026-01-01', null),
            new MetadataProviderEpisode(1, 3, null, '42', 'Salt and Copper', '2026-01-02', null),
        ];
        $this->sync([1]);
        self::assertSame(
            [['episode_order' => 'absolute', 'at_number' => 0], ['episode_order' => 'aired', 'at_number' => 1], ['episode_order' => 'alternate', 'at_number' => 2]],
            $this->rows('SELECT episode_order, at_number FROM metadataprovider_episode_orders ORDER BY episode_order'),
        );
        $asked = count($this->episodes->asked);

        $this->plex(1, ['episode_order' => 'absolute', 'remote_episode_order' => 'tvdbAbsolute']);
        $this->sync([1]);

        self::assertSame(['aired', 'aired', 'default'], [$this->row(1)['episode_order'], $this->row(1)['episode_order_request'], $this->row(1)['episode_order_source']]);
        self::assertCount($asked, $this->episodes->asked, 'The series is not fetched again.');

        $this->exec("UPDATE metadataprovider_episode_orders SET at_number = 1, at_another = 1 WHERE episode_order = 'absolute'");
        $this->sync([1]);

        self::assertSame(['absolute', 'absolute', 'media_server'], [$this->row(1)['episode_order'], $this->row(1)['episode_order_request'], $this->row(1)['episode_order_source']], 'An order with a file at its number answers.');
    }

    /**
     * A new series whose files fit the Aired order has every other order fetched by the pass that
     * finds it too, as a scan fills in everything a new item needs, and Aired is not asked again,
     * because its episodes are the series' own list the pass stores.
     */
    public function testANewSeriesThatFitsAiredHasItsOtherOrdersFetchedByThePassThatFindsIt(): void
    {
        $this->seriesInTwoSeasons();
        $this->episodes->episodes['10|aired|'] = [
            new MetadataProviderEpisode(1, 1, null, '41', 'The Amber Gate', '2026-01-01', null),
            new MetadataProviderEpisode(2, 1, null, '42', 'Salt and Copper', '2026-01-02', null),
        ];

        $this->sync([1]);
        self::assertSame(['10|aired|', '10|absolute|', '10|dvd|g-dvd', '10|alternate|g-arc'], $this->episodes->asked);
        self::assertSame(['alternate'], array_column($this->rows('SELECT episode_order FROM metadataprovider_episode_orders ORDER BY episode_order'), 'episode_order'), 'The orders that answered with episodes are kept, and Aired is not stored a second time.');

        $this->sync([1]);
        self::assertCount(4, $this->episodes->asked, 'A current series asks for nothing.');
    }

    /**
     * A series' orders are fetched again only on a day the provider's change feed lists the series,
     * so an airing show's orders follow its new episodes and an ended show's are fetched once. A
     * refresh whose feed does not list it, and Scan & Update, keep its stored orders without a
     * request.
     */
    public function testASeriesOrdersAreFetchedAgainOnlyWhenTheChangeFeedListsIt(): void
    {
        $this->seriesInTwoSeasons();
        $this->episodes->episodes['10|aired|'] = [
            new MetadataProviderEpisode(1, 1, null, '41', 'The Amber Gate', '2026-01-01', null),
            new MetadataProviderEpisode(2, 1, null, '42', 'Salt and Copper', '2026-01-02', null),
        ];
        $this->sync([1]);
        $orders = ['10|absolute|', '10|dvd|g-dvd', '10|alternate|g-arc'];
        $yesterday = gmdate('Y-m-d', time() - 86400);
        $beforeTheFeed = function () use ($yesterday): void {
            $this->exec("UPDATE metadataprovider_titles SET fetched_at = '" . gmdate('Y-m-d H:i:s', time() - 2 * 86400) . "'");
            $this->askedAsNow();
            $this->markCovered($yesterday . ' 00:00:00');
            $this->episodes->asked = [];
        };

        $beforeTheFeed();
        $this->provider->changes['series:' . $yesterday] = ['777'];
        $this->refresh();
        self::assertSame([], array_values(array_intersect($this->episodes->asked, $orders)), 'A series the feed does not list keeps its orders without a request.');

        $this->sync([1], forceFetch: true);
        self::assertSame([], array_values(array_intersect($this->episodes->asked, $orders)), 'Scan & Update asks for no order again.');

        $beforeTheFeed();
        $this->provider->changes['series:' . $yesterday] = ['10'];
        $this->refresh();
        self::assertSame($orders, array_values(array_intersect($this->episodes->asked, $orders)), 'A series the feed lists has its orders fetched again.');
    }

    /** A series owed its orders, as each is after the update, is fetched though its stored answer is current. */
    public function testACurrentSeriesWhoseOrdersWereNeverFetchedIsFetched(): void
    {
        $this->seriesInTwoSeasons();
        $this->sync([1]);
        $this->exec('DELETE FROM metadataprovider_episode_orders');
        $this->exec('UPDATE metadataprovider_titles SET episode_lists_fetched_at = NULL');
        $this->exec("INSERT INTO owed_provider_fetches (connection_id, media_title_id, owed_at) VALUES (3, 1, '" . self::NOW . "')");
        $this->episodes->asked = [];

        $this->sync([]);

        self::assertSame(['10|aired|', '10|aired|', '10|absolute|', '10|dvd|g-dvd', '10|alternate|g-arc'], $this->episodes->asked);
        self::assertCount(2, $this->rows('SELECT id FROM metadataprovider_episode_orders'));
        self::assertSame([], $this->owed());
    }

    /** An order that fails waits on its own, so no pass asks for it again until then, and the next that may asks for it alone. */
    public function testAnOrderThatFailsWaitsWhateverPassCoversTheSeries(): void
    {
        $this->seriesInTwoSeasons();
        $this->episodes->failures['10|alternate|g-arc'] = MetadataProviderFailure::BadAnswer;
        $this->sync([1]);
        self::assertSame([['episode_order' => 'aired']], $this->rows('SELECT episode_order FROM metadataprovider_episode_orders WHERE failure IS NULL'));
        self::assertSame([], $this->owed());

        $this->episodes->asked = [];
        $this->sync([1]);
        $this->sync([]);
        self::assertSame([], $this->episodes->asked, 'It waits.');

        unset($this->episodes->failures['10|alternate|g-arc']);
        $this->exec("UPDATE metadataprovider_episode_orders SET next_try_at = '2000-01-01 00:00:00'");
        $this->sync([]);
        self::assertSame(['10|aired|', '10|absolute|', '10|dvd|g-dvd', '10|alternate|g-arc'], $this->episodes->asked, 'The series\' own list, the two orders that answered with no episodes, and the one that failed.');
        self::assertCount(2, $this->rows('SELECT id FROM metadataprovider_episode_orders WHERE failure IS NULL'));
    }

    /** A title matched to another record loses the orders of the record before. */
    public function testARematchDropsTheOrdersOfTheRecordBefore(): void
    {
        $this->seriesInTwoSeasons();
        $this->sync([1]);
        self::assertCount(2, $this->rows('SELECT id FROM metadataprovider_episode_orders'));

        $this->provider->titles['series:20'] = new MetadataProviderTitle('20', MediaKind::Series, 'Show', 'Show', 2020, 'en', externalIds: ['tmdb' => '20']);
        $this->exec('UPDATE mediamanager_titles SET tmdb_id = 20');
        $this->sync([1]);

        self::assertSame('20', $this->row(1)['provider_id']);
        self::assertSame([], $this->rows('SELECT id FROM metadataprovider_episode_orders'));
    }

    /**
     * A series matched to another record loses a person's episode answers, because they name the
     * episodes of the record before, and a "No Episode" there says nothing of the new one. Another
     * series keeps its answers, and a refetch of the same record keeps them.
     */
    public function testARematchTakesBackThePersonsEpisodeAnswersOfTheRecordBefore(): void
    {
        $this->seriesInTwoSeasons();
        $this->otherSeriesWithAnAnswer();
        $this->sync([1]);
        $this->answer(101, '41');
        $this->answer(201, null);

        $this->sync([1], forceFetch: true);
        self::assertSame([101, 201, 301], $this->answeredEntries(), 'A refetch of the same record keeps the answers.');

        $this->provider->titles['series:20'] = new MetadataProviderTitle('20', MediaKind::Series, 'Show', 'Show', 2020, 'en', externalIds: ['tmdb' => '20']);
        $this->exec('UPDATE mediamanager_titles SET tmdb_id = 20 WHERE media_title_id = 1');
        $before = RowCast::int($this->rows('SELECT COALESCE(MAX(id), 0) AS id FROM media_title_events')[0]['id'] ?? null);
        $this->sync([1]);

        self::assertSame('20', $this->row(1)['provider_id']);
        self::assertSame([301], $this->answeredEntries(), 'Only the other series keeps its answer.');
        self::assertSame(
            ['24:0', '24:0'],
            array_map(static fn(array $row): string => RowCast::string($row['action'] ?? null) . ':' . RowCast::string($row['actor'] ?? null), $this->rows("SELECT action, actor FROM media_title_events WHERE id > $before ORDER BY id")),
            'The Title History says Tabularr took the answers back, not a person.',
        );
    }

    /** An earlier connection of the provider holds the series' episodes, so its answers are not the moved record's. */
    public function testARematchOnALaterConnectionKeepsTheAnswersAnEarlierOneHolds(): void
    {
        $this->exec("UPDATE connections SET id = 5 WHERE id = 2");
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (2, 'tmdb-2', 'TMDB 2', 'themoviedb')");
        $this->seriesInTwoSeasons();
        $this->sync([1]);
        $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, fetched_at, episodes_fetched_at, created_at, updated_at)
            VALUES (1, 2, 'themoviedb', '10', 'source_id', '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");
        $this->answer(101, '41');

        $this->provider->titles['series:20'] = new MetadataProviderTitle('20', MediaKind::Series, 'Show', 'Show', 2020, 'en', externalIds: ['tmdb' => '20']);
        $this->exec('UPDATE mediamanager_titles SET tmdb_id = 20 WHERE media_title_id = 1');
        $this->sync([1]);

        self::assertSame([101], $this->answeredEntries());
    }

    public function testAMovieAsksForNoEpisodes(): void
    {
        $this->title(1, '/movies/Film', 'movie');
        $this->satellite('mediamanager_titles', 1, 1, 'radarr', ['tmdb_id' => 550]);
        $this->provider->titles['movie:550'] = FakeMetadataProviderTitles::title('550', MediaKind::Movie, 'Film');

        $this->sync([1]);

        self::assertSame([], $this->episodes->asked);
        self::assertNull($this->row(1)['episodes_fetched_at']);
    }

    public function testARowRecordsItsPlotsCrewAndWhatItWasAskedWith(): void
    {
        $this->title(1, '/tv/Show');
        $this->sonarr(1, ['tmdb_id' => 10]);
        $this->provider->titles['series:10'] = new MetadataProviderTitle('10', MediaKind::Series, 'Show', 'Show', 2020, 'en', externalIds: ['tmdb' => '10'], seasonNumbers: [1], overview: 'A show.', tagline: 'Watch it.');
        $this->episodes->episodes['10|aired|'] = [
            new MetadataProviderEpisode(1, 1, null, '1001', 'One', overview: 'An episode.', directors: ['Ann Lee'], writers: ['Ben Cho', 'Cam Roe']),
            new MetadataProviderEpisode(1, 2, null, '1002', 'Two', overview: 'An episode.'),
        ];
        $this->episodes->seasonPlots = [1 => 'A show.'];
        $this->apiKey = 'a-key-of-my-own';

        $this->sync([1]);

        $row = $this->row(1);
        self::assertSame(
            ['Watch it.', 'en-US', 'US', 1, 'en-US', 1],
            [$row['tagline'], $row['asked_language'], $row['asked_country'], $row['own_key'], $row['episodes_asked_language'], $row['episodes_own_key']],
        );
        self::assertSame(['en-US'], $this->episodes->languages);
        $plots = 'SELECT s.value FROM shared_strings s WHERE s.id = ';
        self::assertSame(
            [['title' => 'A show.', 'season' => 'A show.']],
            $this->rows("SELECT ({$plots} t.summary_id) AS title, ({$plots} v.summary_id) AS season FROM metadataprovider_titles t JOIN metadataprovider_volumes v ON v.media_title_id = t.media_title_id"),
        );
        self::assertSame(
            [
                ['plot' => 'An episode.', 'directors_json' => '["Ann Lee"]', 'writers_json' => '["Ben Cho","Cam Roe"]'],
                ['plot' => 'An episode.', 'directors_json' => null, 'writers_json' => null],
            ],
            $this->rows("SELECT ({$plots} e.summary_id) AS plot, e.directors_json, e.writers_json FROM metadataprovider_entries e ORDER BY e.episode_number"),
        );
        self::assertSame([['n' => 2]], $this->rows('SELECT COUNT(*) AS n FROM shared_strings'), 'A plot four rows hold is stored once for each distinct text.');
    }

    public function testARowRecordsTheFactsItsTitleSeasonsAndEpisodesAnswer(): void
    {
        $this->title(1, '/tv/Show');
        $this->sonarr(1, ['tmdb_id' => 10]);
        $this->provider->titles['series:10'] = new MetadataProviderTitle('10', MediaKind::Series, 'Show', 'Show', 2020, 'en', externalIds: ['tmdb' => '10'], seasonNumbers: [1], slug: 'show', facts: new MetadataProviderTitleFacts(
            networks: ['FOX', 'Disney+'],
            voteCount: 11203,
            wikidataId: 'Q886',
            seasonCount: 38,
            seriesType: SeriesType::Scripted,
            inProduction: true,
            nextAirDate: '2026-11-29',
            nextSeasonNumber: 38,
            nextEpisodeNumber: 9,
            homepage: 'http://www.thesimpsons.com/',
            adult: false,
            defaultSeasonType: TvdbSeasonType::Dvd,
            orderRandomized: false,
            airsDays: ['Sunday'],
            airsTime: '20:00',
        ));
        $this->episodes->episodes['10|aired|'] = [
            new MetadataProviderEpisode(1, 1, null, '1001', 'One', facts: new MetadataProviderEpisodeFacts(FinaleType::MidSeason, '101', 8.2, 548, 2, 3, null, true)),
            new MetadataProviderEpisode(1, 2, null, '1002', 'Two'),
        ];
        $this->episodes->seasonRatings = [1 => 8.4];

        $this->sync([1]);

        self::assertSame(
            [[
                'networks_json' => '["FOX","Disney+"]', 'vote_count' => 11203, 'wikidata_id' => 'Q886', 'eidr_id' => null, 'season_count' => 38,
                'series_kind' => 1, 'in_production' => 1, 'next_air_date' => '2026-11-29', 'next_season_number' => 38, 'next_episode_number' => 9,
                'homepage' => 'http://www.thesimpsons.com/', 'adult' => 0, 'softcore' => null, 'default_order_kind' => 2, 'order_randomized' => 0,
                'slug' => 'show', 'airs_days_json' => '["Sunday"]', 'airs_time' => '20:00', 'refetch_due_by' => null,
            ]],
            $this->rows('SELECT networks_json, vote_count, wikidata_id, eidr_id, season_count, series_kind, in_production, next_air_date, next_season_number, next_episode_number,
                    homepage, adult, softcore, default_order_kind, order_randomized, slug, airs_days_json, airs_time, refetch_due_by FROM metadataprovider_titles'),
        );
        self::assertSame([['rating_tmdb' => 8.4]], $this->rows('SELECT rating_tmdb FROM metadataprovider_volumes'));
        self::assertSame(
            [
                ['finale_kind' => 1, 'production_code' => '101', 'rating_tmdb' => 8.2, 'vote_count' => 548, 'airs_before_season' => 2, 'airs_before_episode' => 3, 'airs_after_season' => null, 'is_movie' => 1],
                ['finale_kind' => null, 'production_code' => null, 'rating_tmdb' => null, 'vote_count' => null, 'airs_before_season' => null, 'airs_before_episode' => null, 'airs_after_season' => null, 'is_movie' => null],
            ],
            $this->rows('SELECT finale_kind, production_code, rating_tmdb, vote_count, airs_before_season, airs_before_episode, airs_after_season, is_movie FROM metadataprovider_entries ORDER BY episode_number'),
        );
    }

    public function testAFactThatChangesAloneOwesTheTitleNoMerge(): void
    {
        $this->title(1, '/movies/Film', 'movie');
        $this->sonarr(1, ['tmdb_id' => 10]);
        $this->provider->titles['movie:10'] = new MetadataProviderTitle('10', MediaKind::Movie, 'Film', 'Film', 2020, 'en', externalIds: ['tmdb' => '10'], facts: new MetadataProviderTitleFacts(voteCount: 5));
        $this->sync([1]);
        $this->exec('DELETE FROM owed_title_merges');
        $this->provider->titles['movie:10'] = new MetadataProviderTitle('10', MediaKind::Movie, 'Film', 'Film', 2020, 'en', externalIds: ['tmdb' => '10'], facts: new MetadataProviderTitleFacts(voteCount: 6));

        $this->sync([1], true);

        self::assertSame([['vote_count' => 6]], $this->rows('SELECT vote_count FROM metadataprovider_titles'), 'The new count is stored.');
        self::assertSame([['n' => 0]], $this->rows('SELECT COUNT(*) AS n FROM owed_title_merges'), 'No merge reads the vote count, so the title owes none.');
    }

    public function testTheBuildsKeyIsRecordedAsNotTheUsersOwn(): void
    {
        $this->title(1, '/tv/Show');
        $this->sonarr(1, ['tmdb_id' => 10]);
        $this->provider->titles['series:10'] = self::seriesWithOrders('10');
        $this->episodes->episodes['10|aired|'] = [FakeMetadataProviderEpisodes::episode(1, 1, 'One')];
        $this->apiKey = '  ';

        $this->sync([1]);
        self::assertSame([0, 0], [$this->row(1)['own_key'], $this->row(1)['episodes_own_key']]);

        $this->apiKey = 'a-key-of-my-own';
        $this->sync([1]);
        self::assertSame(0, $this->row(1)['own_key'], 'A key entered later does not make an earlier answer its own.');
        $this->sync([1], forceFetch: true);
        self::assertSame([1, 1], [$this->row(1)['own_key'], $this->row(1)['episodes_own_key']]);
    }

    /** A changed language is due on the next pass of any kind, as a changed episode order is. */
    public function testATitleAskedInAnotherLanguageOrCountryIsDue(): void
    {
        $this->title(1, '/tv/Show');
        $this->sonarr(1, ['tmdb_id' => 10]);
        $this->provider->titles['series:10'] = self::seriesWithOrders('10');
        $this->episodes->episodes['10|aired|'] = [FakeMetadataProviderEpisodes::episode(1, 1, 'One')];
        $this->sync([1]);
        $this->sync([1]);
        self::assertSame(['series:10'], $this->provider->fetched, 'An unchanged locale asks for nothing.');

        $this->language = 'es-ES';
        $this->sync([1]);
        self::assertSame('es-ES', $this->provider->locale?->language);
        self::assertSame(['es-ES', 'es-ES'], [$this->row(1)['asked_language'], $this->row(1)['episodes_asked_language']]);

        $this->country = 'ES';
        $this->sync([1]);
        self::assertSame('ES', $this->row(1)['asked_country']);
        $this->sync([1]);
        self::assertSame(['series:10', 'series:10', 'series:10'], $this->provider->fetched);
    }

    /** A title's own language and country are asked for it alone, and only its row is due when they change. */
    public function testATitleIsAskedInTheLanguageAndCountryChosenForIt(): void
    {
        foreach ([1 => 10, 2 => 20] as $titleId => $tmdbId) {
            $this->title($titleId, '/tv/Show ' . $titleId);
            $this->sonarr($titleId, ['tmdb_id' => $tmdbId]);
            $this->provider->titles['series:' . $tmdbId] = self::seriesWithOrders((string) $tmdbId);
            $this->episodes->episodes[$tmdbId . '|aired|'] = [FakeMetadataProviderEpisodes::episode(1, 1, 'One')];
        }
        $this->sync([1, 2]);
        $this->provider->fetched = [];

        $this->exec("INSERT INTO media_title_metadata_choices (media_title_id, provider_language, certification_country, chosen_at) VALUES (1, 'es-MX', 'MX', '" . self::NOW . "')");
        $this->sync([1, 2]);
        self::assertSame(['series:10'], $this->provider->fetched);
        self::assertSame(['es-MX', 'MX', 'es-MX'], [$this->row(1)['asked_language'], $this->row(1)['asked_country'], $this->row(1)['episodes_asked_language']]);
        self::assertSame(['en-US', 'US'], [$this->row(2)['asked_language'], $this->row(2)['asked_country']]);

        $this->language = 'fr-FR';
        $this->sync([1, 2]);
        self::assertSame(['series:10', 'series:20'], $this->provider->fetched, 'The install\'s language is not the title\'s.');

        $this->exec('DELETE FROM media_title_metadata_choices');
        $this->sync([1, 2]);
        self::assertSame(['series:10', 'series:20', 'series:10'], $this->provider->fetched);
        self::assertSame('fr-FR', $this->row(1)['asked_language']);
    }

    /** An answer that names other images than the last drops the cached ones, as another language's does. */
    public function testAnAnswerWithOtherImagesDropsTheCachedOnes(): void
    {
        $this->dataDir = $this->createTemporaryDirectory('provider_images_');
        $folder = CachePaths::directory($this->dataDir, $this->dataDir, 'artwork');
        self::assertTrue(mkdir($folder, 0o775, true));
        foreach (['provider_1_poster', 'provider_1_s1_poster', 'provider_2_poster', 'v3_1_poster'] as $key) {
            file_put_contents(CachePaths::file($folder, $key . '.cache'), "image/jpeg\nx");
        }
        $left = static function () use ($folder): array {
            $names = array_map(basename(...), glob(CachePaths::file($folder, '*.cache')) ?: []);
            sort($names);

            return $names;
        };
        $this->title(1, '/movies/Film', 'movie');
        $this->sonarr(1, ['tmdb_id' => 10]);
        $answer = static fn(string $poster): MetadataProviderTitle => new MetadataProviderTitle('10', MediaKind::Movie, 'Film', 'Film', 2026, 'en', externalIds: [ExternalIdScheme::Tmdb->value => '10'], posterPath: $poster);
        $this->provider->titles['movie:10'] = $answer('/en.jpg');
        $this->sync([1]);
        $this->sync([1], forceFetch: true);
        self::assertCount(4, $left(), 'The first answer replaces nothing, and the same one again drops nothing.');

        $this->provider->titles['movie:10'] = $answer('/es.jpg');
        $this->sync([1], forceFetch: true);

        self::assertSame(['provider_2_poster.cache', 'v3_1_poster.cache'], $left());
        $this->removeTemporaryDirectories();
    }

    /** Two titles on one id with two languages are two requests, and the daily refresh finds the one asked otherwise. */
    public function testTheRefreshFetchesATitleAskedInAnotherLanguageThanItsOwn(): void
    {
        $this->heldMovie(1, gmdate('Y-m-d') . ' 00:00:01');
        $this->heldMovie(2, gmdate('Y-m-d') . ' 00:00:01');
        $this->markCovered(gmdate('Y-m-d') . ' 00:00:00');
        $this->exec("INSERT INTO media_title_metadata_choices (media_title_id, provider_language, chosen_at) VALUES (2, 'ja-JP', '" . self::NOW . "')");
        $this->provider->titles['movie:102'] = FakeMetadataProviderTitles::title('102', MediaKind::Movie, 'Film');

        $stats = $this->refresh();

        self::assertSame(['movie:102'], $this->provider->fetched);
        self::assertSame(1, $stats->askedOtherwise);
        self::assertSame('ja-JP', $this->provider->locale?->language);
    }

    /** A record that stands by its name in the install's language stands in the title's own too. */
    public function testAChosenLanguageNeverMovesATitleToAnotherRecord(): void
    {
        $this->title(1, '/tv/Show');
        $this->sonarr(1, ['tvdb_id' => 1, 'title' => 'Show', 'year' => 2026]);
        $this->provider->conversions['series:tvdb:1'] = '10';
        $links = ['tvdb' => '1', 'imdb' => 'tt1'];
        $this->exec("UPDATE mediamanager_titles SET imdb_id = 'tt2' WHERE media_title_id = 1");
        $this->provider->titles['series:10'] = FakeMetadataProviderTitles::title('10', MediaKind::Series, 'Show', links: $links);
        $this->provider->inLanguage['series:10:ja-JP'] = FakeMetadataProviderTitles::title('10', MediaKind::Series, 'Bangumi', links: $links);
        $this->sync([1]);
        self::assertSame(['10', 'Show'], [$this->row(1)['provider_id'], $this->row(1)['title']]);

        $this->exec("INSERT INTO media_title_metadata_choices (media_title_id, provider_language, chosen_at) VALUES (1, 'ja-JP', '" . self::NOW . "')");
        $this->provider->fetched = [];
        $this->sync([1]);
        self::assertSame(['10', 'Bangumi', null], [$this->row(1)['provider_id'], $this->row(1)['title'], $this->row(1)['failed_at']]);
        self::assertSame(['series:10', 'series:10'], $this->provider->fetched, 'The name is read once more in the install\'s language.');

        $this->provider->fetched = [];
        $this->sync([1]);
        self::assertSame([], $this->provider->fetched, 'The stored name is not judged again.');
        self::assertSame('10', $this->row(1)['provider_id']);

        $this->provider->titles['series:10'] = FakeMetadataProviderTitles::title('10', MediaKind::Series, 'Other Show', links: $links);
        $this->sync([1], forceFetch: true);
        self::assertSame([], $this->rows('SELECT id FROM metadataprovider_titles WHERE failed_at IS NULL'), 'A record that names another work in the install\'s language is refused.');
    }

    /** A blank or padded setting is asked as it is, and its row is not due again for it. */
    public function testABlankSettingIsNotAskedAgain(): void
    {
        $this->title(1, '/tv/Show');
        $this->sonarr(1, ['tmdb_id' => 10]);
        $this->provider->titles['series:10'] = self::seriesWithOrders('10');
        $this->episodes->episodes['10|aired|'] = [FakeMetadataProviderEpisodes::episode(1, 1, 'One')];
        foreach ([['', ''], ['en-US ', 'US']] as [$this->language, $this->country]) {
            $this->provider->fetched = [];
            $this->sync([1]);
            $this->sync([1]);
            self::assertSame(['series:10'], $this->provider->fetched);
        }
    }

    /** A title fetch that answered and an episode fetch that failed leaves the episodes due. */
    public function testEpisodesLeftInTheOldLanguageAreAskedAgain(): void
    {
        $this->title(1, '/tv/Show');
        $this->sonarr(1, ['tmdb_id' => 10]);
        $this->provider->titles['series:10'] = self::seriesWithOrders('10');
        $this->episodes->episodes['10|aired|'] = [FakeMetadataProviderEpisodes::episode(1, 1, 'One')];
        $this->sync([1]);

        $this->language = 'es-ES';
        $this->episodes->failures['10|aired|'] = MetadataProviderFailure::Unreachable;
        $this->sync([1]);
        self::assertSame(['es-ES', 'en-US'], [$this->row(1)['asked_language'], $this->row(1)['episodes_asked_language']], 'The rows kept are still English.');
        self::assertCount(1, $this->episodeRows());

        unset($this->episodes->failures['10|aired|']);
        $this->sync([1]);
        self::assertSame('es-ES', $this->row(1)['episodes_asked_language']);
    }

    /** A failed fetch keeps the last answer, so it keeps what that answer was asked with. */
    public function testAFailedFetchKeepsWhatItsAnswerWasAskedWith(): void
    {
        $this->title(1, '/movies/Film', 'movie');
        $this->satellite('mediamanager_titles', 1, 1, 'radarr', ['tmdb_id' => 550]);
        $this->provider->titles['movie:550'] = new MetadataProviderTitle('550', MediaKind::Movie, 'Film', 'Film', 1999, 'en', externalIds: ['tmdb' => '550'], overview: 'A film.', tagline: 'See it.', collection: 'Films');
        $this->sync([1]);

        $this->language = 'es-ES';
        $this->provider->failures['movie:550'] = MetadataProviderFailure::BadAnswer;
        $this->sync([1]);

        $row = $this->row(1);
        self::assertNotNull($row['summary_id']);
        self::assertSame(['Film', 'See it.', 'Films', 'en-US', 'US', 0], [$row['title'], $row['tagline'], $row['collection'], $row['asked_language'], $row['asked_country'], $row['own_key']]);

        $this->exec("UPDATE metadataprovider_titles SET fetched_at = '2020-01-01 00:00:00'");
        $this->sync([1]);
        $row = $this->row(1);
        self::assertSame([null, null, null, null, null, null, null], [$row['title'], $row['summary_id'], $row['tagline'], $row['collection'], $row['asked_language'], $row['asked_country'], $row['own_key']], 'An answer past the limit goes whole.');
    }

    /** A plot that changed is a change the pass counts, and one that did not is not. */
    public function testAChangedPlotOrCrewCountsAsAChange(): void
    {
        $this->title(1, '/tv/Show');
        $this->sonarr(1, ['tmdb_id' => 10]);
        $title = static fn(string $plot): MetadataProviderTitle => new MetadataProviderTitle('10', MediaKind::Series, 'Show', 'Show', 2020, 'en', externalIds: ['tmdb' => '10'], seasonNumbers: [1], overview: $plot);
        $episode = static fn(string $plot, string ...$directors): MetadataProviderEpisode => new MetadataProviderEpisode(1, 1, null, '1001', 'One', overview: $plot, directors: array_values($directors));
        $this->provider->titles['series:10'] = $title('A show.');
        $this->episodes->episodes['10|aired|'] = [$episode('An episode.', 'Ann Lee')];
        $this->sync([1]);

        self::assertSame(0, $this->sync([1], forceFetch: true)->changed());
        $this->provider->titles['series:10'] = $title('Another show.');
        self::assertSame(1, $this->sync([1], forceFetch: true)->changed());
        $this->episodes->episodes['10|aired|'] = [$episode('Another episode.', 'Ann Lee')];
        self::assertSame(1, $this->sync([1], forceFetch: true)->changed());
        $this->episodes->episodes['10|aired|'] = [$episode('Another episode.', 'Ann Lee', 'Ben Cho')];
        self::assertSame(1, $this->sync([1], forceFetch: true)->changed());
        $this->episodes->seasonPlots = [1 => 'A season.'];
        self::assertSame(1, $this->sync([1], forceFetch: true)->changed());
        self::assertSame(0, $this->sync([1], forceFetch: true)->changed());
    }

    /**
     * A recheck, which Deep Scan & Update runs, fetches every title again and writes nothing when
     * the provider answers what Tabularr holds, so a second run over an unchanged library leaves
     * the main database as it was, row for row.
     */
    public function testARecheckOfUnchangedAnswersWritesNoRow(): void
    {
        $this->recheckLibrary();
        $this->sync([1, 2]);

        $writes = MainDatabaseWrites::count($this->db);
        $stats = $this->sync([1, 2], forceFetch: true, recheck: true);

        self::assertSame(2, $stats->fetched);
        self::assertSame(0, $stats->changed());
        self::assertSame([], $writes->byTable(), 'An unchanged answer writes no row.');
    }

    /**
     * A value the first row leaves empty does not decide how the other rows compare: a special with
     * no absolute number before numbered episodes, and a release with no kind before a theatrical
     * one, are the same answer again, so a recheck writes no row and keeps the episode fetch time.
     */
    public function testARecheckOfRowsWhoseFirstRowLeavesAValueEmptyWritesNoRow(): void
    {
        $this->recheckLibrary();
        $releases = [new ProviderRelease('US', '1999-09-10', null, '', ''), new ProviderRelease('US', '1999-10-15', ReleaseType::Theatrical, '', 'R')];
        $movie = $this->provider->titles['movie:10'];
        $this->provider->titles['movie:10'] = new MetadataProviderTitle('10', MediaKind::Movie, 'Film', 'Film', 1999, 'en', externalIds: ['tmdb' => '10'], posterPath: '/film.jpg', details: new MetadataProviderTitleDetails(releases: $releases), collection: 'Films', links: $movie->links);
        $list = [FakeMetadataProviderEpisodes::episode(0, 1, 'Pilot Special'), FakeMetadataProviderEpisodes::episode(1, 1, 'Serenity', 1), FakeMetadataProviderEpisodes::episode(1, 2, 'The Train Job', 2)];
        $this->episodes->episodes['20|dvd|g-dvd'] = $list;
        $this->episodes->episodes['20|aired|'] = $list;
        $this->sync([1, 2]);
        self::assertCount(2, $this->rows('SELECT position FROM metadataprovider_releases'));
        self::assertCount(3, $this->rows('SELECT episode_number FROM metadataprovider_entries WHERE media_title_id = 2'));
        $this->exec("UPDATE metadataprovider_titles SET episodes_fetched_at = '2026-01-01 00:00:00' WHERE media_title_id = 2");

        $writes = MainDatabaseWrites::count($this->db);
        $stats = $this->sync([1, 2], forceFetch: true, recheck: true);

        self::assertSame(0, $stats->changed());
        self::assertSame([], $writes->byTable(), 'The same rows write nothing, whichever row leaves a value empty.');
        self::assertSame('2026-01-01 00:00:00', $this->rows('SELECT episodes_fetched_at FROM metadataprovider_titles WHERE media_title_id = 2')[0]['episodes_fetched_at']);
    }

    /** A series whose files fit another order than Aired keeps its order lists, which a recheck of the same lists does not write. */
    public function testARecheckOfUnchangedOrderListsWritesNoRow(): void
    {
        $this->seriesInTwoSeasons();
        $this->sync([1]);
        self::assertCount(2, $this->rows('SELECT id FROM metadataprovider_episode_orders'));

        $writes = MainDatabaseWrites::count($this->db);
        $this->episodes->asked = [];
        $stats = $this->sync([1], forceFetch: true, recheck: true);

        self::assertContains('10|alternate|g-arc', $this->episodes->asked, 'A recheck asks for every order again.');
        self::assertSame(0, $stats->changed());
        self::assertSame([], $writes->byTable(), 'The same order lists write no row.');
    }

    /** A recheck corrects a stored value that differs from the provider's answer and counts it. */
    public function testARecheckCorrectsAStaleValueAndCountsIt(): void
    {
        $this->recheckLibrary();
        $this->sync([1, 2]);
        $this->exec("UPDATE metadataprovider_titles SET title = 'Stale Name' WHERE media_title_id = 1");

        $stats = $this->sync([1, 2], forceFetch: true, recheck: true);

        self::assertSame(1, $stats->changed());
        self::assertSame('Film', $this->row(1)['title']);
    }

    /** A movie with credits and releases and a series with orders and episodes, on a Detailed connection. */
    private function recheckLibrary(): void
    {
        $this->detailsKept = DetailsKept::Detailed;
        $this->title(1, '/movies/Film', 'movie');
        $this->satellite('mediamanager_titles', 1, 1, 'radarr', ['tmdb_id' => 10]);
        $this->title(2, '/tv/Show');
        $this->sonarr(2, ['tmdb_id' => 20, 'episode_order' => 'dvd', 'episode_order_name' => 'DVD Order']);
        $details = new MetadataProviderTitleDetails(
            releases: [new ProviderRelease('US', '1999-10-15', ReleaseType::Theatrical, '', 'R')],
            otherNames: [new TitleName(TitleNameKind::Alternate, 'Alt Name', null, 'AR,MX', 'working title')],
            people: [new MetadataProviderCredit('90', 'A Creator', DetailRole::Creator->value, '', '')],
        );
        $links = new MetadataProviderTitleLinks(
            keywords: [['id' => '264', 'name' => 'Revenge', 'category' => 'Plot Characteristics']],
            companies: [['id' => '7', 'name' => 'Studio', 'country' => 'US', 'role' => MetadataProviderCompanyRole::Production]],
            ratings: [['country' => 'US', 'rating' => 'R', 'description' => '']],
            lists: [['id' => '5', 'name' => 'A List']],
        );
        $this->provider->titles['movie:10'] = new MetadataProviderTitle('10', MediaKind::Movie, 'Film', 'Film', 1999, 'en', externalIds: ['tmdb' => '10'], alternateTitles: ['Alt Name'], posterPath: '/film.jpg', credits: [new MetadataProviderCredit('81', 'Provider Actor', 'actor', 'Lead', '/actor.jpg')], details: $details, collection: 'Films', links: $links);
        $this->provider->titles['series:20'] = self::seriesWithOrders('20');
        $this->episodes->episodes['20|dvd|g-dvd'] = [FakeMetadataProviderEpisodes::episode(1, 1, 'Serenity'), FakeMetadataProviderEpisodes::episode(1, 2, 'The Train Job')];
        $this->episodes->episodes['20|aired|'] = [FakeMetadataProviderEpisodes::episode(1, 1, 'Serenity'), FakeMetadataProviderEpisodes::episode(1, 2, 'The Train Job')];
    }

    /** A movie that moved into another collection is a change, and the same collection again is not. */
    public function testAChangedCollectionCountsAsAChange(): void
    {
        $this->title(1, '/movies/Film', 'movie');
        $this->satellite('mediamanager_titles', 1, 1, 'radarr', ['tmdb_id' => 550]);
        $film = static fn(string $collection): MetadataProviderTitle => new MetadataProviderTitle('550', MediaKind::Movie, 'Film', 'Film', 1999, 'en', externalIds: ['tmdb' => '550'], collection: $collection);
        $this->provider->titles['movie:550'] = $film('Films');
        $this->sync([1]);

        self::assertSame(0, $this->sync([1], forceFetch: true)->changed());
        $this->provider->titles['movie:550'] = $film('Other Films');
        self::assertSame(1, $this->sync([1], forceFetch: true)->changed());
        self::assertSame('Other Films', $this->row(1)['collection']);
        $this->provider->titles['movie:550'] = $film('');
        self::assertSame(1, $this->sync([1], forceFetch: true)->changed());
        self::assertNull($this->row(1)['collection']);
    }

    /** An installed library's rows name no language, so the first refresh after the upgrade asks them all. */
    public function testTheRefreshFetchesARowFromBeforeTheLanguageWasRecorded(): void
    {
        $this->heldMovie(1, gmdate('Y-m-d') . ' 00:00:01');
        $this->heldMovie(2, gmdate('Y-m-d') . ' 00:00:01');
        $this->markCovered(gmdate('Y-m-d') . ' 00:00:00');
        $this->exec('UPDATE metadataprovider_titles SET asked_language = NULL, asked_country = NULL WHERE media_title_id = 1');
        $this->provider->titles['movie:101'] = new MetadataProviderTitle('101', MediaKind::Movie, 'Film', 'Film', 1999, 'en', externalIds: ['tmdb' => '101'], overview: 'A film.');

        $stats = $this->refresh();

        self::assertSame(['movie:101'], $this->provider->fetched);
        self::assertSame(1, $stats->askedOtherwise);
        self::assertStringContainsString('1 asked in another language or country', $stats->summary('TMDB'));
        self::assertNotNull($this->row(1)['summary_id']);

        $this->provider->fetched = [];
        self::assertSame(0, $this->refresh()->askedOtherwise, 'The next refresh finds it asked.');
        self::assertSame([], $this->provider->fetched);
    }

    public function testTheRefreshFetchesEveryTitleAgainAfterALanguageChange(): void
    {
        $this->heldMovie(1, gmdate('Y-m-d') . ' 00:00:01');
        $this->markCovered(gmdate('Y-m-d') . ' 00:00:00');
        $this->provider->titles['movie:101'] = FakeMetadataProviderTitles::title('101', MediaKind::Movie, 'Film');
        $this->language = 'fr-FR';

        self::assertSame(1, $this->refresh()->askedOtherwise);
        self::assertSame('fr-FR', $this->row(1)['asked_language']);
    }

    /** A list is several requests when it has many seasons, pages, or season plots. */
    public function testEveryRequestOfAnEpisodeListIsCounted(): void
    {
        $this->title(1, '/tv/Show');
        $this->sonarr(1, ['tmdb_id' => 10]);
        $this->provider->titles['series:10'] = self::seriesWithOrders('10');
        $this->episodes->episodes['10|aired|'] = [FakeMetadataProviderEpisodes::episode(1, 1, 'One')];
        $this->episodes->answers = 4;

        self::assertSame(8, $this->sync([1])->requests, 'One for the title, four for its episodes, and one for each of its three orders but Aired.');
    }

    /**
     * A series whose episode list the pass ended before, or whose slice of lists was not saved,
     * stays owed, so the next scan of any kind asks for it again rather than leave it without
     * episodes until a Scan & Update. The other slices are saved once each.
     */
    public function testASeriesWhoseEpisodeListWasNotSavedStaysOwed(): void
    {
        $slice = SettingsRegistry::METADATA_PROVIDER_EPISODE_SLICE;
        $count = $slice + 6;
        for ($i = 1; $i <= $count; $i++) {
            $this->title($i, '/tv/Show ' . $i);
            $this->sonarr($i, ['tmdb_id' => 100 + $i]);
            $this->provider->titles['series:' . (100 + $i)] = self::seriesWithOrders((string) (100 + $i));
            $this->episodes->episodes[(100 + $i) . '|aired|'] = [FakeMetadataProviderEpisodes::episode(1, 1, 'One')];
        }
        // The pass ended before the third series' list, which is what a provider port answers once it has.
        $this->episodes->failures['103|aired|'] = MetadataProviderFailure::PassEnded;
        // One series of the second slice cannot be saved, so its whole slice is rolled back.
        $this->exec('CREATE TRIGGER refuse_one_series BEFORE INSERT ON metadataprovider_entries WHEN NEW.media_title_id = ' . ($slice + 2) . " BEGIN SELECT RAISE(ABORT, 'refused'); END");

        $this->sync(range(1, $count), found: range(1, $count));

        self::assertSame([3, ...range($slice + 1, $count)], $this->owed());
        self::assertSame($slice - 1, count($this->episodeRows()), 'Each saved series has its one episode once.');

        $this->exec('DROP TRIGGER refuse_one_series');
        unset($this->episodes->failures['103|aired|']);
        $this->sync([]);

        self::assertSame([], $this->owed());
        self::assertSame($count, count($this->episodeRows()), 'The next scan saved the lists it owed, and none twice.');
    }

    /**
     * A series whose episode list failed, because the provider did not answer, stays owed as a
     * title that failed does, so the next scan asks for its episodes again. A list the provider
     * answered badly is counted, so it waits longer each time and is settled at the limit, as a
     * title is. One the provider has no list for is settled, because asking again gets the same
     * answer.
     */
    public function testASeriesWhoseEpisodeListFailedStaysOwedAndOneWithNoListIsSettled(): void
    {
        foreach ([1 => 101, 2 => 102, 3 => 103] as $titleId => $tmdbId) {
            $this->title($titleId, '/tv/Show ' . $titleId);
            $this->sonarr($titleId, ['tmdb_id' => $tmdbId]);
            $this->provider->titles['series:' . $tmdbId] = self::seriesWithOrders((string) $tmdbId);
        }
        $this->episodes->episodes['101|aired|'] = [FakeMetadataProviderEpisodes::episode(1, 1, 'One')];
        $this->episodes->failures['101|aired|'] = MetadataProviderFailure::Unreachable;
        $this->episodes->failures['102|aired|'] = MetadataProviderFailure::NotFound;
        $this->episodes->failures['103|aired|'] = MetadataProviderFailure::BadAnswer;

        $this->sync([1, 2, 3], found: [1, 2, 3]);

        self::assertSame([1, 3], $this->owed());
        self::assertSame(1, $this->failures(3), 'A bad answer waits before it is asked again.');
        unset($this->episodes->failures['101|aired|']);
        $this->sync([]);
        self::assertSame([3], $this->owed(), 'The bad answer still waits for its next try.');
        self::assertCount(1, $this->episodeRows(), 'The next scan saved the list it owed.');
    }

    /**
     * A chunk's episode lists are fetched and saved a slice of series at a time, so the lane holds
     * one slice's lists and never the whole chunk's, which held 800 MB for 300 series on the guest
     * with answers the size of TMDB's. Every title of one provider id stays in one slice, so the id
     * is still asked once.
     */
    public function testAChunksEpisodesAreFetchedAndSavedASliceAtATime(): void
    {
        $slice = SettingsRegistry::METADATA_PROVIDER_EPISODE_SLICE;
        $count = $slice + 6;
        for ($i = 1; $i <= $count; $i++) {
            $this->title($i, '/tv/Show ' . $i);
            $this->sonarr($i, ['tmdb_id' => 100 + $i]);
            $this->provider->titles['series:' . (100 + $i)] = self::seriesWithOrders((string) (100 + $i));
            $this->episodes->episodes[(100 + $i) . '|aired|'] = [FakeMetadataProviderEpisodes::episode(1, 1, 'One')];
        }
        // A second title of the first series, whose list is the first slice's.
        $this->title($count + 1, '/tv/Show 1 Again');
        $this->sonarr($count + 1, ['tmdb_id' => 101]);
        $savedBefore = [];
        $this->episodes->beforeEachCall = function () use (&$savedBefore): void {
            $savedBefore[] = count($this->episodeRows());
        };

        $this->sync(range(1, $count + 1));

        self::assertSame([$slice, 3 * ($slice + 1), 6, 18], $this->episodes->batches, 'Each slice asks for its episodes in one call and for the orders of its new titles but Aired in another.');
        self::assertSame([0, $slice + 1, $slice + 1, $count + 1], $savedBefore, 'The first slice was saved before the second was asked for.');
        self::assertCount($count + 1, $this->episodeRows());
        self::assertCount($count, array_filter($this->episodes->asked, static fn(string $asked): bool => str_ends_with($asked, '|aired|')), 'Each provider ID asks for its episodes once.');
    }

    private static function seriesWithOrders(string $id): MetadataProviderTitle
    {
        return new MetadataProviderTitle(
            $id,
            MediaKind::Series,
            'Show',
            'Show',
            2020,
            'en',
            externalIds: ['tmdb' => $id],
            episodeOrders: [
                new MetadataProviderEpisodeOrder(EpisodeOrder::Aired, 'Aired'),
                new MetadataProviderEpisodeOrder(EpisodeOrder::Absolute, 'Absolute'),
                new MetadataProviderEpisodeOrder(EpisodeOrder::Dvd, 'DVD Order', 'g-dvd'),
                new MetadataProviderEpisodeOrder(EpisodeOrder::Alternate, 'Story Arcs', 'g-arc'),
            ],
            seasonNumbers: [1, 2],
        );
    }

    /** @return list<array<string, mixed>> */
    private function episodeRows(): array
    {
        return $this->rows('SELECT season_number, episode_number, name FROM metadataprovider_entries ORDER BY season_number, episode_number');
    }

    /**
     * The rows a scan counts as due before a provider pass: no row, a failed fetch, or a row
     * asked in another language or country. Music is never due, and an `Every` pass owes all.
     */
    public function testTheDueRowsAreThoseWithNoAnswerAFailureOrAnotherLocale(): void
    {
        $this->title(1, '/tv/Answered');
        $this->sonarr(1, ['tmdb_id' => 10]);
        $this->title(2, '/movies/Never Fetched', 'movie');
        $this->title(3, '/tv/Asked In French');
        $this->sonarr(3, ['tmdb_id' => 30]);
        $this->title(4, '/tv/Failed');
        $this->sonarr(4, ['tmdb_id' => 40]);
        $this->title(5, '/music/Artist/Album', 'album');
        $this->provider->titles['series:10'] = FakeMetadataProviderTitles::title('10', MediaKind::Series, 'Answered');
        $this->provider->titles['series:30'] = FakeMetadataProviderTitles::title('30', MediaKind::Series, 'Asked In French');
        $this->sync([1, 3, 4]);
        $this->exec("UPDATE metadataprovider_titles SET asked_language = 'fr-FR' WHERE media_title_id = 3");
        $rows = new MetadataProviderTitleRepository($this->main, $this->logger, $this->factory, new MediaTitleOwedMergeRepository($this->main, $this->logger, $this->factory, new OwedWorkLedger($this->main, $this->logger, $this->factory)));

        self::assertSame([2 => false, 3 => true, 4 => true], $rows->dueTitles(3, [1, 2, 3, 4, 5], 'en-US', 'US')->getValue());
        self::assertSame([1 => true, 2 => false, 3 => true, 4 => true], $rows->dueTitles(3, [1, 2, 3, 4, 5], 'en-US', 'US', true)->getValue());
    }

    /**
     * A provider lane's first round fetches what its folder anchors and holds a title only a
     * source anchors until every source covering it has answered. A title no source names waits
     * for the round after every source answered, which searches for it.
     */
    public function testALaneRoundHoldsATitleUntilTheSourcesCoveringItHaveAnswered(): void
    {
        $this->coveredBySonarr();
        $this->title(1, '/tv/Folder Anchored {tmdb-10}');
        $this->title(2, '/tv/Server Anchored');
        $this->plex(2, ['tmdb_id' => 20]);
        $this->title(3, '/tv/Nothing Names It (2012)');
        $this->provider->titles['series:10'] = FakeMetadataProviderTitles::title('10', MediaKind::Series, 'Folder Anchored');
        $this->provider->titles['series:20'] = FakeMetadataProviderTitles::title('20', MediaKind::Series, 'Server Anchored');
        $service = $this->service();
        $lane = $this->openLane($service, [1, 2, 3]);

        $left = $service->workRound($lane, array_fill_keys([1, 2, 3], false), false, true, new NullWorkProgress());

        self::assertSame(['series:10'], $this->provider->fetched);
        self::assertSame([2, 3], $left);
        self::assertSame([], $this->provider->searched, 'Nothing is searched before every source has answered.');
        self::assertSame([2, 3], $this->owed());

        $this->sonarr(2, ['tmdb_id' => 20]);
        $left = $service->workRound($lane, array_fill_keys([2, 3], false), false, false, new NullWorkProgress());
        self::assertSame(['series:10', 'series:20'], $this->provider->fetched);
        self::assertSame([3], $left);

        $this->exec("INSERT INTO mediamanager_title_absences (media_title_id, probed_at) VALUES (3, '" . self::NOW . "')");
        $left = $service->workRound($lane, [3 => false], true, false, new NullWorkProgress());
        self::assertSame([], $left);
        self::assertSame(['series|Nothing Names It|2012', 'series|Nothing Names It|'], $this->provider->searched);
        $stats = $service->closeRounds($lane, false)->getValue();
        self::assertSame(3, $stats->titles, 'A title three rounds worked counts once.');
        self::assertSame(0, $stats->refetched);
    }

    /**
     * While Match Titles by Name is off, a scan's pass asks no provider for a title no source names
     * and leaves it owed, so turning matching on again searches it in the next scan. A title a
     * source names an id for is fetched as before.
     */
    public function testWhileMatchingIsOffAPassSearchesNoTitleAndLeavesItOwed(): void
    {
        $this->matching = false;
        $this->title(1, '/movies/Heat (1995)', 'movie');
        $this->title(2, '/movies/Named {tmdb-10}', 'movie');
        $this->provider->searchAnswers['movie|Heat|1995'] = [
            new MetadataProviderCandidate('949', MediaKind::Movie, 'Heat', 'Heat', 1995, 'en'),
            new MetadataProviderCandidate('1', MediaKind::Movie, 'Heated', 'Heated', 1986, 'en'),
        ];
        $this->provider->titles['movie:10'] = FakeMetadataProviderTitles::title('10', MediaKind::Movie, 'Named', 'en');

        $stats = $this->sync([1, 2], search: true, found: [1, 2]);

        self::assertSame([], $this->provider->searched);
        self::assertSame(['movie:10'], $this->provider->fetched);
        self::assertSame(0, $stats->accepted + $stats->review);
        self::assertSame([], $this->rows('SELECT state FROM runtime.metadataprovider_match_attempts'));
        self::assertSame([1], $this->owed());
    }

    /** A lane's last round, after every source answered, searches nothing while matching is off. */
    public function testWhileMatchingIsOffALanesLastRoundSearchesNothing(): void
    {
        $this->matching = false;
        $this->coveredBySonarr();
        $this->title(3, '/tv/Nothing Names It (2012)');
        $this->exec("INSERT INTO mediamanager_title_absences (media_title_id, probed_at) VALUES (3, '" . self::NOW . "')");
        $service = $this->service();
        $lane = $this->openLane($service, [3]);

        $service->workRound($lane, [3 => false], true, true, new NullWorkProgress());
        self::assertTrue($service->closeRounds($lane, false)->isSuccess());

        self::assertSame([], $this->provider->searched);
        self::assertSame([3], $this->owed());
    }

    /**
     * A title a lane fetched on its folder's token, which its media manager then names by the same
     * id, takes the manager's anchor on the record it holds without a request.
     */
    public function testASourceNamingTheRecordALaneFetchedMovesTheAnchorWithoutARequest(): void
    {
        $this->coveredBySonarr();
        $this->title(1, '/tv/Show {tmdb-10}');
        $this->provider->titles['series:10'] = FakeMetadataProviderTitles::title('10', MediaKind::Series, 'Show');
        $service = $this->service();
        $lane = $this->openLane($service, [1]);
        $service->workRound($lane, [1 => false], false, true, new NullWorkProgress());

        $this->sonarr(1, ['tmdb_id' => 10]);
        $service->workRound($lane, [1 => false], false, false, new NullWorkProgress());

        self::assertSame(['series:10'], $this->provider->fetched);
        self::assertSame(['1 source_id servarr tmdb 10 0'], $this->anchors()[2]);
        $stats = $service->closeRounds($lane, false)->getValue();
        self::assertSame(1, $stats->reanchored);
        self::assertSame(0, $stats->refetched);
        self::assertSame([1], $stats->writtenTitleIds(), 'The merge covers the moved anchor.');
    }

    /**
     * A lane converts no id of a title whose covering sources have not all answered, because a
     * source still to answer may name the provider's own id. Sonarr, answering later with
     * TMDB's own id, anchors the title with no conversion at all.
     */
    public function testALaneConvertsNoIdBeforeTheSourcesCoveringTheTitleHaveAnswered(): void
    {
        $this->coveredBySonarr();
        $this->title(1, '/tv/Show');
        $this->plex(1, ['tvdb_id' => 476744]);
        $this->provider->conversions['series:tvdb:476744'] = '306666';
        $this->provider->titles['series:306666'] = FakeMetadataProviderTitles::title('306666', MediaKind::Series, 'Show', links: ['tvdb' => '476744']);
        $service = $this->service();
        $lane = $this->openLane($service, [1]);

        self::assertSame([1], $service->workRound($lane, [1 => false], false, true, new NullWorkProgress()));
        self::assertSame([], $this->provider->converted, 'Nothing is converted while Sonarr has not answered.');

        $this->sonarr(1, ['tmdb_id' => 306666]);
        $service->workRound($lane, [1 => false], false, false, new NullWorkProgress());

        self::assertSame([], $this->provider->converted);
        self::assertSame(['series:306666'], $this->provider->fetched);
    }

    /** A source that moves a lane's anchor to another record has it fetched again, and the count says so. */
    public function testASourceMovingALanesAnchorToAnotherRecordFetchesAgain(): void
    {
        $this->coveredBySonarr();
        $this->title(1, '/tv/Show {tmdb-10}');
        $this->provider->titles['series:10'] = FakeMetadataProviderTitles::title('10', MediaKind::Series, 'Show');
        $this->provider->titles['series:11'] = FakeMetadataProviderTitles::title('11', MediaKind::Series, 'Show');
        $service = $this->service();
        $lane = $this->openLane($service, [1]);
        $service->workRound($lane, [1 => false], false, true, new NullWorkProgress());

        $this->sonarr(1, ['tmdb_id' => 11]);
        $service->workRound($lane, [1 => false], false, false, new NullWorkProgress());

        self::assertSame(['series:10', 'series:11'], $this->provider->fetched);
        self::assertSame('11', $this->row(1)['provider_id']);
        $stats = $service->closeRounds($lane, false)->getValue();
        self::assertSame(1, $stats->refetched);
        self::assertSame(0, $stats->reanchored);
    }

    /** A pass outside a lane keeps fetching a moved anchor, because it holds no record of this scan. */
    public function testAPassOutsideALaneFetchesAgainWhenTheAnchorMovesToTheSameRecord(): void
    {
        $this->title(1, '/tv/Show {tmdb-10}');
        $this->provider->titles['series:10'] = FakeMetadataProviderTitles::title('10', MediaKind::Series, 'Show');
        $this->sync([1]);
        $this->sonarr(1, ['tmdb_id' => 10]);

        self::assertSame(0, $this->sync([1])->reanchored);
        self::assertSame(['series:10', 'series:10'], $this->provider->fetched);
    }

    /** A lane whose scan stopped sends nothing more, leaves its titles owed, and records no pass. */
    public function testAStoppedLaneSendsNothingAndLeavesItsTitlesOwed(): void
    {
        $this->title(1, '/tv/Show {tmdb-10}');
        $this->provider->titles['series:10'] = FakeMetadataProviderTitles::title('10', MediaKind::Series, 'Show');
        $service = $this->service();
        $lane = $this->openLane($service, [1]);
        $lane->pass->stopWhen(static fn(): bool => true);

        $service->workRound($lane, [1 => false], false, true, new NullWorkProgress());
        self::assertTrue($service->closeRounds($lane, false)->isSuccess());

        self::assertSame([], $this->provider->fetched);
        self::assertSame([1], $this->owed());
        self::assertSame([], $this->rows('SELECT * FROM runtime.metadataprovider_passes'));
    }

    /**
     * A forced lane over the whole library that its scan stopped proves nothing about the change
     * feed, so the feed stays covered only through what it was.
     */
    public function testAStoppedForcedLaneLeavesTheFeedCoverageAsItWas(): void
    {
        $this->heldMovie(1, '2026-01-01 00:00:00');
        $this->heldMovie(2, '2026-01-01 00:00:00');
        $this->markCovered('2026-01-01 00:00:00');
        $this->provider->titles['movie:101'] = FakeMetadataProviderTitles::title('101', MediaKind::Movie, 'Film 1');
        $this->provider->titles['movie:102'] = FakeMetadataProviderTitles::title('102', MediaKind::Movie, 'Film 2');
        $service = $this->service();
        $lane = $service->openRounds($this->connection(), [], true);
        self::assertInstanceOf(\App\MetadataProvider\MetadataProviderSyncContext::class, $lane);
        $lane->pass->stopWhen(fn(): bool => $this->provider->fetched !== []);

        $service->workRound($lane, [1 => true, 2 => true], false, true, new NullWorkProgress());
        self::assertTrue($service->closeRounds($lane, true)->isSuccess());

        self::assertCount(1, $this->provider->fetched, 'The scan stopped the pass after its first fetch.');
        self::assertSame('2026-01-01 00:00:00', $this->coveredThrough());
    }

    /**
     * A title an earlier search anchored is decided again in a lane's last round, where the match
     * step runs, as a pass outside a lane decides it. Before its sources have all answered the
     * lane neither fetches its record nor keeps a match the links no longer pick.
     */
    public function testALaneDecidesAnEarlierSearchMatchAgainInItsLastRound(): void
    {
        $this->provider->scheme = ExternalIdScheme::Tvdb;
        $this->title(1, '/movies/Heat (1995)', 'movie');
        $this->sonarr(1, ['tmdb_id' => 949, 'imdb_id' => 'tt0113277', 'title' => 'Heat', 'year' => 1995]);
        $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, match_score, title, tmdb_id, fetched_at, created_at, updated_at) VALUES (1, 3, 'themoviedb', '500', 'search', 0.9, 'Heat', 12345, '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO runtime.metadataprovider_match_attempts (connection_id, media_title_id, inputs_hash, state, provider_id, score, attempted_at) VALUES (3, 1, 'an earlier matcher', 'accepted', '500', 0.9, '" . self::NOW . "')");
        $this->provider->searchAnswers['movie|Heat|1995'] = [
            new MetadataProviderCandidate('500', MediaKind::Movie, 'Heat', 'Heat', 1995, 'en'),
        ];
        $this->provider->titles['movie:500'] = FakeMetadataProviderTitles::title('500', MediaKind::Movie, 'Heat', 'en', 1995, ['tmdb' => '12345']);
        $service = $this->service();
        $lane = $this->openLane($service, [1]);

        $left = $service->workRound($lane, [1 => false], false, true, new NullWorkProgress());
        self::assertSame([1], $left, 'A search match waits for the round that searches.');
        self::assertSame([], $this->provider->fetched);

        $service->workRound($lane, [1 => false], true, true, new NullWorkProgress());
        $stats = $service->closeRounds($lane, false)->getValue();

        self::assertSame(1, $stats->notFound);
        self::assertSame([], $this->rows('SELECT provider_id FROM metadataprovider_titles'), 'A record whose links name another film is never the title\'s match.');
        self::assertSame([], $this->owed());
    }

    /**
     * @param list<int> $titleIds
     * @param list<int> $found
     * @phpstan-impure
     */
    private function sync(array $titleIds, bool $forceFetch = false, bool $search = false, array $found = [], bool $recheck = false): MetadataProviderSyncStats
    {
        $result = $this->service()->syncTitles($this->connection(), $titleIds, $forceFetch, false, new NullWorkProgress(), $search, $found, recheck: $recheck);
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return $result->getValue();
    }

    /** @param list<int> $connectionIds Each asked about movies and series. */
    private function reviewCount(array $connectionIds): int
    {
        return (new MetadataProviderMatchRepository($this->main, $this->logger, $this->factory))->reviewCount(self::everyKind($connectionIds))->getValue();
    }

    /**
     * @param list<int> $connectionIds
     * @return array<int, list<\App\Config\Model\MediaKind>>
     */
    private static function everyKind(array $connectionIds): array
    {
        return array_fill_keys($connectionIds, [\App\Config\Model\MediaKind::Movie, \App\Config\Model\MediaKind::Series]);
    }

    /** @return list<int> The titles connection 3 owes, in id order. */
    private function owed(): array
    {
        return array_map(static fn(array $row): int => RowCast::int($row['media_title_id'] ?? null), $this->rows('SELECT media_title_id FROM owed_provider_fetches WHERE connection_id = 3 ORDER BY media_title_id'));
    }

    private function failures(int $titleId): int
    {
        $rows = $this->rows('SELECT failures FROM owed_provider_fetches WHERE connection_id = 3 AND media_title_id = ' . $titleId);
        self::assertCount(1, $rows);

        return RowCast::int($rows[0]['failures'] ?? null);
    }

    private function refresh(): MetadataProviderSyncStats
    {
        $result = $this->service()->refreshChanged($this->connection(), new NullWorkProgress());
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return $result->getValue();
    }

    private string $dataDir = '';

    private function service(): MetadataProviderTitleSync
    {
        $handler = new ResultHandler($this->logger);
        $settings = self::createStub(AppSettingsRepository::class);
        $settings->method('getByKey')->willReturn(Result::successWithArray([]));
        $config = self::createStub(Config::class);
        $config->method('settingString')->willReturnMap([
            ['metadata.provider_language', $this->language],
            ['metadata.certification_country', $this->country],
        ]);
        $config->method('settingBool')->willReturnCallback(fn(string $key): bool => $key === MetadataProviderMatching::SETTING && $this->matching);
        $config->method('getDataDir')->willReturn($this->dataDir);
        $config->method('getDbDir')->willReturn($this->dataDir);
        $ledger = self::createStub(ConnectionHealthLedger::class);
        $ledger->method('outages')->willReturn(Result::successWithArray($this->outages));

        $owedMerges = new MediaTitleOwedMergeRepository($this->main, $this->logger, $this->factory, new OwedWorkLedger($this->main, $this->logger, $this->factory));
        $choices = new MetadataProviderTitleChoiceRepository($this->main, $this->logger, $this->factory);
        $sourceIds = new MetadataProviderSourceIdRepository($this->main, $this->logger, $this->factory);
        $libraries = self::createStub(LibraryRegistry::class);
        $libraries->method('getEpisodeOrderForPath')->willReturn($this->libraryOrder);
        $libraries->method('findLibraryPathForPath')->willReturn($this->libraryPath);
        $connections = new ConnectionRepository($this->main, $this->factory, $this->logger, self::createStub(ConnectionTypeChangePurge::class), self::createStub(\App\Connections\Registry\ConnectionDataClearRepository::class));
        $heldFolders = self::createStub(MediaServerHeldFolders::class);
        $heldFolders->method('heldFolders')->willReturnCallback(fn(Connection $server): ?array => $this->serverFolders[$server->id] ?? null);
        $matchStep = new MetadataProviderMatchStep(
            new MetadataProviderMatcher(),
            new MetadataProviderMatchReadiness($libraries, StubConnectionRegistry::of($this->registryConnections), $connections, $sourceIds, $heldFolders, $handler, new MediaServerTitleAbsenceRepository($this->main, $this->factory, $this->logger)),
            new MatchEvidenceRepository($this->main, $this->logger, $this->factory),
            new MetadataProviderMatchRepository($this->main, $this->logger, $this->factory),
            $choices,
            $handler,
        );

        return new MetadataProviderTitleSync(
            new MetadataProviderTitlesRegistry([FakeMetadataProviderTitles::TYPE => $this->provider]),
            new MetadataProviderEpisodesRegistry([FakeMetadataProviderTitles::TYPE => $this->episodes]),
            new EpisodeOrderChain($choices, $sourceIds, $libraries, new MetadataProviderTitlesRegistry([FakeMetadataProviderTitles::TYPE => $this->provider]), new EpisodeOrderRepository($this->main, $this->logger, $this->factory)),
            new MetadataProviderEpisodeRepository($this->main, $this->logger, $this->factory, $owedMerges),
            $anchors = new MetadataProviderAnchors($handler),
            new MetadataProviderAnchorCheck($anchors, $rows = $this->titleRows($owedMerges), $handler),
            $matchStep,
            new MetadataProviderMatching($config),
            $sourceIds,
            new NfoIdSources(
                new NfoTitleIdRepository($this->main, FixedLibraryRegistry::of([new Library('lib', 'Lib', '', [
                    new LibraryPath('/tv', 'series', 1, null, false, readNfo: $this->readsNfo),
                    new LibraryPath('/movies', 'movie', 1, null, false, readNfo: $this->readsNfo),
                ])]), $this->logger, $this->factory),
                $sourceIds,
                $precedence = new MetadataSourcePrecedence($settings, $handler),
                new NfoRecordIds($this->main, $this->logger, $this->factory),
            ),
            new NfoUnheldIds(
                new MetadataProviderConversionAbsenceRepository($this->main, $this->logger, $this->factory),
                new NfoTitleIdRepository($this->main, FixedLibraryRegistry::of([]), $this->logger, $this->factory),
                $owedMerges,
                new MetadataProviderTitlesRegistry([FakeMetadataProviderTitles::TYPE => $this->provider]),
            ),
            $rows,
            $choices,
            new MetadataProviderOwedFetchRepository($this->main, $this->logger, $this->factory, new OwedWorkLedger($this->main, $this->logger, $this->factory)),
            new MetadataProviderConversionAbsenceRepository($this->main, $this->logger, $this->factory),
            new MetadataProviderPassRepository($this->main, $this->logger, $this->factory),
            new TitleNameRepository($this->main, $this->logger, $this->factory),
            new MetadataProviderCredits(new PeopleRepository($this->main, $this->factory, $this->logger), new MediaTitleOwedMergeRepository($this->main, $this->logger, $this->factory, new OwedWorkLedger($this->main, $this->logger, $this->factory))),
            $this->episodeIds($handler),
            $precedence,
            $connections,
            $this->episodeLists($handler),
            $ledger,
            new LanguageUtils(),
            new MetadataChoiceResolver(new TitleMetadataChoiceRepository($this->main, $this->logger, $this->factory), $config, new \App\Library\MetadataChoices\LibraryPathChoices(\Tests\Support\Config\FixedLibraryRegistry::of([]))),
            new ArtworkCacheStore($config, $this->logger),
            $handler,
            $this->logger,
            new MetadataProviderDetailRows(new MetadataProviderDetailRepository($this->main, $this->logger, $this->factory), new PeopleRepository($this->main, $this->factory, $this->logger)),
            $this->runWatch,
        );
    }

    private function episodeIds(ResultHandler $handler): EpisodeIdConversions
    {
        $repository = new EpisodeMapRepository($this->main, $this->logger, $this->factory);

        return new EpisodeIdConversions(
            new MetadataProviderEpisodeIdsRegistry([]),
            new MetadataProviderTitlesRegistry([FakeMetadataProviderTitles::TYPE => $this->provider]),
            new EpisodeMapBuilder($repository),
            $repository,
            $handler,
        );
    }

    private function episodeLists(ResultHandler $handler): EpisodeOrderLists
    {
        $titles = new MetadataProviderTitlesRegistry([FakeMetadataProviderTitles::TYPE => $this->provider]);
        $orders = new EpisodeOrderRepository($this->main, $this->logger, $this->factory);
        $upkeep = new EpisodeOrderUpkeep($orders, new EpisodeMapRepository($this->main, $this->logger, $this->factory), new MetadataProviderOwedFetchRepository($this->main, $this->logger, $this->factory, new OwedWorkLedger($this->main, $this->logger, $this->factory)), $titles);

        return new EpisodeOrderLists($orders, $upkeep, new EpisodeMapBuilder(new EpisodeMapRepository($this->main, $this->logger, $this->factory), $upkeep), $titles, $handler);
    }

    /** Marks every stored row and its episodes as asked in the settings the pass asks in. */
    private function askedAsNow(): void
    {
        $this->exec("UPDATE metadataprovider_titles SET asked_language = 'en-US', asked_country = 'US', episodes_asked_language = CASE WHEN episodes_fetched_at IS NOT NULL THEN 'en-US' END");
    }

    /**
     * A lane's pass over the given titles, which the scan found.
     *
     * @param list<int> $found
     */
    private function openLane(MetadataProviderTitleSync $service, array $found): \App\MetadataProvider\MetadataProviderSyncContext
    {
        $lane = $service->openRounds($this->connection(), $found, false);
        self::assertInstanceOf(\App\MetadataProvider\MetadataProviderSyncContext::class, $lane);

        return $lane;
    }

    /** The library path of every title has Sonarr as its media manager. */
    private function coveredBySonarr(): void
    {
        $this->libraryPath = new LibraryPath('/tv', 'tv', 1, 'sonarr-1', false);
        $this->registryConnections = [new Connection('sonarr-1', 'Sonarr', 'sonarr', true, 'localhost', 8989, false, '', 'key', '')];
    }

    private function connection(): Connection
    {
        return new Connection('tmdb-3', 'TMDB', FakeMetadataProviderTitles::TYPE, true, '', 443, true, '', $this->apiKey, '', detailsKept: $this->detailsKept);
    }

    /** S01E01 and S02E01 on disk, which TMDB airs in one season and an episode group in two. */
    private function seriesInTwoSeasons(): void
    {
        $this->title(1, '/tv/Show');
        $this->sonarr(1, ['tmdb_id' => 10]);
        foreach ([1 => 'The Amber Gate', 2 => 'Salt and Copper'] as $season => $name) {
            $id = 100 * $season + 1;
            $this->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES ({$season}, 1, {$season}, '" . self::NOW . "', '" . self::NOW . "')");
            $this->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES ({$id}, {$season}, 1, 1, '" . self::NOW . "', '" . self::NOW . "')");
            $this->exec("INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at) VALUES ({$id}, 1, 'media', '" . self::NOW . "', '" . self::NOW . "')");
            $this->exec("INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) VALUES ({$id}, {$id}, 1, 1, '" . self::NOW . "')");
            $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
                VALUES ({$id}, {$id}, '/tv/Show/S0{$season}E01.mkv', 'S0{$season}E01.mkv', 'mkv', 1, 1, '" . self::NOW . "')");
            $this->exec("INSERT INTO mediamanager_entries (media_entry_id, connection_id, service, title, release_date, created_at, updated_at) VALUES ({$id}, 1, 'sonarr', '{$name}', '2026-01-0{$season}', '" . self::NOW . "', '" . self::NOW . "')");
        }
        $this->provider->titles['series:10'] = self::seriesWithOrders('10');
        $first = new MetadataProviderEpisode(1, 1, null, '41', 'The Amber Gate', '2026-01-01', null);
        $this->episodes->episodes['10|aired|'] = [$first, new MetadataProviderEpisode(1, 2, null, '42', 'Salt and Copper', '2026-01-02', null)];
        $this->episodes->episodes['10|alternate|g-arc'] = [$first, new MetadataProviderEpisode(2, 1, null, '42', 'Salt and Copper', '2026-01-02', null)];
    }

    /** A second series, matched nowhere, whose one entry carries a person's answer. */
    private function otherSeriesWithAnAnswer(): void
    {
        $this->title(2, '/tv/Other');
        $this->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (3, 2, 1, '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES (301, 3, 2, 1, '" . self::NOW . "', '" . self::NOW . "')");
        $this->answer(301, '77');
    }

    /** A person's answer for an entry on TMDB: one episode, or none when `$providerId` is null. */
    private function answer(int $entryId, ?string $providerId): void
    {
        $id = $providerId === null ? 'NULL' : "'" . $providerId . "'";
        $ids = $providerId === null ? "'[]'" : "'[\"" . $providerId . "\"]'";
        $this->exec("INSERT INTO metadataprovider_entry_matches (media_entry_id, service, state, provider_id, provider_ids_json, joined, created_at, updated_at)
            VALUES ({$entryId}, 'themoviedb', 'person', {$id}, {$ids}, " . ($providerId === null ? 0 : 1) . ", '" . self::NOW . "', '" . self::NOW . "')
            ON CONFLICT (media_entry_id, service) DO UPDATE SET state = 'person', provider_id = excluded.provider_id, provider_ids_json = excluded.provider_ids_json, joined = excluded.joined");
    }

    /** @return list<int> The entries that hold a person's answer. */
    private function answeredEntries(): array
    {
        return array_map(static fn(array $row): int => RowCast::int($row['media_entry_id']), $this->rows("SELECT media_entry_id FROM metadataprovider_entry_matches WHERE state = 'person' ORDER BY media_entry_id"));
    }

    private function title(int $id, string $path, string $kind = 'series'): void
    {
        $this->exec("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES ({$id}, '{$path}', '{$kind}', '" . self::NOW . "', '" . self::NOW . "')");
    }

    /**
     * The NFO file of a title, which names the given ids.
     *
     * @param array<string, int|string> $ids
     */
    private function nfo(int $titleId, array $ids, ?string $role = null): void
    {
        $title = $this->rows('SELECT title_path, kind FROM media_titles WHERE id = ' . $titleId)[0];
        $kind = RowCast::string($title['kind']);
        $path = RowCast::string($title['title_path']) . ($kind === 'movie' ? '/movie.nfo' : '/tvshow.nfo');
        $role ??= $kind;
        $this->exec("INSERT INTO nfo_files (id, file_path, role_kind, media_title_id, file_size, file_mtime, content_hash, state_kind, read_owed, created_at, updated_at)
            VALUES ({$titleId}, '{$path}', '{$role}', {$titleId}, 1, 1, x'01', 'read', 0, '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO nfo_titles (nfo_file_id, media_title_id, is_winner, created_at, updated_at) VALUES ({$titleId}, {$titleId}, 1, '" . self::NOW . "', '" . self::NOW . "')");
        foreach ($ids as $column => $value) {
            $this->exec('UPDATE nfo_titles SET ' . $column . ' = ' . (is_int($value) ? $value : "'" . $value . "'") . ' WHERE nfo_file_id = ' . $titleId);
        }
    }

    /**
     * What the passes fetched and converted, and the anchor each title's row stands on.
     *
     * @return array{list<string>, list<string>, list<string>}
     */
    private function anchors(): array
    {
        return [
            $this->provider->fetched,
            $this->provider->converted,
            array_map(static fn(array $row): string => implode(' ', array_map(static fn(string $column): string => RowCast::nullableString($row[$column] ?? null) ?? '-', ['media_title_id', 'match_kind', 'match_source', 'match_scheme', 'provider_id', 'id_conflict'])), $this->rows('SELECT *, EXISTS (SELECT 1 FROM media_title_id_conflicts c WHERE c.media_title_id = metadataprovider_titles.media_title_id AND c.connection_id = metadataprovider_titles.connection_id) AS id_conflict FROM metadataprovider_titles ORDER BY media_title_id')),
        ];
    }

    /** @param array<string, int|string> $ids */
    private function sonarr(int $titleId, array $ids): void
    {
        $this->satellite('mediamanager_titles', $titleId, 1, 'sonarr', $ids);
    }

    /** @param array<string, int|string> $ids */
    private function plex(int $titleId, array $ids): void
    {
        $this->satellite('mediaserver_titles', $titleId, 2, 'plex', $ids + ['remote_id' => 'r' . $titleId]);
    }

    /** @param array<string, int|string> $values */
    private function satellite(string $table, int $titleId, int $connectionId, string $service, array $values): void
    {
        $names = ['media_title_id', 'connection_id', 'service', 'created_at', 'updated_at'];
        $sqlValues = [(string) $titleId, (string) $connectionId, "'{$service}'", "'" . self::NOW . "'", "'" . self::NOW . "'"];
        foreach ($values as $column => $value) {
            $names[] = $column;
            $sqlValues[] = is_int($value) ? (string) $value : "'" . $value . "'";
        }
        $this->exec('INSERT INTO ' . $table . ' (' . implode(', ', $names) . ') VALUES (' . implode(', ', $sqlValues) . ')');
    }

    /** @return array<string, mixed> */
    private function row(int $titleId): array
    {
        $rows = $this->rows('SELECT metadataprovider_titles.*, EXISTS (SELECT 1 FROM media_title_id_conflicts c WHERE c.media_title_id = metadataprovider_titles.media_title_id AND c.connection_id = metadataprovider_titles.connection_id) AS id_conflict, episodes_fit, episodes_at_number, episodes_at_another, episodes_at_special, episodes_without_match, episodes_to_review, newest_episode_fits, episode_map_key FROM ' . EpisodeMapRows::FROM . ' WHERE media_title_id = ' . $titleId);
        self::assertCount(1, $rows);

        return $rows[0];
    }

    /** A movie title held by connection 3 under provider id `100 + $titleId`, fetched at `$fetchedAt`. */
    private function heldMovie(int $titleId, string $fetchedAt): void
    {
        $providerId = (string) (100 + $titleId);
        $this->title($titleId, '/movies/Film ' . $titleId, 'movie');
        $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, fetched_at, created_at, updated_at) VALUES ({$titleId}, 3, 'themoviedb', '{$providerId}', 'source_id', '{$fetchedAt}', '" . self::NOW . "', '" . self::NOW . "')");
        $this->askedAsNow();
        $this->sonarr($titleId, ['tmdb_id' => (int) $providerId]);
    }

    /** A series title held by connection 3 under provider id `100 + $titleId`, its row and episodes fetched at `$fetchedAt`. */
    private function heldSeries(int $titleId, string $fetchedAt): void
    {
        $providerId = (string) (100 + $titleId);
        $this->title($titleId, '/tv/Show ' . $titleId);
        $this->exec("INSERT INTO metadataprovider_titles (media_title_id, connection_id, service, provider_id, match_kind, fetched_at, episodes_fetched_at, created_at, updated_at) VALUES ({$titleId}, 3, 'themoviedb', '{$providerId}', 'source_id', '{$fetchedAt}', '{$fetchedAt}', '" . self::NOW . "', '" . self::NOW . "')");
        $this->askedAsNow();
        $this->sonarr($titleId, ['tmdb_id' => (int) $providerId]);
    }

    /** @param array{last_title: int, through: string}|null $asked How far an earlier refresh came while it asked the series. */
    private function markCovered(string $instant, ?array $asked = null): void
    {
        $properties = ['change_feed_through' => $instant, ...($asked === null ? [] : ['change_feed_asked' => ['series' => $asked]])];
        $this->exec("UPDATE connections SET properties_json = '" . json_encode($properties, JSON_THROW_ON_ERROR) . "' WHERE id = 3");
    }

    /** @param list<int> $titleIds */
    private function seriesHeldSince(array $titleIds, string $fetchedAt): void
    {
        foreach ($titleIds as $titleId) {
            $this->heldSeries($titleId, $fetchedAt);
            $this->provider->titles['series:' . (100 + $titleId)] = FakeMetadataProviderTitles::title((string) (100 + $titleId), MediaKind::Series, 'Show ' . $titleId);
        }
    }

    /**
     * One refresh, which three answers of 429 for the series after `$lastTitleId` end, or which none ends.
     *
     * @param array<string, true> $answers The series that changed.
     * @return list<int> The series it asked, in order.
     */
    private function askedUntilLimited(?int $lastTitleId, array $answers): array
    {
        $this->provider->dayChanges = $answers;
        $limited = $lastTitleId === null ? [] : range($lastTitleId + 1, $lastTitleId + SettingsRegistry::METADATA_PROVIDER_RATE_LIMITED_REQUEST_LIMIT);
        foreach ($limited as $titleId) {
            $this->provider->dayChanges['series:' . (100 + $titleId)] = MetadataProviderFailure::RateLimited;
        }
        $this->provider->dayChecks = [];
        self::assertSame($lastTitleId === null ? null : MetadataProviderFailure::RateLimited, $this->refresh()->endedBy);

        return array_map(static fn(string $check): int => (int) explode(':', $check)[1] - 100, $this->provider->dayChecks);
    }

    /** @return array<array-key, mixed>|null */
    private function keptAsks(): ?array
    {
        $rows = $this->rows("SELECT json_extract(properties_json, '$.change_feed_asked.series') AS asked FROM connections WHERE id = 3");
        $asked = json_decode(Cast::toString($rows[0]['asked'] ?? null), true);

        return is_array($asked) ? $asked : null;
    }

    /**
     * @param list<string> $keys
     * @return list<string>
     */
    private function sorted(array $keys): array
    {
        sort($keys);

        return $keys;
    }

    private function coveredThrough(): string
    {
        $rows = $this->rows("SELECT json_extract(properties_json, '$.change_feed_through') AS covered FROM connections WHERE id = 3");

        return Cast::toString($rows[0]['covered'] ?? null);
    }
}
