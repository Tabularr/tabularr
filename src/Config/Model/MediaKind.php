<?php

declare(strict_types=1);

namespace App\Config\Model;

use App\Core\ScriptTaskApi;

/**
 * The three kinds of media the app knows: movies, series and music.
 *
 * The backing value is the library path's media type, the spelling config.json stores as
 * `media_type`. Every other spelling of a kind, and every rule that is data and differs by
 * kind, is a method here. A path with no kind has no case and is `null`.
 * See docs/MEDIA_KINDS.md.
 */
#[ScriptTaskApi('The one name of series, movie, and music.')]
enum MediaKind: string
{
    case Movie = 'movie';
    case Series = 'series';
    case Music = 'music';

    /** The `media_type` config.json stores for a library path that has no kind. */
    public const string UNKNOWN_PATH_TYPE = 'unknown';

    /**
     * The name a person reads for a path with no kind, which Plex calls Other Videos. The stored
     * value stays `unknown`, so no settings file changes with the name.
     */
    public const string UNKNOWN_PATH_LABEL = 'Other';

    /** The kind a library path's `media_type` names, or null for `unknown`, null or anything else. */
    public static function fromPathType(?string $pathType): ?self
    {
        return $pathType === null ? null : self::tryFrom($pathType);
    }

    /** The `media_titles.kind` value of a title of this kind. A music library holds albums. */
    public function titleKind(): string
    {
        return match ($this) {
            self::Movie  => 'movie',
            self::Series => 'series',
            self::Music  => 'album',
        };
    }

    /** The kind a `media_titles.kind` value names, or null for null or anything else. */
    public static function fromTitleKind(?string $titleKind): ?self
    {
        foreach (self::cases() as $kind) {
            if ($kind->titleKind() === $titleKind) {
                return $kind;
            }
        }

        return null;
    }

    /** The global search's type for one entry of a title of this kind, or null when it has none. */
    public function entrySearchType(): ?string
    {
        return match ($this) {
            self::Movie  => null,
            self::Series => 'episode',
            self::Music  => 'track',
        };
    }

    /** The levels a file's identity is measured at for this kind. */
    public function grain(): MediaKindGrain
    {
        return match ($this) {
            self::Movie  => MediaKindGrain::Title,
            self::Series,
            self::Music  => MediaKindGrain::VolumeAndEntry,
        };
    }

    /** The kind's name as a person reads it, capitalized. */
    public function label(): string
    {
        return match ($this) {
            self::Movie  => 'Movie',
            self::Series => 'Series',
            self::Music  => 'Music',
        };
    }

    /** The lowercase plural that counts titles of this kind, as in "12 movies". A menu label title-cases it. */
    public function pluralNoun(): string
    {
        return match ($this) {
            self::Movie  => 'movies',
            self::Series => 'series',
            self::Music  => 'music',
        };
    }

    /** The word for a volume of this kind, or null when the kind has no volumes. */
    public function groupTerm(): ?string
    {
        return match ($this) {
            self::Movie  => null,
            self::Series => 'Season',
            self::Music  => 'Disc',
        };
    }

    /** The word for an entry of this kind, or null when the kind has no entries. */
    public function memberTerm(): ?string
    {
        return match ($this) {
            self::Movie  => null,
            self::Series => 'Episode',
            self::Music  => 'Track',
        };
    }

    /**
     * The media panel's tab for a title's entries, or null when the kind has none. An album's is
     * Tracklist, because Tracks already names the streams inside one file.
     */
    public function memberListLabel(): ?string
    {
        return match ($this) {
            self::Movie  => null,
            self::Series => 'Episodes',
            self::Music  => 'Tracklist',
        };
    }

    /**
     * The words a split file's part index follows, as in `part2` or `cd1`, which Plex stacks.
     *
     * Plex stacks a film and an episode by the same six words and stacks no song, so an album's
     * file is never a part. See docs/MEDIA_IDENTITY.md "Split files".
     *
     * @return list<string>
     */
    public function partTokens(): array
    {
        return match ($this) {
            self::Movie,
            self::Series => ['part', 'pt', 'cd', 'dvd', 'disc', 'disk'],
            self::Music  => [],
        };
    }

    /** The kind whose entries the global search types as this, or null for null or anything else. */
    public static function fromEntrySearchType(?string $searchType): ?self
    {
        foreach (self::cases() as $kind) {
            if ($searchType !== null && $kind->entrySearchType() === $searchType) {
                return $kind;
            }
        }

        return null;
    }

    /** The name of one title of this kind as a person reads it. A music title is an album. */
    public function titleLabel(): string
    {
        return match ($this) {
            self::Movie  => 'Movie',
            self::Series => 'Series',
            self::Music  => 'Album',
        };
    }

    /** The capitalized plural of {@see titleLabel()}, as a list of search types names it. */
    public function titlePluralLabel(): string
    {
        return match ($this) {
            self::Movie  => 'Movies',
            self::Series => 'Series',
            self::Music  => 'Albums',
        };
    }

    /** The word for the company that releases a title of this kind. */
    public function companyTerm(): string
    {
        return match ($this) {
            self::Movie  => 'Studio',
            self::Series => 'Network',
            self::Music  => 'Label',
        };
    }
}
