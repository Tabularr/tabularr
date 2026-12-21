<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Clients;

use App\Connections\Servarr\Models\ServarrCatalog;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Core\Logging\LogCategory;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\JsonArrayStream;
use App\Core\Utils\PathNormalizer;

/**
 * Fetches every series or movie record from Sonarr or Radarr in one bulk API call.
 *
 * Sonarr answers GET /api/v3/series and Radarr GET /api/v3/movie, and each item has a `path`
 * field that matches media_titles.title_path.
 *
 * Results are cached in memory per (type, baseUrl), so the endpoint is called once per run.
 * The catalog is one entry per title held for the whole run. Each item is projected down to
 * {@see ServarrContext::getItemKeys()} at ingest, because a Radarr record carries its full
 * `movieFile` with mediaInfo and its `images`, neither of which this app reads whole. The projection is then held as JSON text in a {@see ServarrCatalog}, because its
 * nested arrays cost about five times their text. A field the type meta does not declare is
 * absent here rather than merely unused, so declare it there before reading it.
 */
class ServarrBulkClient extends AbstractServarrClient
{
    /** @var array<string, ServarrCatalog> keyed by type and baseUrl */
    private array $cache = [];

    /**
     * Returns all items from the bulk endpoint indexed by the key of their `path` field.
     *
     * The key is {@see PathNormalizer::servicePathKey()}, so a caller looks a path up under
     * the same key.
     */
    public function getAllItemsByPath(ServarrContext $context): ServarrCatalog
    {
        $cacheKey = $context->getType() . '|' . $context->getBaseUrl();

        if (isset($this->cache[$cacheKey])) {
            return $this->cache[$cacheKey];
        }

        $url = $context->getApiPrefix() . '/' . $context->getEndpoint();
        $errorContext = 'Error fetching bulk ' . $context->getType() . ' items';
        $handle = $this->getJsonBodyStream($context, $url, $errorContext);
        if ($handle === null) {
            return $this->cache[$cacheKey] = new ServarrCatalog();
        }

        // Decoding runs element by element, straight off the response stream; see
        // {@see JsonArrayStream}. Two library-sized allocations otherwise sit side by side
        // here: the raw body, 165.9 MB from a production Radarr, and the decoded array.
        // Decoding one element at a time removes the second and reading from a stream removes
        // the first, leaving the projected catalog the caller asked for. Measured at 389.9 MB
        // against 223.9 MB for a 37,000-movie catalog.
        $catalog = new ServarrCatalog();
        $unencodable = 0;
        $stream = new JsonArrayStream();
        foreach ($stream->elements($handle) as $item) {
            if (!is_array($item)) {
                continue;
            }
            $pathValue = $item['path'] ?? '';
            $rawPath = is_scalar($pathValue) ? (string) $pathValue : '';
            // A record without a folder, or without an ID of the service's own, is no item the
            // service holds, as a record it only looked up is none, so a title is never matched to
            // one and its row never lacks that ID.
            if ($rawPath === '' || Cast::toInt($item['id'] ?? 0) < 1) {
                continue;
            }
            /** @var array<string, mixed> $item */
            if (!$catalog->add(PathNormalizer::servicePathKey($rawPath), $this->projectItem($context, $item))) {
                $unencodable++;
            }
        }
        fclose($handle);

        if ($stream->getError() !== null) {
            // The contract of getJsonArray() holds: a malformed response is logged once,
            // counted on the shared failure tracker and flattened to an empty cached catalog. It
            // covers a top-level error object too, which a whole-body decode passes through
            // an is_array() check and maps to zero items.
            $this->logger->error($errorContext . ': ' . $stream->getError());
            $this->fetchFailures->recordFailure();
            return $this->cache[$cacheKey] = new ServarrCatalog();
        }

        if ($unencodable > 0) {
            $this->logger->warning(sprintf(
                '%s: %s could not be encoded and are left out of the catalog.',
                $errorContext,
                CountFormatter::withNoun($unencodable, 'item', 'items'),
            ), LogCategory::forClass(self::class));
        }

        // The memory reading is attached, because this catalog is the largest allocation a
        // sync holds, 61 MB for a 39,000-movie Radarr, and it loads in the middle of a phase.
        // When a scan dies of memory exhaustion this line says how much went here and when.
        $this->logger->debug(sprintf(
            'Loaded %s %s items from bulk endpoint — arena=%.1fMB peak=%.1fMB.',
            CountFormatter::format(count($catalog)),
            $context->getType(),
            memory_get_usage() / 1048576,
            memory_get_peak_usage() / 1048576,
        ), LogCategory::forClass(self::class));

        return $this->cache[$cacheKey] = $catalog;
    }

