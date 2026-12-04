<?php

declare(strict_types=1);

namespace App\Nfo\Reading;

/**
 * What one root element of an NFO file says. A value the file leaves out, leaves empty, or
 * writes in a form that cannot be read is null, or is missing from its list.
 *
 * A show's `season` and `episode` are totals, so a show has no numbers.
 */
final readonly class NfoBlock
{
    /**
     * @param list<string> $studios
     * @param list<string> $countries
     * @param list<string> $genres
     * @param list<string> $tags
     * @param list<string> $languages
     * @param list<NfoCertification> $certifications
     * @param array<string, float> $ratings the rating per {@see NfoBlockReader::RATING_SCALES} key
     * @param string|null $episodeOrder the active order of a show, such as `aired` or `dvd`
     * @param string|null $episodeGroup the active group of its `episode_groups`, which says what its files are numbered in
     * @param string|null $episodeGroupName the name of that group, which an alternate needs
     * @param array<int, string> $seasonNames season number => name
     * @param array<int, string> $seasonPlots season number => plot
     * @param int|null $lastEpisodeNumber the last episode of a block that stands for several
     * @param list<NfoPerson> $actors
     * @param list<NfoPerson> $directors
     * @param list<NfoPerson> $writers
     * @param list<NfoPerson> $producers
     * @param list<NfoPerson> $crew
     * @param bool $locked whether the file says its tool may not change it
     * @param NfoMusic|null $music what an album's or an artist's root alone says
     */
    public function __construct(
        public NfoRoot $root,
        public NfoIds $ids,
        public ?string $title,
        public ?string $originalTitle,
        public ?string $sortTitle,
        public ?string $localTitle,
        public ?string $englishTitle,
        public ?string $plot,
        public ?string $tagline,
        public ?string $releaseDate,
        public ?int $year,
        public ?string $status,
        public array $studios,
        public array $countries,
        public array $genres,
        public array $tags,
        public array $languages,
        public array $certifications,
        public ?int $runtimeMinutes,
        public array $ratings,
        public ?string $setName,
        public ?string $edition,
        public ?string $source,
        public ?string $userNote,
        public ?string $originalFileName,
        public ?string $episodeOrder,
        public ?string $episodeGroup,
        public ?string $episodeGroupName,
        public array $seasonNames,
        public array $seasonPlots,
        public ?int $seasonNumber,
        public ?int $episodeNumber,
        public ?int $lastEpisodeNumber,
        public ?int $displaySeason,
        public ?int $displayEpisode,
        public ?int $displayAfterSeason,
        public array $actors,
        public array $directors,
        public array $writers,
        public array $producers,
        public array $crew,
        public bool $locked,
        public ?NfoMusic $music = null,
    ) {}
}
