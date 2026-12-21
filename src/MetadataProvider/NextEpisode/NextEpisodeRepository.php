<?php

declare(strict_types=1);

namespace App\MetadataProvider\NextEpisode;

use App\Config\SettingsRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqlBoundList;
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
use App\Core\Utils\DbClock;
use App\Core\Utils\RowCast;
use App\Library\Identity\ChangedRows;
use App\MediaManager\MediaManagerWinningRow;
use App\MetadataProvider\EpisodeMap\EpisodeMapTitles;
use App\MetadataProvider\Support\MetadataProviderNumberingRow;
use App\MetadataProvider\Support\MetadataProviderWinningRow;

/** Reads the dated episodes to come of series, and keeps each series' next one on `media_title_details`. */
class NextEpisodeRepository
{
    private readonly SqliteStatementRunner $runner;
    private readonly SqliteTransactionRunner $transactions;

    public function __construct(MainDatabase $mainDatabase, LoggerInterface $logger, SqliteRunnerFactory $runnerFactory)
    {
        $this->runner = $runnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
        $this->transactions = $runnerFactory->createTransactionRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * The series whose stored next episode has aired by this date.
     *
     * @return Result<list<int>>
     */
    public function aired(string $today): Result
    {
        $rows = $this->runner->fetchColumnList(
            'SELECT media_title_id FROM media_title_details WHERE next_episode_date < :today ORDER BY media_title_id LIMIT :limit',
            [':today' => [$today, SQLITE3_TEXT], ':limit' => [SettingsRegistry::METADATA_PROVIDER_TITLE_CHUNK, SQLITE3_INTEGER]],
            'next episodes aired',
            LogCategory::forClass(self::class),
        );

        return $rows->isFailure() ? $rows : Result::successWithArray(array_map(RowCast::int(...), $rows->getValue()), 'Aired episodes read.', LogLevel::Debug);
    }

    /**
     * The first dated episode each media manager still announces for these series, as the manager
     * numbers it. Specials are left out.
     *
     * @param non-empty-list<int> $titleIds
     * @return Result<array<int, array{entryId: int, season: int, number: int, absolute: int|null, date: string}>> By title.
     */
    public function managed(array $titleIds, string $today): Result
    {
        $in = SqlBoundList::in('me.media_title_id', $titleIds, new SqlPlaceholderAllocator());
        /* sql-identifier: the winning subquery is a static entry correlation */
        $rows = $this->runner->fetchAll(
            'SELECT me.media_title_id, me.id, mv.number AS season_number, me.number, me.absolute_number, substr(mme.release_date, 1, 10) AS air_date
               FROM media_entries me
               JOIN media_volumes mv ON mv.id = me.media_volume_id AND mv.number > 0
               JOIN mediamanager_entries mme ON mme.id = ' . MediaManagerWinningRow::entryWinningIdSubquery('me.id') . '
              WHERE ' . $in->sql . ' AND mme.release_date >= :today
              ORDER BY me.media_title_id, air_date, mv.number, me.number',
            $in->bindings + [':today' => [$today, SQLITE3_TEXT]],
            'next episodes of media managers',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $next = [];
        foreach ($rows->getValue() as $row) {
            $next[RowCast::int($row['media_title_id'] ?? null)] ??= [
                'entryId'  => RowCast::int($row['id'] ?? null),
                'season'   => RowCast::int($row['season_number'] ?? null),
                'number'   => RowCast::int($row['number'] ?? null),
                'absolute' => RowCast::nullableInt($row['absolute_number'] ?? null),
                'date'     => RowCast::string($row['air_date'] ?? null),
            ];
        }

        return Result::successWithArray($next, 'Next episodes read.', LogLevel::Debug);
    }

    /**
     * The dated episodes to come a provider lists for these series, specials left out, with whether
     * the series' files stand at their numbers in its list.
     *
     * @param non-empty-list<int> $titleIds
     * @return Result<array<int, array{fits: bool, newestFits: bool|null, absolute: bool, order: string, episodes: list<array{season: int, number: int, absolute: int|null, id: string, date: string}>}>> By title, a title without the provider's list left out.
     */
    public function listed(array $titleIds, string $service, string $today): Result
    {
        $in = SqlFragment::inList('p.media_title_id', $titleIds, new SqlPlaceholderAllocator());
        /* sql-identifier: episodesRowIdSql() and joinSql() are literal SQL over literal columns */
        $rows = $this->runner->fetchAll(
            'SELECT p.media_title_id, m.episodes_fit, m.newest_episode_fits, p.episode_order, p.episode_order_name,
                    e.season_number, e.episode_number, e.absolute_number, e.provider_id, e.air_date
               FROM metadataprovider_titles p' . EpisodeMapTitles::joinSql('p', 'm') . '
               LEFT JOIN metadataprovider_entries e ON e.media_title_id = p.media_title_id AND e.connection_id = p.connection_id
                    AND e.season_number > 0 AND e.air_date >= :today
              WHERE ' . $in->sql . ' AND p.service = :service AND p.episodes_fetched_at IS NOT NULL
                AND p.id = ' . MetadataProviderWinningRow::episodesRowIdSql('p.media_title_id', 'p.service') . '
              ORDER BY p.media_title_id, e.air_date, e.season_number, e.episode_number, e.position',
            $in->bindings + [':service' => [$service, SQLITE3_TEXT], ':today' => [$today, SQLITE3_TEXT]],
            'next episodes of a provider',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $listed = [];
        foreach ($rows->getValue() as $row) {
            $titleId = RowCast::int($row['media_title_id'] ?? null);
            $newest = RowCast::nullableInt($row['newest_episode_fits'] ?? null);
            $listed[$titleId] ??= [
                'fits'       => RowCast::int($row['episodes_fit'] ?? null) === 1,
                'newestFits' => $newest === null ? null : $newest === 1,
                'absolute'   => RowCast::string($row['episode_order'] ?? null) === 'absolute',
                'order'      => RowCast::string($row['episode_order_name'] ?? null) !== '' ? RowCast::string($row['episode_order_name'] ?? null) : RowCast::string($row['episode_order'] ?? null),
                'episodes'   => [],
            ];
            if (RowCast::nullableString($row['air_date'] ?? null) !== null) {
                $listed[$titleId]['episodes'][] = [
                    'season'   => RowCast::int($row['season_number'] ?? null),
                    'number'   => RowCast::int($row['episode_number'] ?? null),
                    'absolute' => RowCast::nullableInt($row['absolute_number'] ?? null),
                    'id'       => RowCast::string($row['provider_id'] ?? null),
                    'date'     => RowCast::string($row['air_date'] ?? null),
                ];
            }
        }

        return Result::successWithArray($listed, 'Episodes to come read.', LogLevel::Debug);
    }

    /**
     * The provider type whose stored order Tabularr numbers each of these series by, `$tvdb` or
     * `$tmdb`, as {@see MetadataProviderNumberingRow} decides it, keyed by title id.
     *
     * @param non-empty-list<int> $titleIds
     * @return Result<array<int, string>>
     */
    public function numberedBy(array $titleIds, string $tmdb, string $tvdb): Result
    {
        $in = SqlBoundList::in('mt.id', $titleIds, new SqlPlaceholderAllocator());
        /* sql-identifier: the winning rows and the numbering rule are literal SQL over literal aliases */
        $rows = $this->runner->fetchAll(
            'SELECT mt.id, CASE WHEN ' . MetadataProviderNumberingRow::byTvdbSql('p', 'v') . ' THEN :tvdb ELSE :tmdb END AS service
               FROM media_titles mt
               LEFT JOIN metadataprovider_titles p ON p.id = ' . MetadataProviderWinningRow::episodesFirstRowIdSql('mt.id', ':tmdb') . '
               LEFT JOIN metadataprovider_titles v ON v.id = ' . MetadataProviderWinningRow::episodesFirstRowIdSql('mt.id', ':tvdb') . '
              WHERE ' . $in->sql,
            $in->bindings + [':tmdb' => [$tmdb, SQLITE3_TEXT], ':tvdb' => [$tvdb, SQLITE3_TEXT]],
            'provider each series is numbered by',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $services = [];
        foreach ($rows->getValue() as $row) {
            $services[RowCast::int($row['id'] ?? null)] = RowCast::string($row['service'] ?? null);
        }

        return Result::successWithArray($services, 'Providers the series are numbered by read.', LogLevel::Debug);
    }

    /**
     * The provider's episode the map joins to each of these entries.
     *
     * @param list<int> $entryIds
     * @return Result<array<int, string>>
     */
    public function matched(array $entryIds, string $service): Result
    {
        if ($entryIds === []) {
            return Result::successWithArray([], 'No entries.', LogLevel::Debug);
        }
        $in = SqlFragment::inList('media_entry_id', $entryIds, new SqlPlaceholderAllocator());
        $rows = $this->runner->fetchAll(
            'SELECT media_entry_id, provider_id FROM metadataprovider_entry_matches WHERE service = :service AND joined = 1 AND provider_id IS NOT NULL AND ' . $in->sql,
            $in->bindings + [':service' => [$service, SQLITE3_TEXT]],
            'next episodes on the map',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $matched = [];
        foreach ($rows->getValue() as $row) {
            $matched[RowCast::int($row['media_entry_id'] ?? null)] = RowCast::string($row['provider_id'] ?? null);
        }

        return Result::successWithArray($matched, 'Map read.', LogLevel::Debug);
    }

    /**
     * Keeps the next episode of each series. One equal to what is stored writes nothing.
     *
     * @param array<int, NextEpisode|null> $next By title, null where there is none.
     * @param ChangedRows|null $changes Takes the series whose next episode changed.
     * @return Result<int>
     */
    public function save(array $next, ?ChangedRows $changes = null): Result
    {
        $failure = null;
        $written = $this->transactions->runImmediate(function () use ($next, &$failure, $changes): int|false {
            $written = 0;
            foreach ($next as $titleId => $episode) {
                $values = [
                    ':number' => self::text($episode?->number),
                    ':text'   => self::text($episode?->text()),
                    ':date'   => self::text($episode?->date),
                    ':fit'    => self::text($episode?->fit?->value),
                    ':place'  => self::text($episode?->place),
                    ':order'  => self::text($episode?->order),
                ];
                $saved = $this->runner->execute(
                    'INSERT INTO media_title_details (media_title_id, next_episode, next_episode_number, next_episode_date, next_episode_fit, next_episode_place, next_episode_order)
                     SELECT :id, :text, :number, :date, :fit, :place, :order WHERE EXISTS (SELECT 1 FROM media_titles WHERE id = :id)
                         AND (:number IS NOT NULL OR EXISTS (SELECT 1 FROM media_title_details WHERE media_title_id = :id))
                     ON CONFLICT (media_title_id) DO UPDATE SET next_episode = excluded.next_episode, next_episode_number = excluded.next_episode_number,
                            next_episode_date = excluded.next_episode_date, next_episode_fit = excluded.next_episode_fit,
                            next_episode_place = excluded.next_episode_place, next_episode_order = excluded.next_episode_order
                      WHERE next_episode IS NOT excluded.next_episode OR next_episode_fit IS NOT excluded.next_episode_fit
                         OR next_episode_place IS NOT excluded.next_episode_place OR next_episode_order IS NOT excluded.next_episode_order',
                    $values + [':id' => [$titleId, SQLITE3_INTEGER]],
                    'next episode write',
                    LogCategory::forClass(self::class),
                );
                if ($saved->isFailure()) {
                    $failure = $saved;

                    return false;
                }
                $written += $saved->getValue();
                if ($saved->getValue() > 0) {
                    $changes?->title($titleId);
                }
            }

            return $written;
        }, 'next episodes');
        if ($failure instanceof Result) {
            return $failure;
        }

        return is_int($written)
            ? Result::successWithInt($written, 'Next episodes kept.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class))
            : Result::databaseFailure('The next episodes were not kept.')->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The next episode of each of these continuing series that no person hid, by title, a series
     * with none to warn of left out. A caller reads at most a few hundred series at a time.
     *
     * @param list<int> $titleIds
     * @return Result<array<int, NextEpisode>>
     */
    public function toWarnOf(array $titleIds, string $service, string $from, string $until): Result
    {
        if ($titleIds === []) {
            return Result::successWithArray([], 'No series to warn of.', LogLevel::Debug);
        }
        $in = SqlFragment::inList('d.media_title_id', $titleIds, new SqlPlaceholderAllocator());
        $rows = $this->runner->fetchAll(
            "SELECT d.media_title_id, d.next_episode_number, d.next_episode_date, d.next_episode_fit, d.next_episode_place, d.next_episode_order
               FROM media_title_details d
               LEFT JOIN metadataprovider_title_choices c ON c.media_title_id = d.media_title_id AND c.service = :service
              WHERE " . $in->sql . " AND d.status = 'continuing' AND d.next_episode_fit IN ('other', 'missing')
                AND d.next_episode_date BETWEEN :from AND :until AND c.next_episode_hidden_at IS NULL",
            $in->bindings + [
                ':service' => [$service, SQLITE3_TEXT],
                ':from'    => [$from, SQLITE3_TEXT],
                ':until'   => [$until, SQLITE3_TEXT],
            ],
            'next episodes to warn of',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $next = [];
        foreach ($rows->getValue() as $row) {
            $next[RowCast::int($row['media_title_id'] ?? null)] = NextEpisode::fromRow($row);
        }

        return Result::successWithArray($next, 'Next episodes to warn of read.', LogLevel::Debug);
    }

    /**
     * Hides a series' warning for good.
     *
     * @return Result<int>
     */
    public function hide(int $titleId, string $service): Result
    {
        return $this->runner->execute(
            'INSERT INTO metadataprovider_title_choices (media_title_id, service, next_episode_hidden_at) VALUES (:id, :service, :now)
             ON CONFLICT (media_title_id, service) DO UPDATE SET next_episode_hidden_at = excluded.next_episode_hidden_at',
            [':id' => [$titleId, SQLITE3_INTEGER], ':service' => [$service, SQLITE3_TEXT], ':now' => [DbClock::now(), SQLITE3_TEXT]],
            'next episode hide',
            LogCategory::forClass(self::class),
        );
    }

    /** @return array{0: string|null, 1: int} */
    private static function text(?string $value): array
    {
        return $value === null || $value === '' ? [null, SQLITE3_NULL] : [$value, SQLITE3_TEXT];
    }
}
