<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Clients;

use App\Config\SettingsRegistry;
use App\Connections\Servarr\Models\ServarrApiFile;
use App\Connections\Servarr\Models\ServarrContext;
use App\Core\Cache\LruMemoryCache;
use App\Core\Http\HttpClient;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;

/**
 * Fetches Servarr file records for an item id, through Sonarr's
 * GET /episodefile?seriesId={titleId} or Radarr's GET /moviefile?movieId={titleId}.
 *
 * Results are cached in memory per Servarr type, base URL and item id, in a
 * {@see LruMemoryCache} holding {@see SettingsRegistry::SERVARR_ITEM_RESPONSE_CACHE_ENTRIES}
 * items. That is enough for the repeat asks of one title's processing and bounded, so a
 * library-wide walk of about 384,000 file records cannot accumulate the whole catalog in
 * memory.
 */
class ServarrFilesClient extends AbstractServarrClient
{
    /** @var LruMemoryCache<array<int, ServarrApiFile>> */
    private readonly LruMemoryCache $cache;

    /** @var array<string, true> Field-drift signatures already reported this process. */
    private array $reportedFieldDrift = [];

    public function __construct(
        LoggerInterface             $logger,
        HttpClient                  $httpClient,
        ServarrFetchFailureTracker  $fetchFailures,
    ) {
        parent::__construct($logger, $httpClient, $fetchFailures);
        $this->cache = new LruMemoryCache(SettingsRegistry::SERVARR_ITEM_RESPONSE_CACHE_ENTRIES);
    }

    /**
     * Returns file models for a Sonarr series or Radarr movie.
     *
     * @return array<int, ServarrApiFile>
     */
    public function getFiles(ServarrContext $context, int $itemId): array
    {
        $cacheKey = $this->buildCacheKey($context, $itemId);
        $cached = $this->cache->get($cacheKey);
        if ($cached !== null) {
            $this->logger->debug('getFiles: cache hit itemId=' . $itemId, LogCategory::forClass(self::class));
            return $cached;
        }

        $this->logger->debug('getFiles: fetching itemId=' . $itemId . ' type=' . $context->getType(), LogCategory::forClass(self::class));

        $url = $this->buildFilesUrl($context, $itemId);
        $files = $this->getJsonList(
            $context,
            $url,
            'Error fetching ' . $context->getFileLabel() . ' files for '
            . $context->getEntityLabel() . ' ID ' . $itemId,
        );
        if ($files === null) {
            return [];
        }

        $result = $this->hydrateFiles($context, $files);
        unset($files);

        $this->cache->put($cacheKey, $result);
        return $result;
    }

    /**
     * Hydrates fetched file rows and reports field drift without caching or making a request.
     * @param array<mixed> $files
     * @return list<ServarrApiFile>
     */
    public function hydrateFiles(ServarrContext $context, array $files): array
    {
        $result = [];
        foreach ($files as $fileData) {
            if (!is_array($fileData)) {
                continue;
            }
            $unknownKeys = array_diff(array_keys($fileData), $this->getExpectedFileKeys($context));
            if ($unknownKeys !== []) {
                // API shape drift is reported and the file is ingested anyway. hydrateFile()
                // reads only the keys it knows, so an added field is inert, and skipping the
                // record is not: an upgrade that adds one field adds it to every file, so a
                // `continue` here turns a cosmetic drift into a total file-sync outage for
                // every title on that server. Drift is reported once per connection and
                // field-set, so a 300k-file walk cannot flood the log with the same line.
                $this->reportFieldDrift($context, $unknownKeys);
            }
            /** @var array<string, mixed> $fileData */
            $result[] = $this->hydrateFile($context, $fileData);
        }

        return $result;
    }

    /**
     * The file paths for the item. Sonarr uses relative paths and Radarr full absolute ones.
     *
     * @return array<string>
     */
    public function getPaths(ServarrContext $context, int $itemId): array
    {
        $this->logger->debug('getPaths: itemId=' . $itemId, LogCategory::forClass(self::class));
        $pathField = $context->getFilePathField();
        $paths = [];

        foreach ($this->getFiles($context, $itemId) as $file) {
            $path = $pathField === 'path' ? $file->path : $file->relativePath;
            if ($path !== '') {
                $paths[] = $path;
            }
        }

        return $paths;
    }