    /**
     * Clears the in-memory cache, for a test or a long-running process.
     */
    public function clearCache(): void
    {
        $this->cache = [];
    }

    /**
     * Keeps only the keys the app reads off a catalog item, plus the declared
     * sub-projections. An empty `itemKeys`, from a type that has not declared one, keeps the
     * item whole, because dropping everything is a data loss rather than a saving.
     *
     * Three sub-projections run after the top-level intersect: `itemNestedKeys` narrows a list
     * of objects to the object keys that are read, where a dotted key such as
     * `statistics.sizeOnDisk` keeps one field of an object inside each entry, `itemFlattenKeys` replaces a list of
     * objects, or one object, with the single scalar field that is read off each, and
     * `itemJoinKeys` replaces a list with the fields read off each, joined into one string.
     *
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    private function projectItem(ServarrContext $context, array $item): array
    {
        $itemKeys = $context->getItemKeys();
        if ($itemKeys === []) {
            return $item;
        }

        $projected = array_intersect_key($item, array_flip($itemKeys));

        foreach ($context->getItemNestedKeys() as $listKey => $innerKeys) {
            if (!is_array($projected[$listKey] ?? null) || $innerKeys === []) {
                continue;
            }
            $projectedList = [];
            /** @var array<array-key, mixed> $rawList */
            $rawList = $projected[$listKey];
            foreach ($rawList as $index => $entry) {
                $projectedList[$index] = is_array($entry) ? self::projectEntry($entry, $innerKeys) : $entry;
            }
            $projected[$listKey] = $projectedList;
        }

        foreach ($context->getItemFlattenKeys() as $listKey => $valueKey) {
            if (!is_array($projected[$listKey] ?? null)) {
                continue;
            }
            $flattened = [];
            /** @var array<array-key, mixed> $rawList */
            $rawList = $projected[$listKey];
            foreach (array_is_list($rawList) ? $rawList : [$rawList] as $entry) {
                // An already-flat entry passes through, so the shape is stable on either side
                // of a provider change.
                $value = is_array($entry) ? ($entry[$valueKey] ?? null) : $entry;
                if (is_scalar($value) && (string) $value !== '') {
                    $flattened[] = (string) $value;
                }
            }
            $projected[$listKey] = $flattened;
        }

        foreach ($context->getItemJoinKeys() as $listKey => $fieldPaths) {
            if (!is_array($projected[$listKey] ?? null)) {
                continue;
            }
            $joined = [];
            /** @var array<array-key, mixed> $rawList */
            $rawList = $projected[$listKey];
            foreach ($rawList as $entry) {
                if (!is_array($entry)) {
                    continue;
                }
                $joined[] = implode(ServarrTypeMeta::JOINED_FIELD_SEPARATOR, array_map(
                    static fn(string $path): string => self::scalarAt($entry, $path),
                    $fieldPaths,
                ));
            }
            $projected[$listKey] = $joined;
        }

        return $projected;
    }

    /**
     * One list entry narrowed to the keys that are read. A dotted key keeps one field of the object
     * the entry holds under its first part, so the entry keeps that object with only those fields.
     *
     * @param array<array-key, mixed> $entry
     * @param list<string> $keys
     * @return array<array-key, mixed>
     */
    private static function projectEntry(array $entry, array $keys): array
    {
        $kept = [];
        foreach ($keys as $key) {
            $dot = strpos($key, '.');
            $outer = $dot === false ? $key : substr($key, 0, $dot);
            $inner = $dot === false ? null : substr($key, $dot + 1);
            if (!array_key_exists($outer, $entry)) {
                continue;
            }
            if ($inner === null) {
                $kept[$outer] = $entry[$outer];
            } elseif (is_array($entry[$outer]) && array_key_exists($inner, $entry[$outer])) {
                $object = is_array($kept[$outer] ?? null) ? $kept[$outer] : [];
                $object[$inner] = $entry[$outer][$inner];
                $kept[$outer] = $object;
            }
        }

        return $kept;
    }

    /**
     * The scalar at a dotted path inside one list entry, or an empty string.
     *
     * @param array<array-key, mixed> $entry
     */
    private static function scalarAt(array $entry, string $path): string
    {
        $value = $entry;
        foreach (explode('.', $path) as $key) {
            if (!is_array($value) || !array_key_exists($key, $value)) {
                return '';
            }
            $value = $value[$key];
        }

        return is_scalar($value) ? str_replace(ServarrTypeMeta::JOINED_FIELD_SEPARATOR, ' ', (string) $value) : '';
    }
}
