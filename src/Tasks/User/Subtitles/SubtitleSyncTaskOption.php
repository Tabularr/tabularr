<?php

declare(strict_types=1);

namespace App\Tasks\User\Subtitles;

use App\Core\Utils\NameMark;
use App\Core\Models\Result;
use App\MediaProcessing\Subtitles\Timing\SubtitleSpeed;
use App\MediaProcessing\Subtitles\Timing\SubtitleSyncChange;
use App\Tasks\Execution\TaskRunOptions;

/**
 * The sync options both sync tasks declare, and the change they resolve to.
 *
 * Edit Subtitles' Basic Sync sends the same keys, so a preset and a preview mean the same for
 * a file and a track. The Sync Method chooses between those keys and Against the Audio, which
 * Edit Subtitles' Sync to Audio sends with the audio track a person chose, and which finds each
 * subtitle's change by listening to its video instead.
 */
final class SubtitleSyncTaskOption
{
    public const string METHOD = 'sync_method';

    public const string AUDIO_TRACK = 'speech_audio_track';

    /** Which speeds a check against the audio tries besides no change. */
    public const string SPEEDS = 'speech_speeds';

    /** With Against the Audio, whether every line the check would take out is kept where it has a place. */
    public const string KEEP_EVERY_LINE = 'speech_keep_every_line';

    public const bool DEFAULT_KEEP_EVERY_LINE = true;

    /** The changes to and from 25 frames a second, which the aligner tries unless a person chooses. */
    public const string SPEEDS_PAL = 'pal';

    /** No change only. */
    public const string SPEEDS_NONE = 'none';

    /** Every change between 23.976, 24, and 25 frames a second. */
    public const string SPEEDS_ALL = 'all';

    public const string DEFAULT_SPEEDS = self::SPEEDS_PAL;

    /** How many audio tracks the Audio Track menu lists by their place. */
    public const int AUDIO_TRACK_CHOICES = 16;

    /** Moves every cue by the offset and the speed. */
    public const string METHOD_OFFSET = 'offset';

    /** Lines each subtitle up with the audio of its video. */
    public const string METHOD_SPEECH = 'speech';

    public const string DEFAULT_METHOD = self::METHOD_OFFSET;

    /** No audio track is chosen, so the film's original language chooses it. */
    public const string DEFAULT_AUDIO_TRACK = '0';

    public const string OFFSET = 'offset_ms';

    public const string SPEED = 'speed';

    public const string FACTOR = 'speed_factor';

    public const int DEFAULT_OFFSET = 0;

    public const string DEFAULT_SPEED = 'none';

    public const float DEFAULT_FACTOR = 1.0;

    public const array DEFAULTS = [
        self::METHOD => self::DEFAULT_METHOD,
        self::AUDIO_TRACK => self::DEFAULT_AUDIO_TRACK,
        self::SPEEDS => self::DEFAULT_SPEEDS,
        self::KEEP_EVERY_LINE => self::DEFAULT_KEEP_EVERY_LINE,
        self::OFFSET => self::DEFAULT_OFFSET,
        self::SPEED => self::DEFAULT_SPEED,
        self::FACTOR => self::DEFAULT_FACTOR,
    ];

