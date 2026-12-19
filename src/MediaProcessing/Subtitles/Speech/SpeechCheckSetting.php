<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Speech;

use App\Core\Utils\NameMark;

/**
 * Check New Subtitles Against the Audio: when the subtitles New Subtitles lists are checked
 * against the audio of their videos.
 *
 * A check reads the audio of the whole video file once, which takes from about ten seconds to a
 * few minutes for a film, so it runs in Read Audio for Subtitle Checks, one video at a time and
 * never while a library scan runs, and a check only finds a change: nothing is written until a person syncs.
 */
enum SpeechCheckSetting: string
{
    /** The setting's key in the settings registry. */
    public const string KEY = 'speech_sync.new_subtitles';

    /** No subtitle of New Subtitles is checked, and the tasks and Bazarr still check when they run. */
    case Off = 'off';

    /** A subtitle is checked when a person asks with Check Against Audio or Sync to Audio. */
    case WhenAsked = 'asked';

    /**
     * Every subtitle New Subtitles lists is checked in the background, whatever brought it and
     * whatever its timing check found.
     */
    case EveryNewSubtitle = 'every';

    /** The option's name. */
    public function label(): string
    {
        return match ($this) {
            self::Off => 'Off',
            self::WhenAsked => 'When Asked',
            self::EveryNewSubtitle => 'For Every New Subtitle',
        };
    }

    /** Check Subtitles from Bazarr Against the Audio: a subtitle Bazarr downloads is checked whatever this setting says. */
    public const string BAZARR_CHECK = 'speech_sync.bazarr_check';

    /** Sync Subtitles from Bazarr to the Audio: a subtitle from Bazarr that the check lines up clearly is synced at once. */
    public const string BAZARR_WRITE = 'speech_sync.bazarr_write';

    /** The one problem the setting brings, which its row shows. */
    public const string WARNING = 'Each check reads the whole video file once, which can take a few minutes for a long video and keeps the processor and the drive busy while it runs.';

    /** What the option does, the line under its name in the menu. */
    public function description(): string
    {
        return match ($this) {
            self::Off => 'No subtitle is checked against the audio unless a task or Bazarr asks.',
            self::WhenAsked => NameMark::fromStars('A subtitle is checked when you click *Check Against Audio* or *Sync to Audio*.'),
            self::EveryNewSubtitle => 'Every new subtitle is checked in the background.',
        };
    }

    /** The setting's value, with the default for a value it does not know. */
    public static function fromSetting(string $value): self
    {
        return self::tryFrom($value) ?? self::EveryNewSubtitle;
    }
}
