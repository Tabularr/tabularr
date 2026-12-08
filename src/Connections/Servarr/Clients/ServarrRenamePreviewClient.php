<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Clients;

use App\Config\SettingsRegistry;
use App\Connections\Servarr\Models\ServarrContext;
use App\Core\Logging\LogCategory;

/**
 * Fetches Servarr's preview of which files would be renamed for a given item.
 * Results are cached in memory per base URL, id field and item id. Returns null on error
 * so callers can distinguish an HTTP failure from an empty rename list, which means no
 * files need renaming.
 *
 * Endpoint: GET /rename?{idField}={titleId}
 * Examples: GET /rename?seriesId=123 and GET /rename?movieId=456
 */
class ServarrRenamePreviewClient extends AbstractServarrClient
{
    /** @var array<string, array<int, array<string, mixed>>> key = baseUrl_idField_itemId */
    private array $cache = [];

    /**
     * Returns the list of rename candidates, an empty array when nothing needs renaming,
     * or null on an HTTP or parse error.
     *
     * @return array<int, array<string, mixed>>|null
     */
    public function getPreview(ServarrContext $context, int $itemId): ?array
    {
        $cacheKey = $context->getBaseUrl() . '_' . $context->getIdField() . '_' . $itemId;

        if (isset($this->cache[$cacheKey])) {
            $this->logger->debug('getPreview: cache hit itemId=' . $itemId, LogCategory::forClass(self::class));
            return $this->cache[$cacheKey];
        }

        $this->logger->debug('getPreview: fetching itemId=' . $itemId, LogCategory::forClass(self::class));

        $url = $context->getApiPrefix() . '/rename?' . $context->getIdField() . '=' . $itemId;
        // The manager works out the new name of every file of the title before it answers, which
        // took 21 seconds for a series of 243 files on a quarter of a core, so the read keeps the
        // limit of any request rather than the read limit of a title.
        $renameList = $this->getJsonList($context, $url, 'Error fetching rename preview for ID ' . $itemId, timeoutSeconds: SettingsRegistry::HTTP_TIMEOUT_SECONDS);
        if ($renameList === null) {
            return null;
        }

        /** @var array<int, array<string, mixed>> $result */
        $result = $renameList;
        $this->cache[$cacheKey] = $result;
        return $result;
    }

    /**
     * Drops the cached rename preview for an item, such as after a rename command issues.
     */
    public function invalidate(ServarrContext $context, int $itemId): void
    {
        unset($this->cache[$context->getBaseUrl() . '_' . $context->getIdField() . '_' . $itemId]);
    }
}
