<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Updates;

use App\Core\Models\LogLevel;
use App\Connections\Registry\ConnectionFailure;
use App\Connections\Servarr\Clients\ServarrItemClient;
use App\Connections\Servarr\Clients\ServarrTagClient;
use App\Connections\Servarr\Models\ServarrContext;
use App\Core\Http\HttpClient;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Net\UrlRedactor;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\Json;
use App\Core\Utils\StringUtils;

class ServarrTagProcessor
{
    public function __construct(
        private readonly LoggerInterface   $logger,
        private readonly HttpClient        $httpClient,
        private readonly StringUtils       $stringUtils,
        private readonly ServarrItemClient $servarrItemClient,
        private readonly ServarrTagClient  $servarrTagClient,
    ) {}

    /** @return Result<bool> */
    public function addTag(ServarrContext $context, int $itemId, string $tag): Result
    {
        $entityType = $context->getEntityLabel();
        $sanitizedTag = $this->stringUtils->toSlug($tag);
        $this->logger->debug(sprintf(
            'addTag: %s ID %d, raw="%s" sanitized="%s"',
            $entityType,
            $itemId,
            $tag,
            $sanitizedTag,
        ), LogCategory::forClass(self::class));

        if ($sanitizedTag === '') {
            $this->logger->warning(sprintf(
                'Tag "%s" was not added to %s %s %d: it has no letter or digit a tag can keep.',
                $tag,
                LogText::name($context->getConnectionName()),
                $entityType,
                $itemId,
            ), LogCategory::forClass(self::class));
            return Result::successWithBool(false, 'The tag has no letter or digit a tag can keep');
        }

        $tagId = $this->ensureTagExists($context, $sanitizedTag);
        if ($tagId === null) {
            $this->logger->debug(sprintf('ensureTagExists returned null for "%s" — aborting addTag.', $sanitizedTag), LogCategory::forClass(self::class));
            return Result::commandFailure('Could not create the locking tag');
        }
        $this->logger->debug(sprintf('Tag "%s" resolved to id=%d.', $sanitizedTag, $tagId), LogCategory::forClass(self::class));

        $item = $this->servarrItemClient->getItem($context, $itemId);
        if ($item === null) {
            $this->logger->debug(sprintf('getItem returned null for %s ID %d — aborting addTag.', $entityType, $itemId), LogCategory::forClass(self::class));
            return Result::commandFailure('Could not read the title from the media manager');
        }
        /** @var array{tags?: array<int>} $item */

        if (!isset($item['tags']) || !is_array($item['tags'])) {
            $item['tags'] = [];
        }

        $this->logger->debug(sprintf(
            'Current tag IDs on %s ID %d: [%s]',
            $entityType,
            $itemId,
            implode(', ', $item['tags']),
        ), LogCategory::forClass(self::class));

        if (in_array($tagId, $item['tags'], true)) {
            $this->logger->debug(
                'Tag "' . $sanitizedTag . '" already exists on '
                . $entityType . ' ID ' . $itemId,
            );
            return Result::successWithBool(false, 'The title already has this tag');
        }

        $item['tags'][] = $tagId;

        $url = $context->getApiPrefix() . '/' . $context->getEndpoint() . '/' . $itemId;
        $this->logger->debug(sprintf('PUT %s — new tag list: [%s]', UrlRedactor::redact($url), implode(', ', $item['tags'])), LogCategory::forClass(self::class));

        $response = $this->httpClient->put(
            $url,
            ['X-Api-Key: ' . $context->getApiKey(), 'Content-Type: application/json'],
            $item,
            ['log_failure' => false],
        );

        if (!$response['ok']) {
            $line = self::failedLine($context, 'PUT', $url, $response);
            $this->logger->error($line, LogCategory::forClass(self::class));

            // The request's failure is the line above, so this Result is a debug line.
            return Result::commandFailure('Could not add the locking tag.', LogLevel::Debug)->withFailureReason(ConnectionFailure::fromResponse($response) ?? ConnectionFailure::Unreadable);
        }

        $this->logger->debug(sprintf('PUT succeeded (HTTP %d).', $response['status'] ?? 0), LogCategory::forClass(self::class));

        // The item's tags just changed, so the cached copy is stale.
        $this->servarrItemClient->invalidate($context, $itemId);

        $dash = '----------------------------';
        $this->logger->debug($dash);
        $this->logger->info(
            'Tag "' . $sanitizedTag . '" added successfully to '
            . $entityType . ' ID ' . $itemId,
        );
        $this->logger->debug($dash);
        return Result::successWithBool(true);
    }

