<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Clients;

use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionTypeCatalog;
use App\Connections\Servarr\Models\ServarrContext;
use App\Core\Cache\LruMemoryCache;
use App\Core\Http\HttpClient;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Net\UrlRedactor;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Library\Scanner\FolderIdParser;

/**
 * Looks up series and movies by their TVDB or TMDB id, then their folder IMDb id.
 * Results are cached in a bounded {@see LruMemoryCache} keyed by base URL, endpoint,
 * primary external id and folder IMDb id. A 13,800-title walk never holds every record at once.
 *
 * Endpoint: GET /{endpoint}/lookup?term={idType}:{externalId}
 * Examples: GET /series/lookup?term=tvdb:12345 and GET /movie/lookup?term=tmdb:67890
 * {@see getCatalogItem()} completes a held record with GET /{endpoint}/{id} where the type
 * declares it.
 */
class ServarrLookupClient extends AbstractServarrClient
{
    /** @var LruMemoryCache<array<int, array<string, mixed>>> key = baseUrl_endpoint_externalId_imdbId */
    private readonly LruMemoryCache $cache;

    public function __construct(
        LoggerInterface            $logger,
        HttpClient                 $httpClient,
        ServarrFetchFailureTracker $fetchFailures,
        private readonly ServarrItemClient $itemClient,
    ) {
        parent::__construct($logger, $httpClient, $fetchFailures);
        $this->cache = new LruMemoryCache(SettingsRegistry::SERVARR_ITEM_RESPONSE_CACHE_ENTRIES);
    }

    /**
     * Returns the internal Servarr id for the item, or null when not found or on error.
     *
     * @phpstan-impure
     */
    public function lookupItemId(ServarrContext $context, string $externalId): ?int
    {
        $result = $this->fetchLookupResult($context, $externalId);
        if ($result === null) {
            return null;
        }

        if (empty($result) || !isset($result[0]['id'])) {
            $this->logger->info(
                self::serverName($context) . ' has no ' . LogText::name($context->getEntityLabel()) . ' with '
                . self::idLabel(self::lookupIdType($context, $externalId)) . ' ID ' . $externalId . '.',
            );
            return null;
        }

        return Cast::toInt($result[0]['id']);
    }

    /**
     * Returns the internal Servarr id for the item, telling a server that did not answer
     * from one that answered without the item. A failure means the request failed and the
     * log holds why. A no-op means the server holds no such item.
     *
     * @return Result<int>
     */
    public function findItemId(ServarrContext $context, string $externalId): Result
    {
        $result = $this->fetchLookupResult($context, $externalId);
        if ($result === null) {
            return Result::runtimeFailure(sprintf(
                '%s did not answer the lookup of %s ID %s. The task log has the error.',
                LogText::name($context->getConnectionName()),
                self::lookupIdType($context, $externalId),
                $externalId,
            ), LogLevel::Warning);
        }

        if ($result === [] || !isset($result[0]['id'])) {
            return Result::noOp(sprintf(
                '%s has no %s with %s ID %s.',
                self::serverName($context),
                LogText::name($context->getEntityLabel()),
                self::idLabel(self::lookupIdType($context, $externalId)),
                $externalId,
            ), LogLevel::Info);
        }

        return Result::successWithInt(Cast::toInt($result[0]['id']));
    }

    /**
     * Returns the first lookup result record, the full object, or null on error or when
     * not found.
     *
     * @param LogLevel $failureLevel the level an answer that is no answer logs at
     * @return array<string, mixed>|null
     */
    public function getLookupItem(ServarrContext $context, string $externalId, LogLevel $failureLevel = LogLevel::Error): ?array
    {
        $result = $this->fetchLookupResult($context, $externalId, $failureLevel);

        if ($result === null || empty($result) || !isset($result[0]) || !is_array($result[0])) {
            return null;
        }

        return $result[0];
    }

