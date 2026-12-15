<?php

declare(strict_types=1);

namespace App\Tasks\Plans;

use App\Core\Logging\LogChannel;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\PathNormalizer;

/**
 * Plan for Embed Subtitles from Edit Subtitles. It names each video and the subtitle files
 * to embed into it, and replaces the task's own search for files beside the video.
 *
 * ```jsonc
 * { "version": 1,
 *   "entries": [
 *     { "video_id": 12, "path": "D:/TV/Show/Season 01/Show - S01E04.mkv",
 *       "fingerprint": { "size": 1824113221, "mtime": 1790000000 },
 *       "files": [
 *         { "path": "D:/TV/Show/Season 01/Show - S01E04.en.sdh.srt",
 *           "fingerprint": { "size": 41213, "mtime": 1790000000 },
 *           "language": "en", "forced": false, "hearing_impaired": true } ] }
 *   ] }
 * ```
 *
 * Each file carries the language and type the tree showed, so the track takes what the user
 * saw. `keeps_container` is set on a video that stays as it is in a run that converts others to
 * MKV, as an MP4 does beside an AVI. The task refuses a video whose file or subtitles changed since step 2 read them. See
 * docs/SUBTITLE_MANAGER.md "Plans and the apply router".
 */
final readonly class SubtitleEmbedPlan implements PlanInterface
{
    private const array ENTRY_KEYS = ['video_id', 'path', 'fingerprint', 'files', 'keeps_container'];

    private const array FILE_KEYS = ['path', 'fingerprint', 'language', 'forced', 'hearing_impaired'];

    /** A BCP 47 language tag as a subtitle name writes it, such as `en`, `eng` or `pt-BR`. */
    private const string LANGUAGE_PATTERN = '/^[a-z]{2,3}(?:-[A-Za-z0-9]{2,8})*$/';

    /** @param list<SubtitleEmbedEntry> $entries */
    private function __construct(private array $entries) {}

    /**
     * @param array<string, mixed> $raw
     * @return Result<SubtitleEmbedPlan>
     */
    #[\Override]
    public static function fromArray(array $raw): Result
    {
        $version = PlanValidation::requireVersion($raw);
        if ($version->isFailure()) {
            return SubtitlePlanValidation::refuse($version->getMessage());
        }
        $rawEntries = PlanValidation::requireEntries($raw);
        if ($rawEntries->isFailure()) {
            return SubtitlePlanValidation::refuse($rawEntries->getMessage());
        }

        $entries = [];
        $seen = [];
        foreach ($rawEntries->getValue() as $index => $rawEntry) {
            $entry = self::parseEntry($rawEntry, 'entry ' . $index);
            if ($entry->isFailure()) {
                return $entry;
            }
            $parsed = $entry->getValue();
            foreach ([$parsed->path, ...array_map(static fn(SubtitleEmbedFile $file): string => $file->path, $parsed->files)] as $path) {
                $pathKey = PathNormalizer::onDiskKey($path);
                if (isset($seen[$pathKey])) {
                    return SubtitlePlanValidation::refuse('The plan names ' . $path . ' twice.');
                }
                $seen[$pathKey] = true;
            }
            $entries[] = $parsed;
        }

        return Result::successWithObject(new self($entries), 'Subtitle embed plan validated.', LogLevel::Debug)
            ->withCategory(LogChannel::SUBTITLE_PLAN);
    }

    /**
     * @param array<string, mixed> $raw
     * @return Result<SubtitleEmbedEntry>
     */
    private static function parseEntry(array $raw, string $at): Result
    {
        $known = SubtitlePlanValidation::requireKnownKeys($raw, self::ENTRY_KEYS, $at);
        if ($known->isFailure()) {
            return $known;
        }

        $videoId = Cast::toInt($raw['video_id'] ?? 0);
        $path = self::absolutePath($raw['path'] ?? '');
        if ($videoId <= 0 || $path === null) {
            return SubtitlePlanValidation::refuse('The ' . $at . ' needs a video ID and an absolute path.');
        }
        $fingerprint = SubtitlePlanValidation::fingerprint($raw['fingerprint'] ?? null, $at);
        if ($fingerprint->isFailure()) {
            return $fingerprint;
        }

        $rawFiles = $raw['files'] ?? null;
        if (!is_array($rawFiles) || !array_is_list($rawFiles) || $rawFiles === []) {
            return SubtitlePlanValidation::refuse('The ' . $at . ' names no subtitle file.');
        }
        $files = [];
        foreach ($rawFiles as $fileIndex => $rawFile) {
            $file = self::parseFile($rawFile, $at . ' file ' . $fileIndex, $path);
            if ($file->isFailure()) {
                return $file;
            }
            $files[] = $file->getValue();
        }

        $keepsContainer = $raw['keeps_container'] ?? false;
        if (!is_bool($keepsContainer)) {
            return SubtitlePlanValidation::refuse('The ' . $at . ' has an invalid container mark.');
        }

        return Result::successWithObject(new SubtitleEmbedEntry(
            $videoId,
            $path,
            $fingerprint->getValue()->size,
            $fingerprint->getValue()->mtime,
            $files,
            $keepsContainer,
        ));
    }

    /** @return Result<SubtitleEmbedFile> */
    private static function parseFile(mixed $raw, string $at, string $videoPath): Result
    {
        if (!is_array($raw)) {
            return SubtitlePlanValidation::refuse('The ' . $at . ' must be an object.');
        }
        $known = SubtitlePlanValidation::requireKnownKeys($raw, self::FILE_KEYS, $at);
        if ($known->isFailure()) {
            return $known;
        }
        $path = self::absolutePath($raw['path'] ?? '');
        if ($path === null) {
            return SubtitlePlanValidation::refuse('The ' . $at . ' needs an absolute path.');
        }
        if (PathNormalizer::onDiskKey(dirname($path)) !== PathNormalizer::onDiskKey(dirname($videoPath))) {
            return SubtitlePlanValidation::refuse('The ' . $at . ' is not beside its video.');
        }
        $fingerprint = SubtitlePlanValidation::fingerprint($raw['fingerprint'] ?? null, $at);
        if ($fingerprint->isFailure()) {
            return $fingerprint;
        }
        $language = trim(Cast::toString($raw['language'] ?? ''));
        if ($language !== '' && preg_match(self::LANGUAGE_PATTERN, $language) !== 1) {
            return SubtitlePlanValidation::refuse('The ' . $at . ' has a language that is not a code.');
        }

        return Result::successWithObject(new SubtitleEmbedFile(
            $path,
            $fingerprint->getValue()->size,
            $fingerprint->getValue()->mtime,
            $language,
            Cast::toBool($raw['forced'] ?? false),
            Cast::toBool($raw['hearing_impaired'] ?? false),
        ));
    }

    private static function absolutePath(mixed $raw): ?string
    {
        $path = PathNormalizer::normalize(Cast::toString($raw));

        return $path !== '' && PathNormalizer::isAbsolute($path) ? $path : null;
    }

    #[\Override]
    public function targetPaths(): array
    {
        return array_map(static fn(SubtitleEmbedEntry $entry): string => $entry->path, $this->entries);
    }

    /** @return list<SubtitleEmbedEntry> */
    #[\Override]
    public function entries(): array
    {
        return $this->entries;
    }
}