    /**
     * Removes a single tag from the item. No-op if the tag is not present.
     * @return Result<bool>
     */
    public function removeTag(ServarrContext $context, int $itemId, string $tag): Result
    {
        $entityType = $context->getEntityLabel();
        $sanitizedTag = $this->stringUtils->toSlug($tag);
        $this->logger->debug(sprintf(
            'removeTag: %s ID %d, raw="%s" sanitized="%s"',
            $entityType,
            $itemId,
            $tag,
            $sanitizedTag,
        ), LogCategory::forClass(self::class));

        if ($sanitizedTag === '') {
            $this->logger->warning(sprintf(
                'Tag "%s" was not removed from %s %s %d: it has no letter or digit a tag can keep.',
                $tag,
                LogText::name($context->getConnectionName()),
                $entityType,
                $itemId,
            ), LogCategory::forClass(self::class));
            return Result::successWithBool(false, 'The tag has no letter or digit a tag can keep');
        }

        $tagId = $this->servarrTagClient->findTagIdByLabel($context, $sanitizedTag);
        if ($tagId === null) {
            $this->logger->debug(sprintf('Tag "%s" not found in Sonarr/Radarr — nothing to remove.', $sanitizedTag), LogCategory::forClass(self::class));
            return Result::successWithBool(false, 'The media manager has no such tag');
        }
        $this->logger->debug(sprintf('Tag "%s" resolved to id=%d for removal.', $sanitizedTag, $tagId), LogCategory::forClass(self::class));

        $item = $this->servarrItemClient->getItem($context, $itemId);
        if ($item === null) {
            $this->logger->debug(sprintf('getItem returned null for %s ID %d — aborting removeTag.', $entityType, $itemId), LogCategory::forClass(self::class));
            return Result::commandFailure('Could not read the title from the media manager');
        }
        /** @var array{tags?: array<int>} $item */

        if (!isset($item['tags']) || !is_array($item['tags'])) {
            $this->logger->debug(sprintf('%s ID %d has no tags array — nothing to remove.', $entityType, $itemId), LogCategory::forClass(self::class));
            return Result::successWithBool(false, 'The title has no tags');
        }

        $this->logger->debug(sprintf(
            'Tag IDs before removal on %s ID %d: [%s]',
            $entityType,
            $itemId,
            implode(', ', $item['tags']),
        ), LogCategory::forClass(self::class));

        if (!in_array($tagId, $item['tags'], true)) {
            $this->logger->debug(sprintf('Tag id=%d not present on %s ID %d — nothing to remove.', $tagId, $entityType, $itemId), LogCategory::forClass(self::class));
            return Result::successWithBool(false, 'The title does not have this tag');
        }

        $item['tags'] = array_values(array_filter($item['tags'], fn($id) => (int) $id !== $tagId));

        $url = $context->getApiPrefix() . '/' . $context->getEndpoint() . '/' . $itemId;
        $this->logger->debug(sprintf('PUT %s — tag list after removal: [%s]', UrlRedactor::redact($url), implode(', ', $item['tags'])), LogCategory::forClass(self::class));

        $response = $this->httpClient->put(
            $url,
            ['X-Api-Key: ' . $context->getApiKey(), 'Content-Type: application/json'],
            $item,
            ['log_failure' => false],
        );

        if (!$response['ok']) {
            $line = self::failedLine($context, 'PUT', $url, $response);
            $this->logger->error($line, LogCategory::forClass(self::class));

            // The request's failure is the line above, so this Result is a debug line.
            return Result::commandFailure('Could not remove the locking tag.', LogLevel::Debug)->withFailureReason(ConnectionFailure::fromResponse($response) ?? ConnectionFailure::Unreadable);
        }

        $this->logger->debug(sprintf('PUT succeeded (HTTP %d).', $response['status'] ?? 0), LogCategory::forClass(self::class));
        $this->servarrItemClient->invalidate($context, $itemId);

        $dash = '----------------------------';
        $this->logger->debug($dash);
        $this->logger->info('Tag "' . $sanitizedTag . '" removed successfully from ' . $entityType . ' ID ' . $itemId);
        $this->logger->debug($dash);
        return Result::successWithBool(true);
    }