    /**
     * The first lookup record for an external id, telling a server that did not answer from
     * one that found nothing. A failure means the request failed and the log holds why. A
     * no-op means the lookup answered no record.
     *
     * @return Result<array<string, mixed>>
     */
    public function findLookupItem(ServarrContext $context, string $externalId): Result
    {
        $result = $this->fetchLookupResult($context, $externalId);
        if ($result === null) {
            return Result::runtimeFailure(sprintf(
                '%s did not answer the lookup of %s ID %s. The task log has the error.',
                self::serverName($context),
                self::lookupIdType($context, $externalId),
                $externalId,
            ), LogLevel::Warning);
        }
        if (!isset($result[0]) || !is_array($result[0])) {
            return Result::noOp(sprintf('%s found nothing for %s ID %s.', self::serverName($context), self::lookupIdType($context, $externalId), $externalId), LogLevel::Debug);
        }

        return Result::successWithArray($result[0]);
    }

    /**
     * The item the server holds under an external id, or null when the server did not answer or
     * holds no such item.
     *
     * Sonarr and Radarr answer a lookup from their metadata service, also for a series or movie
     * they do not hold, and such a record carries no internal id, so it is no item of theirs.
     *
     * Where the type declares {@see \App\Connections\Servarr\Models\ServarrTypeMeta::$lookupOmitsLibraryFields},
     * the item is read again by its internal id, because Sonarr's lookup
     * answers a held series without its alternate titles. The filtered library route,
     * GET /series?tvdbId=, answers them too but costs about 8 s per call on a 12,000-series
     * library, against about 0.05 s for GET /series/{id}.
     *
     * A failed read by id returns null, which the shared failure tracker has counted, rather
     * than the lookup record, so a silent server never stores a series without its titles.
     *
     * A scan that counts its unanswered lookups into one warning passes a lower `$failureLevel`.
     *
     * @return array<string, mixed>|null
     * @phpstan-impure
     */
    public function getCatalogItem(ServarrContext $context, string $externalId, LogLevel $failureLevel = LogLevel::Error): ?array
    {
        $record = $this->getLookupItem($context, $externalId, $failureLevel);
        $itemId = Cast::toInt($record['id'] ?? 0);
        if ($record === null || $itemId <= 0) {
            return null;
        }

        return $context->getMeta()->lookupOmitsLibraryFields ? $this->itemClient->getItem($context, $itemId) : $record;
    }

    /**
     * Drops every cached answer. A sync pass starts with it, because the cache lives as long as
     * the process, and an item may have been added to the server or deleted there since.
     */
    public function clearCache(): void
    {
        $this->cache->clear();
    }

    /** Sonarr 4, Sonarr 5 and Radarr accept IMDb ids with the same lookup route. */
    private static function lookupIdType(ServarrContext $context, string $externalId): string
    {
        return !$context->isLidarr() && str_starts_with($externalId, 'tt') ? 'imdb' : $context->getIdType();
    }

    /** The connection's name, or the app's name for a context built without one. */
    private static function serverName(ServarrContext $context): string
    {
        $name = $context->getConnectionName();

        return $name !== '' ? $name : ConnectionTypeCatalog::label($context->getType());
    }

    /** The name a log line gives an external id, such as TVDB or MusicBrainz. */
    public static function idLabel(string $idType): string
    {
        return $idType === 'musicbrainz' ? 'MusicBrainz' : strtoupper($idType);
    }

