<?php

declare(strict_types=1);

namespace App\Connections\Tdarr;

use App\Config\Config;
use App\Config\Model\PathMapper;
use App\Config\SettingsRegistry;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionFailure;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\RemotePathRefresh;
use App\Connections\Registry\RemotePathSnapshot;
use App\Core\Http\HttpClient;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Net\UrlRedactor;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Core\Utils\MonotonicClock;
use App\Library\FileUse\EncoderQueueScope;

/**
 * Queries the Tdarr client API of every usable Tdarr connection for files in progress and
 * files waiting, each held in its own {@see RemotePathSnapshot} per connection.
 *
 * Files in progress are the staging area, `/api/v2/client/staged`, which holds a file from the
 * moment a node takes it until Tdarr replaces the original. Files waiting are the transcode
 * queue, the `table1` status table, which can hold most of a library and is read only when the
 * caller's {@see EncoderQueueScope} asks for it.
 *
 * Each snapshot keeps the last known-good set through an outage and reports the failure, so
 * callers answer unknown rather than free. Paths are translated through the connection's path
 * mappings. The basename prefix fallback stays for a connection without mappings whose Tdarr
 * sees another mount path.
 */
class TdarrProcessor
{
    private const int MAX_PAGES = 200;

    /**
     * The shortest basename the prefix fallback matches on. On a short stem a prefix match is
     * coincidence, as "ep" matching "episode.…" is.
     */
    private const int MIN_PREFIX_FALLBACK_LENGTH = 8;

    /** @var array<string, array{RemotePathSnapshot, RemotePathSnapshot}> The in-progress and queued snapshots per connection id. */
    private array $snapshots = [];

    public function __construct(
        private readonly MonotonicClock $monotonicClock,
        private readonly Config             $config,
        private readonly ConnectionRegistry $connectionRegistry,
        private readonly LoggerInterface    $logger,
        private readonly HttpClient         $httpClient,
    ) {}

    /**
     * Whether a Tdarr connection has the file staged or on a worker.
     */
    public function isFileInProgress(string $filePath): bool
    {
        return $this->inProgressHolder($filePath) !== null;
    }

    /** The first connection that has the file staged or on a worker, or null when none has. */
    public function inProgressHolder(string $filePath): ?Connection
    {
        foreach ($this->connections() as $connection) {
            [$inProgress] = $this->snapshotsFor($connection);
            $this->refreshInProgressIfDue($connection, $inProgress);
            if ($inProgress->contains($filePath)) {
                return $connection;
            }
        }

        return null;
    }

    /**
     * Whether the file waits in a Tdarr transcode queue. Ask {@see isFileInProgress()} first.
     */
    public function isFileQueued(string $filePath): bool
    {
        return $this->queuedHolder($filePath) !== null;
    }

    /**
     * The first connection whose transcode queue holds the file, or null when none does. Ask
     * {@see inProgressHolder()} first. A connection's queue is read only while its staged read
     * answers, because a Tdarr that fails one read fails the other after the same HTTP timeout.
     */
    public function queuedHolder(string $filePath): ?Connection
    {
        foreach ($this->connections() as $connection) {
            [$inProgress, $queued] = $this->snapshotsFor($connection);
            if (!$inProgress->lastRefreshFailed()) {
                $this->refreshQueuedIfDue($connection, $queued);
            }
            if ($queued->contains($filePath)) {
                return $connection;
            }
        }

        return null;
    }

    /** Whether the file is in progress, or queued when the scope reaches the queue. */
    public function isFileBeingProcessed(string $filePath, EncoderQueueScope $scope = EncoderQueueScope::Queued): bool
    {
        if (!$scope->checksInProgress()) {
            return false;
        }

        $inProgress = $this->isFileInProgress($filePath);
        $queued = $scope->checksQueued() && $this->isFileQueued($filePath);

        return $inProgress || $queued;
    }

    /**
     * The enabled Tdarr connections the file-use check reads: each usable and with an address
     * to ask. None is a complete answer that nothing is queued, so callers get free rather
     * than unknown.
     *
     * @return list<Connection>
     */
    public function connections(): array
    {
        return array_values(array_filter(
            $this->connectionRegistry->getEnabledConnections('tdarr'),
            fn(Connection $connection): bool => $connection->isUsable()
                && trim($this->connectionRegistry->buildConnectionBaseUrl($connection)) !== '',
        ));
    }

