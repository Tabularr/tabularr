<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Clients;

use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrQualityProfile;
use App\Core\Http\HttpClient;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;

/**
 * Fetches quality profile data from Sonarr/Radarr.
 * Quality profile models are cached in memory by profile id and base URL.
 *
 * Endpoints: GET /qualityprofile/{profileId} and GET /qualityprofile
 *
 * @phpstan-type QualityProfileApiResponse = array{
 *     name: string,
 *     upgradeAllowed: bool,
 *     cutoff: int,
 *     items: array<int, array<string, mixed>>,
 *     minFormatScore: int,
 *     cutoffFormatScore: int,
 *     minUpgradeFormatScore: int,
 *     formatItems: array<int, array<string, mixed>>,
 *     language?: array<string, mixed>,
 *     id: int
 * }
 */
class ServarrQualityProfileClient extends AbstractServarrClient
{
    /** @var array<string, ServarrQualityProfile> key = baseUrl_profileId */
    private array $cache = [];

    public function __construct(
        LoggerInterface            $logger,
        HttpClient                 $httpClient,
        ServarrFetchFailureTracker $fetchFailures,
    ) {
        parent::__construct($logger, $httpClient, $fetchFailures);
    }

    /**
     * Returns the quality profile model, or null on HTTP/parse error.
     */
    public function getQualityProfile(ServarrContext $context, int $profileId): ?ServarrQualityProfile
    {
        $cacheKey = $context->getBaseUrl() . '_' . $profileId;

        if (isset($this->cache[$cacheKey])) {
            $this->logger->debug('getQualityProfile: cache hit profileId=' . $profileId, LogCategory::forClass(self::class));
            return $this->cache[$cacheKey];
        }

        $this->logger->debug('getQualityProfile: fetching profileId=' . $profileId, LogCategory::forClass(self::class));

        $url = $context->getApiPrefix() . '/qualityprofile/' . $profileId;
        $data = $this->getJsonArray($context, $url, 'Error fetching quality profile ' . $profileId);
        if ($data === null) {
            return null;
        }

        $unknownKeys = array_diff(array_keys($data), $this->getExpectedProfileKeys($context));
        if ($unknownKeys !== []) {
            $this->logger->error(
                'Unknown quality profile fields received for profile ' . $profileId . ': '
                . implode(', ', $unknownKeys),
            );
            return null;
        }

        // Narrowed, not asserted: every key was just checked against the product's
        // expected list above, so what reaches the DTO is the documented shape.
        /** @var QualityProfileApiResponse $data */
        $profile = ServarrQualityProfile::fromApiData($data);

        unset($data);

        $this->cache[$cacheKey] = $profile;
        return $profile;
    }

    /**
     * Every quality profile's name by id, in the app's order, read from `GET /qualityprofile`
     * on each call. Nothing is cached, so a profile renamed in the app shows at once.
     *
     * @return Result<array<int, string>>
     */
    public function listProfileNames(ServarrContext $context): Result
    {
        $rows = $this->getJsonList($context, $context->getApiPrefix() . '/qualityprofile', 'Error fetching the quality profiles');
        if ($rows === null) {
            return Result::dependencyFailure(LogText::name($context->getConnectionName()) . ' did not answer its quality profiles.')
                ->withCategory(LogCategory::forClass(self::class));
        }

        $names = [];
        foreach ($rows as $row) {
            $id = is_array($row) ? Cast::toInt($row['id'] ?? 0) : 0;
            if ($id > 0 && is_array($row)) {
                $names[$id] = trim(Cast::toString($row['name'] ?? ''));
            }
        }

        return Result::successWithArray($names, 'Read ' . CountFormatter::withNoun(count($names), 'quality profile', 'quality profiles') . '.', LogLevel::Debug);
    }

    /**
     * Returns custom-format id to score mappings for the given quality profile.
     *
     * @return array<int, int>  [formatId => score]
     */
    public function getFormatScores(ServarrContext $context, int $profileId): array
    {
        $this->logger->debug('getFormatScores: profileId=' . $profileId, LogCategory::forClass(self::class));
        $profile = $this->getQualityProfile($context, $profileId);

        if ($profile === null) {
            return [];
        }

        $scores = [];
        foreach ($profile->formatItems as $item) {
            /** @var array{format?: int, score?: int} $item */
            $id = (int) ($item['format'] ?? 0);
            $score = (int) ($item['score'] ?? 0);
            if ($id > 0) {
                $scores[$id] = $score;
            }
        }

        return $scores;
    }

    /** @return array<int, string> */
    private function getExpectedProfileKeys(ServarrContext $context): array
    {
        return $context->getQualityProfileKeys();
    }
}
