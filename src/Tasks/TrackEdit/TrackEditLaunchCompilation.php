<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit;

use App\Core\Utils\NameMark;
use App\Core\Utils\CountFormatter;

/**
 * What {@see TrackEditLaunchPlanner} compiled for one launch: the plan the worker executes,
 * the files a preset skips, which the plan keeps with the reason so the run lists them, the files
 * Tracks to Keep left as they are
 * because their titles have no original language on record, each with its reason, how many
 * tracks of how many files the plan leaves out, and how many videos the run converts to MKV.
 */
final readonly class TrackEditLaunchCompilation
{
    /**
     * @param array{version: int, entries: list<array<string, mixed>>} $plan
     * @param list<array{media_file_id: int, path: string, reason: string}> $skipped
     * @param list<array{media_file_id: int, path: string, reason: string}> $left
     */
    public function __construct(
        public array $plan,
        public array $skipped = [],
        public array $left = [],
        public int $removedTracks = 0,
        public int $filesLosingTracks = 0,
        public int $convertedFiles = 0,
    ) {}

    /** The sentences of the launch result that count the removed tracks, the converted videos, the skipped files, and the files left as they are, or ''. */
    public function summary(): string
    {
        $sentences = [];
        if ($this->removedTracks > 0) {
            $sentences[] = sprintf(
                'The presets remove %s of %s.',
                CountFormatter::withNoun($this->removedTracks, 'track', 'tracks'),
                CountFormatter::withNoun($this->filesLosingTracks, 'file', 'files'),
            );
        }
        if ($this->convertedFiles > 0) {
            $sentences[] = $this->convertedFiles === 1
                ? '1 video is converted to MKV with its edits.'
                : sprintf('%s videos are converted to MKV with their edits.', CountFormatter::format($this->convertedFiles));
        }
        $skipped = count($this->skipped);
        if ($skipped > 0) {
            $sentences[] = $skipped === 1
                ? '1 file is skipped by its presets.'
                : sprintf('%s files are skipped by their presets.', CountFormatter::format($skipped));
        }
        $left = count(array_unique(array_column($this->left, 'media_file_id')));
        if ($left > 0) {
            $sentences[] = $left === 1
                ? NameMark::fromStars('*Tracks to Keep* leaves 1 file as it is, because its title has no original language on record.')
                : sprintf(NameMark::fromStars('*Tracks to Keep* leaves %s files as they are, because their titles have no original language on record.'), CountFormatter::format($left));
        }

        return implode(' ', $sentences);
    }
}
