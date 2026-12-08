<?php

declare(strict_types=1);

namespace App\Connections\Plex\EpisodeOrders;

use App\Config\SettingsRegistry;
use App\Connections\Plex\Clients\PlexApiClient;
use App\Connections\Plex\Support\PlexItemMapper;
use App\Connections\Registry\Connection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\MediaServer\EpisodeOrders\MediaServerShowOrders;
use App\MediaServer\EpisodeOrders\ServerActivity;
use App\MediaServer\EpisodeOrders\ServerEpisode;
use App\MediaServer\EpisodeOrders\ServerShow;
use App\MediaServer\EpisodeOrders\ShowOrder;
use Override;

/**
 * The episode order of a Plex show, read from its `Preferences` and never from the item's own
 * `showOrdering`, which a change made through another library leaves stale.
 *
 * Plex keeps the order by GUID for the whole server. See docs/MEDIA_SERVERS.md "Episode orders".
 */
final class PlexShowOrders implements MediaServerShowOrders
{
    public function __construct(
        private readonly PlexApiClient $plex,
        private readonly PlexMetadataClient $metadata,
    ) {}

    #[Override]
    public function types(): array
    {
        return ['plex'];
    }

    #[Override]
    public function numbersEpisodesByFile(): bool
    {
        return false;
    }

    #[Override]
    public function serverId(Connection $connection, string $baseUrl): Result
    {
        $identity = $this->plex->getIdentity($baseUrl, $connection->apiKey);

        return $identity->isFailure() ? self::translate($identity) : $identity;
    }

    #[Override]
    public function shows(Connection $connection, string $baseUrl, array $remoteIds): Result
    {
        $keys = array_values(array_unique(array_filter(array_map(Cast::toInt(...), $remoteIds), static fn(int $key): bool => $key > 0)));
        $named = $this->plex->getMetadataBatch($baseUrl, $connection->apiKey, $keys, includePreferences: true);
        if ($named->isFailure()) {
            return self::translate($named);
        }
        $found = [];
        foreach ($keys as $key) {
            if (isset($named->getValue()[$key])) {
                $found[$key] = $named->getValue()[$key];
            }
        }
        foreach (array_unique(array_map(static fn(array $item): string => Cast::toString($item['guid'] ?? ''), $found)) as $guid) {
            $others = $this->plex->getKeysOfGuid($baseUrl, $connection->apiKey, $guid);
            if ($others->isFailure()) {
                return self::translate($others);
            }
            $missing = array_values(array_diff($others->getValue(), array_keys($found)));
            $more = $this->plex->getMetadataBatch($baseUrl, $connection->apiKey, $missing, includePreferences: true);
            if ($more->isFailure()) {
                return self::translate($more);
            }
            $found += $more->getValue();
        }
        $orders = [];
        $shows = [];
        foreach ($found as $item) {
            if (($item['type'] ?? null) !== 'show') {
                continue;
            }
            $library = Cast::toString($item['librarySectionID'] ?? '');
            if (!isset($orders[$library])) {
                $order = $this->plex->getSectionOrder($baseUrl, $connection->apiKey, $library);
                if ($order->isFailure()) {
                    return self::translate($order);
                }
                $orders[$library] = $order->getValue();
            }
            $shows[] = self::show($item, $orders[$library]);
        }

        return Result::successWithArray($shows, '', LogLevel::Debug);
    }

    #[Override]
    public function fingerprints(Connection $connection, string $baseUrl, array $remoteIds): Result
    {
        $keys = array_values(array_unique(array_filter(array_map(Cast::toInt(...), $remoteIds), static fn(int $key): bool => $key > 0)));
        $found = [];
        foreach (array_chunk($keys, SettingsRegistry::PLEX_METADATA_BATCH_SIZE) as $chunk) {
            $named = $this->plex->getMetadataBatch($baseUrl, $connection->apiKey, $chunk, includePreferences: true);
            if ($named->isFailure()) {
                return self::translate($named);
            }
            foreach ($named->getValue() as $key => $item) {
                $found[(string) $key] = self::fingerprint($item);
            }
        }

        return Result::successWithArray($found, '', LogLevel::Debug);
    }