    /**
     * The item's tags, or null when the app did not answer the read of the item, so a caller can
     * tell a title with no tags from one whose tags it could not read.
     *
     * @return array<array{id: int, label: string, tag: array<string, mixed>}>|null
     */
    public function getTags(ServarrContext $context, int $itemId): ?array
    {
        $entityType = $context->getEntityLabel();
        $this->logger->debug(sprintf('getTags: %s ID %d', $entityType, $itemId), LogCategory::forClass(self::class));

        $item = $this->servarrItemClient->getItem($context, $itemId);
        if ($item === null) {
            $this->logger->debug(sprintf('getItem returned null for %s ID %d.', $entityType, $itemId), LogCategory::forClass(self::class));
            return null;
        }
        /** @var array{tags?: array<int>} $item */

        $tagIds = $item['tags'] ?? [];
        if (empty($tagIds) || !is_array($tagIds)) {
            $this->logger->debug(
                'No tags found for ' . $entityType . ' ID ' . $itemId,
            );
            return [];
        }

        $this->logger->debug(sprintf(
            'Raw tag IDs for %s ID %d: [%s]',
            $entityType,
            $itemId,
            implode(', ', $tagIds),
        ), LogCategory::forClass(self::class));

        $allTags = $this->servarrTagClient->getAllTagsMap($context);
        if ($this->hasUnknownTagIds($tagIds, $allTags)) {
            $this->logger->debug(sprintf(
                'Refreshing cached tag map for %s ID %d because one or more tag IDs were missing.',
                $entityType,
                $itemId,
            ), LogCategory::forClass(self::class));
            $this->servarrTagClient->invalidate($context);
            $allTags = $this->servarrTagClient->getAllTagsMap($context);
        }

        $result = [];
        foreach ($tagIds as $tagId) {
            $id = (int) $tagId;
            $label = $allTags['id'][$id] ?? ('unknown-tag-' . $id);
            if (!isset($allTags['id'][$id])) {
                $this->logger->debug(sprintf('Tag ID %d still unknown after cache refresh.', $id), LogCategory::forClass(self::class));
            }
            $result[] = [
                'id'    => $id,
                'label' => $label,
                'tag'   => $allTags['full'][$id] ?? ['id' => $id, 'label' => $label],
            ];
        }

        $this->logger->debug(sprintf(
            'Retrieved %s for %s ID %d: %s',
            CountFormatter::withNoun(count($result), 'tag', 'tags'),
            $entityType,
            $itemId,
            implode(', ', array_column($result, 'label')),
        ));

        return $result;
    }

    /**
     * Finds the tag id for $label, creating it with POST /tag when it does not exist yet.
     */
    private function ensureTagExists(ServarrContext $context, string $label): ?int
    {
        // Read side delegated to the provider.
        $existingId = $this->servarrTagClient->findTagIdByLabel($context, $label);
        if ($existingId !== null) {
            $this->logger->debug(sprintf('ensureTagExists: "%s" already exists with id=%d.', LogText::name($label), $existingId), LogCategory::forClass(self::class));
            return $existingId;
        }

        $this->logger->debug(sprintf('ensureTagExists: "%s" not found — creating via POST /tag.', LogText::name($label)), LogCategory::forClass(self::class));

        // Write side stays here.
        $url = $context->getApiPrefix() . '/tag';
        $create = $this->httpClient->post(
            $url,
            ['X-Api-Key: ' . $context->getApiKey(), 'Content-Type: application/json'],
            ['label' => $label],
            ['log_failure' => false],
        );

        if (!$create['ok']) {
            $line = self::failedLine($context, 'POST', $url, $create);
            $this->logger->error($line, LogCategory::forClass(self::class));
            return null;
        }

        $newTag = Json::decodeValue($create['body'], $jsonError);
        if ($jsonError !== null) {
            $this->logger->error('Tag creation response is invalid JSON: ' . $jsonError);
            return null;
        }

        $newId = is_array($newTag) && isset($newTag['id']) ? Cast::toInt($newTag['id']) : null;
        $this->logger->debug(sprintf('Created new tag "%s" with id=%s.', LogText::name($label), $newId ?? 'null'), LogCategory::forClass(self::class));

        $this->servarrTagClient->invalidate($context);

        return $newId;
    }

    /**
     * @param array<int> $tagIds
     * @param array{id: array<int, string>, full: array<int, array<string, mixed>>} $allTags
     */
    private function hasUnknownTagIds(array $tagIds, array $allTags): bool
    {
        foreach ($tagIds as $tagId) {
            if (!isset($allTags['id'][(int) $tagId])) {
                return true;
            }
        }

        return false;
    }

    /**
     * The one line a failed request to the manager logs, which keeps the method, the address,
     * and the transfer library's words, so the HTTP client logs none of its own. The address and
     * the key are redacted, as {@see ConnectionFailure::lineFor()} redacts them.
     *
     * @param array{status: int, ok?: bool, error?: string|null, errno?: int, connected?: bool} $response
     */
    private static function failedLine(ServarrContext $context, string $method, string $url, array $response): string
    {
        return ConnectionFailure::lineFor($response, $context->getConnectionName(), $method, $url, ['X-Api-Key: ' . $context->getApiKey()]);
    }
}
