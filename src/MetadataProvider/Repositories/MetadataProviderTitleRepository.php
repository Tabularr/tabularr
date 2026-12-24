<?php

declare(strict_types=1);

namespace App\MetadataProvider\Repositories;

use App\Config\Model\MediaKind;
use App\Config\Model\MetadataSource;
use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\ProviderDetailSchema;
use App\Core\Database\SharedStrings;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqliteTransactionRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\DbClock;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;
use App\Library\Identity\PeopleRepository;
use App\Library\Merge\MediaTitleOwedMergeRepository;
use App\Library\Models\ArtworkFlags;
use App\Library\TitleHistory\TitleChangeCause;
use App\Library\TitleHistory\TitleHistory;
use App\MediaManager\MediaManagerWinningRow;
use App\MetadataProvider\EpisodeMap\EpisodeMapTitles;
use App\MetadataProvider\Models\ChangeFeedAsks;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\MetadataProvider\Models\MetadataProviderAnchor;
use App\MetadataProvider\Models\MetadataProviderLocale;
use App\MetadataProvider\Models\MetadataProviderTitleFacts;
use App\MetadataProvider\Models\MetadataProviderTitleRow;
use App\MetadataProvider\Models\MetadataProviderTitleWrite;
use App\MetadataProvider\Models\ProviderRecordFacts;
use App\MetadataProvider\Models\ResolvedEpisodeOrder;
use App\MetadataProvider\Support\MetadataProviderWinningRow;
use App\MetadataProvider\Support\TitleIdConflicts;
use App\MetadataProvider\Support\UsualEpisodeLength;

/**
 * Reads and writes `metadataprovider_titles`, one row per title and metadata provider
 * connection. See docs/METADATA_SOURCES.md "The sources".
 *
 * A row holds exactly what the provider answered. A failed fetch keeps the last answer while
 * the id is unchanged and clears it when the id moved, so a row never pairs one id with another
 * title's data. Every delete or clear of answered data owes the title a merge in the same
 * transaction, through {@see MediaTitleOwedMergeRepository}.
 */
class MetadataProviderTitleRepository
{
    /**
     * The property of a connection that holds the title a pass that ended early was answered for last,
     * by what the pass asks and by whether it covers the whole library. Deep Scan & Update and Get
     * Latest ask for different things, so neither goes on where the other stopped. A run over some
     * folders has a place of its own too, because it would otherwise move the place of the runs over the
     * whole library again and again, and the titles behind it would never get their turn.
     */
    public static function placeKey(bool $recheck, bool $everyTitle): string
    {
        return ($recheck ? 'recheck' : 'get_latest') . ($everyTitle ? '' : '_of_some') . '_stopped_after';
    }

    /** The property of a connection that holds its {@see ChangeFeedAsks}, by media kind. */
    public const string CHANGE_FEED_ASKED = 'change_feed_asked';

    /** The orders of the record a row held before its id moved to another. */
    private const string OTHER_RECORDS_ORDERS_DELETE = 'DELETE FROM metadataprovider_episode_orders
         WHERE media_title_id = :media_title_id AND connection_id = :connection_id
           AND EXISTS (SELECT 1 FROM metadataprovider_titles p
                        WHERE p.media_title_id = :media_title_id AND p.connection_id = :connection_id AND p.provider_id IS NOT :provider_id)';

    /**
     * A person's episode answers of a series whose row moves to another record. Each names an
     * episode of the record before, or says the file is none of its episodes. An earlier
     * connection of the provider that holds the series' episodes is the one the answers were
     * given against, so they stay.
     */
    private const string OTHER_RECORDS_ANSWERS_CLEAR = "UPDATE metadataprovider_entry_matches
           SET state = 'none', provider_id = NULL, provider_ids_json = NULL, joined = 0, updated_at = :now
         WHERE service = :service AND state = 'person'
           AND media_entry_id IN (SELECT id FROM media_entries WHERE media_title_id = :media_title_id)
           AND EXISTS (SELECT 1 FROM metadataprovider_titles p
                        WHERE p.media_title_id = :media_title_id AND p.connection_id = :connection_id AND p.provider_id IS NOT :provider_id)
           AND NOT EXISTS (SELECT 1 FROM metadataprovider_titles x
                            WHERE x.media_title_id = :media_title_id AND x.service = :service
                              AND x.connection_id < :connection_id AND x.episodes_fetched_at IS NOT NULL)";