    #[Override]
    public function episodes(Connection $connection, string $baseUrl, ServerShow $show): Result
    {
        $episodes = [];
        $start = 0;
        do {
            $page = $this->plex->getAllLeaves($baseUrl, $connection->apiKey, Cast::toInt($show->remoteId), $start, SettingsRegistry::PLEX_SYNC_PAGE_SIZE);
            if ($page->isFailure()) {
                return self::translate($page);
            }
            $rows = $page->getValue()['items'];
            foreach ($rows as $row) {
                $episodes[] = self::episode($row, Cast::toString($row['ratingKey'] ?? ''));
            }
            $start += count($rows);
            $total = $page->getValue()['total'];
            if ($rows === [] && $total !== null && $start < $total) {
                return Result::dependencyFailure('Plex stopped in the middle of a list.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
            }
        } while (PlexApiClient::hasMore($total, $start, count($rows), SettingsRegistry::PLEX_SYNC_PAGE_SIZE));

        return Result::successWithArray($episodes, '', LogLevel::Debug);
    }

    #[Override]
    public function inOrder(Connection $connection, string $baseUrl, ServerShow $show, string $orderId): Result
    {
        $identity = $this->plex->getIdentity($baseUrl, $connection->apiKey);
        if ($identity->isFailure()) {
            return self::translate($identity);
        }
        $seasons = $this->metadata->children($connection->apiKey, $identity->getValue(), $show->metadataId(), $orderId);
        if ($seasons->isFailure()) {
            return $seasons;
        }
        // The seasons are asked a few at a time, see PlexMetadataClient::childrenOfEach().
        $episodes = [];
        $keys = array_map(static fn(array $season): string => Cast::toString($season['ratingKey'] ?? ''), $seasons->getValue());
        foreach ($this->metadata->childrenOfEach($connection->apiKey, $identity->getValue(), $keys, $orderId) as $rows) {
            if ($rows->isFailure()) {
                return $rows;
            }
            foreach ($rows->getValue() as $row) {
                $episodes[] = self::episode($row, '');
            }
        }

        return $episodes === []
            ? Result::dependencyFailure('Plex\'s metadata service lists no episodes of this series in the order.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class))
            : Result::successWithArray($episodes, '', LogLevel::Debug);
    }

    #[Override]
    public function setOrder(Connection $connection, string $baseUrl, ServerShow $show, string $orderId): Result
    {
        if (!$show->offers($orderId)) {
            return Result::invalidArgumentFailure('Plex does not offer this order for ' . LogText::name($show->label()) . '.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }
        $set = $this->plex->putShowOrder($baseUrl, $connection->apiKey, $show->remoteId, $orderId);

        return $set->isFailure() ? self::translate($set) : Result::success('', LogLevel::Debug);
    }

    #[Override]
    public function updating(Connection $connection, string $baseUrl, ServerShow $show): Result
    {
        $updates = $this->plex->metadataUpdates($baseUrl, $connection->apiKey);
        if ($updates->isFailure()) {
            return self::translate($updates);
        }
        $activities = array_map(
            static fn(array $update): ServerActivity => new ServerActivity($update['id'], $update['title'], $update['subtitle'], self::names($update['subtitle'], $show)),
            $updates->getValue(),
        );

        return Result::successWithArray($activities, '', LogLevel::Debug);
    }

    /**
     * Whether an activity's subtitle names the show: its title alone, followed by its year, or
     * followed by the season Plex works on, as in "11eyes (2009)" and "11eyes S01", which Plex
     * 1.43.6 lists while it refreshes that show. The rest of the subtitle must be exactly that, so
     * a show whose title only starts with this one's, such as "Dragon Ball Z S01" beside Dragon
     * Ball, and a show of the same title from another year are other shows, whose updates would
     * otherwise hold the wait for up to 180 s. Two shows of one title and year, or two shows of one
     * title in their seasons, both match, which only makes a wait for one hold while Plex updates
     * the other. A show with no year takes any year.
     */
    private static function names(string $subtitle, ServerShow $show): bool
    {
        if ($show->title === '' || !str_starts_with($subtitle, $show->title)) {
            return false;
        }
        $rest = substr($subtitle, strlen($show->title));
        if ($rest === '' || preg_match('/^ S\d+$/D', $rest) === 1) {
            return true;
        }

        return preg_match('/^ \((\d{4})\)$/D', $rest, $year) === 1 && ($show->year === null || (int) $year[1] === $show->year);
    }

    #[Override]
    public function refresh(Connection $connection, string $baseUrl, ServerShow $show): Result
    {
        $asked = $this->plex->putRefresh($baseUrl, $connection->apiKey, $show->remoteId);

        return $asked->isFailure() ? self::translate($asked) : Result::success('', LogLevel::Debug);
    }

    /** @param array<array-key, mixed> $item */
    private static function show(array $item, string $libraryOrder): ServerShow
    {
        $orderId = '';
        $orders = [];
        $preferences = is_array($item['Preferences'] ?? null) ? $item['Preferences'] : [];
        foreach (Cast::toList($preferences['Setting'] ?? null) as $setting) {
            if (is_array($setting) && ($setting['id'] ?? null) === 'showOrdering') {
                $orderId = trim(Cast::toString($setting['value'] ?? ''));
                foreach (explode('|', Cast::toString($setting['enumValues'] ?? '')) as $choice) {
                    [$id, $name] = [...explode(':', $choice, 2), ''];
                    if (trim($id) !== '') {
                        $orders[] = PlexItemMapper::showOrder($id, $name);
                    }
                }
            }
        }
        $asShow = ShowOrder::LIBRARY_ORDERS[$libraryOrder] ?? $libraryOrder;
        // A show Plex scanned and did not refresh offers TheTVDB's orders under the library's ids.
        $listed = array_any($orders, static fn(ShowOrder $order): bool => $order->id === $asShow);

        return new ServerShow(
            Cast::toString($item['ratingKey'] ?? ''),
            Cast::toString($item['guid'] ?? ''),
            Cast::toString($item['title'] ?? ''),
            Cast::toPositiveIntOrNull($item['year'] ?? null),
            Cast::toString($item['librarySectionID'] ?? ''),
            Cast::toString($item['librarySectionTitle'] ?? ''),
            $orderId,
            $orders,
            $listed ? $asShow : $libraryOrder,
            Cast::toPositiveIntOrNull($item['updatedAt'] ?? null),
            Cast::toInt($item['leafCount'] ?? 0),
            self::fingerprint($item),
        );
    }

    /**
     * What one answer about a show says that changes when the show does: its GUID and library,
     * when Plex last fetched its metadata, how many seasons and episodes it has, how many the
     * connection's account watched and when it last watched one, and the order it follows with the
     * orders it offers. A refresh, a new episode, a watched episode, and a new order each change it.
     *
     * @param array<array-key, mixed> $item
     */
    private static function fingerprint(array $item): string
    {
        $ordering = null;
        $preferences = is_array($item['Preferences'] ?? null) ? $item['Preferences'] : [];
        foreach (Cast::toList($preferences['Setting'] ?? null) as $setting) {
            if (is_array($setting) && ($setting['id'] ?? null) === 'showOrdering') {
                $ordering = [Cast::toString($setting['value'] ?? ''), Cast::toString($setting['enumValues'] ?? '')];
            }
        }

        return hash('sha256', (string) Json::encodeValue([
            Cast::toString($item['guid'] ?? ''),
            Cast::toString($item['librarySectionID'] ?? ''),
            Cast::toString($item['updatedAt'] ?? ''),
            Cast::toString($item['childCount'] ?? ''),
            Cast::toString($item['leafCount'] ?? ''),
            Cast::toString($item['viewedLeafCount'] ?? ''),
            Cast::toString($item['lastViewedAt'] ?? ''),
            $ordering,
        ]));
    }

    /** @param array<array-key, mixed> $row */
    private static function episode(array $row, string $remoteId): ServerEpisode
    {
        $ids = [];
        foreach (Cast::toList($row['Guid'] ?? null) as $guid) {
            [$scheme, $id] = [...explode('://', Cast::toString(Cast::toStringKeyedArray($guid)['id'] ?? ''), 2), ''];
            if ($id !== '') {
                $ids[$scheme][] = $id;
            }
        }
        $paths = [];
        foreach (Cast::toList($row['Media'] ?? null) as $media) {
            foreach (Cast::toList(Cast::toStringKeyedArray($media)['Part'] ?? null) as $part) {
                $paths[] = Cast::toString(Cast::toStringKeyedArray($part)['file'] ?? '');
            }
        }
        $date = Cast::toString($row['originallyAvailableAt'] ?? '');

        return new ServerEpisode(
            $remoteId,
            Cast::toInt($row['parentIndex'] ?? 0),
            Cast::toInt($row['index'] ?? 0),
            Cast::toString($row['guid'] ?? ''),
            Cast::toString($row['title'] ?? ''),
            $date !== '' ? $date : null,
            $ids,
            array_values(array_filter($paths, static fn(string $path): bool => $path !== '')),
        );
    }

    /**
     * @template T
     * @param Result<T> $result
     * @return Result<never>
     */
    private static function translate(Result $result): Result
    {
        return Result::dependencyFailure('Plex did not answer.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class))->withCause($result);
    }
}
