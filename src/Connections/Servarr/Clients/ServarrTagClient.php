<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Clients;

use App\Config\SettingsRegistry;
use App\Connections\Servarr\Models\ServarrContext;
use App\Core\Http\HttpClient;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Net\UrlRedactor;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\Json;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\SystemMonotonicClock;
use App\Library\TitleTags\Remote\RemoteTagRole;

/**
 * Reads and writes Sonarr, Radarr and Lidarr tags.
 *
 * The tag list is cached in memory per base URL for {@see SettingsRegistry::SERVARR_TAG_LIST_SECONDS}, and every write
 * invalidates that cache. A list kept longer in the web server would give a title the tag an id
 * was renamed to in the app. The
 * endpoints are `GET /tag`, `GET /tag/detail`, `GET /autotagging`, `POST /tag`,
 * `DELETE /tag/{id}` and the bulk editor `PUT /{endpoint}/editor`.
 */
class ServarrTagClient extends AbstractServarrClient
{
    /** @var array<string, array{tags: array<int, array<string, mixed>>, readAt: float}> keyed by baseUrl */
    private array $cache = [];

    public function __construct(
        LoggerInterface            $logger,
        HttpClient                 $httpClient,
        ServarrFetchFailureTracker $fetchFailures,
        private readonly MonotonicClock $clock = new SystemMonotonicClock(),
    ) {
        parent::__construct($logger, $httpClient, $fetchFailures);
    }

    /**
     * Returns all raw tag records.
     *
     * @return array<int, array<string, mixed>>
     * @phpstan-impure
     */
    public function getAllTags(ServarrContext $context): array
    {
        $cacheKey = $context->getBaseUrl();

        if ($this->hasCachedTags($context)) {
            $cached = $this->cache[$cacheKey]['tags'];
            $this->logger->debug(sprintf(
                'getAllTags: returning %s cached tag(s) for %s',
                CountFormatter::format(count($cached)),
                UrlRedactor::redact($cacheKey),
            ), LogCategory::forClass(self::class));
            return $cached;
        }

        $url = $context->getApiPrefix() . '/tag';
        $this->logger->debug(sprintf('getAllTags: cache miss — GET %s', UrlRedactor::redact($url)), LogCategory::forClass(self::class));
        $tags = $this->getJsonList($context, $url, 'Error fetching all tags');
        if ($tags === null) {
            return [];
        }

        /** @var array<int, array<string, mixed>> $result */
        $result = $tags;
        $this->cache[$cacheKey] = ['tags' => $result, 'readAt' => $this->clock->now()];
        $this->logger->debug(sprintf(
            'getAllTags: fetched and cached %s tag(s) for %s',
            CountFormatter::format(count($result)),
            UrlRedactor::redact($cacheKey),
        ), LogCategory::forClass(self::class));
        return $result;
    }

    public function invalidate(ServarrContext $context): void
    {
        $cacheKey = $context->getBaseUrl();
        $this->logger->debug(sprintf('invalidate: clearing tag cache for %s', UrlRedactor::redact($cacheKey)), LogCategory::forClass(self::class));
        unset($this->cache[$cacheKey]);
    }

    /** Whether a tag list of this app is cached that is young enough, which a failed read leaves unset. */
    public function hasCachedTags(ServarrContext $context): bool
    {
        $cached = $this->cache[$context->getBaseUrl()] ?? null;

        return $cached !== null && $this->clock->now() - $cached['readAt'] < SettingsRegistry::SERVARR_TAG_LIST_SECONDS;
    }

    /**
     * Returns a dual-keyed map of all tags for display purposes.
     *
     * @return array{id: array<int, string>, full: array<int, array<string, mixed>>}
     */
    public function getAllTagsMap(ServarrContext $context): array
    {
        $map = ['id' => [], 'full' => []];

        foreach ($this->getAllTags($context) as $tag) {
            if (!isset($tag['id'], $tag['label'])) {
                continue;
            }
            $id = Cast::toInt($tag['id']);
            $map['id'][$id] = trim(strtolower(Cast::toString($tag['label'])));
            $map['full'][$id] = $tag;
        }

        return $map;
    }

