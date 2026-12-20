<?php

declare(strict_types=1);

namespace App\Tasks\Plans;

use App\Core\Logging\LogChannel;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\PathNormalizer;

/**
 * Plan for a task that changes embedded text tracks, such as Clean Embedded Subtitles. It
 * names each video and the tracks to change in it, and replaces the task's own track
 * selection. The run's options stay options.
 *
 * ```jsonc
 * { "version": 1,
 *   "entries": [
 *     { "video_id": 12, "path": "D:/TV/Show/Season 01/Show - S01E04.mkv",
 *       "fingerprint": { "size": 1824113221, "mtime": 1790000000 },
 *       "tracks": [ { "stream_order": 3, "unique_id": "9876", "line_overrides": {} } ] }
 *   ] }
 * ```
 *
 * A track of a run of Edit Embedded Subtitles carries `cues`, the whole cue list the person left in
 * the Edit step, as {@see SubtitleFilePlan} carries one for a file.
 *
 * The fingerprint is the video's stored size and modification time, and a task compares it
 * with the file before it writes. See docs/SUBTITLE_MANAGER.md "Plans and the apply router".
 */
final readonly class VideoSubtitlePlan implements PlanInterface
{
    private const array ENTRY_KEYS = ['video_id', 'path', 'fingerprint', 'tracks'];

    private const array TRACK_KEYS = ['stream_order', 'unique_id', 'line_overrides', 'cue_edits', 'undone_changes', 'cues'];

    /** @param list<VideoSubtitleEntry> $entries */
    private function __construct(private array $entries) {}

    /**
     * @param array<string, mixed> $raw
     * @return Result<VideoSubtitlePlan>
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

        return Result::successWithObject(new self($entries), 'Video subtitle plan validated.', LogLevel::Debug)
            ->withCategory(LogChannel::SUBTITLE_PLAN);
    }

    /**
     * @param array<string, mixed> $raw
     * @return Result<VideoSubtitleEntry>
     */
    private static function parseEntry(array $raw, string $at): Result
    {
        $known = SubtitlePlanValidation::requireKnownKeys($raw, self::ENTRY_KEYS, $at);
        if ($known->isFailure()) {
            return $known;
        }

        $videoId = Cast::toInt($raw['video_id'] ?? 0);
        $path = PathNormalizer::normalize(Cast::toString($raw['path'] ?? ''));
        if ($videoId <= 0 || $path === '' || !PathNormalizer::isAbsolute($path)) {
            return SubtitlePlanValidation::refuse('The ' . $at . ' needs a video ID and an absolute path.');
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
            if (isset($tracks[$parsed->streamOrder])) {
                return SubtitlePlanValidation::refuse('The ' . $at . ' names stream ' . $parsed->streamOrder . ' twice.');
            }
            $tracks[$parsed->streamOrder] = $parsed;
        }
        ksort($tracks);

        return Result::successWithObject(
            new VideoSubtitleEntry(
                $videoId,
                $path,
                $fingerprint->getValue()->size,
                $fingerprint->getValue()->mtime,
                array_values($tracks),
            ),
        );
    }

    /** @return Result<VideoSubtitleTrack> */
    private static function parseTrack(mixed $raw, string $at): Result
    {
        if (!is_array($raw)) {
            return SubtitlePlanValidation::refuse('The ' . $at . ' must be an object.');
        }
        $known = SubtitlePlanValidation::requireKnownKeys($raw, self::TRACK_KEYS, $at);
        if ($known->isFailure()) {
            return $known;
        }

        $streamOrder = Cast::toIntOrNull($raw['stream_order'] ?? null);
        if ($streamOrder === null || $streamOrder < 0) {
            return SubtitlePlanValidation::refuse('The ' . $at . ' needs a stream order.');
        }
        $uniqueId = $raw['unique_id'] ?? null;
        $uniqueId = $uniqueId === null ? null : trim(Cast::toString($uniqueId));

        $overrides = SubtitlePlanValidation::lineOverrides($raw['line_overrides'] ?? null, $at);
        if ($overrides->isFailure()) {
            return $overrides;
        }
        $edits = SubtitlePlanValidation::cueEdits($raw['cue_edits'] ?? null, $at);
        if ($edits->isFailure()) {
            return $edits;
        }
        $undone = SubtitlePlanValidation::undoneChanges($raw['undone_changes'] ?? null, $at);
        if ($undone->isFailure()) {
            return $undone;
        }

        $cues = SubtitlePlanValidation::editedCues($raw['cues'] ?? null, $at);
        if ($cues->isFailure()) {
            return $cues;
        }

        return Result::successWithObject(
            new VideoSubtitleTrack($streamOrder, $uniqueId === '' ? null : $uniqueId, $overrides->getValue(), $edits->getValue(), $undone->getValue(), $cues->getValue()),
        );
    }

    #[\Override]
    public function targetPaths(): array
    {
        return array_map(static fn(VideoSubtitleEntry $entry): string => $entry->path, $this->entries);
    }

    /** @return list<VideoSubtitleEntry> */
    #[\Override]
    public function entries(): array
    {
        return $this->entries;
    }
}
