<?php

declare(strict_types=1);

namespace App\Tasks\Plans;

use App\Core\Logging\LogChannel;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\PathNormalizer;
use App\MediaProcessing\Subtitles\Extraction\SubtitleTrackText;

/**
 * Plan for Edit Subtitle Tracks in Staged Files, which writes the cues a person left in the Edit
 * step of Edit Subtitles into tracks of a copy of a video that waits in Staged Files. It names each
 * copy by its row and its path, the size and modified time of the copy the step read, and each
 * track by its place among the copy's subtitle tracks, counted from 0, with the format its text was
 * read in and the whole cue list the person left.
 *
 * ```jsonc
 * { "version": 1,
 *   "entries": [
 *     { "staged_id": 41, "video_id": 12, "path": "D:/TV/Show/Season 01/.tmp/Show - S01E04.mkv",
 *       "fingerprint": { "size": 1824113221, "mtime": 1790000000 },
 *       "tracks": [ { "track": 2, "format": "ass",
 *                     "cues": [ { "start": 1000, "end": 2500, "text": "...", "from": "<cue identity>" } ] } ] }
 *   ] }
 * ```
 *
 * The task refuses a copy whose size or modified time changed, because the person edited cues the
 * copy no longer holds. See docs/SUBTITLE_MANAGER.md "Plans and the apply router".
 */
final readonly class StagedTrackEditPlan implements PlanInterface
{
    private const array ENTRY_KEYS = ['staged_id', 'video_id', 'path', 'fingerprint', 'tracks'];

    private const array TRACK_KEYS = ['track', 'format', 'cues'];

    /** @param list<StagedTrackEditEntry> $entries */
    private function __construct(private array $entries) {}

    /**
     * @param array<string, mixed> $raw
     * @return Result<StagedTrackEditPlan>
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
            $pathKey = PathNormalizer::onDiskKey($parsed->path);
            if (isset($seen[$pathKey])) {
                return SubtitlePlanValidation::refuse('The plan names ' . $parsed->path . ' twice.');
            }
            $seen[$pathKey] = true;
            $entries[] = $parsed;
        }

        return Result::successWithObject(new self($entries), 'Staged track edit plan validated.', LogLevel::Debug)
            ->withCategory(LogChannel::SUBTITLE_PLAN);
    }

    /**
     * @param array<string, mixed> $raw
     * @return Result<StagedTrackEditEntry>
     */
    private static function parseEntry(array $raw, string $at): Result
    {
        $known = SubtitlePlanValidation::requireKnownKeys($raw, self::ENTRY_KEYS, $at);
        if ($known->isFailure()) {
            return $known;
        }
        $stagedId = Cast::toInt($raw['staged_id'] ?? 0);
        $videoId = Cast::toInt($raw['video_id'] ?? 0);
        $path = PathNormalizer::normalize(Cast::toString($raw['path'] ?? ''));
        if ($stagedId <= 0 || $videoId <= 0 || $path === '' || !PathNormalizer::isAbsolute($path)) {
            return SubtitlePlanValidation::refuse('The ' . $at . ' needs a staged output, a video ID, and an absolute path.');
        }
        $fingerprint = SubtitlePlanValidation::fingerprint($raw['fingerprint'] ?? null, $at);
        if ($fingerprint->isFailure()) {
            return $fingerprint;
        }
        $rawTracks = $raw['tracks'] ?? null;
        if (!is_array($rawTracks) || !array_is_list($rawTracks) || $rawTracks === []) {
            return SubtitlePlanValidation::refuse('The ' . $at . ' names no track.');
        }

        $tracks = [];
        foreach ($rawTracks as $trackIndex => $rawTrack) {
            $track = self::parseTrack($rawTrack, $at . ' track ' . $trackIndex);
            if ($track->isFailure()) {
                return $track;
            }
            $parsed = $track->getValue();
            if (isset($tracks[$parsed->track])) {
                return SubtitlePlanValidation::refuse('The ' . $at . ' names subtitle ' . ($parsed->track + 1) . ' twice.');
            }
            $tracks[$parsed->track] = $parsed;
        }
        ksort($tracks);

        return Result::successWithObject(new StagedTrackEditEntry(
            $stagedId,
            $videoId,
            $path,
            $fingerprint->getValue()->size,
            $fingerprint->getValue()->mtime,
            array_values($tracks),
        ));
    }

    /** @return Result<StagedTrackEdit> */
    private static function parseTrack(mixed $raw, string $at): Result
    {
        if (!is_array($raw)) {
            return SubtitlePlanValidation::refuse('The ' . $at . ' must be an object.');
        }
        $known = SubtitlePlanValidation::requireKnownKeys($raw, self::TRACK_KEYS, $at);
        if ($known->isFailure()) {
            return $known;
        }
        $track = Cast::toIntOrNull($raw['track'] ?? null);
        if ($track === null || $track < 0) {
            return SubtitlePlanValidation::refuse('The ' . $at . ' needs the place of its subtitle track.');
        }
        $format = strtolower(Cast::toString($raw['format'] ?? ''));
        if (!SubtitleTrackText::reads($format)) {
            return SubtitlePlanValidation::refuse('The ' . $at . ' names a format a track cannot be read in.');
        }
        $cues = SubtitlePlanValidation::editedCues($raw['cues'] ?? null, $at);
        if ($cues->isFailure()) {
            return $cues;
        }

        return Result::successWithObject(new StagedTrackEdit($track, $format, $cues->getValue()));
    }

    #[\Override]
    public function targetPaths(): array
    {
        return array_map(static fn(StagedTrackEditEntry $entry): string => $entry->path, $this->entries);
    }

    /** @return list<StagedTrackEditEntry> */
    #[\Override]
    public function entries(): array
    {
        return $this->entries;
    }
}
