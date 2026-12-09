<?php

declare(strict_types=1);

namespace App\Tasks\User\Subtitles;

use App\Core\Models\Result;
use App\MediaProcessing\Subtitles\Timing\SubtitleSpeed;
use App\MediaProcessing\Subtitles\Timing\SubtitleSyncChange;
use App\Tasks\Execution\TaskRunOptions;

/**
 * The sync options both sync tasks declare, and the change they resolve to.
 *
 * Edit Subtitles' Basic Sync sends the same keys, so a preset and a preview mean the same for
 * a file and a track. The Sync Method chooses between those keys and Against the Speech, which
 * Edit Subtitles' Sync to Speech sends with the audio track a person chose, and which finds each
 * subtitle's change by listening to its video instead.
 */
final class SubtitleSyncTaskOption
{
    public const string METHOD = 'sync_method';

    public const string AUDIO_TRACK = 'speech_audio_track';

    /** Moves every cue by the offset and the speed. */
    public const string METHOD_OFFSET = 'offset';

    /** Lines each subtitle up with the speech of its video. */
    public const string METHOD_SPEECH = 'speech';

    public const string DEFAULT_METHOD = self::METHOD_OFFSET;

    /** No audio track is chosen, so the film's original language chooses it. */
    public const int DEFAULT_AUDIO_TRACK = 0;

    public const string OFFSET = 'offset_ms';

    public const string SPEED = 'speed';

    public const string FACTOR = 'speed_factor';

    public const int DEFAULT_OFFSET = 0;

    public const string DEFAULT_SPEED = 'none';

    public const float DEFAULT_FACTOR = 1.0;

    public const array DEFAULTS = [
        self::METHOD => self::DEFAULT_METHOD,
        self::AUDIO_TRACK => self::DEFAULT_AUDIO_TRACK,
        self::OFFSET => self::DEFAULT_OFFSET,
        self::SPEED => self::DEFAULT_SPEED,
        self::FACTOR => self::DEFAULT_FACTOR,
    ];

    public const array FIELDS = [
        ['key' => self::METHOD, 'type' => 'select', 'label' => 'Sync Method', 'heading' => 'Sync',
            'description' => 'Against the Speech lines each subtitle up with the speech of its video and leaves a subtitle the speech does not line up clearly as it was. Offset and Speed moves every cue by the offset and the speed below.',
            'options' => [
                ['value' => self::METHOD_OFFSET, 'label' => 'Offset and Speed'],
                ['value' => self::METHOD_SPEECH, 'label' => 'Against the Speech'],
            ]],
        ['key' => self::AUDIO_TRACK, 'type' => 'number', 'label' => 'Audio Track', 'heading' => 'Sync', 'min' => 0, 'max' => 99,
            'description' => 'With Against the Speech, the audio track to listen to, counted from 1 among the video\'s audio tracks. 0 listens to the track in the film\'s original language.'],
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

    /** Whether the run syncs each subtitle against the speech of its video. */
    public static function againstTheSpeech(TaskRunOptions $options): bool
    {
        return $options->get(self::METHOD, self::DEFAULT_METHOD) === self::METHOD_SPEECH;
    }

    /** The audio track the run listens to, by its place among the video's audio tracks from 0, or null when the language chooses it. */
    public static function audioStream(TaskRunOptions $options): ?int
    {
        $track = $options->get(self::AUDIO_TRACK, self::DEFAULT_AUDIO_TRACK);
        $number = is_numeric($track) ? (int) $track : 0;

        return $number > 0 ? $number - 1 : null;
    }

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
