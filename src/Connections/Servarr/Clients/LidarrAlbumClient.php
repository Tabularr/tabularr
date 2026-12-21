<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Clients;

use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionFailure;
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

/**
 * Fetches album records from Lidarr by album id.
 *
 * Neither wider fetch is usable. `GET /api/v1/album` with no parameters returns the entire
 * known discography, about 120 MB across about 14,000 albums on the production server, and
 * `GET /album?artistId=` returns one artist's whole known discography, 33 MB across 4,497
 * albums for J. S. Bach, who has 199 files on disk. Both decode into PHP arrays hundreds of
 * megabytes wide for data that is then thrown away. See docs/MEDIA_MANAGERS.md "API versions".
 *
 * The caller knows which albums matter, because the trackfile join yields the album ids that
 * have files on disk. Those are requested in batches of
 * {@see SettingsRegistry::LIDARR_ALBUM_ID_BATCH_SIZE} through the repeated-parameter form
 * `albumIds=1&albumIds=2`, because the comma-separated form returns a 400 body rather than a
 * list.
 *
 * Each album carries `foreignAlbumId`, which is the MusicBrainz release-group GUID, plus
 * `albumType`, `releaseDate`, `media[]` and `genres[]` among others.
 *
 * The endpoint is GET /album?albumIds={id}&albumIds={id}…
 */
class LidarrAlbumClient extends AbstractServarrClient
{
    /**
     * How long the exclusion proof keeps asking, and how long it waits between asks.
     *
     * Lidarr's DELETE returns before the row it promised is readable. Measured against Lidarr
     * 3.1.0.4875 on 2026-09-05: the exclusion collection answers 0 matching rows immediately
     * after the delete and 1 row a second later, repeatably. A single read is therefore a coin
     * toss, and it lands on no exclusion appearing for a delete that worked.
     */
    private const int EXCLUSION_PROOF_ATTEMPTS = 6;
    private const int EXCLUSION_PROOF_WAIT_MICROSECONDS = 500_000;

    /** @var array<string, array<string, mixed>> keyed by baseUrl and albumId */
    private array $cache = [];

    /**
     * The wait between exclusion-proof attempts, as a seam a test can make instant.
     *
     * An optional constructor parameter rather than a setter, because PHP-DI does not
     * autowire optionals, so production gets the real sleep and a test hands in a counter
     * without either knowing about the other.
     *
     * @var \Closure(int): void
     */
    private readonly \Closure $sleeper;

    public function __construct(
        LoggerInterface $logger,
        HttpClient $httpClient,
        ServarrFetchFailureTracker $fetchFailures,
        ?\Closure $sleeper = null,
    ) {
        parent::__construct($logger, $httpClient, $fetchFailures);
        $this->sleeper = $sleeper ?? static function (int $microseconds): void {
            usleep($microseconds);
        };
    }

    /**
     * The requested Lidarr albums keyed by album id. An id already cached is served from
     * memory and the rest are fetched in batches. An id Lidarr does not return is absent from
     * the result rather than guessed, and the caller logs and skips it.
     *
     * @param list<int> $albumIds
     * @return array<int, array<string, mixed>>
     */
    public function getAlbumsByIds(ServarrContext $context, array $albumIds): array
    {
        $wanted = array_values(array_unique(array_filter($albumIds, static fn(int $id): bool => $id > 0)));
        if ($wanted === []) {
            return [];
        }

        $result = [];
        $missing = [];
        foreach ($wanted as $albumId) {
            $cached = $this->cache[$this->cacheKey($context, $albumId)] ?? null;
            if ($cached !== null) {
                $result[$albumId] = $cached;
                continue;
            }
            $missing[] = $albumId;
        }

        foreach (array_chunk($missing, SettingsRegistry::LIDARR_ALBUM_ID_BATCH_SIZE) as $chunk) {
            $query = implode('&', array_map(static fn(int $id): string => 'albumIds=' . $id, $chunk));
            $url = $context->getApiPrefix() . '/album?' . $query;
            $albums = $this->getJsonList(
                $context,
                $url,
                'Error fetching ' . CountFormatter::withNoun(count($chunk), 'album', 'albums') . ' by ID',
            );
            if ($albums === null) {
                continue;
            }

            foreach ($albums as $album) {
                if (!is_array($album) || !isset($album['id'])) {
                    continue;
                }
                /** @var array{id: int} $album */
                $albumId = (int) $album['id'];
                $this->cache[$this->cacheKey($context, $albumId)] = $album;
                $result[$albumId] = $album;
            }
            unset($albums);
        }

        return $result;
    }