    private const string FETCHED_UPSERT = 'INSERT INTO metadataprovider_titles (
            media_title_id, connection_id, service, provider_id, match_kind, match_source, match_scheme,
            match_external_id, match_score, title, original_title, year, release_date, original_language,
            original_language_code, origin_countries_json, spoken_languages_json, status, duration,
            certification, genres_json, studio, rating_tmdb, tvdb_id, tmdb_id, imdb_id, poster_path,
            backdrop_path, banner_path, artwork_flags, summary_id, tagline, collection, asked_language, asked_country, own_key,
            networks_json, vote_count, wikidata_id, eidr_id, season_count, series_kind, in_production, last_air_date,
            next_air_date, next_season_number, next_episode_number, production_countries_json, homepage, adult, softcore,
            collection_id, budget, box_office, box_office_us, video, default_order_kind, order_randomized, slug,
            airs_days_json, airs_time, refetch_due_by,
            fetched_at, failed_at, failure, created_at, updated_at
        ) VALUES (
            :media_title_id, :connection_id, :service, :provider_id, :match_kind, :match_source, :match_scheme,
            :match_external_id, :match_score, :title, :original_title, :year, :release_date, :original_language,
            :original_language_code, :origin_countries_json, :spoken_languages_json, :status, :duration,
            :certification, :genres_json, :studio, :rating_tmdb, :tvdb_id, :tmdb_id, :imdb_id, :poster_path,
            :backdrop_path, :banner_path, :artwork_flags, :summary_id, :tagline, :collection, :asked_language, :asked_country, :own_key,
            :networks_json, :vote_count, :wikidata_id, :eidr_id, :season_count, :series_kind, :in_production, :last_air_date,
            :next_air_date, :next_season_number, :next_episode_number, :production_countries_json, :homepage, :adult, :softcore,
            :collection_id, :budget, :box_office, :box_office_us, :video, :default_order_kind, :order_randomized, :slug,
            :airs_days_json, :airs_time, NULL,
            :now, NULL, NULL, :now, :now
        )
        ON CONFLICT(media_title_id, connection_id) DO UPDATE SET
            service = excluded.service, provider_id = excluded.provider_id, match_kind = excluded.match_kind,
            match_source = excluded.match_source, match_scheme = excluded.match_scheme,
            match_external_id = excluded.match_external_id, match_score = excluded.match_score,
            title = excluded.title, original_title = excluded.original_title, year = excluded.year,
            release_date = excluded.release_date, original_language = excluded.original_language,
            original_language_code = excluded.original_language_code,
            origin_countries_json = excluded.origin_countries_json,
            spoken_languages_json = excluded.spoken_languages_json, status = excluded.status,
            duration = excluded.duration, certification = excluded.certification,
            genres_json = excluded.genres_json, studio = excluded.studio, rating_tmdb = excluded.rating_tmdb,
            tvdb_id = excluded.tvdb_id, tmdb_id = excluded.tmdb_id, imdb_id = excluded.imdb_id,
            poster_path = excluded.poster_path, backdrop_path = excluded.backdrop_path, banner_path = excluded.banner_path,
            artwork_flags = excluded.artwork_flags, summary_id = excluded.summary_id, tagline = excluded.tagline, collection = excluded.collection,
            asked_language = excluded.asked_language, asked_country = excluded.asked_country, own_key = excluded.own_key,
            networks_json = excluded.networks_json, vote_count = excluded.vote_count, wikidata_id = excluded.wikidata_id,
            eidr_id = excluded.eidr_id, season_count = excluded.season_count, series_kind = excluded.series_kind,
            in_production = excluded.in_production, last_air_date = excluded.last_air_date, next_air_date = excluded.next_air_date,
            next_season_number = excluded.next_season_number, next_episode_number = excluded.next_episode_number,
            production_countries_json = excluded.production_countries_json, homepage = excluded.homepage, adult = excluded.adult,
            softcore = excluded.softcore, collection_id = excluded.collection_id, budget = excluded.budget,
            box_office = excluded.box_office, box_office_us = excluded.box_office_us, video = excluded.video,
            default_order_kind = excluded.default_order_kind, order_randomized = excluded.order_randomized, slug = excluded.slug,
            airs_days_json = excluded.airs_days_json, airs_time = excluded.airs_time, refetch_due_by = NULL,
            fetched_at = excluded.fetched_at, failed_at = NULL, failure = NULL, updated_at = excluded.updated_at,
            episode_lists_fetched_at = CASE WHEN metadataprovider_titles.provider_id IS excluded.provider_id THEN metadataprovider_titles.episode_lists_fetched_at END';

    /**
     * Whether a row already holds a fetched answer's data, compared with `IS` so a NULL matches a
     * NULL. A refetch that gets the same answer changes no stored data.
     */
    private const string STORED_ANSWER_MATCHES = 'SELECT 1 FROM metadataprovider_titles
         WHERE media_title_id = :media_title_id AND connection_id = :connection_id AND fetched_at IS NOT NULL
           AND provider_id IS :provider_id AND title IS :title AND original_title IS :original_title AND year IS :year
           AND release_date IS :release_date AND original_language IS :original_language
           AND original_language_code IS :original_language_code AND origin_countries_json IS :origin_countries_json
           AND spoken_languages_json IS :spoken_languages_json AND status IS :status AND duration IS :duration
           AND certification IS :certification AND genres_json IS :genres_json AND studio IS :studio
           AND rating_tmdb IS :rating_tmdb AND tvdb_id IS :tvdb_id AND tmdb_id IS :tmdb_id AND imdb_id IS :imdb_id
           AND poster_path IS :poster_path AND backdrop_path IS :backdrop_path AND banner_path IS :banner_path
           AND artwork_flags IS :artwork_flags AND summary_id IS :summary_id AND tagline IS :tagline
           AND collection IS :collection';

    /**
     * The bindings of a write that the stored answer compare leaves out: how it was matched and
     * asked rather than what the provider answered, and the facts the media table shows, which no
     * merge reads, so a change in them alone owes the title no merge.
     */
    private const array UNCOMPARED_BINDINGS = [
        ':service'           => true,
        ':match_kind'        => true,
        ':match_source'      => true,
        ':match_scheme'      => true,
        ':match_external_id' => true,
        ':match_score'       => true,
        ':asked_language'    => true,
        ':asked_country'     => true,
        ':own_key'           => true,
        ':now'               => true,
        ':networks_json'             => true,
        ':vote_count'                => true,
        ':wikidata_id'               => true,
        ':eidr_id'                   => true,
        ':season_count'              => true,
        ':series_kind'               => true,
        ':in_production'             => true,
        ':last_air_date'             => true,
        ':next_air_date'             => true,
        ':next_season_number'        => true,
        ':next_episode_number'       => true,
        ':production_countries_json' => true,
        ':homepage'                  => true,
        ':adult'                     => true,
        ':softcore'                  => true,
        ':collection_id'             => true,
        ':budget'                    => true,
        ':box_office'                => true,
        ':box_office_us'             => true,
        ':video'                     => true,
        ':default_order_kind'       => true,
        ':order_randomized'          => true,
        ':slug'                      => true,
        ':airs_days_json'            => true,
        ':airs_time'                 => true,
    ];

    private const string FAILED_UPSERT = 'INSERT INTO metadataprovider_titles (
            media_title_id, connection_id, service, provider_id, match_kind, match_source, match_scheme,
            match_external_id, match_score, failed_at, failure, created_at, updated_at
        ) VALUES (
            :media_title_id, :connection_id, :service, :provider_id, :match_kind, :match_source, :match_scheme,
            :match_external_id, :match_score, :now, :failure, :now, :now
        )
        ON CONFLICT(media_title_id, connection_id) DO UPDATE SET
            title = CASE WHEN provider_id = excluded.provider_id AND fetched_at >= :keep_after THEN title END,
            original_title = CASE WHEN provider_id = excluded.provider_id AND fetched_at >= :keep_after THEN original_title END,
            year = CASE WHEN provider_id = excluded.provider_id AND fetched_at >= :keep_after THEN year END,
            release_date = CASE WHEN provider_id = excluded.provider_id AND fetched_at >= :keep_after THEN release_date END,
            original_language = CASE WHEN provider_id = excluded.provider_id AND fetched_at >= :keep_after THEN original_language END,
            original_language_code = CASE WHEN provider_id = excluded.provider_id AND fetched_at >= :keep_after THEN original_language_code END,
            origin_countries_json = CASE WHEN provider_id = excluded.provider_id AND fetched_at >= :keep_after THEN origin_countries_json END,
            spoken_languages_json = CASE WHEN provider_id = excluded.provider_id AND fetched_at >= :keep_after THEN spoken_languages_json END,
            status = CASE WHEN provider_id = excluded.provider_id AND fetched_at >= :keep_after THEN status END,
            duration = CASE WHEN provider_id = excluded.provider_id AND fetched_at >= :keep_after THEN duration END,
            certification = CASE WHEN provider_id = excluded.provider_id AND fetched_at >= :keep_after THEN certification END,
            genres_json = CASE WHEN provider_id = excluded.provider_id AND fetched_at >= :keep_after THEN genres_json END,
            studio = CASE WHEN provider_id = excluded.provider_id AND fetched_at >= :keep_after THEN studio END,
            rating_tmdb = CASE WHEN provider_id = excluded.provider_id AND fetched_at >= :keep_after THEN rating_tmdb END,
            tvdb_id = CASE WHEN provider_id = excluded.provider_id AND fetched_at >= :keep_after THEN tvdb_id END,
            tmdb_id = CASE WHEN provider_id = excluded.provider_id AND fetched_at >= :keep_after THEN tmdb_id END,
            imdb_id = CASE WHEN provider_id = excluded.provider_id AND fetched_at >= :keep_after THEN imdb_id END,
            poster_path = CASE WHEN provider_id = excluded.provider_id AND fetched_at >= :keep_after THEN poster_path END,
            backdrop_path = CASE WHEN provider_id = excluded.provider_id AND fetched_at >= :keep_after THEN backdrop_path END,
            banner_path = CASE WHEN provider_id = excluded.provider_id AND fetched_at >= :keep_after THEN banner_path END,
            artwork_flags = CASE WHEN provider_id = excluded.provider_id AND fetched_at >= :keep_after THEN artwork_flags END,
            summary_id = CASE WHEN provider_id = excluded.provider_id AND fetched_at >= :keep_after THEN summary_id END,
            tagline = CASE WHEN provider_id = excluded.provider_id AND fetched_at >= :keep_after THEN tagline END,
            collection = CASE WHEN provider_id = excluded.provider_id AND fetched_at >= :keep_after THEN collection END,
            asked_language = CASE WHEN provider_id = excluded.provider_id AND fetched_at >= :keep_after THEN asked_language END,
            asked_country = CASE WHEN provider_id = excluded.provider_id AND fetched_at >= :keep_after THEN asked_country END,
            own_key = CASE WHEN provider_id = excluded.provider_id AND fetched_at >= :keep_after THEN own_key END,
            networks_json = CASE WHEN provider_id = excluded.provider_id AND fetched_at >= :keep_after THEN networks_json END,
            vote_count = CASE WHEN provider_id = excluded.provider_id AND fetched_at >= :keep_after THEN vote_count END,
            wikidata_id = CASE WHEN provider_id = excluded.provider_id AND fetched_at >= :keep_after THEN wikidata_id END,
            eidr_id = CASE WHEN provider_id = excluded.provider_id AND fetched_at >= :keep_after THEN eidr_id END,
            season_count = CASE WHEN provider_id = excluded.provider_id AND fetched_at >= :keep_after THEN season_count END,
            series_kind = CASE WHEN provider_id = excluded.provider_id AND fetched_at >= :keep_after THEN series_kind END,
            in_production = CASE WHEN provider_id = excluded.provider_id AND fetched_at >= :keep_after THEN in_production END,
            last_air_date = CASE WHEN provider_id = excluded.provider_id AND fetched_at >= :keep_after THEN last_air_date END,
            next_air_date = CASE WHEN provider_id = excluded.provider_id AND fetched_at >= :keep_after THEN next_air_date END,
            next_season_number = CASE WHEN provider_id = excluded.provider_id AND fetched_at >= :keep_after THEN next_season_number END,
            next_episode_number = CASE WHEN provider_id = excluded.provider_id AND fetched_at >= :keep_after THEN next_episode_number END,
            production_countries_json = CASE WHEN provider_id = excluded.provider_id AND fetched_at >= :keep_after THEN production_countries_json END,
            homepage = CASE WHEN provider_id = excluded.provider_id AND fetched_at >= :keep_after THEN homepage END,
            adult = CASE WHEN provider_id = excluded.provider_id AND fetched_at >= :keep_after THEN adult END,
            softcore = CASE WHEN provider_id = excluded.provider_id AND fetched_at >= :keep_after THEN softcore END,
            collection_id = CASE WHEN provider_id = excluded.provider_id AND fetched_at >= :keep_after THEN collection_id END,
            budget = CASE WHEN provider_id = excluded.provider_id AND fetched_at >= :keep_after THEN budget END,
            box_office = CASE WHEN provider_id = excluded.provider_id AND fetched_at >= :keep_after THEN box_office END,
            box_office_us = CASE WHEN provider_id = excluded.provider_id AND fetched_at >= :keep_after THEN box_office_us END,
            video = CASE WHEN provider_id = excluded.provider_id AND fetched_at >= :keep_after THEN video END,
            default_order_kind = CASE WHEN provider_id = excluded.provider_id AND fetched_at >= :keep_after THEN default_order_kind END,
            order_randomized = CASE WHEN provider_id = excluded.provider_id AND fetched_at >= :keep_after THEN order_randomized END,
            slug = CASE WHEN provider_id = excluded.provider_id AND fetched_at >= :keep_after THEN slug END,
            airs_days_json = CASE WHEN provider_id = excluded.provider_id AND fetched_at >= :keep_after THEN airs_days_json END,
            airs_time = CASE WHEN provider_id = excluded.provider_id AND fetched_at >= :keep_after THEN airs_time END,
            refetch_due_by = CASE WHEN provider_id = excluded.provider_id AND fetched_at >= :keep_after THEN refetch_due_by END,
            fetched_at = CASE WHEN provider_id = excluded.provider_id AND fetched_at >= :keep_after THEN fetched_at END,
            service = excluded.service, provider_id = excluded.provider_id, match_kind = excluded.match_kind,
            match_source = excluded.match_source, match_scheme = excluded.match_scheme,
            match_external_id = excluded.match_external_id, match_score = excluded.match_score,
            failed_at = excluded.failed_at, failure = excluded.failure, updated_at = excluded.updated_at';

    /** Deletes a connection's names of a title whose row a failed fetch just cleared. */
    private const string CLEARED_NAMES_DELETE = 'DELETE FROM media_title_names
        WHERE media_title_id = :media_title_id AND connection_id = :connection_id
          AND EXISTS (SELECT 1 FROM metadataprovider_titles p
                       WHERE p.media_title_id = :media_title_id AND p.connection_id = :connection_id
                         AND p.fetched_at IS NULL)';

    private readonly SqliteStatementRunner $runner;
    private readonly SqliteTransactionRunner $transactions;

    public function __construct(
        MainDatabase $mainDatabase,
        LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly MediaTitleOwedMergeRepository $owedMerges,
    ) {
        $db = $mainDatabase->getDb();
        $this->runner = $sqliteRunnerFactory->createStatementRunner($db, $logger, SqliteRetryPolicy::defaultWrite());
        $this->transactions = $sqliteRunnerFactory->createTransactionRunner($db, $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * One connection's rows for the given titles, keyed by title id.
     *
     * @param list<int> $titleIds
     * @return Result<array<int, MetadataProviderTitleRow>>
     */
    public function rowsFor(int $connectionId, array $titleIds): Result
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique($titleIds)), 500) as $chunk) {
            $allocator = new SqlPlaceholderAllocator();
            $in = SqlFragment::inList('media_title_id', $chunk, $allocator);
            $rows = $this->runner->fetchAll(
                /* sql-identifier: TitleIdConflicts builds literal SQL over a literal table name */
                'SELECT media_title_id, connection_id, provider_id, match_kind, match_source, match_scheme,
                        match_external_id, match_score, ' . TitleIdConflicts::providerSql('metadataprovider_titles') . ' AS id_conflict, fetched_at, failed_at, episodes_fetched_at, episode_order_request,
                        episode_order_source, tvdb_id, tmdb_id, imdb_id, title, original_title, year, asked_language, asked_country,
                        episodes_asked_language, poster_path, backdrop_path, banner_path
                   FROM metadataprovider_titles
                  WHERE connection_id = :connection_id AND ' . $in->sql,
                [':connection_id' => [$connectionId, SQLITE3_INTEGER], ...$in->bindings],
                'metadata provider rows',
                LogCategory::forClass(self::class),
            );
            if ($rows->isFailure()) {
                return $rows;
            }
            foreach ($rows->getValue() as $row) {
                $model = MetadataProviderTitleRow::fromRow($row);
                $out[$model->mediaTitleId] = $model;
            }
        }

        return Result::successWithArray($out, 'Metadata provider rows read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * What each provider's matched record says of the given titles, keyed by title id and then by
     * service, such as `thetvdb`, for the comparison of a Matched view of Metadata Matches. A title
     * a provider has not matched has no entry for it. When two connections of one service hold a
     * title, the first that is on answers, by {@see MetadataProviderWinningRow}, which is the one the
     * title's other pages show, and a connection that is off answers nothing.
     *
     * @param list<int> $titleIds
     * @return Result<array<int, array<string, ProviderRecordFacts>>>
     */
    public function recordFacts(array $titleIds): Result
    {
        $out = [];
        $seasons = [];
        foreach (array_chunk(array_values(array_unique($titleIds)), 500) as $chunk) {
            $allocator = new SqlPlaceholderAllocator();
            $in = SqlFragment::inList('media_title_id', $chunk, $allocator);
            /* sql-identifier: connectionIsOn() is literal SQL over a literal column */
            $rows = $this->runner->fetchAll(
                "SELECT media_title_id, connection_id, service, provider_id, title, year, duration, original_language_code, tvdb_id, tmdb_id, imdb_id,
                        " . UsualEpisodeLength::storedSql('metadataprovider_titles.media_title_id', 'metadataprovider_titles.connection_id') . " AS usual_length
                   FROM metadataprovider_titles
                  WHERE provider_id <> '' AND " . $in->sql . '
                    AND ' . MetadataProviderWinningRow::connectionIsOn('connection_id') . '
                  ORDER BY media_title_id, connection_id',
                $in->bindings,
                'metadata provider records',
                LogCategory::forClass(self::class),
            );
            if ($rows->isFailure()) {
                return $rows;
            }
            $volumeIn = SqlFragment::inList('media_title_id', $chunk, new SqlPlaceholderAllocator());
            $volumes = $this->runner->fetchAll(
                'SELECT media_title_id, connection_id, season_number, episode_count
                   FROM metadataprovider_volumes
                  WHERE ' . $volumeIn->sql,
                $volumeIn->bindings,
                'metadata provider seasons',
                LogCategory::forClass(self::class),
            );
            if ($volumes->isFailure()) {
                return $volumes;
            }
            foreach ($volumes->getValue() as $volume) {
                $seasons[RowCast::int($volume['media_title_id'] ?? null)][RowCast::int($volume['connection_id'] ?? null)][RowCast::int($volume['season_number'] ?? null)] = RowCast::int($volume['episode_count'] ?? null);
            }
            foreach ($rows->getValue() as $row) {
                $titleId = RowCast::int($row['media_title_id'] ?? null);
                $service = RowCast::string($row['service'] ?? null);
                if (isset($out[$titleId][$service])) {
                    continue;
                }
                $ids = [];
                foreach (['tvdb_id', 'tmdb_id', 'imdb_id'] as $column) {
                    $id = trim(RowCast::string($row[$column] ?? null));
                    if ($id !== '' && $id !== '0') {
                        $ids[$column] = $id;
                    }
                }
                $connectionId = RowCast::int($row['connection_id'] ?? null);
                $runtime = RowCast::nullableFloat($row['duration'] ?? null);
                $usual = RowCast::nullableFloat($row['usual_length'] ?? null);
                $out[$titleId][$service] = new ProviderRecordFacts(
                    providerId: RowCast::string($row['provider_id'] ?? null),
                    title: RowCast::string($row['title'] ?? null),
                    year: RowCast::nullableInt($row['year'] ?? null),
                    runtimeSeconds: $usual ?? $runtime,
                    languageCode: RowCast::string($row['original_language_code'] ?? null),
                    ids: $ids,
                    seasonEpisodes: $seasons[$titleId][$connectionId] ?? [],
                    runtimeOfEpisodes: $usual !== null,
                );
            }
        }

        return Result::successWithArray($out, 'Metadata provider records read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The usual length of the episodes stored for the record a write answers, or null when none is
     * stored, or when they are another record's. It stands before the runtime of the title's own
     * answer, which gives no more than the first season's episodes or a list TMDB leaves empty.
     *
     * @return float|Result<never>|null
     */
    private function storedEpisodeLength(MetadataProviderTitleWrite $write): float|Result|null
    {
        if ($write->title?->kind !== MediaKind::Series) {
            return null;
        }
        /* sql-identifier: storedSql() is literal SQL over literal columns */
        $read = $this->runner->fetchOne(
            'SELECT ' . UsualEpisodeLength::storedSql('p.media_title_id', 'p.connection_id') . ' AS usual_length
               FROM metadataprovider_titles p
              WHERE p.media_title_id = :media_title_id AND p.connection_id = :connection_id AND p.provider_id IS :provider_id',
            [
                ':media_title_id' => [$write->mediaTitleId, SQLITE3_INTEGER],
                ':connection_id'  => [$write->connectionId, SQLITE3_INTEGER],
                ':provider_id'    => [$write->anchor->providerId, SQLITE3_TEXT],
            ],
            "usual length of a record's episodes",
            LogCategory::forClass(self::class),
        );

        return $read->isFailure() ? $read : RowCast::nullableFloat($read->getValue()['usual_length'] ?? null);
    }

    /**
     * The movies and series among the given titles whose fetch is due by their row alone: no row,
     * no answer, a failed last fetch, or a row asked in another language or country than the
     * given one. With `$every` every movie and series is due. Each is keyed by title id, true
     * for a series.
     *
     * @param list<int> $titleIds
     * @return Result<array<int, bool>>
     */
    public function dueTitles(int $connectionId, array $titleIds, string $language, string $country, bool $every = false): Result
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique($titleIds)), 500) as $chunk) {
            $allocator = new SqlPlaceholderAllocator();
            $in = SqlFragment::inList('t.id', $chunk, $allocator);
            $rows = $this->runner->fetchAll(
                /* bulk-read-allow: two ints per due title, at most one per movie and series title */
                'SELECT t.id, t.kind = :series AS series
                   FROM media_titles t
                   LEFT JOIN metadataprovider_titles p ON p.media_title_id = t.id AND p.connection_id = :connection_id
                  WHERE t.kind IN (:movie, :series) AND ' . $in->sql . '
                    AND (:every = 1 OR p.media_title_id IS NULL OR p.fetched_at IS NULL OR p.failed_at IS NOT NULL
                         OR p.asked_language IS NOT :language OR p.asked_country IS NOT :country)',
                [
                    ':connection_id' => [$connectionId, SQLITE3_INTEGER],
                    ':every'         => [$every ? 1 : 0, SQLITE3_INTEGER],
                    ':movie'         => [MediaKind::Movie->value, SQLITE3_TEXT],
                    ':series'        => [MediaKind::Series->value, SQLITE3_TEXT],
                    ':language'      => [$language, SQLITE3_TEXT],
                    ':country'       => [$country, SQLITE3_TEXT],
                    ...$in->bindings,
                ],
                'metadata provider due titles',
                LogCategory::forClass(self::class),
            );
            if ($rows->isFailure()) {
                return $rows;
            }
            foreach ($rows->getValue() as $row) {
                $out[RowCast::int($row['id'] ?? null)] = RowCast::int($row['series'] ?? null) === 1;
            }
        }

        return Result::successWithArray($out, 'Metadata provider due titles read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Writes a pass's answers and failures for one connection in one transaction.
     *
     * @param list<MetadataProviderTitleWrite> $writes
     * @return Result<list<int>> The titles whose stored answer changed, a fetched answer that
     *                           differs from the row or that the row did not hold.
     */
    public function saveMany(array $writes): Result
    {
        if ($writes === []) {
            return Result::successWithArray([], 'No metadata provider rows to write.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $failure = null;
        $changed = [];
        $written = $this->transactions->runImmediate(
            function () use ($writes, &$failure, &$changed): int|false {
                $now = DbClock::now();
                $cleared = [];
                foreach ($writes as $write) {
                    $hadData = $write->title === null && $this->hasAnsweredData($write->mediaTitleId, $write->connectionId);
                    $bindings = self::bindings($write, $now);
                    if ($write->title !== null) {
                        $length = $this->storedEpisodeLength($write);
                        if ($length instanceof Result) {
                            $failure = $length;

                            return false;
                        }
                        if ($length !== null) {
                            $bindings[':duration'] = [$length, SQLITE3_FLOAT];
                        }
                        $summary = SharedStrings::intern($this->runner, SharedStrings::KIND_OVERVIEW, trim($write->title->overview));
                        if ($summary->isFailure()) {
                            $failure = $summary;

                            return false;
                        }
                        $bindings[':summary_id'] = [$summary->getValue(), $summary->getValue() === null ? SQLITE3_NULL : SQLITE3_INTEGER];
                        $same = $this->runner->fetchOne(
                            self::STORED_ANSWER_MATCHES,
                            array_diff_key($bindings, self::UNCOMPARED_BINDINGS),
                            'metadata provider stored answer compare',
                            LogCategory::forClass(self::class),
                        );
                        if ($same->isFailure()) {
                            $failure = $same;

                            return false;
                        }
                        if ($same->getValue() === null) {
                            $changed[$write->mediaTitleId] = true;
                        } elseif ($write->recheck) {
                            // A recheck writes nothing where the row holds the answer whole, so its
                            // fetch time stays too, and only the links that differ are written.
                            $whole = $this->holdsWholeAnswer($bindings, $write->anchor->idConflict);
                            if ($whole instanceof Result) {
                                $failure = $whole;

                                return false;
                            }
                            if ($whole) {
                                $links = MetadataProviderDetailLinkRows::replace($this->runner, $write->mediaTitleId, $write->connectionId, $write->service, $write->title->links);
                                if ($links !== null) {
                                    $failure = $links;

                                    return false;
                                }
                                continue;
                            }
                        }
                    }
                    if ($write->title !== null) {
                        $moved = $this->runner->execute(
                            self::OTHER_RECORDS_ORDERS_DELETE,
                            [
                                ':media_title_id' => [$write->mediaTitleId, SQLITE3_INTEGER],
                                ':connection_id'  => [$write->connectionId, SQLITE3_INTEGER],
                                ':provider_id'    => [$write->anchor->providerId, SQLITE3_TEXT],
                            ],
                            "another record's episode orders delete",
                            LogCategory::forClass(self::class),
                        );
                        if ($moved->isFailure()) {
                            $failure = $moved;

                            return false;
                        }
                        $detailed = $this->clearDetailedRows($write->mediaTitleId, $write->connectionId, $write->anchor->providerId);
                        if ($detailed !== null) {
                            $failure = $detailed;

                            return false;
                        }
                    }
                    // Tabularr takes the answers back, which the Title History names, because
                    // its trigger would otherwise say a person cleared each one.
                    $answers = TitleHistory::recordOn($this->runner, TitleChangeCause::tabularr(), fn(): Result => $this->runner->execute(
                        self::OTHER_RECORDS_ANSWERS_CLEAR,
                        [
                            ':media_title_id' => [$write->mediaTitleId, SQLITE3_INTEGER],
                            ':connection_id'  => [$write->connectionId, SQLITE3_INTEGER],
                            ':service'        => [$write->service, SQLITE3_TEXT],
                            ':provider_id'    => [$write->anchor->providerId, SQLITE3_TEXT],
                            ':now'            => [$now, SQLITE3_TEXT],
                        ],
                        "another record's episode answers clear",
                        LogCategory::forClass(self::class),
                    ));
                    if ($answers->isFailure()) {
                        $failure = $answers;

                        return false;
                    }
                    $saved = $this->runner->execute(
                        $write->title === null ? self::FAILED_UPSERT : self::FETCHED_UPSERT,
                        $bindings,
                        'metadata provider row write',
                        LogCategory::forClass(self::class),
                    );
                    if ($saved->isFailure()) {
                        $failure = $saved;

                        return false;
                    }
                    $conflict = TitleIdConflicts::write($this->runner, $write->mediaTitleId, $write->connectionId, $write->anchor->idConflict);
                    if ($conflict->isFailure()) {
                        $failure = $conflict;

                        return false;
                    }
                    if ($write->title !== null) {
                        // A connection that keeps Standard fetches no details, so its title keeps none.
                        $details = MetadataProviderDetailLinkRows::replace($this->runner, $write->mediaTitleId, $write->connectionId, $write->service, $write->title->links);
                        if ($details !== null) {
                            $failure = $details;

                            return false;
                        }
                        continue;
                    }
                    $names = $this->runner->execute(
                        self::CLEARED_NAMES_DELETE,
                        [
                            ':media_title_id' => [$write->mediaTitleId, SQLITE3_INTEGER],
                            ':connection_id'  => [$write->connectionId, SQLITE3_INTEGER],
                        ],
                        'metadata provider cleared names delete',
                        LogCategory::forClass(self::class),
                    );
                    if ($names->isFailure()) {
                        $failure = $names;

                        return false;
                    }
                    if ($hadData && !$this->hasAnsweredData($write->mediaTitleId, $write->connectionId)) {
                        $cleared[] = $write->mediaTitleId;
                        // The credits are part of the answer the fetch cleared, so they go in the
                        // same transaction, and the merge the title is owed below drops them from
                        // its canonical people.
                        $episodes = $this->clearEpisodes($write->mediaTitleId, $write->connectionId)
                            ?? MetadataProviderDetailLinkRows::deleteFor($this->runner, $write->mediaTitleId, $write->connectionId)
                            ?? $this->clearDetailedRows($write->mediaTitleId, $write->connectionId)
                            ?? PeopleRepository::deleteTitleProviderCreditsWithin($this->runner, $write->mediaTitleId, $write->connectionId);
                        if ($episodes instanceof Result) {
                            $failure = $episodes;

                            return false;
                        }
                    }
                }
                $owed = $this->owedMerges->owe($cleared);
                if ($owed->isFailure()) {
                    $failure = $owed;

                    return false;
                }

                return count($writes);
            },
            'metadata provider rows',
        );
        if ($failure instanceof Result) {
            return $failure;
        }
        if (!is_int($written)) {
            return Result::databaseFailure('The metadata provider rows were not written.')->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithArray(array_keys($changed), sprintf('%d metadata provider rows written.', $written), LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The titles of one kind one connection holds under any of the given provider ids that were
     * last fetched before the given instant, and the series among them whose episodes were. A
     * movie and a series can share a provider id, so the kind is part of the match.
     *
     * The change feed names a title for each day it changed, and a title fetched after that day
     * ended holds the change already, so the feed passes the end of the day it reads. That keeps a
     * refresh that follows a stopped one from fetching again every title the stopped one wrote,
     * because the stopped one marks no day as read. A pass writes a series' title row before it
     * asks for the series' episodes, so a series holds the day's change only when its episodes
     * were fetched after the day ended too, and one whose process stopped between the two is
     * fetched again.
     *
     * @param list<string> $providerIds
     * @param string $fetchedBefore A DbClock instant, such as the end of the feed's day.
     * @return Result<list<int>>
     */
    public function titleIdsWithProviderIds(int $connectionId, MediaKind $kind, array $providerIds, string $fetchedBefore): Result
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique($providerIds)), 500) as $chunk) {
            $in = SqlFragment::inList('p.provider_id', $chunk, new SqlPlaceholderAllocator());
            $ids = $this->runner->fetchColumnList(
                'SELECT p.media_title_id FROM metadataprovider_titles p
                   JOIN media_titles mt ON mt.id = p.media_title_id AND mt.kind = :kind
                  WHERE p.connection_id = :connection_id
                    AND (p.fetched_at IS NULL OR p.fetched_at < :fetched_before
                         OR (mt.kind = :series AND (p.episodes_fetched_at IS NULL OR p.episodes_fetched_at < :fetched_before)))
                    AND ' . $in->sql,
                [':connection_id' => [$connectionId, SQLITE3_INTEGER], ':kind' => [$kind->titleKind(), SQLITE3_TEXT], ':fetched_before' => [$fetchedBefore, SQLITE3_TEXT], ':series' => [MediaKind::Series->titleKind(), SQLITE3_TEXT], ...$in->bindings],
                'metadata provider titles by provider id',
                LogCategory::forClass(self::class),
            );
            if ($ids->isFailure()) {
                return $ids;
            }
            foreach ($ids->getValue() as $id) {
                $out[] = RowCast::int($id);
            }
        }

        return Result::successWithArray(array_values(array_unique($out)), 'Titles by provider ID read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The fetched rows of one kind that one connection holds under any of the given provider
     * ids, each with the key of the media manager entry its title stands on, '' for none, and
     * that entry's ids by scheme.
     *
     * @param list<string> $providerIds
     * @return Result<list<array{row: MetadataProviderTitleRow, managerKey: string, managerIds: array<value-of<ExternalIdScheme>, string>}>>
     */
    public function holders(int $connectionId, MediaKind $kind, array $providerIds): Result
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique($providerIds)), 500) as $chunk) {
            $in = SqlFragment::inList('p.provider_id', $chunk, new SqlPlaceholderAllocator());
            $rows = $this->runner->fetchAll(
                /* sql-identifier: the winning row subquery and the conflict are literals MediaManagerWinningRow and TitleIdConflicts build from their own constants */
                'SELECT p.media_title_id, p.connection_id, p.provider_id, p.match_kind, p.match_source, p.match_scheme,
                        p.match_external_id, p.match_score, ' . TitleIdConflicts::providerSql('p') . ' AS id_conflict, p.fetched_at, p.failed_at,
                        p.tvdb_id, p.tmdb_id, p.imdb_id, p.title, p.original_title, p.year,
                        st.id AS servarr_row, st.connection_id AS servarr_connection, st.remote_id AS servarr_remote,
                        st.tvdb_id AS servarr_tvdb, st.tmdb_id AS servarr_tmdb, st.imdb_id AS servarr_imdb
                   FROM metadataprovider_titles p
                   JOIN media_titles mt ON mt.id = p.media_title_id AND mt.kind = :kind
                   LEFT JOIN mediamanager_titles st ON st.id = ' . MediaManagerWinningRow::titleWinningIdSubquery('mt.id') . '
                  WHERE p.connection_id = :connection_id AND p.fetched_at IS NOT NULL AND p.failed_at IS NULL AND ' . $in->sql,
                [':connection_id' => [$connectionId, SQLITE3_INTEGER], ':kind' => [$kind->titleKind(), SQLITE3_TEXT], ...$in->bindings],
                'metadata provider rows by provider id',
                LogCategory::forClass(self::class),
            );
            if ($rows->isFailure()) {
                return $rows;
            }
            foreach ($rows->getValue() as $row) {
                $out[] = [
                    'row'        => MetadataProviderTitleRow::fromRow($row),
                    'managerKey' => MetadataProviderSourceIdRepository::managerKey($row),
                    'managerIds' => MetadataProviderSourceIdRepository::idsOf($row, MetadataSource::SERVARR),
                ];
            }
        }

        return Result::successWithArray($out, 'Metadata provider rows by provider ID read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Marks every title one connection fetched after `$instant` due by `$dueDay`, so the daily
     * refresh refetches them a slice a day, as it refetches the titles a schema step marks for the
     * facts Tabularr started keeping. A title fetched earlier comes due sooner already, and a title
     * marked due sooner keeps its day. The day a title was fetched stays as it is, so the Last Fetched
     * column and the delete of rows not fetched for 180 days still count from it.
     *
     * The count is every title the connection fetched, because each of them is asked again by
     * `$dueDay`: the ones marked here, the ones marked due sooner already, and the ones fetched before
     * `$instant`, which their age makes due sooner.
     *
     * @return Result<int> the titles asked again by `$dueDay`
     */
    public function markRefetchDue(int $connectionId, string $instant, string $dueDay): Result
    {
        $marked = $this->runner->execute(
            'UPDATE metadataprovider_titles SET refetch_due_by = :due
              WHERE connection_id = :connection_id AND fetched_at IS NOT NULL AND fetched_at > :instant
                AND (refetch_due_by IS NULL OR refetch_due_by > :due)',
            [':connection_id' => [$connectionId, SQLITE3_INTEGER], ':instant' => [$instant, SQLITE3_TEXT], ':due' => [$dueDay, SQLITE3_TEXT]],
            'metadata provider titles marked due',
            LogCategory::forClass(self::class),
        );
        if ($marked->isFailure()) {
            return $marked;
        }

        return $this->runner->fetchScalarInt(
            'SELECT COUNT(*) FROM metadataprovider_titles WHERE connection_id = :connection_id AND fetched_at IS NOT NULL',
            [':connection_id' => [$connectionId, SQLITE3_INTEGER]],
            'metadata provider titles asked again',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * The titles one connection last fetched before an instant, or whose seasons and episodes it
     * last fetched before that instant. A title no fetch answered holds no data to refresh, and
     * the owed list and Scan & Update ask it again.
     *
     * @return Result<list<int>>
     */
    public function titleIdsFetchedBefore(int $connectionId, string $instant): Result
    {
        $ids = $this->runner->fetchColumnList(
            /* bulk-read-allow: one int per title the provider holds, tens of thousands on a large library */
            'SELECT media_title_id FROM metadataprovider_titles
              WHERE connection_id = :connection_id
                AND fetched_at IS NOT NULL AND (fetched_at < :instant OR episodes_fetched_at < :instant)',
            [':connection_id' => [$connectionId, SQLITE3_INTEGER], ':instant' => [$instant, SQLITE3_TEXT]],
            'metadata provider titles fetched before',
            LogCategory::forClass(self::class),
        );
        if ($ids->isFailure()) {
            return $ids;
        }

        return Result::successWithArray(array_map(RowCast::int(...), $ids->getValue()), 'Stale titles read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The provider id of each title of one kind that one connection last fetched before an
     * instant, or a series whose episodes it last fetched before that instant, with the earlier of
     * those two fetches, keyed by title id. These are the titles a day the provider cannot list in
     * full may have changed, because a title fetched after the day ended holds the day's change
     * already, and the earlier fetch says which of such days each title must be asked about.
     *
     * @return Result<array<int, array{providerId: string, fetchedAt: string}>>
     */
    public function providerIdsFetchedBefore(int $connectionId, MediaKind $kind, string $instant): Result
    {
        $rows = $this->runner->fetchAll(
            /* bulk-read-allow: one id pair per title of one kind the provider holds, tens of thousands titles on a large library */
            'SELECT p.media_title_id, p.provider_id, MIN(p.fetched_at, COALESCE(p.episodes_fetched_at, p.fetched_at)) AS fetched_at
               FROM metadataprovider_titles p
               JOIN media_titles mt ON mt.id = p.media_title_id AND mt.kind = :kind
              WHERE p.connection_id = :connection_id AND p.fetched_at IS NOT NULL AND p.provider_id IS NOT NULL
                AND (p.fetched_at < :instant OR p.episodes_fetched_at < :instant)',
            [':connection_id' => [$connectionId, SQLITE3_INTEGER], ':kind' => [$kind->titleKind(), SQLITE3_TEXT], ':instant' => [$instant, SQLITE3_TEXT]],
            'metadata provider titles of one kind fetched before',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $out = [];
        foreach ($rows->getValue() as $row) {
            $out[RowCast::int($row['media_title_id'])] = ['providerId' => RowCast::string($row['provider_id']), 'fetchedAt' => RowCast::string($row['fetched_at'])];
        }

        return Result::successWithArray($out, 'Titles of one kind fetched before read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The titles whose stored answer or episodes one connection was asked for in another language or
     * country than `$localeFor` gives the title. A row from before that was recorded is one of them.
     *
     * @param \Closure(int): MetadataProviderLocale $localeFor
     * @return Result<list<int>>
     */
    public function titleIdsAskedOtherwise(int $connectionId, \Closure $localeFor): Result
    {
        $ids = [];
        $read = $this->runner->fetchUntil(
            'SELECT media_title_id, connection_id, asked_language, asked_country, episodes_asked_language, episodes_fetched_at
               FROM metadataprovider_titles
              WHERE connection_id = :connection_id AND fetched_at IS NOT NULL',
            [':connection_id' => [$connectionId, SQLITE3_INTEGER]],
            'metadata provider titles asked otherwise',
            static function (array $row) use (&$ids, $localeFor): bool {
                $stored = MetadataProviderTitleRow::fromRow($row);
                if (!$stored->askedIn($localeFor($stored->mediaTitleId))) {
                    $ids[] = $stored->mediaTitleId;
                }

                return true;
            },
            LogCategory::forClass(self::class),
        );
        if ($read->isFailure()) {
            return $read;
        }

        return Result::successWithArray($ids, 'Titles asked in another locale read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The oldest instant one connection fetched a title or its episodes at, or an empty string
     * when it holds no fetched title. The change feed covers each title from this instant on.
     *
     * @return Result<string>
     */
    public function oldestFetchedAt(int $connectionId): Result
    {
        $row = $this->runner->fetchOne(
            'SELECT MIN(MIN(fetched_at, COALESCE(episodes_fetched_at, fetched_at))) AS oldest
               FROM metadataprovider_titles
              WHERE connection_id = :connection_id AND fetched_at IS NOT NULL',
            [':connection_id' => [$connectionId, SQLITE3_INTEGER]],
            'metadata provider oldest fetch',
            LogCategory::forClass(self::class),
        );
        if ($row->isFailure()) {
            return $row;
        }
        $found = $row->getValue();

        return Result::successWithString(RowCast::string(is_array($found) ? ($found['oldest'] ?? null) : null), 'Oldest fetch read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * How many fetched titles one connection holds per UTC day of their oldest fetch, counting
     * the titles whose oldest fetch falls in `[$notBefore, $before)`.
     *
     * @return Result<array<string, int>> Day as `Y-m-d` to titles, oldest day first.
     */
    public function titlesPerFetchDay(int $connectionId, string $notBefore, string $before): Result
    {
        $rows = $this->runner->fetchAll(
            /* bulk-read-allow: one row per day, at most METADATA_PROVIDER_REFETCH_AGE_DAYS of them */
            'SELECT substr(MIN(fetched_at, COALESCE(episodes_fetched_at, fetched_at)), 1, 10) AS day, COUNT(*) AS titles
               FROM metadataprovider_titles
              WHERE connection_id = :connection_id AND fetched_at IS NOT NULL
                AND MIN(fetched_at, COALESCE(episodes_fetched_at, fetched_at)) >= :not_before
                AND MIN(fetched_at, COALESCE(episodes_fetched_at, fetched_at)) < :before
              GROUP BY day
              ORDER BY day',
            [
                ':connection_id' => [$connectionId, SQLITE3_INTEGER],
                ':not_before'    => [$notBefore, SQLITE3_TEXT],
                ':before'        => [$before, SQLITE3_TEXT],
            ],
            'metadata provider titles per fetch day',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $days = [];
        foreach ($rows->getValue() as $row) {
            $days[RowCast::string($row['day'] ?? null)] = RowCast::int($row['titles'] ?? null);
        }

        return Result::successWithArray($days, 'Titles per fetch day read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The `$limit` titles one connection fetched longest ago, among those whose oldest fetch
     * falls in `[$notBefore, $before)`, oldest first.
     *
     * @return Result<list<int>>
     */
    public function oldestFetchedTitleIds(int $connectionId, string $notBefore, string $before, int $limit): Result
    {
        $ids = $this->runner->fetchColumnList(
            'SELECT media_title_id FROM metadataprovider_titles
              WHERE connection_id = :connection_id AND fetched_at IS NOT NULL
                AND MIN(fetched_at, COALESCE(episodes_fetched_at, fetched_at)) >= :not_before
                AND MIN(fetched_at, COALESCE(episodes_fetched_at, fetched_at)) < :before
              ORDER BY MIN(fetched_at, COALESCE(episodes_fetched_at, fetched_at)), media_title_id
              LIMIT :limit',
            [
                ':connection_id' => [$connectionId, SQLITE3_INTEGER],
                ':not_before'    => [$notBefore, SQLITE3_TEXT],
                ':before'        => [$before, SQLITE3_TEXT],
                ':limit'         => [$limit, SQLITE3_INTEGER],
            ],
            'metadata provider oldest fetched titles',
            LogCategory::forClass(self::class),
        );
        if ($ids->isFailure()) {
            return $ids;
        }

        return Result::successWithArray(array_map(RowCast::int(...), $ids->getValue()), 'Oldest fetched titles read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * How many fetched titles one connection holds per day they are due by for the facts Tabularr
     * started keeping, which {@see \App\MetadataProvider\MetadataProviderRefetchSpread} sizes a
     * day's slice from.
     *
     * @return Result<array<string, int>> Day as `Y-m-d` to titles, earliest day first.
     */
    public function titlesPerRefetchDueDay(int $connectionId): Result
    {
        $rows = $this->runner->fetchAll(
            /* bulk-read-allow: one row per due day, and one schema step marks every title with one day */
            'SELECT substr(refetch_due_by, 1, 10) AS day, COUNT(*) AS titles
               FROM metadataprovider_titles
              WHERE connection_id = :connection_id AND refetch_due_by IS NOT NULL AND fetched_at IS NOT NULL
              GROUP BY day
              ORDER BY day',
            [':connection_id' => [$connectionId, SQLITE3_INTEGER]],
            'metadata provider titles per refetch due day',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $days = [];
        foreach ($rows->getValue() as $row) {
            $days[RowCast::string($row['day'] ?? null)] = RowCast::int($row['titles'] ?? null);
        }

        return Result::successWithArray($days, 'Titles per refetch due day read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Up to `$limit` of one connection's fetched titles marked due for the facts Tabularr started
     * keeping, the earliest due first.
     *
     * @return Result<list<int>>
     */
    public function refetchDueTitleIds(int $connectionId, int $limit): Result
    {
        $ids = $this->runner->fetchColumnList(
            'SELECT media_title_id FROM metadataprovider_titles
              WHERE connection_id = :connection_id AND refetch_due_by IS NOT NULL AND fetched_at IS NOT NULL
              ORDER BY refetch_due_by, media_title_id
              LIMIT :limit',
            [
                ':connection_id' => [$connectionId, SQLITE3_INTEGER],
                ':limit'         => [$limit, SQLITE3_INTEGER],
            ],
            'metadata provider refetch due titles',
            LogCategory::forClass(self::class),
        );
        if ($ids->isFailure()) {
            return $ids;
        }

        return Result::successWithArray(array_map(RowCast::int(...), $ids->getValue()), 'Refetch due titles read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The instant a connection's change feed was last read through, or an empty string when it
     * never was.
     *
     * @return Result<string>
     */
    public function changeFeedCoveredThrough(int $connectionId): Result
    {
        $row = $this->runner->fetchOne(
            "SELECT json_extract(properties_json, '$.change_feed_through') AS covered FROM connections WHERE id = :id",
            [':id' => [$connectionId, SQLITE3_INTEGER]],
            'change feed covered through',
            LogCategory::forClass(self::class),
        );
        if ($row->isFailure()) {
            return $row;
        }
        $found = $row->getValue();

        return Result::successWithString(RowCast::string(is_array($found) ? ($found['covered'] ?? null) : null), 'Change feed coverage read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The title a pass that ended early was answered for last, by the {@see placeKey()} that
     * keeps it, or null when the last pass of its kind reached every title.
     *
     * @return Result<int|null>
     */
    public function stoppedAfter(int $connectionId, string $placeKey): Result
    {
        $row = $this->runner->fetchOne(
            'SELECT json_extract(properties_json, :path) AS title FROM connections WHERE id = :id',
            [':id' => [$connectionId, SQLITE3_INTEGER], ':path' => ['$.' . $placeKey, SQLITE3_TEXT]],
            'where a pass stopped',
            LogCategory::forClass(self::class),
        );
        if ($row->isFailure()) {
            return $row;
        }
        $titleId = RowCast::int($row->getValue()['title'] ?? null);

        return Result::successWithNullableInt($titleId > 0 ? $titleId : null, 'Read where a pass stopped.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * How far a refresh that ended early came while it asked the titles of one kind about the days the
     * connection could not list, or null when none waits to go on.
     *
     * @return Result<ChangeFeedAsks|null>
     */
    public function changeFeedAsks(int $connectionId, MediaKind $kind): Result
    {
        $path = '$.' . self::CHANGE_FEED_ASKED . '.' . $kind->value;
        $row = $this->runner->fetchOne(
            'SELECT json_extract(properties_json, :title_path) AS last_title, json_extract(properties_json, :through_path) AS through,
                    json_extract(properties_json, :changed_path) AS changed
               FROM connections WHERE id = :id',
            [
                ':id'           => [$connectionId, SQLITE3_INTEGER],
                ':title_path'   => [$path . '.last_title', SQLITE3_TEXT],
                ':through_path' => [$path . '.through', SQLITE3_TEXT],
                ':changed_path' => [$path . '.changed', SQLITE3_TEXT],
            ],
            'change feed asks',
            LogCategory::forClass(self::class),
        );
        if ($row->isFailure()) {
            return $row;
        }
        $found = $row->getValue();
        $lastTitleId = RowCast::int($found['last_title'] ?? null);
        $through = RowCast::string($found['through'] ?? null);

        return Result::successWithNullableObject(
            $lastTitleId < 1 || $through === '' ? null : new ChangeFeedAsks($lastTitleId, $through, Cast::toPositiveIntList(Json::decodeArrayOrEmpty(RowCast::string($found['changed'] ?? null)))),
            ChangeFeedAsks::class,
            'Change feed asks read.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Deletes a connection's titles, seasons, and episodes and the names it gave titles before its
     * type changes, and owes each title that held its answers a merge, in one transaction. The
     * confirmed matches and chosen orders stay, because they are a person's decisions.
     *
     * @return Result<null>
     */
    public function purgeConnection(int $connectionId): Result
    {
        $bindings = [':connection_id' => [$connectionId, SQLITE3_INTEGER]];

        // A savepoint, because the connection sync calls this inside its own transaction.
        return $this->transactions->runSavepoint(
            function () use ($bindings): Result {
                $titles = $this->runner->fetchColumnList(
                    /* bulk-read-allow: one int per title the connection answered, at most every movie and series */
                    'SELECT media_title_id FROM metadataprovider_titles WHERE connection_id = :connection_id AND fetched_at IS NOT NULL
                     UNION SELECT media_title_id FROM metadataprovider_volumes WHERE connection_id = :connection_id',
                    $bindings,
                    'metadata provider connection titles',
                    LogCategory::forClass(self::class),
                );
                if ($titles->isFailure()) {
                    return $titles;
                }
                foreach (['metadataprovider_entries', 'metadataprovider_volumes', 'metadataprovider_episode_orders', 'metadataprovider_titles', 'media_title_names', ...array_keys(MetadataProviderDetailLinkRows::LINK_TABLES)] as $table) {
                    $deleted = $this->runner->execute(
                        /* sql-identifier: the table names are literals in this loop */
                        'DELETE FROM ' . $table . ' WHERE connection_id = :connection_id',
                        $bindings,
                        'metadata provider connection purge',
                        LogCategory::forClass(self::class),
                    );
                    if ($deleted->isFailure()) {
                        return $deleted;
                    }
                }
                $owed = $this->owedMerges->owe(array_map(RowCast::int(...), $titles->getValue()));
                if ($owed->isFailure()) {
                    return $owed;
                }

                /** @var Result<null> */
                return Result::success('Metadata provider rows purged.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
            },
            'metadata provider connection purge',
        );
    }

    /**
     * Writes each title's new anchor onto the row that holds the record it names, in one
     * transaction, and leaves the answer as it is. A row that holds another record by now is
     * left alone.
     *
     * @param array<int, array{anchor: MetadataProviderAnchor, externalId: ?string}> $anchors Keyed by title id.
     * @return Result<list<int>> The titles whose row took its new anchor.
     */
    public function reanchor(int $connectionId, array $anchors): Result
    {
        /** @var Result<list<int>> */
        return $this->transactions->runSavepoint(
            function () use ($connectionId, $anchors): Result {
                $moved = [];
                $now = DbClock::now();
                foreach ($anchors as $titleId => ['anchor' => $anchor, 'externalId' => $externalId]) {
                    $changed = $this->runner->execute(
                        'UPDATE metadataprovider_titles
                            SET match_kind = :match_kind, match_source = :match_source, match_scheme = :match_scheme,
                                match_external_id = :match_external_id, match_score = :match_score, updated_at = :now
                          WHERE media_title_id = :media_title_id AND connection_id = :connection_id AND provider_id = :provider_id',
                        [
                            ':media_title_id'    => [$titleId, SQLITE3_INTEGER],
                            ':connection_id'     => [$connectionId, SQLITE3_INTEGER],
                            ':provider_id'       => [$anchor->providerId, SQLITE3_TEXT],
                            ':match_kind'        => [$anchor->matchKind->value, SQLITE3_TEXT],
                            ':match_source'      => self::text($anchor->source),
                            ':match_scheme'      => self::text($anchor->scheme?->value),
                            ':match_external_id' => self::text($externalId),
                            ':match_score'       => $anchor->score === null ? [null, SQLITE3_NULL] : [$anchor->score, SQLITE3_FLOAT],
                            ':now'               => [$now, SQLITE3_TEXT],
                        ],
                        'metadata provider title reanchor',
                        LogCategory::forClass(self::class),
                    );
                    if ($changed->isFailure()) {
                        return $changed;
                    }
                    if ($changed->getValue() > 0) {
                        $conflict = TitleIdConflicts::write($this->runner, $titleId, $connectionId, $anchor->idConflict);
                        if ($conflict->isFailure()) {
                            return $conflict;
                        }
                        $moved[] = $titleId;
                    }
                }

                return Result::successWithArray($moved, 'Metadata provider anchors moved.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
            },
            'metadata provider title reanchor',
        );
    }

    /**
     * Records on each title's row the step of the episode order chain that now resolves the order
     * its episodes are held in. Only a row still holding that order is written, so a fetch that
     * replaced the episodes in the meantime keeps the source it wrote.
     *
     * @param array<int, ResolvedEpisodeOrder> $orders by title id
     * @return Result<list<int>> The titles whose row changed.
     */
    public function recordOrderSources(int $connectionId, array $orders): Result
    {
        /** @var Result<list<int>> */
        return $this->transactions->runSavepoint(
            function () use ($connectionId, $orders): Result {
                $recorded = [];
                $now = DbClock::now();
                foreach ($orders as $titleId => $order) {
                    $changed = $this->runner->execute(
                        'UPDATE metadataprovider_titles SET episode_order_source = :source, updated_at = :now
                          WHERE media_title_id = :media_title_id AND connection_id = :connection_id
                            AND episode_order_request = :request AND episode_order_source IS NOT :source',
                        [
                            ':media_title_id' => [$titleId, SQLITE3_INTEGER],
                            ':connection_id'  => [$connectionId, SQLITE3_INTEGER],
                            ':request'        => [$order->requestKey(), SQLITE3_TEXT],
                            ':source'         => [$order->source->value, SQLITE3_TEXT],
                            ':now'            => [$now, SQLITE3_TEXT],
                        ],
                        'metadata provider episode order source',
                        LogCategory::forClass(self::class),
                    );
                    if ($changed->isFailure()) {
                        return $changed;
                    }
                    if ($changed->getValue() > 0) {
                        $recorded[] = $titleId;
                    }
                }

                return Result::successWithArray($recorded, 'Metadata provider episode order sources recorded.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
            },
            'metadata provider episode order source',
        );
    }

    /**
     * The connections of a provider type that hold a row for the title, enabled or not.
     *
     * @return Result<list<int>>
     */
    public function connectionIdsHolding(int $mediaTitleId, string $service): Result
    {
        $rows = $this->runner->fetchAll(
            'SELECT DISTINCT connection_id FROM metadataprovider_titles WHERE media_title_id = :media_title_id AND service = :service ORDER BY connection_id',
            [':media_title_id' => [$mediaTitleId, SQLITE3_INTEGER], ':service' => [$service, SQLITE3_TEXT]],
            'metadata provider connections holding a title',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(
            array_map(static fn(array $row): int => RowCast::int($row['connection_id'] ?? null), $rows->getValue()),
            'Connections holding the title read.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Deletes one title's rows, seasons, episodes and names from a connection, as a person's
     * decision that the provider does not hold the title does, and owes the title a merge, in
     * one transaction.
     *
     * @return Result<null>
     */
    public function deleteTitle(int $mediaTitleId, int $connectionId): Result
    {
        $bindings = [
            ':media_title_id' => [$mediaTitleId, SQLITE3_INTEGER],
            ':connection_id'  => [$connectionId, SQLITE3_INTEGER],
        ];

        return $this->transactions->runSavepoint(
            function () use ($bindings, $mediaTitleId): Result {
                foreach (['metadataprovider_entries', 'metadataprovider_volumes', 'metadataprovider_episode_orders', 'metadataprovider_titles', 'media_title_names', ...array_keys(MetadataProviderDetailLinkRows::LINK_TABLES)] as $table) {
                    $deleted = $this->runner->execute(
                        /* sql-identifier: the table names are literals in this loop */
                        'DELETE FROM ' . $table . ' WHERE media_title_id = :media_title_id AND connection_id = :connection_id',
                        $bindings,
                        'metadata provider title delete',
                        LogCategory::forClass(self::class),
                    );
                    if ($deleted->isFailure()) {
                        return $deleted;
                    }
                }
                $owed = $this->owedMerges->owe([$mediaTitleId]);
                if ($owed->isFailure()) {
                    return $owed;
                }

                /** @var Result<null> */
                return Result::success('Metadata provider title rows deleted.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
            },
            'metadata provider title delete',
        );
    }

    /**
     * Deletes up to `$limit` rows last fetched before `$cutoff`, with the names their connection
     * wrote for the same titles, in one transaction that also owes each title a merge, and
     * returns the titles they belonged to. A row that never answered holds no data and stays.
     *
     * @return Result<list<int>>
     */
    public function deleteFetchedBefore(string $cutoff, int $limit): Result
    {
        $failure = null;
        $deletedTitles = [];
        $done = $this->transactions->runImmediate(
            function () use ($cutoff, $limit, &$failure, &$deletedTitles): bool {
                $rows = $this->runner->fetchAll(
                    'SELECT id, media_title_id, connection_id FROM metadataprovider_titles
                      WHERE fetched_at IS NOT NULL AND fetched_at < :cutoff
                      ORDER BY id LIMIT :limit',
                    [':cutoff' => [$cutoff, SQLITE3_TEXT], ':limit' => [$limit, SQLITE3_INTEGER]],
                    'expired metadata provider rows',
                    LogCategory::forClass(self::class),
                );
                if ($rows->isFailure()) {
                    $failure = $rows;

                    return false;
                }
                foreach ($rows->getValue() as $row) {
                    $bindings = [
                        ':id'             => [RowCast::int($row['id'] ?? null), SQLITE3_INTEGER],
                        ':media_title_id' => [RowCast::int($row['media_title_id'] ?? null), SQLITE3_INTEGER],
                        ':connection_id'  => [RowCast::int($row['connection_id'] ?? null), SQLITE3_INTEGER],
                    ];
                    $names = $this->runner->execute(
                        'DELETE FROM media_title_names WHERE media_title_id = :media_title_id AND connection_id = :connection_id',
                        [':media_title_id' => $bindings[':media_title_id'], ':connection_id' => $bindings[':connection_id']],
                        'expired metadata provider names delete',
                        LogCategory::forClass(self::class),
                    );
                    $details = MetadataProviderDetailLinkRows::deleteFor($this->runner, RowCast::int($row['media_title_id'] ?? null), RowCast::int($row['connection_id'] ?? null));
                    $names = $details ?? $names;
                    $deleted = $names->isFailure() ? $names : $this->runner->execute(
                        'DELETE FROM metadataprovider_titles WHERE id = :id',
                        [':id' => $bindings[':id']],
                        'expired metadata provider row delete',
                        LogCategory::forClass(self::class),
                    );
                    if ($deleted->isFailure()) {
                        $failure = $deleted;

                        return false;
                    }
                    $deletedTitles[RowCast::int($row['media_title_id'] ?? null)] = true;
                }
                $owed = $this->owedMerges->owe(array_keys($deletedTitles));
                if ($owed->isFailure()) {
                    $failure = $owed;

                    return false;
                }

                return true;
            },
            'expired metadata provider rows',
        );
        if ($failure instanceof Result) {
            return $failure;
        }
        if ($done !== true) {
            return Result::databaseFailure('The expired metadata provider rows were not deleted.')->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithArray(array_keys($deletedTitles), 'Expired metadata provider rows deleted.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Deletes the seasons and episodes of a title whose data a failed fetch cleared, and its
     * episode order columns, inside the caller's transaction.
     *
     * @return Result<never>|null A failure, or null on success.
     */
    private function clearEpisodes(int $mediaTitleId, int $connectionId): ?Result
    {
        $bindings = [':media_title_id' => [$mediaTitleId, SQLITE3_INTEGER], ':connection_id' => [$connectionId, SQLITE3_INTEGER]];
        foreach ([
            'DELETE FROM metadataprovider_entries WHERE media_title_id = :media_title_id AND connection_id = :connection_id',
            'DELETE FROM metadataprovider_volumes WHERE media_title_id = :media_title_id AND connection_id = :connection_id',
            'DELETE FROM metadataprovider_episode_orders WHERE media_title_id = :media_title_id AND connection_id = :connection_id',
            'UPDATE metadataprovider_titles SET episode_order = NULL, episode_order_name = NULL, episode_order_request = NULL,
                    episode_order_fell_back = 0, episode_orders_json = NULL, episodes_fetched_at = NULL, episode_lists_fetched_at = NULL,
                    episodes_asked_language = NULL, episodes_own_key = NULL
              WHERE media_title_id = :media_title_id AND connection_id = :connection_id',
            EpisodeMapTitles::FORGET_OF_PAIR,
        ] as $sql) {
            /* sql-identifier: literals of this method and of the episode map's table */
            $done = $this->runner->execute($sql, $bindings, 'metadata provider cleared episodes', LogCategory::forClass(self::class));
            if ($done->isFailure()) {
                return $done;
            }
        }

        return null;
    }

    /**
     * Deletes the Detailed rows of a title's row inside the caller's transaction, because the row
     * stays and so no cascade takes them. A failed fetch that cleared the row's data deletes them
     * all. An answer deletes them only where the row holds another record than `$unlessRecord`,
     * because the Detailed rows of the new record are written after this transaction, and a
     * process that ends in between would leave the new record with the old one's rows.
     *
     * @return Result<never>|null A failure, or null on success.
     */
    private function clearDetailedRows(int $mediaTitleId, int $connectionId, ?string $unlessRecord = null): ?Result
    {
        $bindings = [':media_title_id' => [$mediaTitleId, SQLITE3_INTEGER], ':connection_id' => [$connectionId, SQLITE3_INTEGER]];
        $other = '';
        if ($unlessRecord !== null) {
            $bindings[':provider_id'] = [$unlessRecord, SQLITE3_TEXT];
            $other = ' AND provider_id IS NOT :provider_id';
        }
        foreach (ProviderDetailSchema::TABLES as $table) {
            $done = $this->runner->execute(
                /* sql-identifier: the table names are ProviderDetailSchema's literals, and $other is a literal of this method */
                'DELETE FROM ' . $table . ' WHERE provider_title_id = (SELECT id FROM metadataprovider_titles WHERE media_title_id = :media_title_id AND connection_id = :connection_id' . $other . ')',
                $bindings,
                'metadata provider cleared detailed rows',
                LogCategory::forClass(self::class),
            );
            if ($done->isFailure()) {
                return $done;
            }
        }

        return null;
    }

    /** Whether a title's row for a connection holds an answer, inside the caller's transaction. */
    private function hasAnsweredData(int $mediaTitleId, int $connectionId): bool
    {
        $row = $this->runner->fetchOne(
            'SELECT 1 AS answered FROM metadataprovider_titles
              WHERE media_title_id = :media_title_id AND connection_id = :connection_id AND fetched_at IS NOT NULL',
            [':media_title_id' => [$mediaTitleId, SQLITE3_INTEGER], ':connection_id' => [$connectionId, SQLITE3_INTEGER]],
            'metadata provider answered row',
            LogCategory::forClass(self::class),
        );

        return $row->isSuccess() && $row->getValue() !== null;
    }

    /**
     * Whether the stored row holds every value a fetched answer's write would set, its matching, whether
     * its IDs conflict, and the facts the compare of {@see STORED_ANSWER_MATCHES} leaves out included,
     * and no failure, so writing it would change nothing but its fetch time.
     *
     * @param array<string, array{0: mixed, 1: int}> $bindings the write's bindings
     * @param bool $conflict Whether the write's anchor says the row's IDs conflict.
     * @return Result<never>|bool a failure, or the answer
     */
    private function holdsWholeAnswer(array $bindings, bool $conflict): Result|bool
    {
        $compared = array_diff_key($bindings, [':now' => true, ':media_title_id' => true, ':connection_id' => true]);
        $where = array_map(static fn(string $key): string => substr($key, 1) . ' IS ' . $key, array_keys($compared));
        $same = $this->runner->fetchOne(
            /* sql-identifier: every column is a binding name of bindings(), which are literals, and the conflict is TitleIdConflicts' literal SQL */
            'SELECT 1 FROM metadataprovider_titles WHERE media_title_id = :media_title_id AND connection_id = :connection_id
                AND fetched_at IS NOT NULL AND failed_at IS NULL AND failure IS NULL AND ' . implode(' AND ', $where)
                . ' AND ' . TitleIdConflicts::existsSql(':media_title_id', ':connection_id') . ' = :id_conflict',
            array_diff_key($bindings, [':now' => true]) + [':id_conflict' => [$conflict ? 1 : 0, SQLITE3_INTEGER]],
            'metadata provider whole answer compare',
            LogCategory::forClass(self::class),
        );
        if ($same->isFailure()) {
            return $same;
        }

        return $same->getValue() !== null;
    }

    /** @return array<string, array{0: mixed, 1: int}> */
    private static function bindings(MetadataProviderTitleWrite $write, string $now): array
    {
        $anchor = $write->anchor;
        $bindings = [
            ':media_title_id'    => [$write->mediaTitleId, SQLITE3_INTEGER],
            ':connection_id'     => [$write->connectionId, SQLITE3_INTEGER],
            ':service'           => [$write->service, SQLITE3_TEXT],
            ':provider_id'       => [$anchor->providerId, SQLITE3_TEXT],
            ':match_kind'        => [$anchor->matchKind->value, SQLITE3_TEXT],
            ':match_source'      => self::text($anchor->source),
            ':match_scheme'      => self::text($anchor->scheme?->value),
            ':match_external_id' => self::text($write->externalId),
            ':match_score'       => $anchor->score === null ? [null, SQLITE3_NULL] : [$anchor->score, SQLITE3_FLOAT],
            ':now'               => [$now, SQLITE3_TEXT],
        ];
        $title = $write->title;
        if ($title === null) {
            $keepAfter = DbClock::fromTimestamp((int) DbClock::parse($now) - SettingsRegistry::METADATA_PROVIDER_KEEP_DAYS * 86400);

            return $bindings + [
                ':failure'    => [$write->failure ?? 'The fetch failed.', SQLITE3_TEXT],
                ':keep_after' => [$keepAfter, SQLITE3_TEXT],
            ];
        }

        return $bindings + [
            ':title'                  => self::text($title->title),
            ':original_title'         => self::text($title->originalTitle),
            ':year'                   => $title->year === null ? [null, SQLITE3_NULL] : [$title->year, SQLITE3_INTEGER],
            ':release_date'           => self::text($title->releaseDate),
            ':original_language'      => self::text($write->originalLanguage),
            ':original_language_code' => self::text($title->originalLanguageCode),
            ':origin_countries_json'  => self::json($title->originCountries),
            ':spoken_languages_json'  => self::json($title->spokenLanguages),
            ':status'                 => self::text($title->status),
            ':duration'               => $title->durationSeconds === null ? [null, SQLITE3_NULL] : [$title->durationSeconds, SQLITE3_FLOAT],
            ':certification'          => self::text($title->certification),
            ':genres_json'            => self::json($title->genres),
            ':studio'                 => self::text($title->studio),
            ':rating_tmdb'            => $title->rating === null ? [null, SQLITE3_NULL] : [$title->rating, SQLITE3_FLOAT],
            ':tvdb_id'                => self::integer($title->externalIds['tvdb'] ?? null),
            ':tmdb_id'                => self::integer($title->externalIds['tmdb'] ?? null),
            ':imdb_id'                => self::text($title->externalIds['imdb'] ?? null),
            ':poster_path'            => self::text($title->posterPath),
            ':backdrop_path'          => self::text($title->backdropPath),
            ':banner_path'            => self::text($title->bannerPath),
            ':tagline'                => self::text($title->tagline),
            ':collection'             => self::text($title->collection),
            ':asked_language'         => [$write->locale->language, SQLITE3_TEXT],
            ':asked_country'          => [$write->locale->certificationCountry, SQLITE3_TEXT],
            ':own_key'                => [$write->ownKey ? 1 : 0, SQLITE3_INTEGER],
            ':artwork_flags'          => [($title->posterPath !== '' ? ArtworkFlags::POSTER : 0) | ($title->backdropPath !== '' ? ArtworkFlags::FANART : 0)
                | ($title->bannerPath !== '' ? ArtworkFlags::BANNER : 0), SQLITE3_INTEGER],
        ] + self::factBindings($title->facts, $title->slug);
    }

    /**
     * The bindings of a title's facts, each null where the provider answered none.
     *
     * @return array<string, array{0: int|string|null, 1: int}>
     */
    private static function factBindings(MetadataProviderTitleFacts $facts, string $slug): array
    {
        return [
            ':networks_json'             => self::json($facts->networks),
            ':vote_count'                => self::number($facts->voteCount),
            ':wikidata_id'               => self::text($facts->wikidataId),
            ':eidr_id'                   => self::text($facts->eidrId),
            ':season_count'              => self::number($facts->seasonCount),
            ':series_kind'               => self::number($facts->seriesType?->value),
            ':in_production'             => self::flag($facts->inProduction),
            ':last_air_date'             => self::text($facts->lastAirDate),
            ':next_air_date'             => self::text($facts->nextAirDate),
            ':next_season_number'        => self::number($facts->nextSeasonNumber),
            ':next_episode_number'       => self::number($facts->nextEpisodeNumber),
            ':production_countries_json' => self::json($facts->productionCountries),
            ':homepage'                  => self::text($facts->homepage),
            ':adult'                     => self::flag($facts->adult),
            ':softcore'                  => self::flag($facts->softcore),
            ':collection_id'             => self::number($facts->collectionId),
            ':budget'                    => self::number($facts->budget),
            ':box_office'                => self::number($facts->boxOffice),
            ':box_office_us'             => self::number($facts->boxOfficeUs),
            ':video'                     => self::flag($facts->video),
            ':default_order_kind'       => self::number($facts->defaultSeasonType?->value),
            ':order_randomized'          => self::flag($facts->orderRandomized),
            ':slug'                      => self::text($slug),
            ':airs_days_json'            => self::json($facts->airsDays),
            ':airs_time'                 => self::text($facts->airsTime),
        ];
    }

    /** @return array{0: int|null, 1: int} */
    private static function number(?int $value): array
    {
        return $value === null ? [null, SQLITE3_NULL] : [$value, SQLITE3_INTEGER];
    }

    /** @return array{0: int|null, 1: int} */
    private static function flag(?bool $value): array
    {
        return $value === null ? [null, SQLITE3_NULL] : [$value ? 1 : 0, SQLITE3_INTEGER];
    }

    /** @return array{0: string|null, 1: int} */
    private static function text(?string $value): array
    {
        $value = $value === null ? '' : trim($value);

        return $value === '' ? [null, SQLITE3_NULL] : [$value, SQLITE3_TEXT];
    }

    /** @return array{0: int|null, 1: int} */
    private static function integer(?string $value): array
    {
        return $value === null || preg_match('/^\d+$/', $value) !== 1 ? [null, SQLITE3_NULL] : [(int) $value, SQLITE3_INTEGER];
    }

    /**
     * @param list<string> $values
     * @return array{0: string|null, 1: int}
     */
    private static function json(array $values): array
    {
        return $values === [] ? [null, SQLITE3_NULL] : self::text(Json::encodeValue($values));
    }
}
