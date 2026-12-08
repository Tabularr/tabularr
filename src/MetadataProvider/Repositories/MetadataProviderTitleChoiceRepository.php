<?php

declare(strict_types=1);

namespace App\MetadataProvider\Repositories;

use App\Config\Model\MediaKind;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Database\TitleSearch;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\DbClock;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;
use App\MetadataProvider\Models\EpisodeOrder;
use App\MetadataProvider\Models\EpisodeOrderSource;
use App\MetadataProvider\Models\MetadataProviderEpisodeOrder;
use App\MetadataProvider\Models\PersonDecision;
use App\MetadataProvider\Models\PersonOrderChoice;
use App\MetadataProvider\Models\ResolvedEpisodeOrder;
use App\MetadataProvider\Support\MetadataProviderWinningRow;

/**
 * `metadataprovider_title_choices`, what a person decided for a title per provider type: the
 * match they confirmed or that the provider does not hold the title, and the episode order they
 * chose. Any part may be unset. It is user data, so a backup keeps it and a deleted connection
 * leaves it.
 */
class MetadataProviderTitleChoiceRepository
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(MainDatabase $mainDatabase, LoggerInterface $logger, SqliteRunnerFactory $sqliteRunnerFactory)
    {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * The confirmed provider id of each given title that has one, keyed by title id.
     *
     * @param list<int> $titleIds
     * @return Result<array<int, string>>
     */
    public function confirmedIds(string $service, array $titleIds): Result
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique($titleIds)), 500) as $chunk) {
            $in = SqlFragment::inList('media_title_id', $chunk, new SqlPlaceholderAllocator());
            $rows = $this->runner->fetchAll(
                'SELECT media_title_id, provider_id FROM metadataprovider_title_choices
                  WHERE service = :service AND provider_id IS NOT NULL AND ' . $in->sql,
                [':service' => [$service, SQLITE3_TEXT], ...$in->bindings],
                'confirmed metadata provider matches',
                LogCategory::forClass(self::class),
            );
            if ($rows->isFailure()) {
                return $rows;
            }
            foreach ($rows->getValue() as $row) {
                $out[RowCast::int($row['media_title_id'] ?? null)] = RowCast::string($row['provider_id'] ?? null);
            }
        }

        return Result::successWithArray($out, 'Confirmed matches read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * One page of the title matches a person decided on the providers given, newest first: each
     * match they confirmed, with the name of its record where a connection fetched it, and each
     * Not on they chose. Set by You of Metadata Matches lists them. The decisions are read from
     * the table itself, which holds one row for each title and provider a person decided anything
     * for, and each title and its record by their own keys, so no title is read on its own.
     *
     * @param list<string> $services
     * @param list<MediaKind> $kinds
     * @param TitleSearch|null $search Keeps only the titles the search finds by name, year, folder, or ID.
     * @return Result<list<PersonDecision>>
     */
    public function decisionsPage(array $services, array $kinds, int $limit, int $offset, ?TitleSearch $search = null): Result
    {
        $where = self::decided($services, $kinds, $search);
        if ($where === null) {
            return Result::successWithArray([], 'No provider to list.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        /* sql-identifier: connectionIsOn() is literal SQL over a literal column */
        $rows = $this->runner->fetchAll(
            'SELECT c.media_title_id, c.service, c.provider_id, c.not_on_provider_at IS NOT NULL AS not_on,
                    COALESCE(c.not_on_provider_at, c.confirmed_at) AS decided_at,
                    mt.kind, mt.title, mt.title_path, mt.release_year,
                    (SELECT f.title FROM metadataprovider_titles f
                      WHERE f.media_title_id = c.media_title_id AND f.service = c.service AND f.provider_id = c.provider_id AND f.title IS NOT NULL
                        AND ' . MetadataProviderWinningRow::connectionIsOn('f.connection_id') . '
                      ORDER BY f.connection_id LIMIT 1) AS record_name
               FROM metadataprovider_title_choices c
               JOIN media_titles mt ON mt.id = c.media_title_id
              WHERE ' . $where->sql . '
              ORDER BY decided_at DESC, mt.title COLLATE NOCASE, c.media_title_id, c.service
              LIMIT :limit OFFSET :offset',
            [...$where->bindings, ':limit' => [$limit, SQLITE3_INTEGER], ':offset' => [$offset, SQLITE3_INTEGER]],
            'title matches a person decided',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $out = [];
        foreach ($rows->getValue() as $row) {
            $notOn = RowCast::int($row['not_on'] ?? null) === 1;
            $out[] = new PersonDecision(
                RowCast::int($row['media_title_id'] ?? null),
                RowCast::string($row['service'] ?? null),
                RowCast::string($row['kind'] ?? null),
                RowCast::string($row['title'] ?? null),
                RowCast::string($row['title_path'] ?? null),
                RowCast::nullableInt($row['release_year'] ?? null),
                $notOn ? '' : RowCast::string($row['provider_id'] ?? null),
                $notOn,
                RowCast::string($row['decided_at'] ?? null),
                RowCast::string($row['record_name'] ?? null),
            );
        }

        return Result::successWithArray($out, 'Decisions read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * How many decisions {@see decisionsPage()} lists over every page.
     *
     * @param list<string> $services
     * @param list<MediaKind> $kinds
     * @return Result<int>
     */
    public function decisionsCount(array $services, array $kinds, ?TitleSearch $search = null): Result
    {
        $where = self::decided($services, $kinds, $search);
        if ($where === null) {
            return Result::successWithInt(0, 'No provider to count.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $row = $this->runner->fetchOne(
            'SELECT COUNT(*) AS n FROM metadataprovider_title_choices c JOIN media_titles mt ON mt.id = c.media_title_id WHERE ' . $where->sql,
            $where->bindings,
            'title matches a person decided, counted',
            LogCategory::forClass(self::class),
        );

        return $row->isFailure() ? $row : Result::successWithInt(RowCast::int(($row->getValue() ?? [])['n'] ?? null), 'Decisions counted.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The condition of a decision a person made on one of the providers, for a title of one of the
     * kinds, or null where no provider or no kind is asked about.
     *
     * @param list<string> $services
     * @param list<MediaKind> $kinds
     */
    private static function decided(array $services, array $kinds, ?TitleSearch $search): ?SqlFragment
    {
        $kindNames = array_values(array_filter(array_map(static fn(MediaKind $kind): string => $kind->value, $kinds), static fn(string $kind): bool => $kind === MediaKind::Movie->value || $kind === MediaKind::Series->value));
        if ($services === [] || $kindNames === []) {
            return null;
        }
        $allocator = new SqlPlaceholderAllocator('decided');
        $in = SqlFragment::inList('c.service', $services, $allocator);
        $kindIn = SqlFragment::inList('mt.kind', $kindNames, $allocator);
        $searched = $search?->condition('mt', $allocator->next());

        return new SqlFragment(
            $in->sql . " AND ((c.provider_id IS NOT NULL AND c.provider_id <> '' AND c.confirmed_at IS NOT NULL) OR c.not_on_provider_at IS NOT NULL) AND " . $kindIn->sql
                . ($searched === null ? '' : ' AND ' . $searched->sql),
            [...$in->bindings, ...$kindIn->bindings, ...($searched->bindings ?? [])],
        );
    }

    /**
     * One page of the series whose episode order a person set in Tabularr on one of the given
     * providers, newest first, which Set in Tabularr of Episode Matching lists. A search keeps the series whose name,
     * year, or folder holds its text. Each holds what the provider's row that stores the series'
     * episodes says of them, so the list can say while they are fetched in the order and why the
     * fetch failed.
     *
     * @param list<string> $services The provider types, such as `themoviedb` and `thetvdb`.
     * @return Result<list<PersonOrderChoice>>
     */
    public function chosenOrdersPage(array $services, int $limit, int $offset, ?TitleSearch $search = null): Result
    {
        $where = self::chosenWhere($services, $search);
        /* sql-identifier: the winning row subquery is literal SQL over literal columns */
        $rows = $this->runner->fetchAll(
            'SELECT c.media_title_id, c.service, c.episode_order, c.episode_order_group, c.episode_order_name, c.episode_order_chosen_at,
                    mt.title, mt.title_path, mt.release_year,
                    p.episode_order_request, COALESCE(p.failure, p.episodes_failure) AS fetch_failure, p.updated_at AS provider_changed_at
               FROM metadataprovider_title_choices c
               JOIN media_titles mt ON mt.id = c.media_title_id
               LEFT JOIN metadataprovider_titles p ON p.id = ' . MetadataProviderWinningRow::episodesFirstRowIdSql('c.media_title_id', 'c.service') . '
              WHERE ' . $where->sql . '
              ORDER BY c.episode_order_chosen_at DESC, mt.title COLLATE NOCASE, c.media_title_id
              LIMIT :limit OFFSET :offset',
            [...$where->bindings, ':limit' => [$limit, SQLITE3_INTEGER], ':offset' => [$offset, SQLITE3_INTEGER]],
            'episode orders a person set',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $out = [];
        foreach ($rows->getValue() as $row) {
            $order = EpisodeOrder::tryFrom(RowCast::string($row['episode_order'] ?? null));
            if ($order === null) {
                continue;
            }
            $out[] = new PersonOrderChoice(
                RowCast::int($row['media_title_id'] ?? null),
                RowCast::string($row['service'] ?? null),
                RowCast::string($row['title'] ?? null),
                RowCast::string($row['title_path'] ?? null),
                RowCast::nullableInt($row['release_year'] ?? null),
                $order,
                RowCast::string($row['episode_order_group'] ?? null),
                RowCast::string($row['episode_order_name'] ?? null),
                RowCast::string($row['episode_order_chosen_at'] ?? null),
                RowCast::nullableString($row['episode_order_request'] ?? null),
                RowCast::string($row['fetch_failure'] ?? null),
                RowCast::string($row['provider_changed_at'] ?? null),
            );
        }

        return Result::successWithArray($out, 'Orders a person set read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * How many series {@see chosenOrdersPage()} lists over every page.
     *
     * @param list<string> $services The provider types.
     * @return Result<int>
     */
    public function chosenOrdersCount(array $services, ?TitleSearch $search = null): Result
    {
        $where = self::chosenWhere($services, $search);
        $row = $this->runner->fetchOne(
            'SELECT COUNT(*) AS n FROM metadataprovider_title_choices c JOIN media_titles mt ON mt.id = c.media_title_id WHERE ' . $where->sql,
            $where->bindings,
            'episode orders a person set, counted',
            LogCategory::forClass(self::class),
        );

        return $row->isFailure() ? $row : Result::successWithInt(RowCast::int(($row->getValue() ?? [])['n'] ?? null), 'Orders a person set counted.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The condition of an episode order a person set on one of the providers, kept to a search where one is given.
     *
     * @param list<string> $services
     */
    private static function chosenWhere(array $services, ?TitleSearch $search): SqlFragment
    {
        $searched = $search?->condition('mt', ':chosen_search');

        return new SqlFragment(
            'c.service IN (SELECT value FROM json_each(:services)) AND c.episode_order IS NOT NULL AND c.episode_order_chosen_at IS NOT NULL' . ($searched === null ? '' : ' AND ' . $searched->sql),
            [':services' => [Json::encodeValue(array_values($services)) ?? '[]', SQLITE3_TEXT], ...($searched->bindings ?? [])],
        );
    }

    /**
     * The episode order a person chose for each given title that has one, keyed by title id.
     *
     * @param list<int> $titleIds
     * @return Result<array<int, ResolvedEpisodeOrder>>
     */
    public function chosenOrders(string $service, array $titleIds): Result
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique($titleIds)), 500) as $chunk) {
            $in = SqlFragment::inList('media_title_id', $chunk, new SqlPlaceholderAllocator());
            $rows = $this->runner->fetchAll(
                'SELECT media_title_id, episode_order, episode_order_group, episode_order_name FROM metadataprovider_title_choices
                  WHERE service = :service AND episode_order IS NOT NULL AND ' . $in->sql,
                [':service' => [$service, SQLITE3_TEXT], ...$in->bindings],
                'chosen metadata provider episode orders',
                LogCategory::forClass(self::class),
            );
            if ($rows->isFailure()) {
                return $rows;
            }
            foreach ($rows->getValue() as $row) {
                $order = EpisodeOrder::tryFrom(RowCast::string($row['episode_order'] ?? null));
                if ($order !== null) {
                    $out[RowCast::int($row['media_title_id'] ?? null)] = new ResolvedEpisodeOrder(
                        $order,
                        EpisodeOrderSource::User,
                        RowCast::string($row['episode_order_name'] ?? null),
                        RowCast::string($row['episode_order_group'] ?? null),
                    );
                }
            }
        }

        return Result::successWithArray($out, 'Chosen episode orders read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Records the episode order a person chose for a title, or clears it with null, which hands
     * the title back to the rest of the chain. The match half of the row stays as it was.
     *
     * @return Result<null>
     */
    public function chooseOrder(int $mediaTitleId, string $service, ?MetadataProviderEpisodeOrder $order): Result
    {
        $saved = $this->runner->execute(
            'INSERT INTO metadataprovider_title_choices (media_title_id, service, episode_order, episode_order_group, episode_order_name, episode_order_chosen_at)
             VALUES (:media_title_id, :service, :episode_order, :episode_order_group, :episode_order_name, :chosen_at)
             ON CONFLICT(media_title_id, service) DO UPDATE SET
                episode_order = excluded.episode_order, episode_order_group = excluded.episode_order_group,
                episode_order_name = excluded.episode_order_name, episode_order_chosen_at = excluded.episode_order_chosen_at',
            [
                ':media_title_id'      => [$mediaTitleId, SQLITE3_INTEGER],
                ':service'             => [$service, SQLITE3_TEXT],
                ':episode_order'       => $order === null ? [null, SQLITE3_NULL] : [$order->order->value, SQLITE3_TEXT],
                ':episode_order_group' => $order === null || $order->id === '' ? [null, SQLITE3_NULL] : [$order->id, SQLITE3_TEXT],
                ':episode_order_name'  => $order === null ? [null, SQLITE3_NULL] : [$order->name, SQLITE3_TEXT],
                ':chosen_at'           => $order === null ? [null, SQLITE3_NULL] : [DbClock::now(), SQLITE3_TEXT],
            ],
            'choose metadata provider episode order',
            LogCategory::forClass(self::class),
        );
        if ($saved->isFailure()) {
            return $saved;
        }

        /** @var Result<null> */
        return Result::success('Episode order chosen.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The folder name each given title was marked as not on the provider under, keyed by title id.
     *
     * @param list<int> $titleIds
     * @return Result<array<int, string>>
     */
    public function notOnProvider(string $service, array $titleIds): Result
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique($titleIds)), 500) as $chunk) {
            $in = SqlFragment::inList('media_title_id', $chunk, new SqlPlaceholderAllocator());
            $rows = $this->runner->fetchAll(
                'SELECT media_title_id, not_on_provider_folder FROM metadataprovider_title_choices
                  WHERE service = :service AND not_on_provider_at IS NOT NULL AND ' . $in->sql,
                [':service' => [$service, SQLITE3_TEXT], ...$in->bindings],
                'titles not on a metadata provider',
                LogCategory::forClass(self::class),
            );
            if ($rows->isFailure()) {
                return $rows;
            }
            foreach ($rows->getValue() as $row) {
                $out[RowCast::int($row['media_title_id'] ?? null)] = RowCast::string($row['not_on_provider_folder'] ?? null);
            }
        }

        return Result::successWithArray($out, 'Titles not on the provider read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Records that the provider does not hold a title, under its current folder name, which ends
     * any confirmed match. The matcher does not search the title again until the folder changes.
     *
     * @return Result<null>
     */
    public function markNotOnProvider(int $mediaTitleId, string $service, string $folderName): Result
    {
        $saved = $this->runner->execute(
            'INSERT INTO metadataprovider_title_choices (media_title_id, service, not_on_provider_at, not_on_provider_folder)
             VALUES (:media_title_id, :service, :now, :folder)
             ON CONFLICT(media_title_id, service) DO UPDATE SET
                provider_id = NULL, confirmed_at = NULL,
                not_on_provider_at = excluded.not_on_provider_at, not_on_provider_folder = excluded.not_on_provider_folder',
            [
                ':media_title_id' => [$mediaTitleId, SQLITE3_INTEGER],
                ':service'        => [$service, SQLITE3_TEXT],
                ':now'            => [DbClock::now(), SQLITE3_TEXT],
                ':folder'         => [$folderName, SQLITE3_TEXT],
            ],
            'mark title not on metadata provider',
            LogCategory::forClass(self::class),
        );
        if ($saved->isFailure()) {
            return $saved;
        }

        /** @var Result<null> */
        return Result::success('Title marked as not on the provider.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Clears a person's match decision for a title, a confirmed match or not on the provider, so
     * the next Scan & Update matches it again. The episode order half stays.
     *
     * @return Result<null>
     */
    public function clearMatch(int $mediaTitleId, string $service): Result
    {
        $saved = $this->runner->execute(
            'UPDATE metadataprovider_title_choices
                SET provider_id = NULL, confirmed_at = NULL, not_on_provider_at = NULL, not_on_provider_folder = NULL
              WHERE media_title_id = :media_title_id AND service = :service',
            [
                ':media_title_id' => [$mediaTitleId, SQLITE3_INTEGER],
                ':service'        => [$service, SQLITE3_TEXT],
            ],
            'clear metadata provider match decision',
            LogCategory::forClass(self::class),
        );
        if ($saved->isFailure()) {
            return $saved;
        }

        /** @var Result<null> */
        return Result::success('Match decision cleared.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The given titles a person hid from Metadata Matches for the provider type.
     *
     * @param list<int> $titleIds
     * @return Result<list<int>>
     */
    public function hiddenIds(string $service, array $titleIds): Result
    {
        $out = [];
        foreach (array_chunk(array_values(array_unique($titleIds)), 500) as $chunk) {
            $in = SqlFragment::inList('media_title_id', $chunk, new SqlPlaceholderAllocator());
            $rows = $this->runner->fetchAll(
                'SELECT media_title_id FROM metadataprovider_title_choices
                  WHERE service = :service AND hidden_at IS NOT NULL AND ' . $in->sql,
                [':service' => [$service, SQLITE3_TEXT], ...$in->bindings],
                'titles hidden from review matches',
                LogCategory::forClass(self::class),
            );
            if ($rows->isFailure()) {
                return $rows;
            }
            foreach ($rows->getValue() as $row) {
                $out[] = RowCast::int($row['media_title_id'] ?? null);
            }
        }

        return Result::successWithArray($out, 'Hidden titles read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Hides a title from Metadata Matches for the provider type, or shows it again with false.
     * Nothing else a person decided for the title changes.
     *
     * @return Result<null>
     */
    public function setHidden(int $mediaTitleId, string $service, bool $hidden): Result
    {
        $bindings = [
            ':media_title_id' => [$mediaTitleId, SQLITE3_INTEGER],
            ':service'        => [$service, SQLITE3_TEXT],
        ];
        $saved = $this->runner->execute(
            $hidden
                ? 'INSERT INTO metadataprovider_title_choices (media_title_id, service, hidden_at)
                   VALUES (:media_title_id, :service, :hidden_at)
                   ON CONFLICT(media_title_id, service) DO UPDATE SET hidden_at = excluded.hidden_at'
                : 'UPDATE metadataprovider_title_choices SET hidden_at = NULL
                    WHERE media_title_id = :media_title_id AND service = :service',
            $hidden ? [...$bindings, ':hidden_at' => [DbClock::now(), SQLITE3_TEXT]] : $bindings,
            $hidden ? 'hide title from review matches' : 'unhide title in review matches',
            LogCategory::forClass(self::class),
        );
        if ($saved->isFailure()) {
            return $saved;
        }

        /** @var Result<null> */
        return Result::success($hidden ? 'Title hidden.' : 'Title unhidden.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Records a person's confirmed match, which every later pass anchors the title to, and ends
     * a decision that the provider does not hold the title.
     *
     * A title already confirmed to the same record is left as it is, in the same statement, so
     * of two Confirms at once, from two tabs or a double click, only one changes the row. That
     * one answers success and the other a no-op, which the caller reads as nothing to send.
     *
     * @return Result<null>
     */
    public function confirm(int $mediaTitleId, string $service, string $providerId): Result
    {
        $saved = $this->runner->execute(
            'INSERT INTO metadataprovider_title_choices (media_title_id, service, provider_id, confirmed_at)
             VALUES (:media_title_id, :service, :provider_id, :confirmed_at)
             ON CONFLICT(media_title_id, service) DO UPDATE SET
                provider_id = excluded.provider_id, confirmed_at = excluded.confirmed_at,
                not_on_provider_at = NULL, not_on_provider_folder = NULL
             WHERE metadataprovider_title_choices.provider_id IS NOT excluded.provider_id
                OR metadataprovider_title_choices.confirmed_at IS NULL
                OR metadataprovider_title_choices.not_on_provider_at IS NOT NULL',
            [
                ':media_title_id' => [$mediaTitleId, SQLITE3_INTEGER],
                ':service'        => [$service, SQLITE3_TEXT],
                ':provider_id'    => [$providerId, SQLITE3_TEXT],
                ':confirmed_at'   => [DbClock::now(), SQLITE3_TEXT],
            ],
            'confirm metadata provider match',
            LogCategory::forClass(self::class),
        );
        if ($saved->isFailure()) {
            return $saved;
        }
        if ($saved->getValue() === 0) {
            /** @var Result<null> */
            return Result::noOp('The title was already confirmed to that record.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        /** @var Result<null> */
        return Result::success('Match confirmed.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
