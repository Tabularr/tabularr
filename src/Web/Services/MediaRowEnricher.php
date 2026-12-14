<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Config\Config;
use App\Config\Registry\LibraryRegistry;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypeCatalog;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Core\Utils\StoredJsonProblem;
use App\Library\Libraries\LibraryRepository;
use App\MediaManager\MediaManagerDeepLinks;
use App\MediaServer\MediaServerDeepLinks;
use App\MediaServer\MediaServerService;
use App\Tasks\Results\TaskResultRepository;
use App\Tasks\Results\TaskResultState;
use App\Web\Config\DetailPanelLink;
use App\Web\Models\MediaTableRow;

/**
 * Turns the raw rows and detail records the repositories return into the display-ready
 * values the Media Table renders.
 *
 * It decorates a page of table rows after the fetch, resolving Servarr ids to names,
 * labeling file foreign keys, pivoting multi-track values and attaching task-result
 * payloads. It also builds the per-item links the detail and suggestion payloads carry:
 * cover art, Servarr deep links and external provider links.
 *
 * The enrichment lives in one class so it is testable on its own. MediaTableService
 * delegates to it and keeps its own public surface unchanged.
 */
class MediaRowEnricher
{
    /** A title's media manager link where it has none. */
    private const array NO_MANAGER_LINK = ['label' => '', 'type' => '', 'url' => '', 'available' => false, 'in_use' => false];

    public function __construct(
        private readonly LoggerInterface          $logger,
        private readonly ResultHandler           $resultHandler,
        private readonly MediaRowColumnResolver   $columnResolver,
        private readonly LibraryRepository       $libraryRepository,
        private readonly TaskResultRepository    $taskResultRepository,
        private readonly MainDatabase         $mainDatabase,
        private readonly SqliteRunnerFactory     $sqliteRunnerFactory,
        private readonly LibraryRegistry         $libraryRegistry,
        private readonly Config                  $config,
        private readonly MediaManagerDeepLinks    $mediaManagerDeepLinks,
        private readonly MediaServerDeepLinks     $mediaServerDeepLinks,
        private readonly StyleWhenMatcher        $styleWhenMatcher,
        private readonly PlexNotSentColumnResolver $plexNotSent,
        private readonly TitleEpisodeOrderColumnResolver $episodeOrder,
    ) {}

    /**
     * @param list<MediaTableRow> $rows
     * @param list<string> $visibleColumnKeys
     * @return list<MediaTableRow>
     * @see PlexNotSentColumnResolver::resolve()
     */
    public function resolvePlexNotSentColumns(array $rows, array $visibleColumnKeys): array
    {
        return $this->plexNotSent->resolve($rows, $visibleColumnKeys);
    }

    /**
     * @param list<MediaTableRow> $rows
     * @param list<string> $visibleColumnKeys
     * @return list<MediaTableRow>
     * @see TitleEpisodeOrderColumnResolver::resolve()
     */
    public function resolveEpisodeOrderColumn(array $rows, array $visibleColumnKeys): array
    {
        return $this->episodeOrder->resolve($rows, $visibleColumnKeys);
    }

    /**
     * Attach each row's task-result payload (when viewing a result job) so the
     * renderer can surface per-file outcomes. Mutates the given rows in place.
     *
     * In a run that lists its removed files, a matched row is a file that left the library,
     * and its payload says so under `removed`, which the grid draws struck through.
     *
     * @param list<MediaTableRow> $rows
     */
    public function decorateRowsWithTaskResults(array $rows, int $taskResultJobId, bool $listsRemovedFiles = false): void
    {
        $mediaFileIds = array_map(static fn(MediaTableRow $r): int => $r->id, $rows);
        $mediaFileIds = array_filter($mediaFileIds, static fn(int $id): bool => $id > 0);
        if ($mediaFileIds === []) {
            return;
        }

        $resultsResult = $this->taskResultRepository
            ->getResultsForJob($taskResultJobId, $mediaFileIds)
            ->log($this->resultHandler, __METHOD__);
        if ($resultsResult->isFailure()) {
            return;
        }

        $resultsByName = $resultsResult->getValue();
        foreach ($rows as $row) {
            $result = $resultsByName[$row->id] ?? null;
            if (is_array($result)) {
                $result['removed'] = $listsRemovedFiles && ($result['state'] ?? null) === TaskResultState::Match;
                $row->extra['__task_result'] = $result;
            }
        }
    }

