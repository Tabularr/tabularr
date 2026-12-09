<?php

declare(strict_types=1);

namespace App\Connections\FileFlows;

use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionFailure;
use App\Core\Http\HttpClient;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Net\UrlRedactor;
use App\Core\Utils\Json;

/**
 * Reads FileFlows' API for the files it has in progress and the files waiting to be processed.
 *
 * `/api/status` lists each runner's file by its full path. `/api/library-file` pages one status
 * at a time through `skip` and `top`. A waiting file is unprocessed, on hold or outside its
 * library's schedule. The API answers 404 to everything while it is off in Config > API or
 * FileFlows is unlicensed. Both shapes were measured on FileFlows 26.10.9 on 2026-10-28.
 */
class FileFlowsClient
{
    /** FileFlows' `FileStatus` values for Unprocessed, OutOfSchedule and OnHold. */
    private const array WAITING_STATUSES = [0, -1, -3];

    private const int MAX_PAGES = 200;

    public function __construct(
        private readonly HttpClient      $httpClient,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * The path of every file a runner holds, or null when FileFlows did not answer.
     *
     * @return list<string>|null
     */
    public function inProgressPaths(string $baseUrl, #[\SensitiveParameter] string $token): ?array
    {
        $status = $this->get($baseUrl, '/api/status', $token);
        $files = $status['processingFiles'] ?? null;
        if (!is_array($files) || !array_is_list($files)) {
            return null;
        }

        return self::paths($files, 'name');
    }

    /**
     * The path of every file waiting to be processed, or null when FileFlows did not answer or
     * a status ran past the page cap.
     *
     * @return list<string>|null
     */
    public function queuedPaths(string $baseUrl, #[\SensitiveParameter] string $token): ?array
    {
        $paths = [];
        foreach (self::WAITING_STATUSES as $status) {
            $statusPaths = $this->pathsWithStatus($baseUrl, $token, $status);
            if ($statusPaths === null) {
                return null;
            }
            array_push($paths, ...$statusPaths);
        }

        return $paths;
    }

    /** @return list<string>|null */
    private function pathsWithStatus(string $baseUrl, #[\SensitiveParameter] string $token, int $status): ?array
    {
        $paths = [];
        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            $rows = $this->get($baseUrl, '/api/library-file?' . http_build_query([
                'status' => $status,
                'skip'   => $page * SettingsRegistry::FILEFLOWS_PAGE_SIZE,
                'top'    => SettingsRegistry::FILEFLOWS_PAGE_SIZE,
            ]), $token);
            if ($rows === null || !array_is_list($rows)) {
                return null;
            }
            array_push($paths, ...self::paths($rows, 'Name'));
            if (count($rows) < SettingsRegistry::FILEFLOWS_PAGE_SIZE) {
                return $paths;
            }
        }

        // A truncated queue reads as the rest being free, which this read never answers.
        $this->logger->warning(sprintf('FileFlowsClient: the files with status %d exceeded %d pages, so the queue counts as unread.', $status, self::MAX_PAGES));

        return null;
    }

    /**
     * @param array<array-key, mixed> $rows
     * @return list<string>
     */
    private static function paths(array $rows, string $field): array
    {
        $paths = [];
        foreach ($rows as $row) {
            $path = is_array($row) ? ($row[$field] ?? null) : null;
            if (is_string($path) && $path !== '') {
                $paths[] = $path;
            }
        }

        return $paths;
    }

    /** @return array<array-key, mixed>|null */
    private function get(string $baseUrl, string $path, #[\SensitiveParameter] string $token): ?array
    {
        $url = rtrim($baseUrl, '/') . $path;
        $headers = ['Accept: application/json', ...FileFlowsSigner::headersNow('GET', $path, $token)];
        // The one line about a failed request is written below, so the HTTP client logs none.
        $response = $this->httpClient->request('GET', $url, $headers, null, [
            'connect_timeout' => 3,
            'timeout'         => 8,
            'log_failure'     => false,
        ]);
        if ($response['body'] === '' || $response['status'] >= 400) {
            // The line redacts the address and the token, as ConnectionFailure::lineFor() does.
            $line = ConnectionFailure::lineFor($response, 'FileFlows', 'GET', $url, $headers, 'API token');
            $this->logger->notice($line, LogCategory::forClass(self::class));
            return null;
        }

        $decoded = Json::decodeValue($response['body'], $jsonError);
        if ($jsonError !== null || !is_array($decoded)) {
            $this->logger->notice(ConnectionFailure::Unreadable->requestLine('FileFlows', 'GET', UrlRedactor::redact($url), $jsonError ?? 'the answer was not a JSON object', 'API token'), LogCategory::forClass(self::class));
            return null;
        }

        return $decoded;
    }
}
