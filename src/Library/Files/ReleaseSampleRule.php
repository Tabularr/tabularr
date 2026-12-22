<?php

declare(strict_types=1);

namespace App\Library\Files;

use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\Library\Paths\TitlePathResolver;
use App\Library\Rename\SidecarFiles;

/**
 * Decides whether a video is a release's sample, the one rule that Remove Release Leftover Files
 * reads before it moves a sample to the trash and that Find Duplicate Movie Files and Find Duplicate
 * Episode Files read before they compare a video with the others of its film or episode, so a file
 * the first moves away is never listed by the others as a copy.
 *
 * A video is a sample when all of these hold: its name starts or ends with the word sample, or it
 * sits in a `Sample` folder inside its title folder; MediaInfo read it no longer than the longest
 * sample the caller names; and no media manager or media server lists it, because a video that
 * Sonarr, Radarr, Lidarr, Plex, Jellyfin, or Emby lists is one they use, whatever its name says.
 */
class ReleaseSampleRule
{
    /** A release's sample runs a minute or two, and Sonarr takes a video under five minutes of a half-hour episode for one. */
    public const int DEFAULT_LONGEST_SAMPLE_MINUTES = 5;

    /** The folder names a release keeps its sample in, in lower case. */
    public const array SAMPLE_FOLDERS = ['sample', 'samples'];

    public function __construct(
        private readonly TitlePathResolver $titlePathResolver,
        private readonly SampleVideoFacts $sampleVideoFacts,
    ) {}

    /**
     * Whether the video is a sample by the whole rule, and if not, which part of it says no.
     *
     * @param int|null $mediaFileId The video's library row, or null to find it by its path.
     * @return Result<ReleaseSampleVerdict>
     */
    public function verdict(string $path, ?int $mediaFileId, int $longestMinutes): Result
    {
        if (!$this->isNamedOrFiledAsSample($path)) {
            return Result::successWithObject(ReleaseSampleVerdict::notNamed());
        }
        $facts = $mediaFileId === null ? $this->sampleVideoFacts->ofPath($path) : $this->sampleVideoFacts->of($mediaFileId);
        if ($facts->isFailure()) {
            return Result::databaseFailure('Could not read what the library knows of the video')->withCause($facts);
        }
        ['seconds' => $seconds, 'listed' => $listed] = $facts->getValue();
        if ($listed) {
            return Result::successWithObject(ReleaseSampleVerdict::listed());
        }
        if ($seconds === null || $seconds <= 0.0) {
            return Result::successWithObject(ReleaseSampleVerdict::lengthUnknown());
        }
        if ($seconds > max(1, $longestMinutes) * 60) {
            return Result::successWithObject(ReleaseSampleVerdict::tooLong($seconds));
        }

        return Result::successWithObject(ReleaseSampleVerdict::sample($seconds));
    }

    /**
     * Whether the video's name starts or ends with the word sample, as `sample-movie.mkv` and
     * `Movie.2020.1080p-GROUP.sample.mkv` do, or the video sits in a `Sample` folder inside its
     * title folder. A title whose own name starts with the word, as the film `Sample (2016)` does,
     * names its videos so, and its title folder is the title's own name, so neither counts.
     */
    public function isNamedOrFiledAsSample(string $path): bool
    {
        return self::isNamedOrFiledAsSampleIn($path, $this->titlePathResolver->getTitlePath($path));
    }

    /**
     * {@see isNamedOrFiledAsSample()} for a reader that holds the video's title folder already, such
     * as the episode map and the .plexmatch planner, which read a series' videos with their title.
     */
    public static function isNamedOrFiledAsSampleIn(string $path, string $titlePath): bool
    {
        $path = PathNormalizer::normalize($path);
        $titlePath = PathNormalizer::normalize($titlePath);
        $words = self::words(SidecarFiles::stem(basename($path)));
        $titleWords = $titlePath === '' ? [] : self::words(basename($titlePath));
        if ($words !== [] && $words[array_key_last($words)] === 'sample') {
            return true;
        }
        if ($words !== [] && $words[0] === 'sample' && ($titleWords[0] ?? '') !== 'sample') {
            return true;
        }
        if ($titlePath === '' || !PathNormalizer::isAncestorOrEqualOnDisk($titlePath, dirname($path)) || PathNormalizer::equalsOnDisk($titlePath, dirname($path))) {
            return false;
        }
        foreach (explode('/', substr(dirname($path), strlen($titlePath) + 1)) as $folder) {
            if (in_array(strtolower($folder), self::SAMPLE_FOLDERS, true)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> The words of a name in lower case, split at every character that is not a letter or a digit. */
    private static function words(string $name): array
    {
        return preg_split('/[^a-z0-9]+/', strtolower($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }
}
