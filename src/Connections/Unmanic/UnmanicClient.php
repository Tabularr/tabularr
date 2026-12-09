<?php

declare(strict_types=1);

namespace App\Connections\Unmanic;

use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionFailure;
use App\Core\Http\HttpClient;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Net\UrlRedactor;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;

/**
 * Reads Unmanic's API v2 for the files it has in progress and the files waiting in its queue.
 *
 * A worker reports its task's id and a basename only, so the in-progress read asks
 * `/pending/status/get` for the full paths of the tasks the workers hold, and remembers which
 * were busy for the next read, per base URL. The pending list
 * returns only waiting tasks, whatever status filter it is sent. Both shapes were measured on
 * Unmanic 0.4.1 on 2026-10-28.
 */
class UnmanicClient
{
    public const string API = '/unmanic/api/v2';

    private const int MAX_PAGES = 200;

    /** The task statuses of a file on a worker or being copied back over its original. */
    private const array BUSY_STATUSES = ['in_progress', 'processed'];

    /** @var array<string, list<int>> Per base URL, the ids of the tasks the last read found busy. */
    private array $busyTaskIds = [];

    public function __construct(
        private readonly HttpClient      $httpClient,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * The path of every task a worker holds or Unmanic is still copying back, or null when
     * Unmanic did not answer.
     *
     * A worker lets go of a finished task before the post-processor copies the output over the
     * original, and in that copy the task is on no worker and off the pending list. So each
     * read also asks about the tasks the previous read found, and keeps those still
     * `in_progress` or `processed`. Measured on Unmanic 0.4.1 on 2026-10-28.
     *
     * @return list<string>|null
     */
    public function inProgressPaths(string $baseUrl): ?array
    {
        $workers = $this->request('GET', $baseUrl, '/workers/status');
        if (!is_array($workers['workers_status'] ?? null)) {
            return null;
        }

        $ids = [];
        foreach ($workers['workers_status'] as $worker) {
            $task = is_array($worker) ? ($worker['current_task'] ?? null) : null;
            if (is_int($task) || (is_string($task) && ctype_digit($task))) {
                $ids[] = (int) $task;
            }
        }
        $asked = array_values(array_unique([...$ids, ...($this->busyTaskIds[$baseUrl] ?? [])]));
        // The status read refuses an empty id list.
        if ($asked === []) {
            return [];
        }

        $tasks = $this->request('POST', $baseUrl, '/pending/status/get', ['id_list' => $asked]);
        if (!is_array($tasks['results'] ?? null) && $asked !== $ids) {
            // Unmanic answers 500 when none of the ids exists, which is how a remembered task
            // that finished reads, so the workers' own ids are asked alone.
            $tasks = $ids === [] ? ['results' => []] : $this->request('POST', $baseUrl, '/pending/status/get', ['id_list' => $ids]);
        }
        if (!is_array($tasks['results'] ?? null)) {
            return null;
        }

        $busy = [];
        $busyIds = [];
        foreach ($tasks['results'] as $task) {
            // Task ids restart at 1 once the pending table empties, so a remembered id can
            // name a new task that only waits.
            if (is_array($task) && in_array($task['status'] ?? null, self::BUSY_STATUSES, true)) {
                $busy[] = $task;
                $busyIds[] = Cast::toInt($task['id'] ?? 0);
            }
        }
        $this->busyTaskIds[$baseUrl] = array_values(array_filter($busyIds, static fn(int $id): bool => $id > 0));

        return self::paths($busy);
    }

    /**
     * The path of every task waiting in the queue, or null when Unmanic did not answer or the
     * queue ran past the page cap.
     *
     * @return list<string>|null
     */
    public function queuedPaths(string $baseUrl): ?array
    {
        $paths = [];
        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            $data = $this->request('POST', $baseUrl, '/pending/tasks', ['start' => $page * SettingsRegistry::UNMANIC_PAGE_SIZE, 'length' => SettingsRegistry::UNMANIC_PAGE_SIZE]);
            $rows = $data['results'] ?? null;
            if (!is_array($rows) || !array_is_list($rows)) {
                return null;
            }
            array_push($paths, ...self::paths($rows));
            if (count($rows) < SettingsRegistry::UNMANIC_PAGE_SIZE) {
                return $paths;
            }
        }

        // A truncated queue reads as the rest being free, which this read never answers.
        $this->logger->warning(sprintf('UnmanicClient: the pending list exceeded %d pages, so the queue counts as unread.', self::MAX_PAGES));

        return null;
    }

    /**
     * @param array<array-key, mixed> $rows
     * @return list<string>
     */
    private static function paths(array $rows): array
    {
        $paths = [];
        foreach ($rows as $row) {
            $path = is_array($row) ? ($row['abspath'] ?? null) : null;
            if (is_string($path) && $path !== '') {
                $paths[] = $path;
            }
        }

        return $paths;
    }

    /**
     * @param array<string, mixed>|null $body
     * @return array<array-key, mixed>|null
     */
    private function request(string $method, string $baseUrl, string $endpoint, ?array $body = null): ?array
    {
        $url = rtrim($baseUrl, '/') . self::API . $endpoint;
        // The one line about a failed request is written below, so the HTTP client logs none.
        $response = $this->httpClient->request($method, $url, ['Accept: application/json'], $body, [
            'connect_timeout' => 3,
            'timeout'         => 8,
            'log_failure'     => false,
        ]);
        if ($response['body'] === '' || $response['status'] >= 400) {
            // The line redacts the address, as ConnectionFailure::lineFor() does.
            $line = ConnectionFailure::lineFor($response, 'Unmanic', $method, $url);
            $this->logger->notice($line, LogCategory::forClass(self::class));
            return null;
        }

        $decoded = Json::decodeValue($response['body'], $jsonError);
        if ($jsonError !== null || !is_array($decoded)) {
            $this->logger->notice(ConnectionFailure::Unreadable->requestLine('Unmanic', $method, UrlRedactor::redact($url), $jsonError ?? 'the answer was not a JSON object'), LogCategory::forClass(self::class));
            return null;
        }

        return $decoded;
    }
}
