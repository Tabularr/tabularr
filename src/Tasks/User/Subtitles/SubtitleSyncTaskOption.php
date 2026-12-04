<?php

declare(strict_types=1);

namespace App\Tasks\User\Subtitles;

use App\Core\Models\Result;
use App\MediaProcessing\Subtitles\Timing\SubtitleSpeed;
use App\MediaProcessing\Subtitles\Timing\SubtitleSyncChange;
use App\Tasks\Execution\TaskRunOptions;

/**
 * The Basic Sync options both sync tasks declare, and the change they resolve to.
 *
 * Edit Subtitles' Basic Sync sends the same keys, so a preset and a preview mean the same for
 * a file and a track.
 */
final class SubtitleSyncTaskOption
{
    public const string OFFSET = 'offset_ms';

    public const string SPEED = 'speed';

    public const string FACTOR = 'speed_factor';

    public const int DEFAULT_OFFSET = 0;

    public const string DEFAULT_SPEED = 'none';

    public const float DEFAULT_FACTOR = 1.0;

    public const array DEFAULTS = [
        self::OFFSET => self::DEFAULT_OFFSET,
        self::SPEED => self::DEFAULT_SPEED,
        self::FACTOR => self::DEFAULT_FACTOR,
    ];

    public const array FIELDS = [
        ['key' => self::OFFSET, 'type' => 'number', 'label' => 'Subtitle Time Offset', 'unit' => 'ms', 'heading' => 'Sync',
            'min' => -SubtitleSyncChange::MAX_OFFSET_MS, 'max' => SubtitleSyncChange::MAX_OFFSET_MS,
            'description' => 'Every cue moves by this many milliseconds. A negative offset shows the subtitles earlier, and a cue that would end before the video starts is removed.'],
        ['key' => self::SPEED, 'type' => 'select', 'label' => 'Subtitle Speed Change', 'heading' => 'Sync',
            'description' => 'Every time is stretched or shrunk from the start of the video, for a subtitle timed to a video at another frame rate. 25 to 23.976 fits a subtitle timed for a 25 fps video to a 23.976 fps one. Custom multiplies every time by the custom speed factor.',
            'options' => [
                ['value' => SubtitleSpeed::None->value, 'label' => 'No Change'],
                ['value' => SubtitleSpeed::FilmToPal->value, 'label' => '23.976 to 25'],
                ['value' => SubtitleSpeed::PalToFilm->value, 'label' => '25 to 23.976'],
                ['value' => SubtitleSpeed::FilmToCinema->value, 'label' => '23.976 to 24'],
                ['value' => SubtitleSpeed::CinemaToFilm->value, 'label' => '24 to 23.976'],
                ['value' => SubtitleSpeed::CinemaToPal->value, 'label' => '24 to 25'],
                ['value' => SubtitleSpeed::PalToCinema->value, 'label' => '25 to 24'],
                ['value' => SubtitleSpeed::Custom->value, 'label' => 'Custom'],
            ]],
        ['key' => self::FACTOR, 'type' => 'number', 'label' => 'Custom Speed Factor', 'unit' => '×', 'heading' => 'Sync',
            'min' => SubtitleSyncChange::MIN_FACTOR, 'max' => SubtitleSyncChange::MAX_FACTOR, 'step' => 0.0001,
            'description' => 'With the Custom speed, every time is multiplied by this factor before the offset. 1.0427 makes the subtitle 4.27% longer.'],
    ];

    /**
     * The change the run's options describe.
     *
     * @return Result<SubtitleSyncChange>
     */
    public static function change(TaskRunOptions $options): Result
    {
        return self::fromValues([
            self::OFFSET => $options->get(self::OFFSET, self::DEFAULT_OFFSET),
            self::SPEED => $options->get(self::SPEED, self::DEFAULT_SPEED),
            self::FACTOR => $options->get(self::FACTOR, self::DEFAULT_FACTOR),
        ]);
    }

    /**
     * The change option values describe, with the task's default for a value that is absent.
     *
     * @param array<string, mixed> $values
     * @return Result<SubtitleSyncChange>
     */
    public static function fromValues(array $values): Result
    {
        return SubtitleSyncChange::fromValues(
            $values[self::OFFSET] ?? self::DEFAULT_OFFSET,
            $values[self::SPEED] ?? self::DEFAULT_SPEED,
            $values[self::FACTOR] ?? self::DEFAULT_FACTOR,
        );
    }
}
