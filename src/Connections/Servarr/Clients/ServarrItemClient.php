<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Clients;

use App\Config\SettingsRegistry;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrItemWrite;
use App\Connections\Servarr\Models\ServarrValidationError;
use App\Core\Cache\LruMemoryCache;
use App\Core\Http\HttpClient;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Net\UrlRedactor;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;

/**
 * Fetches the full item record for a Sonarr series or a Radarr movie by its internal Servarr
 * id. Results are cached in a bounded {@see LruMemoryCache}, sized for the repeat asks of one
 * item's processing rather than for a library-wide walk.
 *
 * The endpoints are GET, PUT and DELETE /{endpoint}/{id}, such as GET /series/123 or
 * PUT /movie/456. {@see putItem()} is the one sender of a whole item record.
 */
class ServarrItemClient extends AbstractServarrClient
{
    /** @var LruMemoryCache<array<string, mixed>> */
    private readonly LruMemoryCache $cache;

    public function __construct(
        LoggerInterface            $logger,
        HttpClient                 $httpClient,
        ServarrFetchFailureTracker $fetchFailures,
    ) {
        parent::__construct($logger, $httpClient, $fetchFailures);
        $this->cache = new LruMemoryCache(SettingsRegistry::SERVARR_ITEM_RESPONSE_CACHE_ENTRIES);
    }

    /**
     * The full item record, or null on an HTTP or parse error.
     *
     * @return array<string, mixed>|null
     */
    public function getItem(ServarrContext $context, int $itemId): ?array
    {
        $cacheKey = $context->getBaseUrl() . '_' . $itemId;

        $cached = $this->cache->get($cacheKey);
        if ($cached !== null) {
            $this->logger->debug(sprintf('getItem: cache hit for %s ID %d', $context->getEndpoint(), $itemId), LogCategory::forClass(self::class));
            return $cached;
        }

        $url = $context->getApiPrefix() . '/' . $context->getEndpoint() . '/' . $itemId;
        $this->logger->debug(sprintf('getItem: cache miss — GET %s', UrlRedactor::redact($url)), LogCategory::forClass(self::class));
        $item = $this->getJsonArray($context, $url, 'Error fetching ' . $context->getEndpoint() . ' details for ID ' . $itemId);
        if ($item === null) {
            return null;
        }

        /** @var array<string, mixed> $itemArray */
        $itemArray = (array) $item;
        $this->cache->put($cacheKey, $itemArray);
        $this->logger->debug(sprintf('getItem: fetched and cached %s ID %d (title="%s")', $context->getEndpoint(), $itemId, Cast::toString($itemArray['title'] ?? 'unknown')), LogCategory::forClass(self::class));
        return $itemArray;
    }

    /**
     * The item as the app holds it now, read past the cache, where an item the app no longer
     * holds is a failure like any other unanswered read.
     *
     * @return Result<array<string, mixed>>
     */
    public function fetchItem(ServarrContext $context, int $itemId): Result
    {
        $read = $this->findItem($context, $itemId);

        return $read->isNoOp() ? Result::dependencyFailure($read->getMessage())->withCategory(LogCategory::forClass(self::class)) : $read;
    }

