<?php

declare(strict_types=1);

namespace App\Connections\Bazarr;

use App\Core\Utils\Cast;
use App\MediaProcessing\Subtitles\Downloads\SubtitleDownloadOutcome;

/**
 * The rows of Bazarr's history that name one subtitle, newest first, as
 * {@see BazarrSubtitleHistory::rowsOf()} found them, with whether they belong to an episode or a
 * movie.
 *
 * Only a `Found` answer holds rows. Every action Bazarr takes on the subtitle names it by the
 * fields of its download row: the episode's or the movie's id, the provider, the subtitle's id at
 * the provider, its language, and its path as Bazarr sees it, which is sent back untouched so no
 * path is mapped in reverse.
 */
final readonly class BazarrSubtitleRows
{
    /** @param list<array<mixed>> $rows */
    public function __construct(
        public SubtitleDownloadOutcome $outcome,
        public array $rows,
        public bool $series,
    ) {}

    /** @return array<mixed>|null */
    public function download(): ?array
    {
        return BazarrSubtitleHistory::download($this->rows);
    }

    /** The language of the download as Bazarr's two letters, such as `en`, or ''. */
    public function languageCode(): string
    {
        $language = $this->download()['language'] ?? null;

        return is_array($language) ? trim(Cast::toString($language['code2'] ?? '')) : '';
    }

    /** Whether Bazarr holds the subtitle as forced, or for the hearing impaired, from its language. */
    public function flag(string $flag): bool
    {
        $language = $this->download()['language'] ?? null;

        return is_array($language) && ($language[$flag] ?? false) === true;
    }

    /** The subtitle's path as Bazarr sees it, which it takes back untouched. */
    public function bazarrPath(): string
    {
        return Cast::toString($this->download()['subtitles_path'] ?? '');
    }

    /** The Sonarr episode id or the Radarr movie id the download names. */
    public function mediaId(): string
    {
        return Cast::toString($this->download()[$this->series ? 'sonarrEpisodeId' : 'radarrId'] ?? '');
    }
}