    /**
     * @param list<MediaTableRow> $rows
     * @param string[] $visibleColumnKeys
     * @return list<MediaTableRow>
     * @see MediaRowColumnResolver::resolveFileColumnLookups()
     */
    public function resolveFileColumnLookups(array $rows, array $visibleColumnKeys): array
    {
        return $this->columnResolver->resolveFileColumnLookups($rows, $visibleColumnKeys, $this->libraryRepository->loadNameMap(...));
    }

    /**
     * @param list<MediaTableRow> $rows
     * @param string[] $visibleColumnKeys
     * @return list<MediaTableRow>
     * @see MediaRowColumnResolver::resolveMultiTrackColumns()
     */
    public function resolveMultiTrackColumns(array $rows, array $visibleColumnKeys): array
    {
        // It is read once per call and never memoized on this long-lived service, because
        // under FrankenPHP worker mode the instance outlives the request and a cached
        // preference goes stale the moment the user toggles it.
        $friendlyLabels = $this->config->settingBool('ui.mediainfo_friendly_labels');

        return $this->columnResolver->resolveMultiTrackColumns($rows, $visibleColumnKeys, $friendlyLabels);
    }

    /**
     * Decides in SQL what the styles on a page need the database for: each Only When group,
     * and each style on a truncated JSON column.
     *
     * @param list<MediaTableRow> $rows
     * @param string[] $visibleColumnKeys
     * @return list<MediaTableRow>
     */
    public function resolveStyleMatchSets(array $rows, array $visibleColumnKeys, ?StyleEvaluator $styleEvaluator): array
    {
        if ($rows === [] || $styleEvaluator === null) {
            return $rows;
        }

        $this->resolveStyleMatchesOf(array_map(static fn(MediaTableRow $r): int => $r->id, $rows), $visibleColumnKeys, $styleEvaluator);

        return $rows;
    }

    /**
     * Decides in SQL what the styles need the database for, for files with no row of their own,
     * such as those a folder's value stands for.
     *
     * @param list<int> $mediaFileIds
     * @param string[] $visibleColumnKeys
     */
    public function resolveStyleMatchesOf(array $mediaFileIds, array $visibleColumnKeys, StyleEvaluator $styleEvaluator): void
    {
        $mediaFileIds = array_values(array_unique(array_filter($mediaFileIds, static fn(int $id): bool => $id > 0)));
        if ($mediaFileIds === []) {
            return;
        }

        $this->styleWhenMatcher->resolve($styleEvaluator, $mediaFileIds, $visibleColumnKeys);
        $this->columnResolver->resolveJsonBlobStyleMatches($mediaFileIds, $visibleColumnKeys, $styleEvaluator);
    }

    /**
     * @param list<MediaTableRow> $rows
     * @param string[] $visibleColumnKeys
     * @param array<string, array<int, string>>|null $tagMapsByType Pre-loaded per-type tag maps.
     * @param array<string, array<int, string>>|null $cfMapsByType Pre-loaded per-type custom-format maps.
     * @return list<MediaTableRow>
     * @see MediaRowColumnResolver::resolveMediaManagerLookupColumns()
     */
    public function resolveMediaManagerLookupColumns(array $rows, array $visibleColumnKeys, ?array $tagMapsByType = null, ?array $cfMapsByType = null): array
    {
        return $this->columnResolver->resolveMediaManagerLookupColumns($rows, $visibleColumnKeys, $tagMapsByType, $cfMapsByType);
    }