    /**
     * Finds a tag's id by its label, matched case-insensitively, or null when no tag carries
     * that label.
     *
     * @phpstan-impure
     */
    public function findTagIdByLabel(ServarrContext $context, string $label): ?int
    {
        $this->logger->debug(sprintf('findTagIdByLabel: searching for "%s"', LogText::name($label)), LogCategory::forClass(self::class));
        foreach ($this->getAllTags($context) as $tag) {
            if (strtolower(Cast::toString($tag['label'] ?? '')) === strtolower($label)) {
                $this->logger->debug(sprintf('findTagIdByLabel: found "%s" → id=%d', LogText::name($label), Cast::toInt($tag['id'])), LogCategory::forClass(self::class));
                return Cast::toInt($tag['id']);
            }
        }
        $this->logger->debug(sprintf('findTagIdByLabel: "%s" not found', LogText::name($label)), LogCategory::forClass(self::class));
        return null;
    }

    /**
     * Every tag with the ids of the items carrying it, from `GET /tag/detail`.
     *
     * The membership list is under `seriesIds`, `movieIds` or `artistIds`, depending on the
     * instance kind. Measured on Radarr 6.3 with 925 movies: 3,448 bytes in 6 ms, against
     * 5,419,651 bytes in 134 ms for `GET /movie`.
     *
     * @return Result<list<array<string, mixed>>>
     */
    public function getTagDetail(ServarrContext $context): Result
    {
        $url = $context->getApiPrefix() . '/tag/detail';
        $rows = $this->getJsonList($context, $url, 'Error fetching tag detail');
        if ($rows === null) {
            return Result::commandFailure(
                'Could not read the tag catalog from ' . LogText::name($context->getConnectionName()) . '.',
            )->withCategory(LogCategory::forClass(self::class));
        }

        $out = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $named = [];
            foreach ($row as $key => $field) {
                $named[Cast::toString($key)] = $field;
            }
            $out[] = $named;
        }

