<?php

declare(strict_types=1);

namespace App\Library\EpisodeGuard;

use App\Config\Model\MediaKind;
use App\Connections\Registry\ConnectionInUseSql;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqlBoundList;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqliteTransactionRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Database\TitleSearch;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\RowCast;
use App\Core\Utils\TitleYear;
use App\MediaManager\MediaManagerWinningRow;
use App\MediaManager\SonarrFilePlacement;
use App\MetadataProvider\EpisodeMap\EpisodeProof;
use App\MetadataProvider\EpisodeMap\EpisodeTitleAgreement;
use App\MetadataProvider\MetadataProviderTitlesRegistry;
use App\MetadataProvider\Models\ExternalIdScheme;

/**
 * Reads what the media servers show beside the episode map, and the marks of the files they show
 * wrong on `mediaserver_entries`.
 *
 * A server that is off or gone, or was turned on and not read since, is left out of every read. Its
 * marks stand as they were, with the events that named them.
 */
class ShownEpisodeRepository
{
    /** The connection `c` is in use and its rows are what it shows now. */
    public static function judged(): string
    {
        return ConnectionInUseSql::row('c') . ' AND c.episodes_unread_since IS NULL';
    }

    /** The row `ix` holds an ID of the episode it shows, which tells which episode that is. */
    private const string NAMES_AN_EPISODE = '(ix.tmdb_id IS NOT NULL OR ix.tvdb_id IS NOT NULL OR ix.imdb_id IS NOT NULL)';

    /**
     * The match `m` says which episode the file holds: it is sure and joined, or it waits for review
     * while the file's own name names the episode exactly and nothing refutes it. Two files whose
     * names name the same episode both wait for review, and a server that shows either as another
     * episode still shows it wrong. A file Sonarr does not manage, whose own name names another
     * episode than the one Sonarr has at its number, and which waits for review with Sonarr Differs,
     * is not known until a person chooses its episode, because nothing but its name speaks for either,
     * so the guard marks no server wrong for it meanwhile, and a server's cell on an Episode Matching
     * card counts it as not known. A file Sonarr manages never waits so, because it is on the episode
     * Sonarr has it on, see `EpisodeMatchRun::bySonarr()`. Set Episode
     * Order reads what a file holds by the same rule, see {@see HeldEpisodeRepository}, so its window
     * and this guard judge a file alike. A server's cell asks more than this rule before it counts a
     * file shown right, see {@see PROVED}.
     */
    public const string KNOWN = "((m.joined = 1 AND m.state IN ('sure', 'person')) OR (m.state = 'review' AND instr(COALESCE(m.proofs_json, ''), :known_name) > 0 AND instr(COALESCE(m.proofs_json, ''), :known_conflict) = 0 AND instr(COALESCE(m.proofs_json, ''), :known_differs) = 0))";

    /**
     * The match `m` of a special says which special the file holds: it is sure or a person's answer,
     * and joined. A special whose own name names it still waits, because the specials of the
     * providers and the media servers are seldom alike enough for a name to settle it.
     */
    private const string SURE_SPECIAL = "(m.joined = 1 AND m.state IN ('sure', 'person'))";