    /**
     * Builds a title's media manager link through its adapter's deep link service. A connection that
     * is turned off keeps its link, so the detail panel keeps the source and says that its values are
     * not used, and `in_use` says whether the connection is on. A deleted connection has none.
     *
     * @return array{label: string, type: string, url: string, available: bool, in_use: bool}
     */
    public function buildMediaManagerLink(?int $connectionId, string $titleSlug, ?int $servarrId, ?string $foreignAlbumId = null): array
    {
        if ($connectionId === null || $connectionId <= 0) {
            return self::NO_MANAGER_LINK;
        }

        return $this->managerLinkOf($this->fetchConnectionById($connectionId), $titleSlug, $foreignAlbumId);
    }

    /**
     * The media manager link of each of many titles, as {@see buildMediaManagerLink()} builds one,
     * reading each connection once however many titles it holds, so a page that lists titles makes
     * one small read per connection and sends no request to the manager.
     *
     * @param array<int, array{connectionId: int, slug: string, albumId: ?string}> $titles keyed by title id
     * @return array<int, array{label: string, type: string, url: string, available: bool, in_use: bool}> keyed by title id
     */
    public function buildMediaManagerLinks(array $titles): array
    {
        $connections = [];
        $links = [];
        foreach ($titles as $titleId => $title) {
            $connectionId = $title['connectionId'];
            if (!array_key_exists($connectionId, $connections)) {
                $connections[$connectionId] = $connectionId > 0 ? $this->fetchConnectionById($connectionId) : null;
            }
            $links[$titleId] = $this->managerLinkOf($connections[$connectionId], $title['slug'], $title['albumId']);
        }

        return $links;
    }

    /**
     * The link of a title in the media manager `$connection`, a row {@see fetchConnectionById()}
     * read, or no link when the connection is gone, has no web address, is not a media manager, or
     * has no page for the title.
     *
     * @param array{type: string, web_url: string, properties: array<string, mixed>, enabled: bool}|null $connection
     * @return array{label: string, type: string, url: string, available: bool, in_use: bool}
     */
    private function managerLinkOf(?array $connection, string $titleSlug, ?string $foreignAlbumId): array
    {
        if ($connection === null || $connection['web_url'] === '') {
            return self::NO_MANAGER_LINK;
        }
        $connType = $connection['type'];
        if (ConnectionRole::forType($connType) !== ConnectionRole::MediaManager) {
            return self::NO_MANAGER_LINK;
        }
        $path = $this->mediaManagerDeepLinks->forType($connType)?->titlePath($connType, $titleSlug, $foreignAlbumId) ?? '';
        if ($path === '') {
            return self::NO_MANAGER_LINK;
        }

        return [
            'label'     => ConnectionTypeCatalog::label($connType),
            'type'      => $connType,
            'url'       => $connection['web_url'] . $path,
            'available' => true,
            'in_use'    => $connection['enabled'],
        ];
    }

    /**
     * Builds an item's media server link through its adapter's deep link service. A connection that
     * is turned off keeps its link, and `in_use` says whether the connection is on, as for
     * {@see buildMediaManagerLink()}.
     *
     * @return array{label: string, type: string, url: string, available: bool, in_use: bool}
     */
    public function buildMediaServerLink(MediaServerService $service, ?int $connectionId, string $remoteId): array
    {
        $unavailable = ['label' => '', 'type' => '', 'url' => '', 'available' => false, 'in_use' => false];
        $remoteId = trim($remoteId);
        if ($connectionId === null || $connectionId <= 0 || $remoteId === '' || $remoteId === '0') {
            return $unavailable;
        }

        $connection = $this->fetchConnectionById($connectionId);
        if ($connection === null || Cast::toString($connection['type'] ?? '') !== $service->value) {
            return $unavailable;
        }

        $webUrl = $connection['web_url'];
        if ($webUrl === '') {
            return $unavailable;
        }

        $path = $this->mediaServerDeepLinks->forType($service->value)?->itemPath(
            $service->value,
            $remoteId,
            $connection['properties'],
        ) ?? '';
        if ($path === '') {
            return $unavailable;
        }

        return [
            'label' => $service->label(),
            'type' => $service->value,
            'url' => $webUrl . $path,
            'available' => true,
            'in_use' => $connection['enabled'],
        ];
    }