    /**
     * The item as the app holds it now, read past the cache. The answer replaces the cached
     * entry, so a later {@see getItem()} sees it too. Only an HTTP 404 is a no-op, which
     * tells a removed item from a request that went unanswered, and only from an app that
     * {@see answersAsItself()}.
     *
     * @return Result<array<string, mixed>>
     */
    public function findItem(ServarrContext $context, int $itemId): Result
    {
        $this->invalidate($context, $itemId);
        $url = $context->getApiPrefix() . '/' . $context->getEndpoint() . '/' . $itemId;
        $headers = ['X-Api-Key: ' . $context->getApiKey()];
        $label = $context->getEntityLabel() . ' ' . $itemId;
        $this->logger->debug('findItem: GET ' . UrlRedactor::redact($url), LogCategory::forClass(self::class));
        $response = $this->httpClient->get($url, $headers, ['max_bytes' => SettingsRegistry::SERVARR_RESPONSE_MAX_BYTES]);
        if ($response['status'] === 404 && $this->answersAsItself($context)) {
            return Result::noOp(LogText::name($context->getConnectionName()) . ' no longer holds ' . LogText::name($label) . '.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        }
        if ($response['status'] === 404) {
            $this->fetchFailures->recordFailure();
            return Result::dependencyFailure(self::unconfirmed($context, $label))->withCategory(LogCategory::forClass(self::class));
        }
        if (!$response['ok']) {
            $this->fetchFailures->recordFailure();
            $detail = UrlRedactor::redactHttpMessage($response['error'] ?? ('HTTP ' . $response['status']), $url, $headers);
            return Result::dependencyFailure(LogText::name($context->getConnectionName()) . ' did not answer ' . LogText::name($label) . ': ' . $detail)
                ->withCategory(LogCategory::forClass(self::class));
        }

        $item = Json::decodeValue($response['body'], $error);
        if ($error !== null || !is_array($item) || array_is_list($item) || Cast::toInt($item['id'] ?? 0) !== $itemId) {
            $this->fetchFailures->recordFailure();
            return Result::dependencyFailure(LogText::name($context->getConnectionName()) . ' did not answer ' . LogText::name($label) . ' with its record: ' . ($error ?? 'unexpected record'))
                ->withCategory(LogCategory::forClass(self::class));
        }
        /** @var array<string, mixed> $item */
        $this->cache->put($context->getBaseUrl() . '_' . $itemId, $item);

        return Result::successWithArray($item, 'Read ' . LogText::name($label) . '.', LogLevel::Debug);
    }

    /**
     * Many items as the app holds them now, read past the cache with several requests in flight,
     * for a caller that sends a write to each id and has to know first what the id names.
     *
     * A record is believed only when it carries the id that was asked for. `false` is an item the
     * app no longer holds, which only a 404 from an app that {@see answersAsItself()} says, and
     * `null` is a read that went unanswered, so the caller sends nothing to either.
     *
     * @param list<int> $itemIds
     * @return array<int, array<string, mixed>|false|null> by item id
     */
    public function readItems(ServarrContext $context, array $itemIds): array
    {
        $urls = [];
        foreach ($itemIds as $itemId) {
            $urls[$itemId] = $context->getApiPrefix() . '/' . $context->getEndpoint() . '/' . $itemId;
        }
        if ($urls === []) {
            return [];
        }
        $responses = $this->httpClient->getConcurrent($urls, ['X-Api-Key: ' . $context->getApiKey()], ['max_bytes' => SettingsRegistry::SERVARR_RESPONSE_MAX_BYTES]);

        $items = [];
        foreach ($urls as $itemId => $url) {
            $response = $responses[$itemId] ?? null;
            $this->invalidate($context, $itemId);
            if ($response !== null && $response['status'] === 404 && $this->answersAsItself($context)) {
                $items[$itemId] = false;
                continue;
            }
            $record = $response !== null && $response['ok'] ? Json::decodeValue($response['body'], $error) : null;
            if (!is_array($record) || array_is_list($record) || Cast::toInt($record['id'] ?? 0) !== $itemId) {
                $this->fetchFailures->recordFailure();
                $items[$itemId] = null;
                continue;
            }
            /** @var array<string, mixed> $record */
            $items[$itemId] = $record;
        }

        return $items;
    }

    /**
     * Sends the whole record through `PUT /{endpoint}/{id}?moveFiles=…` and drops the cached
     * entry once the app accepts it.
     *
     * A `400` is a success carrying the refused fields, because the app stored nothing and the
     * caller reports them. Any other error status, or no answer, is a failure.
     *
     * @param array<string, mixed> $record
     * @param ?string $apiVersion The write's API version, or null for the context's version.
     * @return Result<ServarrItemWrite>
     */
    public function putItem(ServarrContext $context, int $itemId, array $record, bool $moveFiles = false, ?string $apiVersion = null): Result
    {
        $prefix = $apiVersion === null ? $context->getApiPrefix() : $context->getBaseUrl() . '/api/' . $apiVersion;
        $url = $prefix . '/' . $context->getEndpoint() . '/' . $itemId
            . '?moveFiles=' . ($moveFiles ? 'true' : 'false');
        $headers = ['X-Api-Key: ' . $context->getApiKey()];
        $this->logger->debug(sprintf('putItem: PUT %s', UrlRedactor::redact($url)), LogCategory::forClass(self::class));

        $response = $this->httpClient->put($url, $headers, $record);
        if ($response['status'] === 400) {
            $refusal = self::firstLine($response['body'], $url, $headers);

            return Result::successWithObject(
                ServarrItemWrite::rejected(
                    ServarrValidationError::listFromBody($response['body']),
                    $refusal === '' ? 'HTTP 400' : $refusal,
                ),
                sprintf('%s refused the %s %d update: %s', LogText::name($context->getConnectionName()), $context->getEndpoint(), $itemId, $refusal),
                LogLevel::Notice,
            )->withCategory(LogCategory::forClass(self::class));
        }
        if (!$response['ok']) {
            $this->fetchFailures->recordFailure();
            $detail = $response['error'] !== null && $response['status'] === 0
                ? UrlRedactor::redactHttpMessage($response['error'], $url, $headers)
                : self::firstLine($response['body'], $url, $headers);

            return Result::commandFailure(sprintf(
                '%s did not accept the %s %d update (HTTP %d): %s',
                LogText::name($context->getConnectionName()),
                $context->getEndpoint(),
                $itemId,
                $response['status'],
                $detail,
            ))->withCategory(LogCategory::forClass(self::class));
        }

        // The record changed, so the cached copy is stale.
        $this->invalidate($context, $itemId);

        $answered = Json::decodeArrayOrEmpty($response['body']);
        /** @var array<string, mixed> $body */
        $body = array_is_list($answered) ? [] : $answered;

        return Result::successWithObject(
            ServarrItemWrite::accepted($body),
            'Updated ' . $context->getEndpoint() . ' ' . $itemId . '.',
            LogLevel::Debug,
        );
    }

    /**
     * Removes the series or movie from Sonarr or Radarr entirely, through
     * DELETE /{endpoint}/{id}?deleteFiles=…&{exclusionParam}=….
     *
     * `$addExclusion` is what prevents a re-download. A bare delete leaves the title eligible
     * for any import list the user follows, so the next list sync re-adds it and the grab
     * starts over. The exclusion makes the removal stick, which is the point of the caller's
     * option.
     *
     * The exclusion parameter is spelled differently per product and comes from
     * {@see \App\Connections\Servarr\Models\ServarrTypeMeta::$deleteExclusionParam}: `addImportExclusion`
     * on Radarr and `addImportListExclusion` on Sonarr. Hard-coding either name disarms the
     * option on the other, because the delete still answers 200 and no exclusion is created.
     *
     * `$deleteFiles` defaults to false and every caller in this app leaves it there. The app
     * owns its own trash; see {@see \App\Library\Cleanup\TrashFileMover}. Asking Servarr
     * to delete the files as well races that move and puts the same files through a second,
     * unrecoverable deletion.
     *
     * Returns true on a 2xx, and on a 404 from an app that {@see answersAsItself()}, because
     * an id the instance does not have is an id already gone, which is the state the caller
     * wanted. Anything else is false, and a caller that promised the user the title will not
     * come back treats that as fatal to its own work rather than as a warning.
     */
    public function deleteItem(
        ServarrContext $context,
        int            $itemId,
        bool           $addExclusion = true,
        bool           $deleteFiles = false,
    ): bool {
        $exclusionParam = $context->getMeta()->deleteExclusionParam;

        $url = $context->getApiPrefix() . '/' . $context->getEndpoint() . '/' . $itemId
            . '?deleteFiles=' . ($deleteFiles ? 'true' : 'false')
            . '&' . $exclusionParam . '=' . ($addExclusion ? 'true' : 'false');

        $this->logger->debug(sprintf(
            'deleteItem: DELETE %s (%s=%s)',
            UrlRedactor::redact($url),
            $exclusionParam,
            $addExclusion ? 'true' : 'false',
        ), LogCategory::forClass(self::class));

        $response = $this->httpClient->request('DELETE', $url, ['X-Api-Key: ' . $context->getApiKey()]);

        // A 404 says nothing of the item where the address does not answer as the app.
        if (!$response['ok'] && $response['status'] === 404 && !$this->answersAsItself($context)) {
            $this->logger->error(self::unconfirmed($context, $context->getEntityLabel() . ' ' . $itemId), LogCategory::forClass(self::class));
            $this->fetchFailures->recordFailure();

            return false;
        }
        // A 404 means the instance has no such id, which counts as done rather than as a
        // failure, because the caller's goal is that the title is not in Servarr and it
        // already is not. Without this, a delete-title run that removed the title and then
        // failed on a locked file cannot be re-run: the second attempt 404s and the task
        // refuses to move anything, leaving the files stranded until an unrelated sync clears
        // the stale id.
        if (!$response['ok'] && $response['status'] === 404) {
            $this->logger->debug(sprintf(
                '%s ID %d is already absent from %s (HTTP 404) — nothing to delete.',
                ucfirst($context->getEndpoint()),
                $itemId,
                $context->getType(),
            ));
            $this->invalidate($context, $itemId);

            return true;
        }

        if (!$response['ok']) {
            $this->logger->error(sprintf(
                'Failed to delete %s ID %d from %s (HTTP %d): %s',
                $context->getEndpoint(),
                $itemId,
                $context->getType(),
                $response['status'],
                $response['body'],
            ));
            $this->fetchFailures->recordFailure();
            return false;
        }

        // The item is gone, so a cached copy of it is stale.
        $this->invalidate($context, $itemId);

        $this->logger->debug(sprintf(
            'Removed %s ID %d from %s%s.',
            $context->getEndpoint(),
            $itemId,
            $context->getType(),
            $addExclusion ? ' and added an import-list exclusion' : '',
        ));

        return true;
    }

    /**
     * Drops the cached entry for an item, such as after a PUT that mutates it.
     */
    public function invalidate(ServarrContext $context, int $itemId): void
    {
        $cacheKey = $context->getBaseUrl() . '_' . $itemId;
        $this->logger->debug(sprintf('invalidate: clearing cache for %s ID %d', $context->getEndpoint(), $itemId), LogCategory::forClass(self::class));
        $this->cache->forget($cacheKey);
    }
}
