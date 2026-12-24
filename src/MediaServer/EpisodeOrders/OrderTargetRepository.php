<?php

declare(strict_types=1);

namespace App\MediaServer\EpisodeOrders;

use App\Config\Model\MediaKind;
use App\Config\Registry\ProviderAvailability;
use App\Config\SettingsRegistry;
use App\Connections\Registry\Connection;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Core\Utils\RowCast;
use App\Core\Utils\TitleYear;
use App\MetadataProvider\EpisodeMap\EpisodeMapTitles;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderRepository;
use App\MetadataProvider\EpisodeOrders\StoredEpisodeOrder;
use App\MetadataProvider\MetadataProviderTitlesRegistry;
use App\MetadataProvider\Models\EpisodeOrder;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\MetadataProvider\Support\MetadataProviderWinningRow;

/**
 * Reads what a media server calls the app's series, which provider it reads each from, and which
 * order of that provider fits each best.
 */
class OrderTargetRepository
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase $mainDatabase,
        LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly EpisodeOrderRepository $orders,
        private readonly MetadataProviderTitlesRegistry $titles,
        private readonly ProviderAvailability $availability,
    ) {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * The names of the titles among these that the connection's server holds only as items that
     * matched another work, by title id. A sync judges an item so when the server gives it another
     * show's IDs, as Plex does once it reads a show a person matched the item to, and Jellyfin and
     * Emby do at once, so such a series is one a person matched to another show, which
     * {@see targets()} leaves out and Set Episode Order says it sets nothing on.
     *
     * @param list<int> $titleIds
     * @return Result<array<int, string>>
     */
    public function movedAway(Connection $connection, array $titleIds): Result
    {
        if ($titleIds === []) {
            return Result::successWithArray([], '', LogLevel::Debug);
        }
        $in = SqlFragment::inList('s.media_title_id', $titleIds, new SqlPlaceholderAllocator());
        $rows = $this->runner->fetchAll(
            'SELECT mt.id, mt.title, mt.release_year
               FROM mediaserver_titles s
               JOIN connections c ON c.id = s.connection_id AND c.deleted_at IS NULL
               JOIN media_titles mt ON mt.id = s.media_title_id AND mt.kind = :kind
              WHERE ' . $in->sql . ' AND c.config_key = :config_key
              GROUP BY mt.id
             HAVING MIN(s.matched_another_work) = 1',
            $in->bindings + [':config_key' => [$connection->id, SQLITE3_TEXT], ':kind' => [MediaKind::Series->titleKind(), SQLITE3_TEXT]],
            'series a media server matched to another show',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $names = [];
        foreach ($rows->getValue() as $row) {
            $names[RowCast::int($row['id'] ?? null)] = TitleYear::name(RowCast::string($row['title'] ?? null), RowCast::int($row['release_year'] ?? null));
        }

        return Result::successWithArray($names, '', LogLevel::Debug);
    }

    /**
     * The series among these titles that the connection's server holds, by name.
     *
     * @param list<int> $titleIds
     * @return Result<list<OrderTarget>>
     */
    public function targets(Connection $connection, array $titleIds): Result
    {
        $found = [];
        foreach (array_chunk($titleIds, SettingsRegistry::WATCH_HISTORY_LOOKUP_BATCH_SIZE) as $chunk) {
            $rows = $this->rows($connection, $chunk);
            if ($rows->isFailure()) {
                return $rows;
            }
            $providers = $this->providers($connection, $chunk);
            if ($providers->isFailure()) {
                return $providers;
            }
            $best = $this->best($chunk, $providers->getValue());
            if ($best->isFailure()) {
                return $best;
            }
            foreach ($rows->getValue() as $row) {
                $titleId = RowCast::int($row['id'] ?? null);
                $year = RowCast::int($row['release_year'] ?? null);
                $found[$titleId]['name'] = TitleYear::name(RowCast::string($row['title'] ?? null), $year);
                [$found[$titleId]['best'], $found[$titleId]['group']] = $best->getValue()[$titleId] ?? ['', ''];
                $found[$titleId]['from'] = $providers->getValue()[$titleId] ?? null;
                $found[$titleId]['ids'][] = RowCast::string($row['remote_id'] ?? null);
                $found[$titleId]['status'] = RowCast::string($row['status'] ?? null);
                $found[$titleId]['items'][RowCast::string($row['remote_id'] ?? null)] = [
                    'guid' => RowCast::string($row['guid'] ?? null),
                    'ids'  => array_filter([
                        ExternalIdScheme::Tmdb->value => RowCast::string($row['tmdb_id'] ?? null),
                        ExternalIdScheme::Tvdb->value => RowCast::string($row['tvdb_id'] ?? null),
                    ], static fn(string $id): bool => $id !== ''),
                ];
            }
        }
        $targets = [];
        foreach ($found as $titleId => $of) {
            $targets[] = new OrderTarget($titleId, $of['name'], array_values(array_unique($of['ids'])), $of['best'], $of['from'], $of['status'], $of['items'], $of['group']);
        }
        usort($targets, static fn(OrderTarget $a, OrderTarget $b): int => strnatcasecmp($a->name, $b->name));

        return Result::successWithArray($targets, '', LogLevel::Debug);
    }

    /**
     * Keeps the orders the server offers for each show as it answered them now, so the Episode Matching area
     * of Metadata Matches says of an order what the Set Episode Order in Media Servers dialog lists. A scan
     * writes the list only when it fills a show, and Plex adds TMDB's orders of a show when it
     * refreshes the show later. A show the server lists no order for keeps what it had, because
     * such an answer says nothing, as it does for a scan.
     *
     * @param list<ServerShow> $shows
     * @return Result<int> how many rows changed
     */
    public function storeOffered(Connection $connection, array $shows): Result
    {
        $changed = 0;
        foreach ($shows as $show) {
            $json = ShowOrder::listJson($show->orders);
            if ($json === null) {
                continue;
            }
            $written = $this->runner->execute(
                'UPDATE mediaserver_titles SET remote_episode_orders_json = :json
                  WHERE remote_id = :remote_id
                    AND connection_id IN (SELECT c.id FROM connections c WHERE c.config_key = :config_key AND c.deleted_at IS NULL)
                    AND remote_episode_orders_json IS NOT :json',
                [':json' => [$json, SQLITE3_TEXT], ':remote_id' => [$show->remoteId, SQLITE3_TEXT], ':config_key' => [$connection->id, SQLITE3_TEXT]],
                'orders a show offers',
                LogCategory::forClass(self::class),
            );
            if ($written->isFailure()) {
                return $written;
            }
            $changed += $written->getValue();
        }

        return Result::successWithInt($changed, '', LogLevel::Debug);
    }

    /**
     * The folders of every title the connection's server holds under a GUID. Jellyfin and Emby keep
     * an order on the item, so their show's GUID is the item's id, which finds its one title.
     *
     * @return Result<list<string>>
     */
    public function titlePaths(Connection $connection, string $guid): Result
    {
        $rows = $this->runner->fetchAll(
            'SELECT DISTINCT mt.title_path
               FROM mediaserver_titles s
               JOIN connections c ON c.id = s.connection_id AND c.deleted_at IS NULL
               JOIN media_titles mt ON mt.id = s.media_title_id
              WHERE c.config_key = :config_key AND (s.guid = :guid OR s.remote_id = :guid)',
            [':config_key' => [$connection->id, SQLITE3_TEXT], ':guid' => [$guid, SQLITE3_TEXT]],
            'folders of a show',
            LogCategory::forClass(self::class),
        );

        return $rows->isFailure() ? $rows : Result::successWithArray(array_values(array_filter(
            array_map(static fn(array $row): string => RowCast::string($row['title_path'] ?? null), $rows->getValue()),
            static fn(string $path): bool => $path !== '',
        )), '', LogLevel::Debug);
    }

    /**
     * The episodes a Jellyfin or Emby order of a series names at each number, from the provider's
     * order Tabularr stores, because such a server takes each episode's number from its file and
     * lists no order itself. The server reads the series' episodes from TMDB or from TheTVDB, as the
     * IDs on the episodes it shows say, and the order names an order of that provider by its `tmdb`
     * or `tvdb` key. Jellyfin's DVD and Absolute show TMDB's group of that type, so on TMDB they name
     * the group of that kind while TMDB has one, and none while it has several. Where the episodes
     * say neither provider, TMDB's order is looked for first. Aired is listed from the provider's
     * episodes Tabularr holds where no Aired order of it is stored, see {@see airedHeld()}. A failure
     * says which list is missing and, while the provider is off, to turn it on, or, where TMDB has
     * several groups of the kind, that Tabularr cannot tell which one the server shows.
     *
     * @return Result<list<ServerEpisode>>
     */
    public function listing(Connection $connection, int $titleId, ServerShow $show, string $orderId): Result
    {
        $label = OrderServer::labelOf($connection);
        $order = array_find($show->orders, static fn(ShowOrder $one): bool => $one->id === $orderId);
        if ($order === null) {
            return Result::invalidArgumentFailure($label . ' no longer lists this order.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }
        $from = $this->providerOf($connection, $titleId);
        if ($from->isFailure()) {
            return $from;
        }
        $schemes = match ($from->getValue()) {
            ExternalIdScheme::Tmdb => [ExternalIdScheme::Tmdb],
            ExternalIdScheme::Tvdb => [ExternalIdScheme::Tvdb],
            default                => [ExternalIdScheme::Tmdb, ExternalIdScheme::Tvdb],
        };
        // Jellyfin's DVD and Absolute show TMDB's group of that type, which is known while TMDB has one.
        $groupKind = $order->tmdb === '' ? $order->tmdbGroup : '';
        $severalGroups = false;
        foreach ($schemes as $scheme) {
            $key = $scheme === ExternalIdScheme::Tmdb ? $order->tmdb : $order->tvdb;
            $service = $this->serviceOf($scheme);
            $byGroup = $scheme === ExternalIdScheme::Tmdb && $groupKind !== '';
            if (($key === '' && !$byGroup) || $service === '') {
                continue;
            }
            $stored = $this->orders->ordersOf([$titleId], $service, members: true, scheme: $scheme);
            if ($stored->isFailure()) {
                return $stored;
            }
            $groups = array_values(array_filter($stored->getValue(), static fn(StoredEpisodeOrder $one): bool => $one->orderId !== '' && $one->order->value === $groupKind));
            $severalGroups = $severalGroups || ($byGroup && count($groups) > 1);
            $found = $byGroup
                ? (count($groups) === 1 ? $groups[0] : null)
                : array_find($stored->getValue(), static fn(StoredEpisodeOrder $one): bool => ($one->orderId !== '' ? $one->orderId : $one->order->value) === $key);
            if ($found !== null) {
                $members = array_values(array_filter($found->members()->members, static fn(array $member): bool => $member['id'] !== ''));
                $titles = array_any($members, static fn(array $member): bool => $member['name'] === '') ? $this->heldTitles($titleId, $service) : Result::successWithArray([], '', LogLevel::Debug);
                if ($titles->isFailure()) {
                    return $titles;
                }

                return Result::successWithArray(array_map(
                    static fn(array $member): ServerEpisode => new ServerEpisode('', $member['season'], $member['number'], $scheme->value . '://' . $member['id'], $member['name'] !== '' ? $member['name'] : $titles->getValue()[$member['id']] ?? '', $member['date'], [$scheme->value => [$member['id']]]),
                    $members,
                ), '', LogLevel::Debug);
            }
        }
        foreach ($order->tmdb === EpisodeOrder::Aired->value || $order->tvdb === EpisodeOrder::Aired->value ? $schemes : [] as $scheme) {
            $held = $this->airedHeld($titleId, $scheme);
            if ($held->isFailure() || $held->getValue() !== []) {
                return $held;
            }
        }

        if ($severalGroups) {
            return Result::dependencyFailure(
                'TMDB has more than one ' . LogText::name($order->name) . ' order for this series, so Tabularr cannot tell which of them ' . $label . ' shows. Choose another order.',
                LogLevel::Notice,
            )->withCategory(LogCategory::forClass(self::class));
        }
        $provider = match ($from->getValue()) {
            ExternalIdScheme::Tmdb => "TMDB's",
            ExternalIdScheme::Tvdb => "TVDB's",
            default                => "TMDB's or TVDB's",
        };
        // A provider that is on had its orders fetched, because the dialog offers the fetch in place
        // of this sentence while one is owed, so only turning a provider on can bring the list.
        $off = array_values(array_filter($schemes, fn(ExternalIdScheme $scheme): bool => $this->serviceOf($scheme) === '' || $this->availability->usableConnections($this->serviceOf($scheme)) === []));
        $action = count($off) === count($schemes)
            ? ' Turn on ' . implode(' or ', array_map(static fn(ExternalIdScheme $scheme): string => $scheme === ExternalIdScheme::Tmdb ? 'TMDB' : 'TVDB', $off)) . NameMark::fromStars(' on the *Connections* page of *Settings*, so Tabularr can fetch the list.')
            : ' Choose another order.';

        return Result::dependencyFailure(
            'Tabularr has no list of the episodes in ' . $provider . ' ' . LogText::name($order->name) . ' order for this series, so it cannot tell which episode ' . $label . ' shows for each file in that order.' . $action,
            LogLevel::Notice,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The episode title Tabularr holds for each of a series' episodes of a provider, by the
     * provider's episode id, which names an episode a stored order lists without a title, because an
     * episode keeps its id and its title in every order of the provider. It reads nothing from the
     * provider.
     *
     * @return Result<array<string, string>>
     */
    private function heldTitles(int $titleId, string $service): Result
    {
        /* sql-identifier: the winning row is literal SQL over literal aliases */
        $rows = $this->runner->fetchAll(
            'SELECT e.provider_id, e.name
               FROM metadataprovider_titles p
               JOIN metadataprovider_entries e ON e.media_title_id = p.media_title_id AND e.connection_id = p.connection_id
              WHERE p.id = ' . MetadataProviderWinningRow::episodesRowIdSql(':media_title_id', ':service') . '
                AND LENGTH(e.provider_id) > 0 AND LENGTH(e.name) > 0',
            [':media_title_id' => [$titleId, SQLITE3_INTEGER], ':service' => [$service, SQLITE3_TEXT]],
            'provider episode titles held',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $titles = [];
        foreach ($rows->getValue() as $row) {
            $titles[RowCast::string($row['provider_id'] ?? null)] = RowCast::string($row['name'] ?? null);
        }

        return Result::successWithArray($titles, '', LogLevel::Debug);
    }

    /**
     * A series' Aired order of the provider of the scheme, from that provider's episodes Tabularr
     * holds, where they are held in Aired. A series whose files all fit Aired has no stored order of
     * the provider, because the orders are fetched only for a series that does not fit, so this is
     * what a Jellyfin or Emby server shows in Aired there. It reads nothing from the provider.
     *
     * @return Result<list<ServerEpisode>> Empty where the episodes held are in another order or none are held.
     */
    private function airedHeld(int $titleId, ExternalIdScheme $scheme): Result
    {
        $service = $this->serviceOf($scheme);
        if ($service === '') {
            return Result::successWithArray([], '', LogLevel::Debug);
        }
        /* sql-identifier: the winning row is literal SQL over literal aliases */
        $rows = $this->runner->fetchAll(
            'SELECT e.season_number, e.episode_number, e.provider_id, e.name, e.air_date
               FROM metadataprovider_titles p
               JOIN metadataprovider_entries e ON e.media_title_id = p.media_title_id AND e.connection_id = p.connection_id
              WHERE p.id = ' . MetadataProviderWinningRow::episodesRowIdSql(':media_title_id', ':service') . '
                AND p.episode_order = :aired AND LENGTH(e.provider_id) > 0
              ORDER BY e.season_number, e.episode_number, e.position, e.id',
            [':media_title_id' => [$titleId, SQLITE3_INTEGER], ':service' => [$service, SQLITE3_TEXT], ':aired' => [EpisodeOrder::Aired->value, SQLITE3_TEXT]],
            'provider episodes held in the aired order',
            LogCategory::forClass(self::class),
        );

        return $rows->isFailure() ? $rows : Result::successWithArray(array_map(static function (array $row) use ($scheme): ServerEpisode {
            $id = RowCast::string($row['provider_id'] ?? null);

            return new ServerEpisode('', RowCast::int($row['season_number'] ?? null), RowCast::int($row['episode_number'] ?? null), $scheme->value . '://' . $id, RowCast::string($row['name'] ?? null), RowCast::nullableString($row['air_date'] ?? null), [$scheme->value => [$id]]);
        }, $rows->getValue()), '', LogLevel::Debug);
    }

    /**
     * The provider a server reads a series' episodes from: TMDB when an episode it shows holds a TMDB
     * ID, or when the series' library reads its episodes from TMDB and they hold TVDB IDs alone, as
     * Jellyfin gives them ({@see LibraryEpisodeProvider}), TVDB when one holds only a TVDB ID, and null
     * otherwise.
     *
     * @return Result<ExternalIdScheme|null>
     */
    public function providerOf(Connection $connection, int $titleId): Result
    {
        $read = $this->providers($connection, [$titleId]);

        return $read->isFailure() ? $read : Result::successWithNullableObject($read->getValue()[$titleId] ?? null, ExternalIdScheme::class, '', LogLevel::Debug);
    }

    /**
     * {@see providerOf()} for each of these series, by title, leaving out a series whose episodes
     * say neither provider.
     *
     * @param non-empty-list<int> $titleIds
     * @return Result<array<int, ExternalIdScheme>>
     */
    private function providers(Connection $connection, array $titleIds): Result
    {
        $in = SqlFragment::inList('me.media_title_id', $titleIds, new SqlPlaceholderAllocator());
        $rows = $this->runner->fetchAll(
            /* sql-identifier: readsTmdbSql() is literal SQL over the literal aliases it is given */
            'SELECT /* bulk-read-allow: one row per series of the chunk asked for */ me.media_title_id, MAX(e.tmdb_id IS NOT NULL OR (e.tvdb_id IS NOT NULL AND ' . LibraryEpisodeProvider::readsTmdbSql('me.media_title_id', 'c.id') . ')) AS tmdb, MAX(e.tvdb_id IS NOT NULL) AS tvdb
               FROM media_entries me
               JOIN mediaserver_entries e ON e.media_entry_id = me.id
               JOIN connections c ON c.id = e.connection_id AND c.deleted_at IS NULL
              WHERE ' . $in->sql . ' AND c.config_key = :config_key
              GROUP BY me.media_title_id',
            $in->bindings + [':config_key' => [$connection->id, SQLITE3_TEXT]],
            'provider a media server reads a series from',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $providers = [];
        foreach ($rows->getValue() as $row) {
            $provider = match (true) {
                RowCast::int($row['tmdb'] ?? null) === 1 => ExternalIdScheme::Tmdb,
                RowCast::int($row['tvdb'] ?? null) === 1 => ExternalIdScheme::Tvdb,
                default                                  => null,
            };
            if ($provider !== null) {
                $providers[RowCast::int($row['media_title_id'] ?? null)] = $provider;
            }
        }

        return Result::successWithArray($providers, '', LogLevel::Debug);
    }

    /**
     * The connections whose servers hold one of these titles as a series, by config key.
     *
     * @param list<int> $titleIds
     * @param non-empty-list<string> $types The connection types to look at.
     * @return Result<list<string>>
     */
    public function connectionKeys(array $titleIds, array $types): Result
    {
        $keys = [];
        foreach (array_chunk($titleIds, SettingsRegistry::WATCH_HISTORY_LOOKUP_BATCH_SIZE) as $chunk) {
            $allocator = new SqlPlaceholderAllocator();
            $in = SqlFragment::inList('s.media_title_id', $chunk, $allocator);
            $of = SqlFragment::inList('c.type', $types, $allocator);
            $rows = $this->runner->fetchAll(
                'SELECT DISTINCT c.config_key
                   FROM mediaserver_titles s
                   JOIN connections c ON c.id = s.connection_id AND c.deleted_at IS NULL
                   JOIN media_titles mt ON mt.id = s.media_title_id AND mt.kind = :kind
                  WHERE ' . $in->sql . ' AND ' . $of->sql . ' AND s.matched_another_work = 0',
                $in->bindings + $of->bindings + [':kind' => [MediaKind::Series->titleKind(), SQLITE3_TEXT]],
                'media servers that hold a series',
                LogCategory::forClass(self::class),
            );
            if ($rows->isFailure()) {
                return $rows;
            }
            foreach ($rows->getValue() as $row) {
                $keys[RowCast::string($row['config_key'] ?? null)] = true;
            }
        }

        return Result::successWithArray(array_map(strval(...), array_keys($keys)), '', LogLevel::Debug);
    }

    /**
     * @param list<int> $titleIds
     * @return Result<list<array<string, mixed>>>
     */
    private function rows(Connection $connection, array $titleIds): Result
    {
        $in = SqlFragment::inList('s.media_title_id', $titleIds, new SqlPlaceholderAllocator());

        return $this->runner->fetchAll(
            'SELECT mt.id, mt.title, mt.release_year, s.remote_id, s.guid, s.tmdb_id, s.tvdb_id, d.status
               FROM mediaserver_titles s
               JOIN connections c ON c.id = s.connection_id AND c.deleted_at IS NULL
               JOIN media_titles mt ON mt.id = s.media_title_id AND mt.kind = :kind
               LEFT JOIN media_title_details d ON d.media_title_id = mt.id
              WHERE ' . $in->sql . ' AND c.config_key = :config_key AND s.matched_another_work = 0
              ORDER BY mt.id, s.remote_id',
            $in->bindings + [':config_key' => [$connection->id, SQLITE3_TEXT], ':kind' => [MediaKind::Series->titleKind(), SQLITE3_TEXT]],
            'series of a media server',
            LogCategory::forClass(self::class),
        );
    }

    /**
     * The order that fits each series best, of the provider the server reads it from, as
     * {@see OrderTarget::$bestOrder} names it: the order with the most files at their own number,
     * else the aired order where its files all fit it, with {@see OrderTarget::$bestGroup}.
     *
     * @param non-empty-list<int> $titleIds
     * @param array<int, ExternalIdScheme> $providers By title, see {@see providers()}.
     * @return Result<array<int, array{string, string}>> by title
     */
    private function best(array $titleIds, array $providers): Result
    {
        $bySchemes = [];
        foreach ($titleIds as $titleId) {
            $bySchemes[OrderTarget::countedFrom($providers[$titleId] ?? null)->value][] = $titleId;
        }
        $best = [];
        foreach ($bySchemes as $scheme => $ids) {
            $read = $this->bestOf(ExternalIdScheme::from($scheme), $ids);
            if ($read->isFailure()) {
                return $read;
            }
            $best += $read->getValue();
        }

        return Result::successWithArray($best, '', LogLevel::Debug);
    }

    /**
     * {@see best()} for series read from one provider.
     *
     * @param non-empty-list<int> $titleIds
     * @return Result<array<int, array{string, string}>> by title
     */
    private function bestOf(ExternalIdScheme $scheme, array $titleIds): Result
    {
        $service = $this->serviceOf($scheme);
        $stored = $this->orders->ordersOf($titleIds, $service, scheme: $scheme);
        if ($stored->isFailure()) {
            return $stored;
        }
        $in = SqlFragment::inList('media_title_id', $titleIds, new SqlPlaceholderAllocator());
        /* sql-identifier: the map's table is a literal of EpisodeMapTitles, and the id list is bound */
        $fitting = $this->runner->fetchAll(
            'SELECT DISTINCT p.media_title_id FROM metadataprovider_titles p JOIN ' . EpisodeMapTitles::TABLE . ' m ON m.provider_title_id = p.id
              WHERE ' . $in->sql . ' AND p.service = :service AND p.episode_order = :aired AND m.episodes_fit = 1',
            $in->bindings + [':service' => [$service, SQLITE3_TEXT], ':aired' => [EpisodeOrder::Aired->value, SQLITE3_TEXT]],
            'series with every file at its own number in the aired order',
            LogCategory::forClass(self::class),
        );
        if ($fitting->isFailure()) {
            return $fitting;
        }
        $best = [];
        $groups = [];
        foreach ($stored->getValue() as $order) {
            if ($order->orderId !== '') {
                $groups[$order->mediaTitleId][$order->order->value][] = $order->orderId;
            }
        }
        foreach ($stored->getValue() as $order) {
            // TMDB names an episode group by its id, and TVDB names each of its orders by its season type.
            $best[$order->mediaTitleId] ??= match (true) {
                $order->orderId !== ''                                                => [$order->orderId, count($groups[$order->mediaTitleId][$order->order->value] ?? []) === 1 ? $order->order->value : ''],
                $scheme === ExternalIdScheme::Tvdb || $order->order === EpisodeOrder::Aired => [$order->order->value, ''],
                default                                                               => ['', ''],
            };
        }
        foreach ($fitting->getValue() as $row) {
            $best[RowCast::int($row['media_title_id'] ?? null)] ??= [EpisodeOrder::Aired->value, ''];
        }

        return Result::successWithArray($best, '', LogLevel::Debug);
    }

    /** The type of the metadata provider whose IDs are of the scheme, such as `themoviedb`, or '' for none. */
    private function serviceOf(ExternalIdScheme $scheme): string
    {
        return array_find($this->titles->types(), fn(string $type): bool => $this->titles->forType($type)?->idScheme() === $scheme) ?? '';
    }
}