    /**
     * The match `m` proves which episode the file holds, for a media server's cell on an Episode
     * Matching card: a person said so, or the match is sure by a name, a similar name, a date, a
     * converted ID, or Sonarr's placement of the file, which a person checked when Sonarr imported it,
     * see {@see EpisodeProof::Sonarr}. A match that is sure by the file's own episode number alone, or by that number
     * and a server's ID, is not proof, because the server took its ID from the same file name, so a
     * server that shows the file at that number only agrees with the file name. A match that waits
     * for review is not proof either. Such a match still numbers the file everywhere else.
     */
    public const string PROVED = "(m.joined = 1 AND (m.state = 'person' OR (m.state = 'sure' AND (instr(COALESCE(m.proofs_json, ''), :proved_name) > 0
        OR instr(COALESCE(m.proofs_json, ''), :proved_similar) > 0 OR instr(COALESCE(m.proofs_json, ''), :proved_date) > 0 OR instr(COALESCE(m.proofs_json, ''), :proved_converted) > 0
        OR instr(COALESCE(m.proofs_json, ''), :proved_sonarr) > 0))))";

    /**
     * The name of the episode a file holds, for the On Disk column of Hidden Files: the episode of
     * its sure or a person's match, a person's answer first, because a special's number names no
     * special and a file's own name can name another episode than Sonarr's at its number. A file with
     * no such match is named by Sonarr's episode at its number, or the episode Tabularr numbers it by.
     */
    private const string HOLDS = "COALESCE((SELECT pe.name FROM metadataprovider_entry_matches m
                JOIN metadataprovider_entries pe ON pe.media_title_id = me.media_title_id AND pe.service = m.service AND pe.provider_id = m.provider_id
               WHERE m.media_entry_id = me.id AND m.provider_id IS NOT NULL AND " . self::SURE_SPECIAL . " AND pe.name <> ''
               ORDER BY m.state = 'person' DESC, m.service LIMIT 1), mme.title, me.name)";

    private readonly SqliteStatementRunner $runner;
    private readonly SqliteTransactionRunner $transactions;

    public function __construct(
        MainDatabase $mainDatabase,
        LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly MetadataProviderTitlesRegistry $titles,
    ) {
        $db = $mainDatabase->getDb();
        $this->runner = $sqliteRunnerFactory->createStatementRunner($db, $logger, SqliteRetryPolicy::defaultWrite());
        $this->transactions = $sqliteRunnerFactory->createTransactionRunner($db, $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * The rows of these titles that may be wrong, which are those whose id differs from a known
     * match's ({@see KNOWN}), those the server matched to nothing, and those marked now. A marked
     * row always comes back, so its mark goes when the reason does. An episode of an item that
     * matched another work is never wrong. A special is never wrong unless `$specials` is true, and
     * then only another episode its server's ID names against a sure match ({@see SURE_SPECIAL}),
     * never unmatched, because which special the server shows is not known without an ID. Sonarr's
     * name and date are among an episode's known ones except where the match says Sonarr differs,
     * because then they are of another episode. They are those of the episode Sonarr has the file on,
     * {@see SonarrFilePlacement}, so a server that shows the episode the file name numbers, where
     * Sonarr has the file on another, is not taken for right.
     *
     * @param non-empty-list<int> $titleIds
     * @param bool $specials Whether specials are judged, which {@see EpisodeGuard::SPECIALS_SETTING} says.
     * @return Result<list<ShownEpisode>>
     */
    public function suspects(array $titleIds, bool $specials): Result
    {
        $allocator = new SqlPlaceholderAllocator();
        $in = SqlBoundList::in('me.media_title_id', $titleIds, $allocator);
        $of = SqlBoundList::in('ox.media_title_id', $titleIds, $allocator);
        $tmdb = SqlFragment::inList('m.service', $this->servicesOf(ExternalIdScheme::Tmdb), $allocator);
        $tvdb = SqlFragment::inList('m.service', $this->servicesOf(ExternalIdScheme::Tvdb), $allocator);
        $differs = static fn(string $column): string => 's.' . $column . ' IS NOT NULL AND m.provider_id <> CAST(s.' . $column . ' AS TEXT)'
            . " AND instr(COALESCE(m.provider_ids_json, ''), '\"' || s." . $column . " || '\"') = 0";
        $item = 'SELECT 1 FROM mediaserver_titles t WHERE t.media_title_id = me.media_title_id AND t.connection_id = s.connection_id AND t.remote_library_id IS s.remote_library_id';
        $named = "COALESCE(t.guid, '') NOT LIKE 'local://%' AND (t.tmdb_id IS NOT NULL OR t.tvdb_id IS NOT NULL OR t.imdb_id IS NOT NULL)";
        $otherWork = 'NOT EXISTS (' . $item . ' AND t.matched_another_work = 1)';
        $judged = 'mv.number >= 1 AND ' . $otherWork;
        $sure = 'm.media_entry_id = me.id AND m.provider_id IS NOT NULL AND ' . ($specials ? '(CASE WHEN mv.number = 0 THEN ' . self::SURE_SPECIAL . ' ELSE ' . self::KNOWN . ' END)' : self::KNOWN);
        $byId = $specials ? 'mv.number >= 0 AND ' . $otherWork : $judged;
        /* sql-identifier: the fragments are literals of this method and bound lists */
        $rows = $this->runner->fetchAll(
            'WITH identified(media_title_id, connection_id) AS MATERIALIZED (
                SELECT DISTINCT ox.media_title_id, ix.connection_id FROM media_entries ox CROSS JOIN mediaserver_entries ix ON ix.media_entry_id = ox.id
                 WHERE ' . $of->sql . ' AND ' . self::NAMES_AN_EPISODE . ')
             SELECT s.id, me.id AS entry_id, me.media_title_id, s.title, s.originally_available_at, s.shown_episode, mme.title AS manager_name, mme.release_date AS manager_date,
                    ((s.tmdb_id IS NOT NULL OR s.tvdb_id IS NOT NULL) AND ' . $byId . ' AND EXISTS (SELECT 1 FROM metadataprovider_entry_matches m WHERE ' . $sure . ' AND ((' . $tmdb->sql . ' AND ' . $differs('tmdb_id') . ')
                        OR (' . $tvdb->sql . ' AND ' . $differs('tvdb_id') . ")))) AS id_contradicts,
                    ((s.guid LIKE 'local://%' OR (COALESCE(s.guid, '') NOT LIKE 'plex://%' AND s.tmdb_id IS NULL AND s.tvdb_id IS NULL AND s.imdb_id IS NULL AND s.originally_available_at IS NULL
                            AND (me.media_title_id, s.connection_id) IN (SELECT media_title_id, connection_id FROM identified)))
                        AND " . $judged . ' AND EXISTS (' . $item . ' AND ' . $named . ') AND NOT EXISTS (' . $item . ' AND NOT (' . $named . '))) AS unidentified,
                    EXISTS (SELECT 1 FROM metadataprovider_entry_matches m WHERE ' . $sure . ') AS known,
                    EXISTS (SELECT 1 FROM metadataprovider_entry_matches m WHERE ' . $sure . " AND instr(COALESCE(m.proofs_json, ''), :sonarr_differs) > 0) AS sonarr_differs
               FROM media_entries me" . '
              CROSS JOIN mediaserver_entries s ON s.media_entry_id = me.id
               JOIN connections c ON c.id = s.connection_id AND ' . self::judged() . '
               JOIN media_volumes mv ON mv.id = me.media_volume_id
               LEFT JOIN mediamanager_entries mme ON mme.id = ' . MediaManagerWinningRow::entryWinningIdSubquery('me.id') . '
              WHERE ' . $in->sql . ' AND (s.shown_episode IS NOT NULL OR id_contradicts = 1 OR unidentified = 1)',
            $in->bindings + $of->bindings + $tmdb->bindings + $tvdb->bindings + [':sonarr_differs' => ['"' . EpisodeProof::SonarrDiffers->label() . '"', SQLITE3_TEXT]] + self::knownBindings(),
            'media server episodes that may be wrong',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $entries = array_values(array_unique(array_map(static fn(array $row): int => RowCast::int($row['entry_id'] ?? null), $rows->getValue())));
        $known = $this->knownEpisodes($entries);
        if ($known->isFailure()) {
            return $known;
        }

        $placement = $this->placementOf($rows->getValue());
        if ($placement->isFailure()) {
            return $placement;
        }
        $placement = $placement->getValue();

        return Result::successWithArray(array_map(static function (array $row) use ($known, $placement): ShownEpisode {
            $isKnown = RowCast::int($row['known'] ?? null) === 1;
            $episodes = $known->getValue()[RowCast::int($row['entry_id'] ?? null)] ?? ['names' => [], 'dates' => []];
            // Sonarr's name and date are of the episode at the file's number where the file's own
            // name names another, so they say nothing of what the file holds.
            $placed = $placement?->elsewhere(RowCast::int($row['entry_id'] ?? null));
            $manager = match (true) {
                RowCast::int($row['sonarr_differs'] ?? null) === 1 => [],
                $placed !== null                                   => ['name' => $placed->title, 'date' => $placed->releaseDate ?? ''],
                default                                            => ['name' => RowCast::string($row['manager_name'] ?? null), 'date' => RowCast::string($row['manager_date'] ?? null)],
            };

            return new ShownEpisode(
                RowCast::int($row['id'] ?? null),
                RowCast::int($row['id_contradicts'] ?? null) === 1,
                $isKnown && RowCast::int($row['unidentified'] ?? null) === 1,
                RowCast::string($row['title'] ?? null),
                RowCast::nullableString($row['originally_available_at'] ?? null),
                $manager === [] ? $episodes['names'] : [$manager['name'], ...$episodes['names']],
                $manager === [] ? $episodes['dates'] : [$manager['date'], ...$episodes['dates']],
                ShownEpisodeKind::tryFrom(RowCast::string($row['shown_episode'] ?? null)),
                RowCast::int($row['entry_id'] ?? null),
                $manager === [],
            );
        }, $rows->getValue()), 'Media server episodes read.', LogLevel::Debug);
    }

    /**
     * Marks rows, or takes the mark off where the kind is null. A row whose mark another merge
     * changed since it was read is left.
     *
     * @param array<int, array{from: ShownEpisodeKind|null, to: ShownEpisodeKind|null}> $marks Keyed by row id.
     * @return Result<int> The marks written.
     */
    public function mark(array $marks): Result
    {
        if ($marks === []) {
            return Result::successWithInt(0, 'No mark to change.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $failure = null;
        $written = $this->transactions->runImmediate(function () use ($marks, &$failure): int|false {
            $now = DbClock::now();
            $written = 0;
            foreach ($marks as $rowId => ['from' => $from, 'to' => $kind]) {
                $saved = $this->runner->execute(
                    'UPDATE mediaserver_entries SET shown_episode = :kind, shown_episode_since = :since, shown_episode_notified_at = NULL, shown_episode_event_id = NULL, shown_episode_hidden_at = NULL WHERE id = :id AND shown_episode IS :from',
                    [
                        ':from'  => $from === null ? [null, SQLITE3_NULL] : [$from->value, SQLITE3_TEXT],
                        ':kind'  => $kind === null ? [null, SQLITE3_NULL] : [$kind->value, SQLITE3_TEXT],
                        ':since' => $kind === null ? [null, SQLITE3_NULL] : [$now, SQLITE3_TEXT],
                        ':id'    => [$rowId, SQLITE3_INTEGER],
                    ],
                    'media server episode mark',
                    LogCategory::forClass(self::class),
                );
                if ($saved->isFailure()) {
                    $failure = $saved;

                    return false;
                }
                $written += $saved->getValue();
            }

            return $written;
        }, 'media server episode marks');
        if ($failure instanceof Result) {
            return $failure;
        }

        return is_int($written)
            ? Result::successWithInt($written, 'Media server episode marks written.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class))
            : Result::databaseFailure('The media server episode marks were not written.')->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * How many files stand under each kind, hidden ones left out, or only the hidden ones when
     * `$hidden` is true, which Hidden on Metadata Matches lists. A search counts only the files
     * of the series the search finds by name, year, folder, or ID, and a set of series keeps or
     * leaves out the files of those series.
     *
     * The statement names the order its tables are read in, so it plans the same on a database
     * whose tables have no statistics. One series' files are read from its episodes. Every other
     * count reads the index of the files a media server shows wrong, which holds only those, and
     * SQLite without statistics would read every file of each media server instead: 1.3 to 1.5 s
     * against 0.1 ms on a library of 1.6 million media server files.
     *
     * @return Result<array<string, int>> Keyed by kind.
     */
    public function counts(?int $titleId = null, ?TitleSearch $search = null, ?ShownEpisodeSeries $series = null, bool $hidden = false): Result
    {
        $searched = $search?->condition('mt', ':search');
        $among = $series?->condition('me.media_title_id');
        $episodesFirst = $titleId === null ? '' : 'media_entries me INDEXED BY idx_media_entries_title CROSS JOIN ';
        $index = match (true) {
            $titleId !== null => 'idx_mediaserver_entries_media_entry ON s.media_entry_id = me.id AND me.media_title_id = :media_title_id',
            $searched === null && $among === null => 'idx_mediaserver_entries_shown_episode',
            default => 'idx_mediaserver_entries_shown_episode CROSS JOIN media_entries me ON me.id = s.media_entry_id',
        };
        $rows = $this->runner->fetchAll(
            /* sql-identifier: judged() gives static SQL over a literal alias, the index and the episodes are literal SQL, and the search's and the series' conditions are literal SQL over bound values */
            'SELECT s.shown_episode AS kind, COUNT(*) AS files FROM ' . $episodesFirst . 'mediaserver_entries s INDEXED BY ' . $index
                . ' CROSS JOIN connections c ON c.id = s.connection_id AND ' . self::judged()
                . ($among === null ? '' : ' AND ' . $among->sql)
                . ($searched === null ? '' : ' CROSS JOIN media_titles mt ON mt.id = me.media_title_id AND ' . $searched->sql)
                . ' WHERE s.shown_episode IS NOT NULL AND ' . self::hiddenCondition($hidden) . ' GROUP BY s.shown_episode LIMIT 10',
            ($titleId === null ? [] : [':media_title_id' => [$titleId, SQLITE3_INTEGER]]) + ($searched->bindings ?? []) + ($among->bindings ?? []),
            $hidden ? 'hidden media server episode counts' : 'wrong media server episode counts',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $counts = [];
        foreach ($rows->getValue() as $row) {
            $counts[RowCast::string($row['kind'] ?? null)] = RowCast::int($row['files'] ?? null);
        }

        return Result::successWithArray($counts, 'Wrong media server episodes counted.', LogLevel::Debug);
    }

    /**
     * How many files of these kinds each of these series has, hidden ones left out, or only the
     * hidden ones when `$hidden` is true. The heading of a series on Media Server Matching counts
     * every file of the series in its view, and a page shows only some of them when the series
     * goes on to the next page. A series with none is left out.
     *
     * @param list<ShownEpisodeKind> $kinds
     * @param list<int> $titleIds
     * @return Result<array<int, int>> Keyed by series.
     */
    public function filesOfSeries(array $kinds, array $titleIds, bool $hidden = false): Result
    {
        if ($kinds === [] || $titleIds === []) {
            return Result::successWithArray([], 'No series or kind to count.', LogLevel::Debug);
        }
        $allocator = new SqlPlaceholderAllocator();
        $in = SqlFragment::inList('s.shown_episode', self::values($kinds), $allocator);
        $of = SqlBoundList::in('me.media_title_id', array_values(array_unique($titleIds)), $allocator);
        $rows = $this->runner->fetchAll(
            /* sql-identifier: judged() gives static SQL over a literal alias, and the fragments are bound lists */
            'SELECT me.media_title_id AS title_id, COUNT(*) AS files FROM media_entries me
               JOIN mediaserver_entries s ON s.media_entry_id = me.id
               JOIN connections c ON c.id = s.connection_id AND ' . self::judged() . '
              WHERE ' . $of->sql . ' AND s.shown_episode IS NOT NULL AND ' . $in->sql . ' AND ' . self::hiddenCondition($hidden) . '
              GROUP BY me.media_title_id',
            $of->bindings + $in->bindings,
            'wrong media server episodes of each series',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $files = [];
        foreach ($rows->getValue() as $row) {
            $files[RowCast::int($row['title_id'] ?? null)] = RowCast::int($row['files'] ?? null);
        }

        return Result::successWithArray($files, 'Wrong media server episodes of each series counted.', LogLevel::Debug);
    }

    /**
     * The files of these kinds, newest mark first, then by series and number, hidden ones left
     * out, or only the hidden ones, the latest hidden first, when `$hidden` is true. A negative
     * limit reads them all.
     *
     * Each row carries the name of the file the media server plays for it, from the server's own
     * file rows, because two files of one episode, such as two copies in two libraries, cannot be
     * told apart by the episode alone. A row with two files names the first the server listed,
     * and a row the server names no file for has ''.
     *
     * The page is picked first, from what `idx_mediaserver_entries_shown_episode` holds of every
     * marked row and from the episodes, seasons, and series it sorts by, and the rest of each row
     * is read only for the rows of the page. The marked rows lie spread over the whole table, so
     * reading the whole of each one fetches a page of the database from the disk for every marked
     * row when the database is not in memory, which on a large library makes a page take seconds.
     *
     * @param list<ShownEpisodeKind> $kinds
     * @param int|null $titleId Only those of one series.
     * @param string|null $eventId Only those one event names.
     * @param TitleSearch|null $search Only those of the series the search finds by name, year, folder, or ID.
     * @param ShownEpisodeSeries|null $series Only those of a set of series, or all but those.
     * @param bool $hidden Only the files a person hid.
     * @return Result<list<ShownEpisodeRow>>
     */
    public function page(array $kinds, int $limit, int $offset, ?int $titleId = null, ?string $eventId = null, ?TitleSearch $search = null, ?ShownEpisodeSeries $series = null, bool $hidden = false): Result
    {
        if ($kinds === []) {
            return Result::successWithArray([], 'No kind shown.', LogLevel::Debug);
        }
        $in = SqlFragment::inList('s.shown_episode', self::values($kinds), new SqlPlaceholderAllocator());
        $searched = $search?->condition('mt', ':search');
        $among = $series?->condition('mt.id');
        $order = ($hidden ? 's.shown_episode_hidden_at DESC, ' : '') . 's.shown_episode_since DESC, mt.title COLLATE NOCASE, mt.id, mv.number, me.number, s.id';
        /* sql-identifier: the fragments are literals of this method and bound lists */
        $rows = $this->runner->fetchAll(
            'WITH page(id, place) AS MATERIALIZED (
                SELECT s.id, row_number() OVER (ORDER BY ' . $order . ')
                  FROM mediaserver_entries s
                 CROSS JOIN media_entries me ON me.id = s.media_entry_id
                  JOIN media_volumes mv ON mv.id = me.media_volume_id
                  JOIN media_titles mt ON mt.id = me.media_title_id
                  JOIN connections c ON c.id = s.connection_id AND ' . self::judged() . '
                 WHERE s.shown_episode IS NOT NULL AND ' . $in->sql . ' AND ' . self::hiddenCondition($hidden)
                . ($titleId === null ? '' : ' AND mt.id = :media_title_id')
                . ($eventId === null ? '' : ' AND s.shown_episode_event_id = :event_id AND s.shown_episode_notified_at IS NULL')
                . ($searched === null ? '' : ' AND ' . $searched->sql)
                . ($among === null ? '' : ' AND ' . $among->sql) . '
                 ORDER BY ' . $order . '
                 LIMIT :limit OFFSET :offset)
             SELECT s.id, s.service, s.connection_id, s.remote_library_id, s.remote_id, s.shown_episode, s.shown_episode_since, s.title AS shows, s.originally_available_at,
                    mt.id AS title_id, mt.title, mt.release_year, c.name AS connection_name, mv.number AS season_number, me.number, ' . self::HOLDS . ' AS holds,
                    (SELECT f.filename FROM mediaserver_files sf JOIN media_files f ON f.id = sf.media_file_id
                      WHERE sf.connection_id = s.connection_id AND sf.remote_id = s.remote_id ORDER BY sf.id LIMIT 1) AS file_name
               FROM page p
              CROSS JOIN mediaserver_entries s ON s.id = p.id
              CROSS JOIN media_entries me ON me.id = s.media_entry_id
               JOIN media_volumes mv ON mv.id = me.media_volume_id
               JOIN media_titles mt ON mt.id = me.media_title_id
               JOIN connections c ON c.id = s.connection_id
               LEFT JOIN mediamanager_entries mme ON mme.id = ' . MediaManagerWinningRow::entryWinningIdSubquery('me.id') . '
              ORDER BY p.place',
            $in->bindings + [':limit' => [$limit, SQLITE3_INTEGER], ':offset' => [$offset, SQLITE3_INTEGER]]
                + ($titleId === null ? [] : [':media_title_id' => [$titleId, SQLITE3_INTEGER]])
                + ($eventId === null ? [] : [':event_id' => [$eventId, SQLITE3_TEXT]])
                + ($searched->bindings ?? [])
                + ($among->bindings ?? []),
            $hidden ? 'hidden media server episodes' : 'wrong media server episodes',
            LogCategory::forClass(self::class),
        );

        return $rows->isFailure() ? $rows : Result::successWithArray(array_map(static fn(array $row): ShownEpisodeRow => new ShownEpisodeRow(
            RowCast::int($row['id'] ?? null),
            RowCast::int($row['title_id'] ?? null),
            RowCast::string($row['title'] ?? null),
            RowCast::nullableInt($row['release_year'] ?? null),
            RowCast::string($row['service'] ?? null),
            RowCast::string($row['connection_name'] ?? null),
            RowCast::int($row['connection_id'] ?? null),
            RowCast::string($row['remote_library_id'] ?? null),
            RowCast::string($row['remote_id'] ?? null),
            ShownEpisodeKind::from(RowCast::string($row['shown_episode'] ?? null)),
            RowCast::int($row['season_number'] ?? null),
            RowCast::int($row['number'] ?? null),
            RowCast::string($row['holds'] ?? null),
            RowCast::string($row['shows'] ?? null),
            RowCast::nullableString($row['originally_available_at'] ?? null),
            RowCast::string($row['shown_episode_since'] ?? null),
            RowCast::string($row['file_name'] ?? null),
        ), $rows->getValue()), 'Wrong media server episodes read.', LogLevel::Debug);
    }

    /**
     * Hides one file while the server shows it wrong in the same way, or every file of a series that stands
     * under these kinds.
     *
     * @param list<ShownEpisodeKind> $kinds
     * @return Result<int> The files hidden.
     */
    public function hide(array $kinds, ?int $rowId, ?int $titleId): Result
    {
        $in = SqlFragment::inList('shown_episode', self::values($kinds), new SqlPlaceholderAllocator());

        return $this->runner->execute(
            /* sql-identifier: judged() gives static SQL over a literal alias */
            'UPDATE mediaserver_entries SET shown_episode_hidden_at = :now WHERE ' . $in->sql . ' AND shown_episode_hidden_at IS NULL AND connection_id IN (SELECT c.id FROM connections c WHERE ' . self::judged() . ') AND '
                . ($rowId !== null ? 'id = :id' : 'media_entry_id IN (SELECT id FROM media_entries WHERE media_title_id = :id)'),
            $in->bindings + [':now' => [DbClock::now(), SQLITE3_TEXT], ':id' => [$rowId ?? (int) $titleId, SQLITE3_INTEGER]],
            'wrong media server episode hide',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Lists one hidden file under its kind again. A file that is not hidden is left.
     *
     * @return Result<int> The files unhidden.
     */
    public function unhide(int $rowId): Result
    {
        return $this->runner->execute(
            'UPDATE mediaserver_entries SET shown_episode_hidden_at = NULL WHERE id = :id AND shown_episode_hidden_at IS NOT NULL',
            [':id' => [$rowId, SQLITE3_INTEGER]],
            'hidden media server episode unhide',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * Gives the files marked by an instant that no event names an event each server's share. The id
     * is kept before the event is, so a process that ends between the two raises the same event.
     *
     * @param list<ShownEpisodeKind> $kinds
     * @param callable(): string $newId
     * @return Result<int> The files given one.
     */
    public function assignEvents(array $kinds, string $markedBy, callable $newId): Result
    {
        $in = SqlFragment::inList('shown_episode', self::values($kinds), new SqlPlaceholderAllocator());
        $open = $in->sql . ' AND shown_episode_hidden_at IS NULL AND shown_episode_notified_at IS NULL AND shown_episode_event_id IS NULL AND shown_episode_since <= :marked_by AND connection_id IN (SELECT c.id FROM connections c WHERE ' . self::judged() . ')';
        $bindings = $in->bindings + [':marked_by' => [$markedBy, SQLITE3_TEXT]];
        /* sql-identifier: $open is literal SQL of this method and a bound list */
        $servers = $this->runner->fetchColumnList(
            'SELECT DISTINCT connection_id FROM mediaserver_entries WHERE ' . $open . ' ORDER BY connection_id LIMIT 100',
            $bindings,
            'media servers with wrong episodes to announce',
            LogCategory::forClass(self::class),
        );
        if ($servers->isFailure()) {
            return Result::databaseFailure($servers->getMessage())->withCategory(LogCategory::forClass(self::class));
        }
        $given = 0;
        foreach ($servers->getValue() as $connectionId) {
            /* sql-identifier: $open is literal SQL of this method and a bound list */
            $done = $this->runner->execute(
                'UPDATE mediaserver_entries SET shown_episode_event_id = :event_id WHERE ' . $open . ' AND connection_id = :connection_id',
                $bindings + [':event_id' => [$newId(), SQLITE3_TEXT], ':connection_id' => [RowCast::int($connectionId), SQLITE3_INTEGER]],
                'wrong media server episodes event',
                LogCategory::forClass(self::class),
            );
            if ($done->isFailure()) {
                return $done;
            }
            $given += $done->getValue();
        }

        return Result::successWithInt($given, 'Wrong media server episodes given an event.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * What each event that is not kept yet says: the files of these kinds one server shows wrong.
     *
     * @param list<ShownEpisodeKind> $kinds
     * @return Result<list<array{eventId: string, server: string, another: int, unmatched: int, titles: int}>>
     */
    public function unannounced(array $kinds): Result
    {
        $in = SqlFragment::inList('s.shown_episode', self::values($kinds), new SqlPlaceholderAllocator());
        /* sql-identifier: ConnectionInUseSql gives static SQL over a literal alias */
        $rows = $this->runner->fetchAll(
            "SELECT /* bulk-read-allow: one row per wrong-episode event not announced yet, which each pass announces */ s.shown_episode_event_id AS event_id, c.name, SUM(s.shown_episode = 'another') AS another, SUM(s.shown_episode = 'unmatched') AS unmatched, COUNT(DISTINCT me.media_title_id) AS titles
               FROM mediaserver_entries s
              CROSS JOIN media_entries me ON me.id = s.media_entry_id
               JOIN connections c ON c.id = s.connection_id AND " . self::judged() . "
              WHERE " . $in->sql . ' AND s.shown_episode_hidden_at IS NULL AND s.shown_episode_notified_at IS NULL AND s.shown_episode_event_id IS NOT NULL
              GROUP BY s.shown_episode_event_id
              ORDER BY s.shown_episode_event_id',
            $in->bindings,
            'wrong media server episodes to announce',
            LogCategory::forClass(self::class),
        );

        return $rows->isFailure() ? $rows : Result::successWithArray(array_map(static fn(array $row): array => [
            'eventId'      => RowCast::string($row['event_id'] ?? null),
            'server'       => RowCast::string($row['name'] ?? null),
            'another'      => RowCast::int($row['another'] ?? null),
            'unmatched'    => RowCast::int($row['unmatched'] ?? null),
            'titles'       => RowCast::int($row['titles'] ?? null),
        ], $rows->getValue()), 'Wrong media server episodes to announce read.', LogLevel::Debug);
    }

    /**
     * Records that a kept event names these files, after it is kept. The event's other files, which
     * a person hid or whose kind is off, are free for a later event.
     *
     * @param list<ShownEpisodeKind> $kinds
     * @return Result<int>
     */
    public function announced(array $kinds, string $eventId): Result
    {
        $in = SqlFragment::inList('shown_episode', self::values($kinds), new SqlPlaceholderAllocator());

        return $this->runner->execute(
            'UPDATE mediaserver_entries SET shown_episode_event_id = NULL,
                    shown_episode_notified_at = CASE WHEN ' . $in->sql . ' AND shown_episode_hidden_at IS NULL THEN :now ELSE shown_episode_notified_at END
              WHERE shown_episode IS NOT NULL AND shown_episode_event_id = :event_id',
            $in->bindings + [
                ':now'      => [DbClock::now(), SQLITE3_TEXT],
                ':event_id' => [$eventId, SQLITE3_TEXT],
            ],
            'wrong media server episodes announced',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * The servers that were turned on and not read since, with when.
     *
     * @return Result<list<array{id: int, key: string, since: string}>>
     */
    public function unreadServers(): Result
    {
        /* sql-identifier: ConnectionInUseSql gives static SQL over a literal alias */
        $rows = $this->runner->fetchAll(
            'SELECT id, config_key, episodes_unread_since FROM connections WHERE ' . ConnectionInUseSql::row('connections') . ' AND episodes_unread_since IS NOT NULL ORDER BY id LIMIT 100',
            [],
            'media servers turned on and not read',
            LogCategory::forClass(self::class),
        );

        return $rows->isFailure() ? $rows : Result::successWithArray(array_map(static fn(array $row): array => [
            'id'    => RowCast::int($row['id'] ?? null),
            'key'   => RowCast::string($row['config_key'] ?? null),
            'since' => RowCast::string($row['episodes_unread_since'] ?? null),
        ], $rows->getValue()), 'Media servers read.', LogLevel::Debug);
    }

    /**
     * Counts a server again, unless it was turned off and on since.
     *
     * @return Result<int>
     */
    public function markRead(int $connectionId, string $since): Result
    {
        return $this->runner->execute(
            'UPDATE connections SET episodes_unread_since = NULL WHERE id = :id AND episodes_unread_since = :since',
            [':id' => [$connectionId, SQLITE3_INTEGER], ':since' => [$since, SQLITE3_TEXT]],
            'media server read again',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * The series a server holds episodes of.
     *
     * @return Result<list<int>>
     */
    public function seriesOn(int $connectionId): Result
    {
        $rows = $this->runner->fetchColumnList(
            'SELECT /* bulk-read-allow: one int per series of one server, about 11,000 on the reference library */ mt.id FROM media_titles mt WHERE mt.kind = :kind
                AND EXISTS (SELECT 1 FROM media_entries me CROSS JOIN mediaserver_entries s ON s.media_entry_id = me.id AND s.connection_id = :connection_id WHERE me.media_title_id = mt.id)
              ORDER BY mt.id',
            [':kind' => [MediaKind::Series->titleKind(), SQLITE3_TEXT], ':connection_id' => [$connectionId, SQLITE3_INTEGER]],
            'series on a media server',
            LogCategory::forClass(self::class),
        );

        return $rows->isFailure() ? $rows : Result::successWithArray(array_map(RowCast::int(...), $rows->getValue()), 'Series read.', LogLevel::Debug);
    }

    /**
     * The series that hold a special a media server that is judged now shows, which a change of
     * {@see EpisodeGuard::SPECIALS_SETTING} judges again. It reads the seasons numbered 0 and the
     * files of each, so it reads no regular episode.
     *
     * @return Result<list<int>>
     */
    public function seriesWithSpecialsShown(): Result
    {
        $rows = $this->runner->fetchColumnList(
            /* sql-identifier: judged() gives static SQL over a literal alias */
            'SELECT /* bulk-read-allow: one int per series that has specials on a media server */ DISTINCT mv.media_title_id FROM media_volumes mv
              WHERE mv.number = 0
                AND EXISTS (SELECT 1 FROM media_entries me CROSS JOIN mediaserver_entries s ON s.media_entry_id = me.id
                    JOIN connections c ON c.id = s.connection_id AND ' . self::judged() . ' WHERE me.media_volume_id = mv.id)
              ORDER BY mv.media_title_id',
            [],
            'series with specials on a media server',
            LogCategory::forClass(self::class),
        );

        return $rows->isFailure() ? $rows : Result::successWithArray(array_map(RowCast::int(...), $rows->getValue()), 'Series with specials read.', LogLevel::Debug);
    }

    /**
     * Each media server that is judged now and holds a series, by name, with the episodes of
     * series it shows and the files it shows wrong of the kinds given, a file a person hid counted
     * too, because Hide chooses only what the lists name, and the count says what the server shows.
     *
     * The episodes are the servers' own counts of each series' episodes, `leaf_count`, which a
     * sync keeps, because counting the rows of `mediaserver_entries` that belong to a series takes
     * about 1.3 s over the 1.7 million rows of the reference library, which also holds the tracks
     * of albums, and the sum of `leaf_count` takes about 165 ms and differs from it by less than
     * one in a thousand. {@see \App\Web\Services\WrongEpisodeReview::servers()} keeps the answer
     * until the database changes.
     *
     * @param list<ShownEpisodeKind> $kinds The kinds of wrong file counted.
     * @return Result<list<array{connectionId: int, name: string, shown: int, wrong: int}>>
     */
    public function servers(array $kinds): Result
    {
        /* sql-identifier: ConnectionInUseSql gives static SQL over a literal alias */
        $shown = $this->runner->fetchAll(
            /* plan-audit-allow: one pass over the series rows of mediaserver_titles, about 25,000 on the reference library, for the overview of Metadata Matches, which keeps the answer until the database changes */
            'SELECT c.id, c.name, SUM(x.leaf_count) AS shown FROM mediaserver_titles x JOIN connections c ON c.id = x.connection_id AND ' . self::judged() . '
              WHERE x.library_type = :series GROUP BY c.id, c.name ORDER BY c.name COLLATE NOCASE, c.id LIMIT 100',
            [':series' => [MediaKind::Series->titleKind(), SQLITE3_TEXT]],
            'episodes media servers show',
            LogCategory::forClass(self::class),
        );
        if ($shown->isFailure()) {
            return $shown;
        }
        $in = SqlFragment::inList('s.shown_episode', self::values($kinds), new SqlPlaceholderAllocator());
        $wrong = $this->runner->fetchAll(
            /* sql-identifier: judged() gives static SQL over a literal alias, and the kinds are a bound list */
            'SELECT s.connection_id, COUNT(*) AS files FROM mediaserver_entries s INDEXED BY idx_mediaserver_entries_shown_episode
               JOIN connections c ON c.id = s.connection_id AND ' . self::judged() . '
              WHERE s.shown_episode IS NOT NULL AND ' . $in->sql . ' GROUP BY s.connection_id LIMIT 100',
            $in->bindings,
            'wrong episodes by media server',
            LogCategory::forClass(self::class),
        );
        if ($wrong->isFailure()) {
            return $wrong;
        }
        $files = [];
        foreach ($wrong->getValue() as $row) {
            $files[RowCast::int($row['connection_id'] ?? null)] = RowCast::int($row['files'] ?? null);
        }

        return Result::successWithArray(array_map(static fn(array $row): array => [
            'connectionId' => RowCast::int($row['id'] ?? null),
            'name'         => RowCast::string($row['name'] ?? null),
            'shown'        => RowCast::int($row['shown'] ?? null),
            'wrong'        => $files[RowCast::int($row['id'] ?? null)] ?? 0,
        ], $shown->getValue()), 'Media servers counted.', LogLevel::Debug);
    }

    /**
     * What each media server that is judged now shows of each of these series: how many of the
     * series' episodes it holds, how many of them it shows as another episode or as none, and how
     * many Tabularr cannot tell. Every kind counts, whatever Settings turns on, and so does a file a
     * person hid, because those settings and Hide choose what the lists and the notifications name,
     * and the count says what the server shows. The specials are left out of
     * those counts, because the season table of Episode Matching counts the files on disk without them
     * and a server's panel there names the same count, and the specials it shows as another episode
     * are counted apart, because no episode order puts one right. Each episode counts once
     * for a server that holds the series in two libraries. A server that holds only specials of a
     * series is named with no file counted, because Tabularr read it. A series no such server holds
     * is left out, and so is a server that holds no series row of its own for the series that
     * matched no other work, because the season table's column and Compare Episodes' panel of a
     * server read that row, so the card names no server they leave out. Episodes' rows read it for
     * the series of one page, through the index on `media_entry_id`, so it reads only the episodes of
     * those series.
     *
     * A file the server does not show wrong counts as right only where {@see shownKnown()} holds,
     * and as one whose episode Tabularr cannot tell otherwise: the server shows no provider's
     * episode of it, as Emby does whose metadata fetchers are off and which shows each file by its
     * file name, or one no proved match ({@see PROVED}) of that provider names. A file Sonarr manages
     * that the server shows under IDs no proved match names counts as right where the server's episode
     * title is Sonarr's, by {@see EpisodeTitleAgreement::shownAgrees()}, because Sonarr has the
     * file on that episode, as the dialog of the cell judges it, see `HeldEpisode::whyNotKnown()`.
     *
     * A file of several episodes that the server shows as fewer, {@see severalAsFewer()}, is not known
     * once, and `shared` counts its episodes the server shows nothing for, which are not missing.
     *
     * @param list<int> $titleIds
     * @return Result<array<int, list<array{connectionId: int, name: string, service: string, files: int, another: int, unmatched: int, specials: int, unknown: int, shared: int}>>> By series, the servers by name.
     */
    public function seriesOnServers(array $titleIds): Result
    {
        if ($titleIds === []) {
            return Result::successWithArray([], 'No series asked about.', LogLevel::Debug);
        }
        $allocator = new SqlPlaceholderAllocator();
        $in = SqlBoundList::in('me.media_title_id', $titleIds, $allocator);
        $known = $this->shownKnown($allocator);
        $rows = $this->runner->fetchAll(
            /* sql-identifier: judged() gives static SQL over a literal alias, shownKnown() is literal SQL over bound lists, and the series are bound lists */
            /* bulk-read-allow: one row per series and media server, a page of series at a time */
            'SELECT me.media_title_id, c.id AS connection_id, c.name, c.type, COUNT(DISTINCT CASE WHEN mv.number <> 0 THEN me.id END) AS files,
                    COUNT(DISTINCT CASE WHEN mv.number <> 0 AND s.shown_episode = :another THEN me.id END) AS another,
                    COUNT(DISTINCT CASE WHEN mv.number <> 0 AND s.shown_episode = :unmatched THEN me.id END) AS unmatched,
                    COUNT(DISTINCT CASE WHEN mv.number = 0 AND s.shown_episode = :another THEN me.id END) AS specials,
                    COUNT(DISTINCT CASE WHEN mv.number <> 0 AND s.shown_episode IS NULL AND NOT ' . $known->sql . ' THEN me.id END) AS unknown
               FROM media_entries me
              CROSS JOIN mediaserver_entries s ON s.media_entry_id = me.id
               JOIN connections c ON c.id = s.connection_id AND ' . self::judged() . '
               JOIN media_volumes mv ON mv.id = me.media_volume_id
              WHERE ' . $in->sql . '
                AND EXISTS (SELECT 1 FROM mediaserver_titles t WHERE t.media_title_id = me.media_title_id AND t.connection_id = c.id AND t.matched_another_work = 0)
              GROUP BY me.media_title_id, c.id, c.name, c.type
              ORDER BY me.media_title_id, c.name COLLATE NOCASE, c.id',
            $in->bindings + $known->bindings + [
                ':another'   => [ShownEpisodeKind::Another->value, SQLITE3_TEXT],
                ':unmatched' => [ShownEpisodeKind::Unmatched->value, SQLITE3_TEXT],
            ],
            'what media servers show of series',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $agreeing = $this->agreeingWithSonarr($titleIds);
        if ($agreeing->isFailure()) {
            return $agreeing;
        }
        $several = $this->severalAsFewer($titleIds, $agreeing->getValue());
        if ($several->isFailure()) {
            return $several;
        }
        $servers = [];
        foreach ($rows->getValue() as $row) {
            $titleId = RowCast::int($row['media_title_id'] ?? null);
            $connectionId = RowCast::int($row['connection_id'] ?? null);
            $servers[$titleId][] = [
                'connectionId' => RowCast::int($row['connection_id'] ?? null),
                'name'         => RowCast::string($row['name'] ?? null),
                'service'      => RowCast::string($row['type'] ?? null),
                'files'        => RowCast::int($row['files'] ?? null),
                'another'      => RowCast::int($row['another'] ?? null),
                'unmatched'    => RowCast::int($row['unmatched'] ?? null),
                'specials'     => RowCast::int($row['specials'] ?? null),
                'unknown'      => max(0, RowCast::int($row['unknown'] ?? null) - count($agreeing->getValue()[$titleId][$connectionId] ?? [])) + ($several->getValue()[$titleId][$connectionId]['unknown'] ?? 0),
                'shared'       => $several->getValue()[$titleId][$connectionId]['shared'] ?? 0,
            ];
        }

        return Result::successWithArray($servers, 'Media servers of series counted.', LogLevel::Debug);
    }

    /**
     * The entries of the files outside the specials that {@see seriesOnServers()} would count as not
     * known each server shows right by the rule for a file Sonarr manages: Sonarr lists the file, and
     * the server's episode title agrees with Sonarr's title of the episode Sonarr has the file on,
     * {@see SonarrFilePlacement}, on every row of the file the server holds,
     * whatever IDs the server shows or leaves out. Sonarr's placement is what Tabularr knows of such a
     * file, so no match of it has to prove the episode, and the dialog of the files a server shows
     * wrong judges it by the same rule, {@see HeldEpisode::whyNotKnown()}, so the cell drawn from a
     * sync counts what that dialog lists.
     *
     * @param non-empty-list<int> $titleIds
     * @return Result<array<int, array<int, array<int, true>>>> By series, then by connection, then by entry.
     */
    private function agreeingWithSonarr(array $titleIds): Result
    {
        $allocator = new SqlPlaceholderAllocator();
        $in = SqlBoundList::in('me.media_title_id', $titleIds, $allocator);
        $known = $this->shownKnown($allocator);
        $rows = $this->runner->fetchAll(
            /* sql-identifier: judged() gives static SQL over a literal alias, shownKnown(), listsFile(), and the in-use predicate are literal SQL over bound lists, and the series are bound lists */
            /* bulk-read-allow: the rows a page of series' servers count as not known */
            'SELECT me.media_title_id, c.id AS connection_id, me.id AS entry_id, s.title, mme.title AS sonarr_title,
                    EXISTS (SELECT 1 FROM media_entry_items lei JOIN media_files lmf ON lmf.media_item_id = lei.media_item_id AND lmf.deleted_at IS NULL
                                 WHERE lei.media_entry_id = me.id AND ' . MediaManagerWinningRow::listsFile('lmf.id') . ') AS placed
               FROM media_entries me
              CROSS JOIN mediaserver_entries s ON s.media_entry_id = me.id
               JOIN connections c ON c.id = s.connection_id AND ' . self::judged() . '
               JOIN media_volumes mv ON mv.id = me.media_volume_id
               LEFT JOIN mediamanager_entries mme ON mme.id = ' . MediaManagerWinningRow::entryWinningIdSubquery('me.id') . '
              WHERE ' . $in->sql . ' AND mv.number <> 0 AND s.shown_episode IS NULL AND NOT ' . $known->sql . '
                AND EXISTS (SELECT 1 FROM mediaserver_titles t WHERE t.media_title_id = me.media_title_id AND t.connection_id = c.id AND ' . ConnectionInUseSql::predicate('t.connection_id') . ' AND t.matched_another_work = 0)',
            $in->bindings + $known->bindings,
            'files a media server shows under IDs Tabularr cannot link',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $placement = $this->placementOf($rows->getValue());
        if ($placement->isFailure()) {
            return $placement;
        }
        $agrees = [];
        foreach ($rows->getValue() as $row) {
            $key = RowCast::int($row['media_title_id'] ?? null) . ':' . RowCast::int($row['connection_id'] ?? null);
            $entryId = RowCast::int($row['entry_id'] ?? null);
            $elsewhere = $placement->getValue()?->elsewhere($entryId);
            $sonarr = $elsewhere === null ? RowCast::nullableString($row['sonarr_title'] ?? null) : $elsewhere->title;
            $right = RowCast::int($row['placed'] ?? null) === 1 && $sonarr !== null && EpisodeTitleAgreement::shownAgrees(RowCast::string($row['title'] ?? null), [$sonarr]);
            $agrees[$key][$entryId] = ($agrees[$key][$entryId] ?? true) && $right;
        }
        $right = [];
        foreach ($agrees as $key => $entries) {
            [$titleId, $connectionId] = array_map(intval(...), explode(':', $key));
            $right[$titleId][$connectionId] = array_filter($entries);
        }

        return Result::successWithArray($right, 'Files shown under unlinked IDs read.', LogLevel::Debug);
    }

    /**
     * The files of several episodes outside the specials that a server shows as fewer, as Jellyfin and
     * Emby show a file of two episodes as one item, which a sync keeps on the first of them: `shared` how
     * many of their episodes the server shows nothing for though it holds their file, and `unknown` how
     * many of the episodes it does show {@see seriesOnServers()} would count as right. The one item
     * cannot show every episode of the file right, so each such file is not known, as the dialog of the
     * cell lists it once, see {@see HeldEpisode::SEVERAL}.
     *
     * @param non-empty-list<int> $titleIds
     * @param array<int, array<int, array<int, true>>> $agreeing What {@see agreeingWithSonarr()} answered.
     * @return Result<array<int, array<int, array{shared: int, unknown: int}>>> By series, then by connection.
     */
    private function severalAsFewer(array $titleIds, array $agreeing): Result
    {
        $allocator = new SqlPlaceholderAllocator();
        $in = SqlBoundList::in('me.media_title_id', $titleIds, $allocator);
        $known = $this->shownKnown($allocator);
        $rows = $this->runner->fetchAll(
            /* sql-identifier: judged() gives static SQL over a literal alias, shownKnown() is literal SQL over bound lists, and the series are bound lists */
            /* bulk-read-allow: the episodes of the files of several episodes of a page of series */
            'SELECT DISTINCT me.media_title_id, c.id AS connection_id, mei.media_item_id, me.id AS entry_id, s.id AS shown_id,
                    s.shown_episode IS NULL AND ' . $known->sql . ' AS known
               FROM media_entries me
               JOIN media_volumes mv ON mv.id = me.media_volume_id AND mv.number <> 0
              CROSS JOIN media_entry_items mei ON mei.media_entry_id = me.id
              CROSS JOIN media_files mf ON mf.media_item_id = mei.media_item_id AND mf.deleted_at IS NULL
              CROSS JOIN mediaserver_files sf ON sf.media_file_id = mf.id
               JOIN connections c ON c.id = sf.connection_id AND ' . self::judged() . '
               LEFT JOIN mediaserver_entries s ON s.media_entry_id = me.id AND s.connection_id = c.id
              WHERE ' . $in->sql . '
                AND EXISTS (SELECT 1 FROM media_entry_items oi WHERE oi.media_item_id = mei.media_item_id AND oi.media_entry_id <> me.id)',
            $in->bindings + $known->bindings,
            'files of several episodes a media server shows as fewer',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $items = [];
        foreach ($rows->getValue() as $row) {
            $titleId = RowCast::int($row['media_title_id'] ?? null);
            $connectionId = RowCast::int($row['connection_id'] ?? null);
            $entryId = RowCast::int($row['entry_id'] ?? null);
            $right = RowCast::int($row['known'] ?? null) === 1 || isset($agreeing[$titleId][$connectionId][$entryId]);
            $items[$titleId][$connectionId][RowCast::int($row['media_item_id'] ?? null)][($row['shown_id'] ?? null) === null ? 'shared' : 'shown'][$entryId] = $right;
        }
        $counts = [];
        foreach ($items as $titleId => $connections) {
            foreach ($connections as $connectionId => $of) {
                $shared = [];
                $unknown = [];
                foreach ($of as $entries) {
                    if (($entries['shared'] ?? []) !== [] && ($entries['shown'] ?? []) !== []) {
                        $shared += $entries['shared'];
                        $unknown += array_filter($entries['shown']);
                    }
                }
                $counts[$titleId][$connectionId] = ['shared' => count($shared), 'unknown' => count($unknown)];
            }
        }

        return Result::successWithArray($counts, 'Files of several episodes read.', LogLevel::Debug);
    }

    /**
     * The episodes Sonarr has the files of the series of these rows on, null for no row, so a read
     * that found nothing to judge asks nothing more.
     *
     * @param list<array<string, mixed>> $rows Each with its `media_title_id`.
     * @return Result<SonarrFilePlacement|null>
     */
    private function placementOf(array $rows): Result
    {
        $titleIds = array_values(array_unique(array_map(static fn(array $row): int => RowCast::int($row['media_title_id'] ?? null), $rows)));

        return $titleIds === [] ? Result::success('No row to place.', LogLevel::Debug) : SonarrFilePlacement::ofTitles($this->runner, $titleIds);
    }

    /**
     * The condition that the media server row `s` shows the file `me` as the episode a proved match
     * says it holds ({@see PROVED}): the row holds the ID of that match's provider that the match
     * names. Only then did anything compare what the server shows with what Tabularr knows of the
     * file, so a server's cell, the dialog of what it shows wrong, and the .plexmatch tasks count a
     * file right on this alone. A server that shows only an ID of a provider whose match waits for a
     * person or rests on the file's number, another ID of the proved provider, or no provider's ID
     * leaves the file not known, because Tabularr cannot tell whether it shows the right episode.
     * Its bindings are {@see provedBindings()} and two lists of provider types, so a statement uses
     * it once.
     */
    public function shownKnown(SqlPlaceholderAllocator $allocator): SqlFragment
    {
        $tmdb = SqlFragment::inList('m.service', $this->servicesOf(ExternalIdScheme::Tmdb), $allocator);
        $tvdb = SqlFragment::inList('m.service', $this->servicesOf(ExternalIdScheme::Tvdb), $allocator);
        $names = static fn(string $column): string => 's.' . $column . ' IS NOT NULL AND (m.provider_id = CAST(s.' . $column . ' AS TEXT)'
            . " OR instr(COALESCE(m.provider_ids_json, ''), '\"' || s." . $column . " || '\"') > 0)";

        return new SqlFragment(
            'EXISTS (SELECT 1 FROM metadataprovider_entry_matches m WHERE m.media_entry_id = me.id AND m.provider_id IS NOT NULL AND ' . self::PROVED
            . ' AND ((' . $tmdb->sql . ' AND ' . $names('tmdb_id') . ') OR (' . $tvdb->sql . ' AND ' . $names('tvdb_id') . ')))',
            self::provedBindings() + $tmdb->bindings + $tvdb->bindings,
        );
    }

    /**
     * A series' name with its year, '' for one that is gone.
     *
     * @return Result<string>
     */
    public function seriesName(int $titleId): Result
    {
        $row = $this->runner->fetchOne(
            'SELECT title, release_year FROM media_titles WHERE id = :id',
            [':id' => [$titleId, SQLITE3_INTEGER]],
            'series name',
            LogCategory::forClass(self::class),
        );
        if ($row->isFailure()) {
            return $row;
        }
        $year = RowCast::nullableInt($row->getValue()['release_year'] ?? null);

        return Result::successWithString(TitleYear::name(RowCast::string($row->getValue()['title'] ?? null), $year), 'Series name read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** The condition on `s` that keeps the files a person hid, or those nobody hid. */
    private static function hiddenCondition(bool $hidden): string
    {
        return $hidden ? 's.shown_episode_hidden_at IS NOT NULL' : 's.shown_episode_hidden_at IS NULL';
    }

    /**
     * @param list<ShownEpisodeKind> $kinds
     * @return non-empty-list<string> The stored values, or one no row holds.
     */
    private static function values(array $kinds): array
    {
        return $kinds === [] ? [''] : array_map(static fn(ShownEpisodeKind $kind): string => $kind->value, $kinds);
    }

    /**
     * The names and dates the providers hold of what each entry is sure to be.
     *
     * @param list<int> $entryIds
     * @return Result<array<int, array{names: list<string>, dates: list<string>}>>
     */
    private function knownEpisodes(array $entryIds): Result
    {
        $known = [];
        foreach (array_chunk($entryIds, 500) as $chunk) {
            $in = SqlBoundList::in('m.media_entry_id', $chunk, new SqlPlaceholderAllocator());
            $rows = $this->runner->fetchAll(
                "SELECT m.media_entry_id, e.name, e.air_date
                   FROM metadataprovider_entry_matches m
                   JOIN media_entries me ON me.id = m.media_entry_id
                  CROSS JOIN json_each(COALESCE(m.provider_ids_json, json_array(m.provider_id))) ids
                   JOIN metadataprovider_entries e ON e.media_title_id = me.media_title_id AND e.service = m.service AND e.provider_id = ids.value
                  WHERE " . $in->sql . ' AND ' . self::KNOWN,
                $in->bindings + self::knownBindings(),
                'known episodes',
                LogCategory::forClass(self::class),
            );
            if ($rows->isFailure()) {
                return $rows;
            }
            foreach ($rows->getValue() as $row) {
                $entryId = RowCast::int($row['media_entry_id'] ?? null);
                $known[$entryId] ??= ['names' => [], 'dates' => []];
                $known[$entryId]['names'][] = RowCast::string($row['name'] ?? null);
                $known[$entryId]['dates'][] = RowCast::string($row['air_date'] ?? null);
            }
        }

        return Result::successWithArray($known, 'Known episodes read.', LogLevel::Debug);
    }

    /** @return array<string, array{string, int}> The bindings of {@see KNOWN}. */
    public static function knownBindings(): array
    {
        return [
            ':known_name'     => ['"' . EpisodeProof::Name->label() . '"', SQLITE3_TEXT],
            ':known_conflict' => ['"' . EpisodeProof::Conflict->label() . '"', SQLITE3_TEXT],
            ':known_differs'  => ['"' . EpisodeProof::SonarrDiffers->label() . '"', SQLITE3_TEXT],
        ];
    }

    /** @return array<string, array{string, int}> The bindings of {@see PROVED}. */
    public static function provedBindings(): array
    {
        return [
            ':proved_name'      => ['"' . EpisodeProof::Name->label() . '"', SQLITE3_TEXT],
            ':proved_similar'   => ['"' . EpisodeProof::Similar->label() . '"', SQLITE3_TEXT],
            ':proved_date'      => ['"' . EpisodeProof::Date->label() . '"', SQLITE3_TEXT],
            ':proved_converted' => ['"' . EpisodeProof::ConvertedId->label() . '"', SQLITE3_TEXT],
            ':proved_sonarr'    => ['"' . EpisodeProof::Sonarr->label() . '"', SQLITE3_TEXT],
        ];
    }

    /** @return non-empty-list<string> The provider types of a scheme, or one that names none. */
    private function servicesOf(ExternalIdScheme $scheme): array
    {
        $types = array_values(array_filter($this->titles->types(), fn(string $type): bool => $this->titles->forType($type)?->idScheme() === $scheme));

        return $types === [] ? [''] : $types;
    }
}
