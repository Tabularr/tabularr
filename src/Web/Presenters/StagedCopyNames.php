<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;

/**
 * How a page names a file that a run took as a copy of a video that waits in Staged Files: by the file
 * name of the video, with Staged Files beside it, such as "Show - S01E08.mkv in Staged Files".
 *
 * The copy's own path, such as `.tmp/.Show - S01E08.101188f8.mkv`, is a name Tabularr gave it while it
 * waits, which a person never chose and does not know. {@see \App\Tasks\Staging\StagedCopyVideos} finds
 * the video of each copy from the run's plan, and a path of any other run, or a copy whose video was not
 * found, is shown as it is.
 */
final readonly class StagedCopyNames
{
    /** @param array<int, array<string, string>> $videos the video of each copy, by run and by the copy's path in its on-disk key */
    private function __construct(private array $videos) {}

    /** @param array<int, array<string, string>> $videos the video of each copy, by run and by the copy's path in its on-disk key */
    public static function of(array $videos): self
    {
        return new self($videos);
    }

    public static function none(): self
    {
        return new self([]);
    }

    /** The path of the video whose copy is at `$path` in run `$jobId`, or null when the path is no such copy. */
    public function videoOf(int $jobId, string $path): ?string
    {
        return $this->videos[$jobId][PathNormalizer::onDiskKey($path)] ?? null;
    }

    /**
     * The words a page shows for `$path` in run `$jobId`, with the page's name marked for
     * `OptionName::marked()`, or null when the path is no copy of a video, which a page shows as it is.
     */
    public function label(int $jobId, string $path): ?string
    {
        $video = $this->videoOf($jobId, $path);

        return $video === null ? null : self::labelFor($video);
    }

    /** The words for a copy of the video at `$video`: its file name and where the copy waits. */
    public static function labelFor(string $video): string
    {
        return basename(PathNormalizer::toUnix($video)) . NameMark::fromStars(' in *Staged Files*');
    }
}
