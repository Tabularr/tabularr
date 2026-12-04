<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Models;

use App\Core\Utils\Cast;

/**
 * One Sonarr/Radarr/Lidarr quality profile as the *arr API returns it.
 *
 * An API ingest DTO, like its sibling {@see ServarrApiFile}. It is built only in
 * {@see \App\Connections\Servarr\Clients\ServarrQualityProfileClient::getQualityProfile()} from the
 * JSON of `GET /qualityprofile/{id}`, and is never a row of any table.
 *
 * Immutable by construction. The client memoizes profiles for the life of the process,
 * keyed by base URL and profile id, so one object is handed to
 * {@see \App\Connections\Servarr\Services\ServarrCustomFormatProcessor} and
 * {@see \App\Tasks\User\Find\FindUpgradableFormatScore}. A setter on either would rewrite what
 * the other reads.
 *
 * `language` is Radarr only. It is absent from the Sonarr and Lidarr profile key lists in
 * {@see ServarrTypeMeta}, so it defaults to `[]` for those two rather than signaling a
 * malformed response.
 */
final readonly class ServarrQualityProfile
{
    public function __construct(
        public string $name,
        public bool   $upgradeAllowed,
        public int    $cutoff,
        /** @var array<int, array<string, mixed>> */
        public array  $items,
        public int    $minFormatScore,
        public int    $cutoffFormatScore,
        public int    $minUpgradeFormatScore,
        /** @var array<int, array<string, mixed>> */
        public array  $formatItems,
        /** @var array<string, mixed> Radarr only; `[]` for Sonarr and Lidarr. */
        public array  $language,
        public int    $id,
    ) {}

    /**
     * Builds the DTO from one decoded *arr quality-profile object.
     *
     * Values arrive as raw JSON, so every scalar goes through {@see Cast} rather than a
     * bare cast (CODING_STANDARDS, "Casting `mixed` Values"). A `(bool)` on the string
     * `"false"` is `true`, and a `(string)` on an array is a warning plus `"Array"`.
     * Reads only the keys it knows. The client rejects an unknown key before calling
     * this, so an *arr upgrade is reported there rather than absorbed here.
     *
     * @param array<string, mixed> $data JSON-decoded *arr quality-profile object
     */
    public static function fromApiData(array $data): self
    {
        /** @var array<int, array<string, mixed>> $items */
        $items = self::arrayValue($data, 'items');
        /** @var array<int, array<string, mixed>> $formatItems */
        $formatItems = self::arrayValue($data, 'formatItems');

        return new self(
            name                 : Cast::toString($data['name'] ?? null),
            upgradeAllowed       : Cast::toBool($data['upgradeAllowed'] ?? null),
            cutoff               : Cast::toInt($data['cutoff'] ?? null),
            items                : $items,
            minFormatScore       : Cast::toInt($data['minFormatScore'] ?? null),
            cutoffFormatScore    : Cast::toInt($data['cutoffFormatScore'] ?? null),
            minUpgradeFormatScore: Cast::toInt($data['minUpgradeFormatScore'] ?? null),
            formatItems          : $formatItems,
            language             : self::arrayValue($data, 'language'),
            id                   : Cast::toInt($data['id'] ?? null),
        );
    }

    /**
     * A non-array value yields `[]` rather than `[$value]`, which is what a bare
     * `(array)` cast would have produced out of a scalar.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private static function arrayValue(array $data, string $key): array
    {
        $value = $data[$key] ?? [];
        if (is_array($value)) {
            /** @var array<string, mixed> $value */
            return $value;
        }

        return [];
    }
}
