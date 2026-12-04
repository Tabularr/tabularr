<?php

declare(strict_types=1);

namespace App\Library\Models;

use App\Core\Utils\Cast;

/**
 * Shared bit vocabulary for artwork claims reported by Servarr and Plex syncs.
 *
 * A null database value means the source has not reported availability yet. A
 * non-null mask is authoritative for the bits that source can witness.
 */
final class ArtworkFlags
{
    public const int POSTER = 1;
    public const int BANNER = 2;
    public const int FANART = 4;
    public const int ARTIST_FANART = 8;

    /**
     * The bits whose absence from a Servarr claim proves nothing.
     *
     * A Servarr `images` array describes what the metadata provider offers rather than what
     * is in the instance's own MediaCover cache, and Sonarr, Radarr and Lidarr each need a
     * poster for their own UI and keep one on disk regardless. Audited against the live
     * instances over 65k satellite rows, 144 checks across every bucket that itemized a
     * poster found no wrong claim of absence, and every wrong claim of absence came from a
     * bucket with no poster entry, for which Sonarr and Radarr served a poster anyway.
     *
     * The poster is therefore read as unknown rather than absent for a Servarr source. Banner
     * and fanart have no such fallback and their absence held in every check.
     */
    public const int SERVARR_UNPROVABLE_ABSENCE = self::POSTER;

    /**
     * Null when the payload itemized nothing. An empty `images` array is Servarr saying it
     * has no image metadata, which the audit found does not mean the instance has no image,
     * because one such series served both a poster and a fanart. Unknown keeps the
     * fetch-on-demand behavior, where claiming 0 would make real artwork disappear.
     *
     * @param array<mixed> $images Sonarr/Radarr item images.
     */
    public static function fromServarrImages(array $images): ?int
    {
        if ($images === []) {
            return null;
        }

        $flags = 0;
        foreach ($images as $image) {
            if (!is_array($image)) {
                continue;
            }
            $flags |= match (strtolower(Cast::toString($image['coverType'] ?? ''))) {
                'poster' => self::POSTER,
                'banner' => self::BANNER,
                'fanart' => self::FANART,
                default => 0,
            };
        }

        return $flags;
    }

    /**
     * Null when neither the album nor the artist itemized anything.
     * {@see fromServarrImages()} says why an empty list is not a claim of absence.
     *
     * @param array<mixed> $albumImages
     * @param array<mixed> $artistImages
     */
    public static function fromLidarrImages(array $albumImages, array $artistImages): ?int
    {
        if ($albumImages === [] && $artistImages === []) {
            return null;
        }

        $flags = 0;
        foreach ($albumImages as $image) {
            if (!is_array($image)) {
                continue;
            }
            if (strtolower(Cast::toString($image['coverType'] ?? '')) === 'cover') {
                $flags |= self::POSTER;
            }
        }
        foreach ($artistImages as $image) {
            if (!is_array($image)) {
                continue;
            }
            if (strtolower(Cast::toString($image['coverType'] ?? '')) === 'fanart') {
                $flags |= self::ARTIST_FANART;
            }
        }

        return $flags;
    }

    public static function fromPlexAttributes(bool $thumb, bool $art, bool $banner): int
    {
        return ($thumb ? self::POSTER : 0)
            | ($art ? self::FANART : 0)
            | ($banner ? self::BANNER : 0);
    }

    /**
     * Jellyfin and Emby artwork availability, which is provable in both directions where
     * Servarr's and Plex's are not, so this returns a plain int and never null.
     *
     * `ImageTags` is the server's own inventory of the images it holds for the item rather
     * than a provider's catalog of what exists somewhere. `/Items/{id}/Images/{type}` answers
     * 200 for a type listed there and 404 for one that is not, verified live. An absent key is
     * therefore a real claim of absence, which is why there is no counterpart to
     * {@see SERVARR_UNPROVABLE_ABSENCE} here.
     *
     * Backdrops are not inside `ImageTags`, which holds Primary, Logo, Thumb and Banner.
     * Backdrops live in a sibling `BackdropImageTags` list, so fanart is read from the second
     * argument. Both servers agree on this.
     *
     * @param array<array-key, mixed> $imageTags         the item's `ImageTags` map
     * @param array<array-key, mixed> $backdropImageTags the item's `BackdropImageTags` list
     */
    public static function fromJellyfinFamilyImageTags(array $imageTags, array $backdropImageTags): int
    {
        $hasTag = static fn(string $key): bool => Cast::toString($imageTags[$key] ?? '') !== '';

        return ($hasTag('Primary') ? self::POSTER : 0)
            | ($hasTag('Banner') ? self::BANNER : 0)
            | ($backdropImageTags !== [] ? self::FANART : 0);
    }

    /** Null means availability is unknown and a caller keeps its existing behavior. */
    public static function has(?int $flags, int $bit): ?bool
    {
        return $flags === null ? null : ($flags & $bit) !== 0;
    }

    /**
     * {@see has()} for flags that came from a Servarr satellite, which cannot prove the
     * absence of {@see SERVARR_UNPROVABLE_ABSENCE}. Asking for such a bit answers unknown, so
     * a caller cannot suppress a request on that claim.
     */
    public static function servarrHas(?int $flags, int $bit): ?bool
    {
        if (($bit & self::SERVARR_UNPROVABLE_ABSENCE) !== 0) {
            return null;
        }

        return self::has($flags, $bit);
    }

    /**
     * True only when every present source reports the artwork absent. A missing source is
     * not a candidate, and a null flag mask stays unknown, which leaves fetch-on-demand in
     * place.
     *
     * @param list<array{present: bool, flags: int|null}> $mediaServers One entry per media server.
     */
    public static function suppressArtworkUrl(
        string $type,
        bool $servarrPresent,
        ?int $servarrFlags,
        array $mediaServers = [],
    ): bool {
        $requiredBits = match ($type) {
            'poster' => ArtworkFlags::POSTER,
            'banner' => ArtworkFlags::BANNER,
            'fanart' => ArtworkFlags::FANART | ArtworkFlags::ARTIST_FANART,
            default => 0,
        };
        if ($requiredBits === 0) {
            return false;
        }

        foreach ($mediaServers as $source) {
            if ($source['present'] && ArtworkFlags::has($source['flags'], $requiredBits) !== false) {
                return false;
            }
        }

        return !$servarrPresent || ArtworkFlags::servarrHas($servarrFlags, $requiredBits) === false;
    }
}
