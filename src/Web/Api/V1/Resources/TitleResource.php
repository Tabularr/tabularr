<?php

declare(strict_types=1);

namespace App\Web\Api\V1\Resources;

use App\Web\Api\V1\Http\Timestamp;
use App\Web\Api\V1\Queries\TitleRecord;
use App\Web\Api\V1\Queries\TitleTagRecord;
use App\Web\Api\V1\Queries\VolumeRecord;

/**
 * The v1 JSON shape of a title, `Title` in `api/openapi.yaml`.
 *
 * Every field is identity or resolved metadata. A title holds no user data of its own, and
 * the tags a user assigns arrive through the `tags` include.
 */
final class TitleResource
{
    /** The kinds a title answers with. Any other stored kind reads as null. */
    public const array KINDS = ['movie', 'series', 'album'];

    /**
     * @param \Closure(string): string $path Translates a server path into the caller's view.
     * @param list<TitleTagRecord>|null $tags The `tags` include, or null when not asked for.
     * @param list<VolumeRecord>|null $volumes The `volumes` include, or null when not asked for.
     * @return array<string, mixed>
     */
    public static function toArray(TitleRecord $title, ?string $libraryKey, \Closure $path, ?array $tags = null, ?array $volumes = null): array
    {
        $data = [
            'id'                        => $title->id,
            'kind'                      => in_array($title->kind, self::KINDS, true) ? $title->kind : null,
            'name'                      => $title->name,
            'year'                      => $title->year,
            'artist'                    => $title->artist,
            'path'                      => $path($title->path),
            'libraryKey'                => $libraryKey,
            'tvdbId'                    => $title->tvdbId,
            'tmdbId'                    => $title->tmdbId,
            'imdbId'                    => $title->imdbId,
            'tvmazeId'                  => $title->tvmazeId,
            'musicbrainzArtistId'       => $title->musicbrainzArtistId,
            'musicbrainzReleaseGroupId' => $title->musicbrainzReleaseGroupId,
            'musicbrainzReleaseId'      => $title->musicbrainzReleaseId,
            'originalTitle'             => $title->originalTitle,
            'summary'                   => $title->summary,
            'tagline'                   => $title->tagline,
            'releaseDate'               => Timestamp::date($title->releaseDate),
            'releaseKind'               => $title->releaseKind,
            'status'                    => $title->status,
            'durationSeconds'           => $title->durationSeconds,
            'certification'             => $title->certification,
            'genres'                    => $title->genres,
            'studio'                    => $title->studio,
            'countries'                 => $title->countries,
            'collection'                => $title->collection,
            'originalLanguage'          => $title->originalLanguage,
            'ratings'                   => [
                'imdb'                   => $title->ratingImdb,
                'tmdb'                   => $title->ratingTmdb,
                'rottenTomatoesCritic'   => $title->ratingRottenTomatoesCritic,
                'rottenTomatoesAudience' => $title->ratingRottenTomatoesAudience,
                'metacritic'             => $title->ratingMetacritic,
            ],
            'firstSource'               => $title->firstSource,
            'metadataChoices'           => $title->metadataChoices,
            'addedAt'                   => $title->addedAt === null || $title->addedAt <= 0 ? null : Timestamp::fromUnix($title->addedAt),
            'createdAt'                 => Timestamp::fromDb($title->createdAt),
            'updatedAt'                 => Timestamp::fromDb($title->updatedAt),
        ];
        if ($tags !== null) {
            $data['tags'] = array_map(TitleTagResource::toArray(...), $tags);
        }
        if ($volumes !== null) {
            $data['volumes'] = array_map(VolumeResource::toArray(...), $volumes);
        }

        return $data;
    }
}