    /**
     * Fetches a connection row from the connections table by its integer primary key: one that is
     * not deleted, on or off, with whether it is on.
     *
     * Its `web_url` is the address a browser opens the service at, which is its Web URL, or its own
     * address when the Web URL is blank, as {@see Connection::browserUrl()} gives it.
     *
     * @return array{type: string, web_url: string, properties: array<string, mixed>, enabled: bool}|null
     */
    private function fetchConnectionById(int $id): ?array
    {
        $db = $this->mainDatabase->getDb();
        $runner = $this->sqliteRunnerFactory->createStatementRunner($db, $this->logger);
        $fetchResult = $runner->fetchOne(
            'SELECT type, web_url, address, port, ssl, base_url, properties_json, enabled
               FROM connections
              WHERE id = :id AND deleted_at IS NULL',
            [':id' => [$id, SQLITE3_INTEGER]],
            'fetchConnectionById',
            LogCategory::forClass(self::class),
        );
        if ($fetchResult->isFailure()) {
            return null;
        }
        $row = $fetchResult->getValue();
        if ($row === null) {
            return null;
        }
        $properties = RowCast::jsonToMap($row['properties_json'] ?? null, $problem);
        if ($problem !== null) {
            $this->logger->warning(StoredJsonProblem::row('connections', 'properties_json', $id, $problem, 'no connection properties'), LogCategory::forClass(self::class));
        }

        return [
            'type'                    => strtolower(RowCast::string($row['type'] ?? null)),
            'web_url'                 => (new Connection('', '', RowCast::string($row['type'] ?? null), true, RowCast::string($row['address'] ?? null), RowCast::int($row['port'] ?? null), RowCast::int($row['ssl'] ?? null) === 1, RowCast::string($row['base_url'] ?? null), '', RowCast::string($row['web_url'] ?? null)))->browserUrl(),
            'properties'              => $properties,
            'enabled'                 => RowCast::int($row['enabled'] ?? null) === 1,
        ];
    }

    /**
     * Builds browsable MusicBrainz links for the ids the detail panel carries. Only the
     * entities with a real MusicBrainz page are emitted: artist, release group, release,
     * recording and work. An empty id is skipped, so a caller can hand in a partial map.
     * The canonical-first, satellite-fallback resolution happens upstream, and this maps a
     * present id to `https://musicbrainz.org/<entity>/<mbid>`.
     *
     * @param array<string, string> $ids entity to MBID, where entity is one of artist,
     *                                   release_group, release, recording or work
     * @return list<array{entity: string, label: string, id: string, url: string}>
     */
    public function buildMusicBrainzLinks(array $ids): array
    {
        $entities = [
            'artist'        => 'Artist',
            'release_group' => 'Release Group',
            'release'       => 'Release',
            'recording'     => 'Recording',
            'work'          => 'Work',
        ];

        $links = [];
        foreach ($entities as $entity => $label) {
            $id = trim($ids[$entity] ?? '');
            if ($id === '') {
                continue;
            }
            $links[] = [
                'entity' => $entity,
                'label'  => $label,
                'id'     => $id,
                'url'    => DetailPanelLink::musicBrainzUrl($entity, $id),
            ];
        }

        return $links;
    }

    /**
     * Resolves the media_type for a file or title by matching its path against the
     * configured library paths, which carry the series, movie and music metadata.
     *
     * It returns 'series', 'movie' or 'music', or an empty string when nothing matches, and
     * the caller then keeps its own default.
     */
    public function resolveMediaTypeFromPath(string $filePath, string $titlePath): string
    {
        $candidate = $filePath !== '' && $filePath !== '-' ? $filePath : $titlePath;
        if ($candidate === '') {
            return '';
        }

        return $this->libraryRegistry->getMediaKindForPath($candidate)->value ?? '';
    }
}