    /**
     * The albums Lidarr holds under each MusicBrainz release group id, keyed by that id.
     *
     * `GET /album?foreignAlbumId=` takes one id and answers with a list: the album, carrying
     * its `artistId`, or an empty list when Lidarr holds no album for it. The match is
     * case-sensitive and Lidarr stores ids in lower case, so each id is lowered first.
     * Measured on Lidarr 3.1.0.4875 on 2026-11-14. A failed request leaves its id out of the
     * result and counts as a fetch failure.
     *
     * @param list<string> $releaseGroupIds
     * @return array<string, list<array<string, mixed>>>
     */
    public function getAlbumsByReleaseGroupIds(ServarrContext $context, array $releaseGroupIds): array
    {
        /** @var array<int, string> $wanted */
        $wanted = [];
        foreach ($releaseGroupIds as $releaseGroupId) {
            $normalized = strtolower(trim($releaseGroupId));
            if ($normalized !== '' && !in_array($normalized, $wanted, true)) {
                $wanted[] = $normalized;
            }
        }
        if ($wanted === []) {
            return [];
        }

        $urls = array_map(
            static fn(string $id): string => $context->getApiPrefix() . '/album?foreignAlbumId=' . rawurlencode($id),
            $wanted,
        );
        $responses = $this->getJsonArrayBatch($context, $urls, 'Error looking up an album by release group', lists: true);

        $result = [];
        foreach ($responses as $index => $albums) {
            if ($albums === null) {
                continue;
            }
            $found = [];
            foreach ($albums as $album) {
                if (is_array($album) && isset($album['id'])) {
                    /** @var array<string, mixed> $album */
                    $found[] = $album;
                }
            }
            $result[$wanted[$index]] = $found;
        }

        return $result;
    }

