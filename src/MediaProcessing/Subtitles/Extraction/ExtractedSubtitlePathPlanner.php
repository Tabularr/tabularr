<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Extraction;

use App\Core\Files\LongNamePolicy;
use App\Core\Files\TempDirectoryNames;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Naming\SubtitleFileNamer;
use App\MediaProcessing\Subtitles\SubtitleTrack;
use App\MediaProcessing\Subtitles\SubtitleTrackCollection;

/**
 * Plans every sidecar path before extraction can write a destination.
 *
 * A name follows {@see SubtitleFileNamer}, so the tree reads an extracted track's language
 * and tags as Edit Subtitles writes them. A taken name carries the track number after the
 * stem, as `Movie.track3.en.srt`. The name policy keeps each subtitle paired with its video.
 */
final readonly class ExtractedSubtitlePathPlanner
{
    /** A negated tag such as "Non-Forced" or "not SDH" names the opposite track. */
    private const string NOT_NEGATED = '(?<!non-)(?<!non )(?<!not )';

    public function __construct(private LanguageUtils $languageUtils, private LongNamePolicy $policy, private ResultHandler $resultHandler) {}

    /**
     * The files one extracted track occupies: its own, plus the `.sub` a VobSub `.idx`
     * indexes. mkvextract writes both, and the `.idx` is unreadable without it.
     *
     * @return list<string>
     */
    public static function occupiedPaths(string $path): array
    {
        $paths = [$path];
        if (strtolower(TempDirectoryNames::extensionOf($path)) === 'idx') {
            $paths[] = substr($path, 0, -3) . 'sub';
        }

        return $paths;
    }

    /**
     * The path of each track, in the collection's order. `$exists` answers whether a path
     * is taken, and the filesystem answers when it is null. Step 2 passes the folder listing
     * it already holds.
     *
     * @param (\Closure(string): bool)|null $exists
     * @return Result<list<string>>
     */
    public function plan(
        string $videoPath,
        SubtitleTrackCollection $tracks,
        bool $hidden,
        bool $overwrite,
        bool $languageTag,
        bool $dispositionTags,
        bool $alwaysNumber,
        ?\Closure $exists = null,
    ): Result {
        $resolved = $this->resolve($videoPath, $tracks, $hidden, $overwrite, $languageTag, $dispositionTags, $alwaysNumber, false, $exists);

        return $resolved->isFailure() ? $resolved : Result::successWithArray(array_values($resolved->getValue()['paths']));
    }

    /**
     * The path of each track that has no file yet, and under `taken` the file that already
     * holds the name of each other track. Both are keyed by the track's place in the
     * collection. A run that does not replace files extracts the first and leaves the second,
     * so a second run over a video writes nothing beside the files of the first.
     *
     * A track's name is the one {@see plan()} gives it in a folder with none of its files: its
     * plain name, or its name with the track number when two tracks share the plain one or
     * `$alwaysNumber` asks for it.
     *
     * @param (\Closure(string): bool)|null $exists
     * @return Result<array{paths: array<int, string>, taken: array<int, string>}>
     */
    public function planNew(
        string $videoPath,
        SubtitleTrackCollection $tracks,
        bool $hidden,
        bool $languageTag,
        bool $dispositionTags,
        bool $alwaysNumber,
        ?\Closure $exists = null,
    ): Result {
        return $this->resolve($videoPath, $tracks, $hidden, false, $languageTag, $dispositionTags, $alwaysNumber, true, $exists);
    }

    /**
     * @param (\Closure(string): bool)|null $exists
     * @return Result<array{paths: array<int, string>, taken: array<int, string>}>
     */
    private function resolve(
        string $videoPath,
        SubtitleTrackCollection $tracks,
        bool $hidden,
        bool $overwrite,
        bool $languageTag,
        bool $dispositionTags,
        bool $alwaysNumber,
        bool $leaveTaken,
        ?\Closure $exists,
    ): Result {
        $exists ??= self::existsOnDisk(...);
        $stem = ($hidden ? '.' : '') . pathinfo($videoPath, PATHINFO_FILENAME);
        $directory = dirname($videoPath);
        $candidates = [];
        foreach ($tracks as $track) {
            $candidates[] = PathNormalizer::join(
                $directory,
                $this->fileName($stem, $track, $languageTag, $dispositionTags, false),
            );
        }

        $counts = array_count_values(array_map('strtolower', $candidates));
        $paths = [];
        $taken = [];
        $reserved = [];
        foreach ($tracks as $index => $track) {
            $candidate = $candidates[$index];
            $numbered = $alwaysNumber
                || $counts[strtolower($candidate)] > 1
                || (!$leaveTaken && !$overwrite && self::anyExists($candidate, $exists));
            $path = $numbered
                ? PathNormalizer::join(
                    $directory,
                    $this->fileName($stem, $track, $languageTag, $dispositionTags, true),
                )
                : $candidate;
            if ($leaveTaken && self::anyExists($path, $exists)) {
                $taken[$index] = $path;
                continue;
            }
            foreach (self::occupiedPaths($path) as $occupied) {
                $fitted = $this->policy->fit($occupied, pairedSidecar: true)->log($this->resultHandler, __METHOD__);
                if ($fitted->isFailure()) {
                    return $fitted;
                }
                $key = strtolower($occupied);
                if (isset($reserved[$key])) {
                    return Result::fileSystemFailure('Multiple subtitle tracks resolve to: ' . $occupied);
                }
                if (!$overwrite && $exists($occupied)) {
                    return Result::fileSystemFailure('Subtitle already exists: ' . $occupied);
                }
                $reserved[$key] = true;
            }
            $paths[$index] = $path;
        }

        return Result::successWithArray(['paths' => $paths, 'taken' => $taken]);
    }

    /** The tags follow the title and precede the subtitle extension. */
    private function fileName(
        string $stem,
        SubtitleTrack $track,
        bool $languageTag,
        bool $dispositionTags,
        bool $numbered,
    ): string {
        $language = $languageTag ? $this->languageUtils->normalizeToIso2($track->getLanguage()) : null;
        $title = $track->getTitle();

        return SubtitleFileNamer::compose(
            $numbered ? $stem . '.track' . $track->getId() : $stem,
            $language === null ? '' : strtolower($language),
            $dispositionTags && ($track->isForced() || preg_match('/' . self::NOT_NEGATED . '\bforced\b/i', $title) === 1),
            $dispositionTags && ($track->isHearingImpaired()
                || preg_match('/' . self::NOT_NEGATED . '\b(?:sdh|hearing[\s-]*impaired|closed[\s-]*captions|cc)\b/i', $title) === 1),
            $dispositionTags && $track->isCommentary(),
            false,
            $track->getExtension(),
        );
    }

    /** @param \Closure(string): bool $exists */
    private static function anyExists(string $path, \Closure $exists): bool
    {
        foreach (self::occupiedPaths($path) as $occupied) {
            if ($exists($occupied)) {
                return true;
            }
        }

        return false;
    }

    /** An existing link also reserves its destination name. */
    private static function existsOnDisk(string $path): bool
    {
        return file_exists(WindowsLongPath::forPhp($path)) || is_link(WindowsLongPath::forPhp($path));
    }
}