    /**
     * The first connection whose read the scope needs failed on its latest attempt, or null.
     * A failed read means its set is stale, or empty because no first answer arrived, so a
     * `false` from {@see isFileBeingProcessed()} means unknown rather than free.
     */
    public function failedConnection(EncoderQueueScope $scope = EncoderQueueScope::Queued): ?Connection
    {
        if (!$scope->checksInProgress()) {
            return null;
        }

        foreach ($this->connections() as $connection) {
            $snapshots = $this->snapshots[$connection->id] ?? null;
            if ($snapshots === null) {
                continue;
            }
            [$inProgress, $queued] = $snapshots;
            if ($inProgress->lastRefreshFailed() || ($scope->checksQueued() && $queued->lastRefreshFailed())) {
                return $connection;
            }
        }

        return null;
    }

    /** Whether a read the scope needs failed on its latest attempt, for any connection. */
    public function lastRefreshFailed(EncoderQueueScope $scope = EncoderQueueScope::Queued): bool
    {
        return $this->failedConnection($scope) !== null;
    }

    /** @return array{RemotePathSnapshot, RemotePathSnapshot} */
    private function snapshotsFor(Connection $connection): array
    {
        return $this->snapshots[$connection->id] ??= [
            new RemotePathSnapshot(self::MIN_PREFIX_FALLBACK_LENGTH),
            new RemotePathSnapshot(self::MIN_PREFIX_FALLBACK_LENGTH),
        ];
    }

    /**
     * The in-progress set lives at most {@see SettingsRegistry::FILE_USE_ENCODER_IN_PROGRESS_TTL_SECONDS},
     * or the cache TTL when that is shorter. The write-time recheck reads this set, so a file a
     * worker took after the run started is seen within that time.
     */
    private function refreshInProgressIfDue(Connection $connection, RemotePathSnapshot $snapshot): void
    {
        $ttl = min(SettingsRegistry::FILE_USE_ENCODER_IN_PROGRESS_TTL_SECONDS, max(0, $this->config->getTdarrCacheTtl()));
        $this->refreshIfDue($connection, $snapshot, $ttl, fn(): ?array => $this->fetchStagedFilePaths($connection), 'in-progress');
    }

    private function refreshQueuedIfDue(Connection $connection, RemotePathSnapshot $snapshot): void
    {
        $ttl = max(0, $this->config->getTdarrCacheTtl());
        $this->refreshIfDue($connection, $snapshot, $ttl, fn(): ?array => $this->fetchQueuedFilePaths($connection), 'queued');
    }

    /** @param \Closure(): (list<string>|null) $fetch */
    private function refreshIfDue(Connection $connection, RemotePathSnapshot $snapshot, int $ttl, \Closure $fetch, string $label): void
    {
        $refresh = $snapshot->refreshIfDue(
            $this->monotonicClock->now(),
            $ttl,
            $fetch,
            fn(): PathMapper => (new PathMapper($connection->pathMappings))->withRefusalLog($this->logger, self::class),
        );

        // The snapshot reports the first failure of an outage once, so the warning logs once
        // per outage rather than once per file.
        if ($refresh === RemotePathRefresh::Refreshed) {
            $this->logger->debug('TdarrProcessor: cached ' . LogText::name($label) . ' paths of ' . LogText::name($connection->name) . ' count=' . $snapshot->count());
        } elseif ($refresh === RemotePathRefresh::OutageStarted) {
            $this->logger->warning(
                'TdarrProcessor: ' . LogText::name($connection->name) . ' is unreachable. File-in-use answers fall back to the remaining probes '
                . 'until it responds again.',
            );
        }
    }

    /**
     * The staging-area endpoint, POST /api/v2/client/staged.
     *
     * @return list<string>|null Null when the fetch failed.
     */
    private function fetchStagedFilePaths(Connection $connection): ?array
    {
        $path = '/api/v2/client/staged';

        $rows = $this->fetchPaginatedRows($connection, $path, [
            'filters' => [],
            'sorts'   => [],
            'opts'    => new \stdClass(),
        ]);
        if ($rows === null) {
            return null;
        }

        $paths = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }

            /** @var array{originalLibraryFile?: array{file?: string}, _id?: string} $row */
            // The original library file path wins.
            $path = $row['originalLibraryFile']['file']
                ?? $row['_id']
                ?? null;

