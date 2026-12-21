<?php

declare(strict_types=1);

namespace App\Connections\Plex\Plexmatch;

use App\Config\SettingsRegistry;
use App\Connections\Plex\Clients\PlexApiClient;
use App\Connections\Plex\ProviderSetup\PlexMetadataAgentClient;
use App\Connections\Plex\Services\PlexFolderRefresh;
use App\Connections\Plex\Support\PlexItemMapper;
use App\Connections\Registry\Connection;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\MediaServer\EpisodeOrders\ShowOrder;
use App\MediaServer\Notify\MediaServerSender;
use App\MediaServer\Plexmatch\PlexmatchEpisode;
use App\MediaServer\Plexmatch\PlexmatchLibrary;
use App\MediaServer\Plexmatch\PlexmatchReader;
use App\MediaServer\Plexmatch\PlexmatchShow;
use Override;

/**
 * Plex's side of the `.plexmatch` files. A library scan of the series folder takes an added line,
 * a changed line, and an emptied file, and lists each file under the episode its line gives (Plex
 * 1.43.6.11212, 2026-12-16). A forced library scan gave the same and queued a metadata refresh of
 * every show of the section, so it is never sent. The library scan leaves through
 * {@see PlexFolderRefresh}, so a library whose own folder is the series folder, or lies inside it, is
 * not asked, while every other library that holds the series is.
 */
final class PlexPlexmatchReader implements PlexmatchReader
{
    private const string LIBRARY_TYPE = 'show';

    /** What the identifier of an agent that reads NFO files holds. */
    private const string NFO_AGENT = '.nfo.';

    public function __construct(
        private readonly PlexApiClient $plex,
        private readonly PlexMetadataAgentClient $agents,
        private readonly PlexFolderRefresh $folderRefresh,
    ) {}

    #[Override]
    public function types(): array
    {
        return ['plex'];
    }

    #[Override]
    public function tmdbOrder(string $order): string
    {
        return PlexItemMapper::tmdbOrder($order);
    }

    #[Override]
    public function libraries(Connection $connection, string $baseUrl): Result
    {
        $sections = $this->agents->libraries($baseUrl, $connection->apiKey);
        if ($sections->isFailure()) {
            return $sections;
        }
        $libraries = [];
        foreach ($sections->getValue() as $section) {
            if ($section['type'] !== self::LIBRARY_TYPE) {
                continue;
            }
            $order = $this->plex->getSectionEpisodeOrder($baseUrl, $connection->apiKey, $section['key']);
            if ($order->isFailure()) {
                return $order;
            }
            $libraries[$section['key']] = new PlexmatchLibrary($section['key'], $section['title'], str_contains($section['agent'], self::NFO_AGENT), $order->getValue(), $section['locations']);
        }

        return Result::successWithArray($libraries, '', LogLevel::Debug);
    }

    #[Override]
    public function show(Connection $connection, string $baseUrl, string $remoteId): Result
    {
        $item = $this->plex->getMetadata($baseUrl, $connection->apiKey, (int) $remoteId, includePreferences: true);
        if ($item->isFailure()) {
            return $item;
        }
        $show = $item->getValue();
        if ($show === null) {
            /** @var Result<PlexmatchShow|null> */
            return Result::success('Plex does not hold the series.', LogLevel::Debug);
        }
        $order = PlexItemMapper::episodeOrder($show);
        $orders = [];
        foreach (Json::decodeArrayOrEmpty($order['remote_episode_orders_json'] ?? '') as $one) {
            if (is_array($one)) {
                $orders[] = ['id' => Cast::toString($one['id'] ?? ''), 'name' => ShowOrder::of(Cast::toString($one['id'] ?? ''), Cast::toString($one['name'] ?? ''), stopped: ($one['stopped'] ?? false) === true)->name, 'tmdb' => Cast::toString($one['tmdb'] ?? '')];
            }
        }

        return Result::successWithObject(
            new PlexmatchShow($remoteId, Cast::toString($show['librarySectionID'] ?? ''), $order['remote_episode_order'] ?? '', $orders),
            '',
            LogLevel::Debug,
        );
    }

    #[Override]
    public function scanFolder(Connection $connection, string $baseUrl, string $libraryKey, string $serverFolder): Result
    {
        return $this->folderRefresh->refresh($connection, $baseUrl, $libraryKey, $serverFolder, MediaServerSender::Plexmatch);
    }

    #[Override]
    public function episodes(Connection $connection, string $baseUrl, string $remoteId): Result
    {
        $episodes = [];
        $start = 0;
        do {
            $page = $this->plex->getAllLeaves($baseUrl, $connection->apiKey, (int) $remoteId, $start, SettingsRegistry::PLEX_SYNC_PAGE_SIZE);
            if ($page->isFailure()) {
                return $page;
            }
            $items = $page->getValue()['items'];
            foreach ($items as $item) {
                $episode = new PlexmatchEpisode(
                    Cast::toInt($item['parentIndex'] ?? 0),
                    Cast::toInt($item['index'] ?? 0),
                    str_starts_with(Cast::toString($item['guid'] ?? ''), 'plex://'),
                );
                foreach (self::files($item) as $file) {
                    $episodes[$file] = $episode;
                }
            }
            $start += count($items);
        } while (PlexApiClient::hasMore($page->getValue()['total'], $start, count($items), SettingsRegistry::PLEX_SYNC_PAGE_SIZE));

        return Result::successWithArray($episodes, '', LogLevel::Debug);
    }

    /**
     * @param array<array-key, mixed> $item
     * @return list<string>
     */
    private static function files(array $item): array
    {
        $files = [];
        foreach (Cast::toList($item['Media'] ?? null) as $media) {
            foreach (is_array($media) ? Cast::toList($media['Part'] ?? null) : [] as $part) {
                $file = is_array($part) ? Cast::toString($part['file'] ?? '') : '';
                if ($file !== '') {
                    $files[] = $file;
                }
            }
        }

        return $files;
    }
}
