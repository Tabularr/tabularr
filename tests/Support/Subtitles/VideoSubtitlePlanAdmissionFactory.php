<?php

declare(strict_types=1);

namespace Tests\Support\Subtitles;

use App\Tasks\Plans\TaskPlanRegistry;
use App\Tasks\Plans\VideoSubtitlePlan;
use App\Tasks\SubtitleApply\VideoSubtitlePlanAdmission;

/**
 * A real {@see VideoSubtitlePlanAdmission} for a task test: with no plan, as a Task Picker
 * run has, or seeded with a plan the way the batch adapter seeds a worker.
 */
final class VideoSubtitlePlanAdmissionFactory
{
    public static function withoutPlan(): VideoSubtitlePlanAdmission
    {
        return new VideoSubtitlePlanAdmission(new TaskPlanRegistry(), SubtitleFilePlanAdmissionFactory::reader());
    }

    public static function forPlan(VideoSubtitlePlan $plan): VideoSubtitlePlanAdmission
    {
        $registry = new TaskPlanRegistry();
        $entries = [];
        foreach ($plan->entries() as $entry) {
            $entries[$entry->path] = $entry;
        }
        $registry->initialize($plan, $entries);

        return new VideoSubtitlePlanAdmission($registry, SubtitleFilePlanAdmissionFactory::reader());
    }

    /**
     * A one-video plan dated with the file's own size and time, naming its tracks by stream
     * order and unique id.
     *
     * @param list<array{stream_order: int, unique_id?: string|null, line_overrides?: array<string, 'keep'|'remove'>, cues?: list<array{start: int, end: int, text: string, from: string}>}> $tracks
     */
    public static function planFor(string $videoPath, array $tracks, ?int $size = null, ?int $mtime = null): VideoSubtitlePlan
    {
        clearstatcache(true, $videoPath);

        return VideoSubtitlePlan::fromArray([
            'version' => 1,
            'entries' => [[
                'video_id' => 1,
                'path' => $videoPath,
                'fingerprint' => [
                    'size' => $size ?? (int) filesize($videoPath),
                    'mtime' => $mtime ?? (int) filemtime($videoPath),
                ],
                'tracks' => $tracks,
            ]],
        ])->getValue();
    }
}