        return Result::successWithArray($out);
    }

    /**
     * Every auto tagging rule, from `GET /autotagging`.
     *
     * Sonarr 3.0.10, Radarr 3.2.2 and Lidarr 1.0.2 have no auto tagging and answer 404, which
     * is an empty list. Any other failure is logged as a warning and returned.
     *
     * @return Result<list<array<string, mixed>>>
     */
    public function getAutoTaggingRules(ServarrContext $context): Result
    {
        $url = $context->getApiPrefix() . '/autotagging';
        $headers = ['X-Api-Key: ' . $context->getApiKey()];
        $response = $this->httpClient->get($url, $headers, ['max_bytes' => SettingsRegistry::SERVARR_RESPONSE_MAX_BYTES]);
        if ($response['status'] === 404) {
            return Result::successWithArray([], LogText::name($context->getConnectionName()) . ' has no auto tagging rules.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        }

        if (!$response['ok']) {
            return $this->autoTaggingFailure(
                $context,
                UrlRedactor::redactHttpMessage($response['error'] ?? ('HTTP ' . $response['status']), $url, $headers),
            );
        }
        $rows = Json::decodeValue($response['body'], $error);
        if (!is_array($rows)) {
            return $this->autoTaggingFailure($context, $error ?? 'the response was not a JSON array');
        }
        if (!self::isJsonList($response['body'])) {
            return $this->autoTaggingFailure($context, 'the response was not a JSON list');
        }

        $out = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $named = [];
            foreach ($row as $key => $field) {
                $named[Cast::toString($key)] = $field;
            }
            $out[] = $named;
        }

        return Result::successWithArray($out, sprintf('%s auto tagging rule(s) read.', CountFormatter::format(count($out))), LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The names of one role's settings by id. A failed read logs a warning and answers no
     * names, so the refresh goes on and the warnings count those settings instead.
     *
     * @return array<int, string>
     */
    public function getTagRoleNames(ServarrContext $context, RemoteTagRole $role): array
    {
        $endpoint = match ($role) {
            RemoteTagRole::ReleaseProfile => 'releaseprofile',
            RemoteTagRole::Indexer => 'indexer',
            RemoteTagRole::DownloadClient => 'downloadclient',
            RemoteTagRole::Notification => 'notification',
            RemoteTagRole::ImportList => 'importlist',
            default => null,
        };
        if ($endpoint === null) {
            return [];
        }

        $url = $context->getApiPrefix() . '/' . $endpoint;
        $headers = ['X-Api-Key: ' . $context->getApiKey()];
        $response = $this->httpClient->get($url, $headers, ['max_bytes' => SettingsRegistry::SERVARR_RESPONSE_MAX_BYTES]);
        if ($response['status'] === 404 && $context->isRadarr() && $role === RemoteTagRole::ReleaseProfile) {
            $url = $context->getApiPrefix() . '/restriction';
            $response = $this->httpClient->get($url, $headers, ['max_bytes' => SettingsRegistry::SERVARR_RESPONSE_MAX_BYTES]);
        }
        $rows = $response['ok'] ? Json::decodeValue($response['body'], $error) : null;
        if (!is_array($rows) || !array_is_list($rows)) {
            $reason = !$response['ok']
                ? UrlRedactor::redactHttpMessage($response['error'] ?? ('HTTP ' . $response['status']), $url, $headers)
                : ($error ?? 'the response was not a JSON list');
            $this->logger->warning(sprintf(
                'Could not read the %s names of %s: %s',
                str_replace('_', ' ', $role->value),
                LogText::name($context->getConnectionName()),
                $reason,
            ), LogCategory::forClass(self::class));
            return [];
        }

        $names = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = Cast::toInt($row['id'] ?? 0);
            if ($id > 0) {
                $names[$id] = trim(Cast::toString($row['name'] ?? ''));
            }
        }

        return $names;
    }

    /**
     * Logs a failed rules read as a warning, because the tag refresh goes on without the rules.
     *
     * @return Result<never>
     */
    private function autoTaggingFailure(ServarrContext $context, string $reason): Result
    {
        $message = sprintf('Could not read the auto tagging rules of %s: %s', $context->getConnectionName(), $reason);
        $this->logger->warning($message, LogCategory::forClass(self::class));

        return Result::commandFailure($message)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Creates a tag and returns its id.
     *
     * Sonarr, Radarr and Lidarr lowercase the label, so the id is the only durable handle.
     * Creating a label that exists answers 409 with a raw SQLite unique-constraint error
     * rather than the existing tag, so callers resolve through {@see findTagIdByLabel()}
     * first.
     *
     * @return Result<int>
     */
    public function createTag(ServarrContext $context, string $label): Result
    {
        $label = trim($label);
        if ($label === '') {
            return Result::invalidArgumentFailure('A remote tag needs a label.', LogLevel::Error)
                ->withCategory(LogCategory::forClass(self::class));
        }

        $written = $this->writeJson(
            $context,
            'POST',
            $context->getApiPrefix() . '/tag',
            ['label' => $label],
        );
        if ($written->isFailure()) {
            return $written;
        }
        $this->invalidate($context);

        $id = Cast::toInt($written->getValue()['id'] ?? 0);
        if ($id < 1) {
            return Result::commandFailure(
                'Creating the tag "' . LogText::name($label) . '" on ' . LogText::name($context->getConnectionName())
                . ' returned no ID.',
            )->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithInt($id, 'Remote tag created.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Adds or removes one tag across many items through the bulk editor and returns each
     * answered item's tag ids.
     *
     * Sonarr and Radarr run their auto tagging rules before answering, so an item's tags can
     * disagree with the request. One unknown item id fails the whole request with a 500 and
     * applies nothing, so the caller retries a refused chunk one id at a time.
     *
     * @param list<int> $itemIds
     * @return Result<array<int, list<int>>> item id to tag ids
     */
    public function applyTag(ServarrContext $context, int $tagId, array $itemIds, string $applyTags): Result
    {
        if (!in_array($applyTags, ['add', 'remove'], true)) {
            return Result::invalidArgumentFailure('applyTags is add or remove.', LogLevel::Error)
                ->withCategory(LogCategory::forClass(self::class));
        }
        if ($itemIds === []) {
            return Result::successWithArray([], 'No items to tag.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $meta = $context->getMeta();
        $written = $this->writeJson(
            $context,
            'PUT',
            $context->getApiPrefix() . '/' . $meta->endpoint . '/editor',
            [
                $meta->endpoint . 'Ids' => array_values($itemIds),
                'tags' => [$tagId],
                'applyTags' => $applyTags,
            ],
        );
        if ($written->isFailure()) {
            return $written;
        }

        return Result::successWithArray(
            self::tagsByItemId($written->getValue()),
            sprintf('%s tag %d on %s item(s).', $applyTags === 'add' ? 'Added' : 'Removed', $tagId, CountFormatter::format(count($itemIds))),
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Each item's tag ids from an editor answer, skipping entries without an id or a tags list.
     *
     * @param array<mixed> $body
     * @return array<int, list<int>>
     */
    private static function tagsByItemId(array $body): array
    {
        $out = [];
        foreach ($body as $item) {
            if (!is_array($item) || !is_array($item['tags'] ?? null)) {
                continue;
            }
            $id = Cast::toInt($item['id'] ?? 0);
            if ($id < 1) {
                continue;
            }
            $tags = [];
            foreach ($item['tags'] as $tag) {
                $tags[] = Cast::toInt($tag);
            }
            $out[$id] = $tags;
        }

        return $out;
    }
}
