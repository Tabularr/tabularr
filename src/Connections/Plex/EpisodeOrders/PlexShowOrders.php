<?php

declare(strict_types=1);

namespace App\Connections\Plex\EpisodeOrders;

use App\Config\SettingsRegistry;
use App\Connections\Plex\Clients\PlexApiClient;
use App\Connections\Plex\Support\PlexItemMapper;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionFailure;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\MediaServer\EpisodeOrders\MediaServerShowOrders;
use App\MediaServer\EpisodeOrders\ServerEpisode;
use App\MediaServer\EpisodeOrders\ServerShow;
use App\MediaServer\EpisodeOrders\ShowOrder;
use App\MetadataProvider\Models\ExternalIdScheme;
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

        return $identity->isFailure() ? self::translate($connection, $identity) : $identity;
    }

    #[Override]
    public function shows(Connection $connection, string $baseUrl, array $remoteIds): Result
    {
        $keys = array_values(array_unique(array_filter(array_map(Cast::toInt(...), $remoteIds), static fn(int $key): bool => $key > 0)));
        $named = $this->plex->getMetadataBatch($baseUrl, $connection->apiKey, $keys, includePreferences: true, classifyNotFound: true);
        // Plex answers 404 when it holds none of the keys, as for an item it merged into another
        // show's item, which says it no longer holds the series there once the server answers as
        // Plex, and a 404 from something else at the address is that failure.
        if ($named->isFileNotFoundFailure()) {
            $identity = $this->plex->getIdentity($baseUrl, $connection->apiKey);

            return $identity->isFailure() ? self::translate($connection, $identity) : Result::successWithArray([], '', LogLevel::Debug);
        }
        if ($named->isFailure()) {
            return self::translate($connection, $named);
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
                return self::translate($connection, $others);
            }
            $missing = array_values(array_diff($others->getValue(), array_keys($found)));
            $more = $this->plex->getMetadataBatch($baseUrl, $connection->apiKey, $missing, includePreferences: true);
            if ($more->isFailure()) {
                return self::translate($connection, $more);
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
                    return self::translate($connection, $order);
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
                return self::translate($connection, $named);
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
                return self::translate($connection, $page);
            }
            $rows = $page->getValue()['items'];
            foreach ($rows as $row) {
                $episodes[] = self::episode($row, Cast::toString($row['ratingKey'] ?? ''));
            }
            $start += count($rows);
            $total = $page->getValue()['total'];
            if ($rows === [] && $total !== null && $start < $total) {
                return Result::dependencyFailure(self::label($connection) . ' stopped in the middle of a list.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
            }
        } while (PlexApiClient::hasMore($total, $start, count($rows), SettingsRegistry::PLEX_SYNC_PAGE_SIZE));

        return Result::successWithArray($episodes, '', LogLevel::Debug);
    }

    #[Override]
    public function inOrder(Connection $connection, string $baseUrl, ServerShow $show, string $orderId): Result
    {
        $identity = $this->plex->getIdentity($baseUrl, $connection->apiKey);
        if ($identity->isFailure()) {
            return self::translate($connection, $identity);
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
            return Result::invalidArgumentFailure(self::label($connection) . ' no longer lists this order for ' . LogText::name($show->label()) . '.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }
        $set = $this->plex->putShowOrder($baseUrl, $connection->apiKey, $show->remoteId, $orderId);

        return $set->isFailure() ? self::translate($connection, $set) : Result::success('', LogLevel::Debug);
    }

    #[Override]
    public function refresh(Connection $connection, string $baseUrl, ServerShow $show): Result
    {
        $asked = $this->plex->putRefresh($baseUrl, $connection->apiKey, $show->remoteId);

        return $asked->isFailure() ? self::translate($connection, $asked) : Result::success('', LogLevel::Debug);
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
            ids: self::ids($item),
        );
    }

    /**
     * The IDs of TMDB and TheTVDB Plex holds for the show now, from its `Guid` tags.
     *
     * @param array<array-key, mixed> $item
     * @return array<string, string>
     */
    private static function ids(array $item): array
    {
        $found = PlexItemMapper::extractExternalIds($item);

        return array_filter([
            ExternalIdScheme::Tmdb->value => $found['tmdb_id'] === null ? '' : (string) $found['tmdb_id'],
            ExternalIdScheme::Tvdb->value => $found['tvdb_id'] === null ? '' : (string) $found['tvdb_id'],
        ], static fn(string $id): bool => $id !== '');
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

    /** The name the person gave the connection, which every sentence of the reader names it by. */
    private static function label(Connection $connection): string
    {
        return $connection->name !== '' ? $connection->name : $connection->id;
    }

    /**
     * A failed read of the server, in words that name the connection, {@see ConnectionFailure::readFailure()}.
     *
     * @template T
     * @param Result<T> $result
     * @return Result<never>
     */
    private static function translate(Connection $connection, Result $result): Result
    {
        return ConnectionFailure::readFailure($connection, $result, LogCategory::forClass(self::class));
    }
}
