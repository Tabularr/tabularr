<?php

declare(strict_types=1);

namespace App\Web\PlexProvider;

use App\Config\Model\MediaKind;
use App\MetadataProvider\EpisodeText\SeriesKey;

/**
 * The key Plex keeps of a movie, a series, a season, or an episode the provider answered.
 *
 * Plex asks by it again without a file name, so it has to mean the same series for as long as Plex
 * keeps it. It holds the series' id and a signature over the id and the row's creation time, so
 * nobody finds a series by counting up, and a database made anew answers none of the old keys.
 */
final readonly class PlexProviderItemKey
{
    private const string PATTERN = '/\A(movie|show|season|episode)-([1-9][0-9]{0,17})-([0-9a-f]{20})(?:-([0-9]{1,5}))?(?:-([0-9]{1,6}))?\z/';

    private function __construct(
        public string $type,
        public int $titleId,
        private string $signature,
        public ?int $season,
        public ?int $episode,
    ) {}

    public static function of(SeriesKey $series, PlexProviderKey $key, ?int $season = null, ?int $episode = null, bool $movie = false): self
    {
        return new self(
            $movie ? MediaKind::Movie->value : ($episode !== null ? 'episode' : ($season !== null ? 'season' : 'show')),
            $series->titleId,
            $key->sign(self::signed($series, $movie)),
            $season,
            $episode,
        );
    }

    /** The key a text spells, or null for any other text. It is signed by nobody until {@see isOf()} says so. */
    public static function parse(string $text): ?self
    {
        if (preg_match(self::PATTERN, $text, $parts) !== 1) {
            return null;
        }
        $season = isset($parts[4]) ? (int) $parts[4] : null;
        $episode = isset($parts[5]) ? (int) $parts[5] : null;
        $complete = match ($parts[1]) {
            MediaKind::Movie->value, 'show' => $season === null && $episode === null,
            'season'  => $season !== null && $episode === null,
            default   => $season !== null && $episode !== null,
        };

        return $complete ? new self($parts[1], (int) $parts[2], $parts[3], $season, $episode) : null;
    }

    /** Whether this key was made for that series by the app. */
    public function isOf(SeriesKey $series, PlexProviderKey $key): bool
    {
        return $series->titleId === $this->titleId && $key->signs(self::signed($series, $this->isMovie()), $this->signature);
    }

    /** Whether the key is of a movie, which has no season or episode. */
    public function isMovie(): bool
    {
        return $this->type === MediaKind::Movie->value;
    }

    public function text(): string
    {
        return $this->type . '-' . $this->titleId . '-' . $this->signature
            . ($this->season === null ? '' : '-' . $this->season)
            . ($this->episode === null ? '' : '-' . $this->episode);
    }

    /**
     * The key without its signature, such as "episode-12-3-4", which the Recent Requests list shows,
     * because the signature means nothing to a person.
     */
    public function id(): string
    {
        return $this->type . '-' . $this->titleId
            . ($this->season === null ? '' : '-' . $this->season)
            . ($this->episode === null ? '' : '-' . $this->episode);
    }

    /** A movie is signed with a text of its own, so the key of a show never passes for the key of a movie. */
    private static function signed(SeriesKey $series, bool $movie): string
    {
        return ($movie ? 'movie ' : 'series ') . $series->titleId . ' ' . $series->createdAt;
    }
}