    public const array FIELDS = [
        ['key' => self::METHOD, 'type' => 'select', 'label' => 'Sync Method', 'heading' => 'Sync',
            'description' => 'Against the Audio lines each subtitle up with the audio of its video and leaves a subtitle the audio does not line up clearly as it was. Offset and Speed moves every cue by the offset and the speed below.',
            'options' => [
                ['value' => self::METHOD_OFFSET, 'label' => 'Offset and Speed'],
                ['value' => self::METHOD_SPEECH, 'label' => 'Against the Audio'],
            ]],
        ['key' => self::AUDIO_TRACK, 'type' => 'select', 'label' => 'Audio Track', 'heading' => 'Sync',
            'description' => 'With ' . NameMark::OPEN . 'Against the Audio' . NameMark::CLOSE . ', the audio track to listen to. ' . NameMark::OPEN . 'Original Language' . NameMark::CLOSE . ' listens to the track in the film\'s original language, and Track 1 is the first audio track of the video.',
            'options' => self::AUDIO_TRACK_OPTIONS],
        ['key' => self::SPEEDS, 'type' => 'select', 'label' => 'Speeds to Try', 'heading' => 'Sync',
            'description' => 'With Against the Audio, the speed changes the check tries besides no change. Changes to and from 25 fps tries a subtitle timed for a 25 fps video on a 23.976 or 24 fps video, and the other way. Every Frame Rate Change also tries 23.976 to 24 and 24 to 23.976.',
            'options' => [
                ['value' => self::SPEEDS_PAL, 'label' => 'Changes to and from 25 fps'],
                ['value' => self::SPEEDS_ALL, 'label' => 'Every Frame Rate Change'],
                ['value' => self::SPEEDS_NONE, 'label' => 'No Change Only'],
            ]],
        ['key' => self::KEEP_EVERY_LINE, 'type' => 'checkbox', 'label' => 'Keep Every Line', 'heading' => 'Sync',
            'description' => 'With Against the Audio, the sync takes out no line. A line the check would take out is moved with the lines around it, and a line of a scene the video does not have, which has no place between them, is kept after the line before it and shows for its own length, and the lines of such a scene follow one another.'],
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
            'description' => 'With the ' . NameMark::OPEN . 'Custom' . NameMark::CLOSE . ' speed, every time is multiplied by this factor before the offset. 1.0427 makes the subtitle 4.27% longer.'],
    ];

    /** The Audio Track menu: the track in the film's original language, then the tracks by their place. */
    private const array AUDIO_TRACK_OPTIONS = [
        ['value' => '0', 'label' => 'Original Language'],
        ['value' => '1', 'label' => 'Track 1'],
        ['value' => '2', 'label' => 'Track 2'],
        ['value' => '3', 'label' => 'Track 3'],
        ['value' => '4', 'label' => 'Track 4'],
        ['value' => '5', 'label' => 'Track 5'],
        ['value' => '6', 'label' => 'Track 6'],
        ['value' => '7', 'label' => 'Track 7'],
        ['value' => '8', 'label' => 'Track 8'],
        ['value' => '9', 'label' => 'Track 9'],
        ['value' => '10', 'label' => 'Track 10'],
        ['value' => '11', 'label' => 'Track 11'],
        ['value' => '12', 'label' => 'Track 12'],
        ['value' => '13', 'label' => 'Track 13'],
        ['value' => '14', 'label' => 'Track 14'],
        ['value' => '15', 'label' => 'Track 15'],
        ['value' => '16', 'label' => 'Track 16'],
    ];

    /** Whether the run syncs each subtitle against the audio of its video. */
    public static function againstTheSpeech(TaskRunOptions $options): bool
    {
        return $options->get(self::METHOD, self::DEFAULT_METHOD) === self::METHOD_SPEECH;
    }

    /**
     * Whether the run keeps every line the check would take out, from a run's options or from the
     * options of an Edit Subtitles request.
     *
     * @param TaskRunOptions|array<string, mixed> $options
     */
    public static function keepsEveryLine(TaskRunOptions|array $options): bool
    {
        $value = $options instanceof TaskRunOptions ? $options->get(self::KEEP_EVERY_LINE, self::DEFAULT_KEEP_EVERY_LINE) : ($options[self::KEEP_EVERY_LINE] ?? self::DEFAULT_KEEP_EVERY_LINE);

        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    /** The audio track the run listens to, by its place among the video's audio tracks from 0, or null when the language chooses it. */
    public static function audioStream(TaskRunOptions $options): ?int
    {
        $track = $options->get(self::AUDIO_TRACK, self::DEFAULT_AUDIO_TRACK);
        $number = is_numeric($track) ? (int) $track : 0;

        return $number > 0 ? $number - 1 : null;
    }

    /**
     * The speeds a check against the audio tries for this Speeds to Try value, or null for the
     * aligner's own, which are the changes to and from 25 frames a second.
     *
     * @return list<SubtitleSpeed>|null
     */
    public static function speedsOf(mixed $value): ?array
    {
        return match ($value) {
            self::SPEEDS_NONE => [SubtitleSpeed::None],
            self::SPEEDS_ALL => [
                SubtitleSpeed::None,
                SubtitleSpeed::PalToFilm,
                SubtitleSpeed::FilmToPal,
                SubtitleSpeed::PalToCinema,
                SubtitleSpeed::CinemaToPal,
                SubtitleSpeed::CinemaToFilm,
                SubtitleSpeed::FilmToCinema,
            ],
            default => null,
        };
    }

    /**
     * The speeds the run tries against the audio, or null for the aligner's own.
     *
     * @return list<SubtitleSpeed>|null
     */
    public static function speeds(TaskRunOptions $options): ?array
    {
        return self::speedsOf($options->get(self::SPEEDS, self::DEFAULT_SPEEDS));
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
