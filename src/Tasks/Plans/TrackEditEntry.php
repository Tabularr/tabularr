<?php

declare(strict_types=1);

namespace App\Tasks\Plans;

/**
 * One file's track-edit instruction: the kept tracks in the desired output order. A source
 * track absent from {@see $tracks} is dropped. {@see $source} lists every track the plan was
 * made from, so the worker can tell a track the plan drops from one the file gained since.
 * The container is informational, because the applier re-derives it.
 *
 * {@see $unsettledPresets} names the presets of a schedule's or a trigger's launch when an earlier
 * run of them left the file's tracks as they are and a run would change them again, so Edit Tracks
 * skips the file rather than change it at every run. It is empty for every other file.
 *
 * {@see $presetSkip} says why a preset of a launch skips the file, so the run lists the file as
 * skipped with that reason, and it is null for a file the presets edit.
 *
 * {@see $repeatCheck} is set on a file a schedule's or a trigger's launch changes once while its
 * presets never settle, so the worker asks the repeat guard again just before it edits the file,
 * and it is null for every other file.
 *
 * {@see $fastRead} is true when the launch planned the file from a fast MediaInfo read that can
 * hide a value a recipe reads, so the worker never applies the plan, because it can name the wrong
 * track: the run either leaves the file to wait for its Detailed MediaInfo, or finds it read since
 * and asks for a new plan.
 *
 * {@see $converts} is true when the launch planned the edit for the MKV the run converts the video
 * to, so the run can say beforehand how many videos it converts. It gives no permission: the run
 * converts a video only while its own option is on.
 */
final readonly class TrackEditEntry implements PlanEntryInterface
{
    /**
     * @param list<TrackSpec> $tracks kept tracks in desired output order
     * @param list<TrackSourceRef> $source
     * @param list<string> $unsettledPresets
     */
    public function __construct(
        public int    $mediaFileId,
        public string $path,
        public string $container,
        public array  $tracks,
        public array  $source,
        public array  $unsettledPresets = [],
        public ?TrackEditPresetSkip $presetSkip = null,
        public ?TrackEditRepeatCheck $repeatCheck = null,
        public bool $fastRead = false,
        public bool $converts = false,
    ) {}

    #[\Override]
    public function targetPath(): string
    {
        return $this->path;
    }
}