    /**
     * The lookup list for an external id, cached under that id. An unheld first record that
     * carries a different external id is the provider's replacement for a retired id, so the
     * list is fetched once more by the replacement, and a held answer there wins.
     *
     * @return array<int, array<string, mixed>>|null  null on HTTP/parse error, [] if not found
     */
    private function fetchLookupResult(ServarrContext $context, string $externalId, LogLevel $failureLevel = LogLevel::Error): ?array
    {
        $imdbId = $context->isLidarr() ? null : FolderIdParser::parse($context->getTitlePath())['imdb'];
        $cacheKey = $context->getBaseUrl() . '_' . $context->getEndpoint() . '_' . $externalId . '_' . ($imdbId ?? '');

        $cached = $this->cache->get($cacheKey);
        if ($cached !== null) {
            $this->logger->debug(sprintf('fetchLookupResult: cache hit for %s/%s', $context->getEndpoint(), $externalId), LogCategory::forClass(self::class));
            return $cached;
        }

        $result = $this->requestLookup($context, $externalId, $failureLevel);
        if ($result === null) {
            return null;
        }

        $result = $this->followReplacement($context, $externalId, $result, $failureLevel);
        if (!isset($result[0]['id']) && $imdbId !== null && $imdbId !== $externalId) {
            $imdbResult = $this->requestLookup($context, $imdbId, $failureLevel);
            if ($imdbResult === null) {
                return null;
            }
            if (isset($imdbResult[0]['id'])) {
                $result = $imdbResult;
            }
        }
        $this->cache->put($cacheKey, $result);
        $this->logger->debug(sprintf(
            'fetchLookupResult: cached %s for %s/%s (internal id=%s)',
            CountFormatter::withNoun(count($result), 'result', 'results'),
            $context->getEndpoint(),
            $externalId,
            Cast::toString($result[0]['id'] ?? 'n/a'),
        ), LogCategory::forClass(self::class));
        return $result;
    }

    /**
     * @return array<int, array<string, mixed>>|null  null on HTTP/parse error
     */
    private function requestLookup(ServarrContext $context, string $externalId, LogLevel $failureLevel = LogLevel::Error): ?array
    {
        $idType = self::lookupIdType($context, $externalId);
        $url = $context->getApiPrefix() . '/' . $context->getEndpoint() . '/lookup?term='
            . $idType . ':' . $externalId;

        $this->logger->debug(sprintf('requestLookup: GET %s', UrlRedactor::redact($url)), LogCategory::forClass(self::class));
        // The manager asks its metadata service before it answers a lookup, so the read keeps the
        // limit of any request rather than the read limit of a title it already holds.
        $lookupResult = $this->getJsonList($context, $url, 'Error looking up ' . $idType . ' ID ' . $externalId, $failureLevel, SettingsRegistry::HTTP_TIMEOUT_SECONDS);
        if ($lookupResult === null) {
            return null;
        }

        /** @var array<int, array<string, mixed>> $result */
        $result = $lookupResult;
        return $result;
    }

    /**
     * The lookup by the replacement id when `$result` names one and the server holds it, and
     * `$result` otherwise.
     *
     * @param array<int, array<string, mixed>> $result
     * @return array<int, array<string, mixed>>
     */
    private function followReplacement(ServarrContext $context, string $externalId, array $result, LogLevel $failureLevel = LogLevel::Error): array
    {
        $replacementId = $this->replacementIdOf($context, $externalId, $result);
        if ($replacementId === null) {
            return $result;
        }

        $replaced = $this->requestLookup($context, $replacementId, $failureLevel);
        if ($replaced === null || !isset($replaced[0]['id'])) {
            return $result;
        }

        $this->logger->info(sprintf(
            '%s ID %s now belongs to %s ID %s, which %s holds as %s ID %s. The title folder still names the old ID.',
            self::lookupIdType($context, $externalId),
            $externalId,
            self::lookupIdType($context, $externalId),
            $replacementId,
            LogText::name($context->getConnectionName()),
            LogText::name($context->getEntityLabel()),
            Cast::toString($replaced[0]['id']),
        ), LogCategory::forClass(self::class));
        return $replaced;
    }

    /**
     * The external id an unheld first record carries when it differs from the one asked for,
     * or null. A held record, a type with no external id field, a missing id and the same id
     * in other letter case are all null.
     *
     * @param array<int, array<string, mixed>> $result
     */
    private function replacementIdOf(ServarrContext $context, string $externalId, array $result): ?string
    {
        $field = self::lookupIdType($context, $externalId) === 'imdb' ? 'imdbId' : $context->getMeta()->externalIdField;
        $first = $result[0] ?? null;
        if ($field === '' || !is_array($first) || isset($first['id'])) {
            return null;
        }

        $carried = Cast::toString($first[$field] ?? '');
        if ($carried === '' || $carried === '0' || strcasecmp($carried, $externalId) === 0) {
            return null;
        }

        return $carried;
    }
}