            if (is_string($path) && $path !== '') {
                $paths[] = $path;
            }
        }

        return $paths;
    }

    /**
     * The active-queue endpoint, POST /api/v2/client/status-tables with opts.table=table1.
     *
     * @return list<string>|null Null when the fetch failed.
     */
    private function fetchQueuedFilePaths(Connection $connection): ?array
    {
        $path = '/api/v2/client/status-tables';

        $rows = $this->fetchPaginatedRows($connection, $path, [
            'filters' => [['id' => 'file', 'value' => '']],
            'sorts'   => [],
            'opts'    => ['table' => 'table1'],
        ]);
        if ($rows === null) {
            return null;
        }

        $paths = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }

            /** @var array{file?: string, _id?: string} $row */
            $path = $row['file']
                ?? $row['_id']
                ?? null;

            if (is_string($path) && $path !== '') {
                $paths[] = $path;
            }
        }

        return $paths;
    }

    /**
     * Fetches all pages for endpoints returning { "array": [...] }.
     *
     * A failed page aborts the whole fetch with null rather than returning the pages that
     * arrived, because a truncated queue reads as those files being free, which is the
     * failure mode this class does not allow.
     *
     * @param string $path
     * @param array<string, mixed> $basePayload
     * @return array<int, mixed>|null Null when a request failed.
     */
    private function fetchPaginatedRows(Connection $connection, string $path, array $basePayload): ?array
    {
        $baseUrl = rtrim($this->connectionRegistry->buildConnectionBaseUrl($connection), '/');
        $url = $baseUrl . $path;
        $headers = $this->requestHeaders($connection);

        $pageSize = SettingsRegistry::TDARR_PAGE_SIZE;
        $start = 0;
        $allRows = [];

        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            $payload = $basePayload + [
                'start'    => $start,
                'pageSize' => $pageSize,
            ];

            $data = $this->post($url, $headers, $payload);
            if (!is_array($data)) {
                return null;
            }

            $rows = $data['array'] ?? null;
            if (!is_array($rows) || !array_is_list($rows)) {
                $this->logger->debug('TdarrProcessor: queue response has no list in array for ' . LogText::path($path));

                return null;
            }
            if ($rows === []) {
                return $allRows;
            }

            foreach ($rows as $row) {
                $allRows[] = $row;
            }

            if (count($rows) < $pageSize) {
                return $allRows;
            }

            $start += $pageSize;
        }

        // The page cap ran out before Tdarr did. Rows beyond it were never read, so returning
        // what arrived is the truncated-queue answer the docblock forbids, and a queue this
        // size is no answer at all.
        $this->logger->warning(sprintf(
            'TdarrProcessor: %s exceeded %d pages. The fetch is treated as failed because the queue is truncated.',
            LogText::path($path),
            self::MAX_PAGES,
        ));
        return null;
    }

    /**
     * The headers for both queue reads, with `X-Api-Key` when the connection holds a key.
     * Tdarr with authentication on answers both queue reads with 401 without the key, as
     * {@see TdarrConnectionTester} records.
     *
     * @return list<string>
     */
    private function requestHeaders(Connection $connection): array
    {
        $apiKey = trim($connection->apiKey);
        $headers = ['Accept: application/json'];
        if ($apiKey !== '') {
            $headers[] = 'X-Api-Key: ' . $apiKey;
        }

        return $headers;
    }

    /**
     * Tdarr expects the body wrapped as { "data": ... }.
     *
     * @param string $url
     * @param list<string> $headers
     * @param array<string, mixed> $payload
     * @return array<string, mixed>|null
     */
    private function post(string $url, #[\SensitiveParameter] array $headers, array $payload): ?array
    {
        // Tdarr expects the body wrapped as { "data": ... }, and HttpClient JSON-encodes it.
        // The one line about a failed request is written below, so the HTTP client logs none.
        $response = $this->httpClient->post($url, $headers, ['data' => $payload], [
            'connect_timeout' => 3,
            'timeout'         => 8,
            'log_failure'     => false,
        ]);

        $body = $response['body'];
        if ($body === '') {
            // The line redacts the address and the key, as ConnectionFailure::lineFor() does.
            $line = ConnectionFailure::lineFor($response, 'Tdarr', 'POST', $url, $headers);
            $this->logger->notice($line, LogCategory::forClass(self::class));
            return null;
        }

        $decoded = Json::decodeValue($body, $jsonError);
        if ($jsonError !== null) {
            $this->logger->error('TdarrProcessor: response decode failed: ' . $jsonError);
            return null;
        }

        if ($response['status'] >= 400) {
            $msg = is_array($decoded) && isset($decoded['message']) ? Cast::toString($decoded['message']) : 'HTTP error';
            $this->logger->debug('TdarrProcessor: HTTP ' . $response['status'] . ' for ' . UrlRedactor::redact($url) . ' - ' . $msg);
            return null;
        }

        /** @var array<string, mixed> $decoded */
        return is_array($decoded) ? $decoded : null;
    }
}