    /**
     * One album as Lidarr holds it now, read past the cache, for a caller that is about to
     * remove it and has to know first which album the id names.
     *
     * Only a 404 from an address that {@see answersAsItself()} is a no-op, which says Lidarr no
     * longer holds the album. Any other failed read, and a record of another id, is a failure.
     *
     * @return Result<array<string, mixed>>
     */
    public function findAlbum(ServarrContext $context, int $albumId): Result
    {
        $this->invalidate($context, [$albumId]);
        $url = $context->getApiPrefix() . '/album/' . $albumId;
        $headers = ['X-Api-Key: ' . $context->getApiKey()];
        $label = 'album ' . $albumId;
        $response = $this->httpClient->get($url, $headers, self::readOptions());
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
            [$failure, $line] = $this->failedRequest($context, 'GET', $url, $response);

            return Result::dependencyFailure($line)->withFailureReason($failure)->withCategory(LogCategory::forClass(self::class));
        }
        $album = Json::decodeValue($response['body'], $error);
        if (!is_array($album) || array_is_list($album) || Cast::toInt($album['id'] ?? 0) !== $albumId) {
            $this->fetchFailures->recordFailure();
            $line = ConnectionFailure::Unreadable->requestLine($this->labelOf($context), 'GET', UrlRedactor::redact($url), $error ?? 'the answer was not the album asked for');

            return Result::dependencyFailure($line)->withFailureReason(ConnectionFailure::Unreadable)->withCategory(LogCategory::forClass(self::class));
        }
        /** @var array<string, mixed> $album */
        return Result::successWithArray($album, 'Read ' . LogText::name($label) . '.', LogLevel::Debug);
    }

    /** @param list<int> $albumIds */
    public function invalidate(ServarrContext $context, array $albumIds): void
    {
        foreach ($albumIds as $albumId) {
            unset($this->cache[$this->cacheKey($context, $albumId)]);
        }
    }

    /**
     * Removes one album without touching its artist or files, then proves the requested
     * album-level import-list exclusion exists.
     *
     * A failure means Lidarr still holds the album. A success carries true when every part
     * the call asked for holds, and false when the album is gone but its exclusion did not
     * appear, because a caller treats a removed album differently from a kept one.
     *
     * Measured on Lidarr 3.1.3.4956 on 2026-08-29: DELETE /album/{id} accepts
     * `deleteFiles=false&addImportListExclusion=true`, removes only that album, and writes an
     * /importlistexclusion row whose foreignId is the album's foreignAlbumId. The GET proof is
     * required, because ASP.NET ignores an unbound query parameter. A 404 is an album already gone
     * only from an address that {@see answersAsItself()}.
     *
     * @return Result<bool>
     */
    public function deleteAlbum(
        ServarrContext $context,
        int $albumId,
        ?string $foreignAlbumId,
        bool $addExclusion,
    ): Result {
        $foreignId = trim((string) $foreignAlbumId);
        if ($addExclusion && $foreignId === '') {
            return Result::runtimeFailure(
                'Lidarr album ID ' . $albumId
                . ' has no foreignAlbumId, so an album-level list exclusion cannot be verified.',
            )->withCategory(LogCategory::forClass(self::class));
        }

        $url = $context->getApiPrefix() . '/album/' . $albumId
            . '?deleteFiles=false&' . $context->getMeta()->deleteExclusionParam
            . '=' . ($addExclusion ? 'true' : 'false');
        // The Result below is the one line about a failed delete, so the HTTP client logs none.
        $response = $this->httpClient->request(
            'DELETE',
            $url,
            ['X-Api-Key: ' . $context->getApiKey()],
            null,
            ['log_failure' => false],
        );

        if (!$response['ok'] && $response['status'] === 404 && !$this->answersAsItself($context)) {
            $this->fetchFailures->recordFailure();
            return Result::runtimeFailure(self::unconfirmed($context, 'album ' . $albumId))->withCategory(LogCategory::forClass(self::class));
        }
        if (!$response['ok'] && $response['status'] !== 404) {
            $this->fetchFailures->recordFailure();
            // Whatever answers at the address wrote the body, so the request's key is taken out of it.
            [$failure, $line] = $this->failedRequest(
                $context,
                'DELETE',
                $url,
                $response,
                $response['status'] > 0 ? trim('HTTP ' . $response['status'] . ' ' . self::firstLine($response['body'], $url, ['X-Api-Key: ' . $context->getApiKey()])) : null,
            );

            return Result::runtimeFailure($line)->withFailureReason($failure)->withCategory(LogCategory::forClass(self::class));
        }

        $this->invalidate($context, [$albumId]);
        if (!$addExclusion) {
            return Result::successWithBool(true, 'Lidarr album removed.', LogLevel::Debug);
        }

        // The route comes from the type meta rather than a literal here, because the three
        // products spell this collection differently and Radarr answers 404 on the name the
        // other two serve. It is one place to be right about, beside the parameter name it
        // belongs with; see
        // {@see \App\Connections\Servarr\Models\ServarrTypeMeta::$exclusionCollectionPath}.
        //
        // It is asked repeatedly, because the DELETE returns before the row is readable. A
        // single read reports that no exclusion appeared for a delete that excluded the album,
        // which the caller then reports as a broken promise. The proof stays required, because
        // ASP.NET ignores an unbound query parameter without complaint and a delete that
        // never excluded anything still has to be caught.
        //
        // It is seeded rather than left null, because the loop below always runs and a
        // `?? default` on the way out would be a branch nothing can reach.
        $lastFailure = 'Lidarr album ID ' . $albumId . ' exclusion could not be verified.';
        for ($attempt = 1; $attempt <= self::EXCLUSION_PROOF_ATTEMPTS; $attempt++) {
            if ($attempt > 1) {
                ($this->sleeper)(self::EXCLUSION_PROOF_WAIT_MICROSECONDS);
            }

            $exclusions = $this->getJsonList(
                $context,
                $context->getApiPrefix() . $context->getMeta()->exclusionCollectionPath,
                'Could not verify Lidarr album import-list exclusion',
            );
            if ($exclusions === null) {
                $lastFailure = 'Lidarr removed album ID ' . $albumId
                    . ', but its import-list exclusion could not be verified.';
                continue;
            }

            foreach ($exclusions as $exclusion) {
                if (is_array($exclusion) && ($exclusion['foreignId'] ?? null) === $foreignId) {
                    return Result::successWithBool(
                        true,
                        'Lidarr album removed and its import-list exclusion was verified.',
                        LogLevel::Debug,
                    );
                }
            }
            $lastFailure = 'Lidarr removed album ID ' . $albumId
                . ', but no album-level import-list exclusion appeared.';
        }

        return Result::successWithBool(false, $lastFailure, LogLevel::Error)->withCategory(LogCategory::forClass(self::class));
    }

    private function cacheKey(ServarrContext $context, int $albumId): string
    {
        return $context->getBaseUrl() . '_' . $albumId;
    }
}