    public function invalidate(ServarrContext $context, int $itemId): void
    {
        $this->cache->forget($this->buildCacheKey($context, $itemId));
    }

    /** Fetches fresh file records for an edit without reading the item cache.
     * @param list<int> $ids
     * @return Result<list<ServarrApiFile>>
     */
    public function getFilesByIds(ServarrContext $context, array $ids): Result
    {
        $files = [];
        foreach (array_chunk(array_values(array_unique($ids)), 100) as $chunk) {
            $parameter = $context->getFileEditorIdField();
            $query = implode('&', array_map(static fn(int $id): string => $parameter . '=' . $id, $chunk));
            $data = $this->getJsonList($context, $context->getApiPrefix() . $context->getFileApiPath() . '?' . $query, 'Could not load selected files');
            if ($data === null || !array_is_list($data)) {
                return Result::commandFailure('Files could not be loaded from ' . LogText::name($context->getConnectionName()) . '.');
            }
            array_push($files, ...$this->hydrateFiles($context, $data));
        }
        return Result::successWithArray($files);
    }

    /**
     * Logs an unknown-field set once per type, base URL and field-set. The same drift repeats
     * on every file the server returns, so an unguarded log line is written hundreds of
     * thousands of times in one walk.
     *
     * @param array<int|string, string> $unknownKeys
     */
    private function reportFieldDrift(ServarrContext $context, array $unknownKeys): void
    {
        $fields = array_values($unknownKeys);
        sort($fields);
        $signature = $context->getType() . '|' . $context->getBaseUrl() . '|' . implode(',', $fields);
        if (isset($this->reportedFieldDrift[$signature])) {
            return;
        }
        $this->reportedFieldDrift[$signature] = true;

        $this->logger->warning(self::unknownFieldsLine(
            $context->getType(),
            $context->getBaseUrl(),
            $fields,
        ), LogCategory::forClass(self::class));
    }

    private function buildCacheKey(ServarrContext $context, int $itemId): string
    {
        return $context->getType() . '_' . $context->getBaseUrl() . '_' . $itemId;
    }

    private function buildFilesUrl(ServarrContext $context, int $itemId): string
    {
        return $context->getApiPrefix() . $context->getFileApiPath() . '?' . $context->getIdField() . '=' . $itemId;
    }

    /** @return array<int, string> */
    private function getExpectedFileKeys(ServarrContext $context): array
    {
        return $context->getFileKeys();
    }

    /**
     * The path below the title's folder comes with forward slashes. Sonarr and Radarr on Windows
     * separate its folders with backslashes, and the path has no drive that says so, which a
     * Tabularr on Linux then reads as one file name. What tells the system is the connection.
     *
     * @param array<string, mixed> $data JSON-decoded Servarr file data with validated keys
     */
    private function hydrateFile(ServarrContext $context, array $data): ServarrApiFile
    {
        if ($context->usesWindowsPaths() && is_string($data['relativePath'] ?? null)) {
            $data['relativePath'] = str_replace('\\', '/', $data['relativePath']);
        }

        return ServarrApiFile::fromApiData($data, $context->getIdField());
    }

    /**
     * The warning of the file fields a Servarr app sent that the type metadata does not map.
     *
     * @param list<string> $fields
     */
    private static function unknownFieldsLine(string $type, string $baseUrl, array $fields): string
    {
        return sprintf(
            'Unknown %s %s from %s: %s. The files are ingested with unmapped fields ignored. %s',
            $type,
            CountFormatter::noun(count($fields), 'file field', 'file fields'),
            $baseUrl,
            implode(', ', $fields),
            CountFormatter::noun(count($fields), 'Add that field to the type metadata to store it.', 'Add those fields to the type metadata to store them.'),
        );
    }
}
