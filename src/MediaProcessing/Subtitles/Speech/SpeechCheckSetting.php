<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Speech;

/**
 * Check New Subtitles Against the Speech: when the subtitles New Subtitles lists are checked
 * against the speech of their videos.
 *
 * A check reads the speech of the whole video file once, which takes from about ten seconds to a
 * few minutes for a film, so it runs in Read Speech Profiles, one video at a time and never while
 * a library scan runs, and a check only finds a change: nothing is written until a person syncs.
 */
enum SpeechCheckSetting: string
{
    /** The setting's key in the settings registry. */
    public const string KEY = 'speech_sync.new_subtitles';

    /** No subtitle of New Subtitles is checked, and the tasks and Bazarr still check when they run. */
    case Off = 'off';

    /** A subtitle is checked when a person asks with Check Speech or Sync to Speech. */
    case WhenAsked = 'asked';

    /**
     * Every new subtitle whose timing check found no other subtitle to compare with, or said
     * Timing unclear, is checked by itself, and a person can ask for any other.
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

    /** Check Subtitles from Bazarr Against the Speech: a subtitle Bazarr downloads is checked whatever this setting says. */
    public const string BAZARR_CHECK = 'speech_sync.bazarr_check';

    /** Sync Subtitles from Bazarr to the Speech: a subtitle from Bazarr that the check lines up clearly is synced at once. */
    public const string BAZARR_WRITE = 'speech_sync.bazarr_write';

    /** The one problem the setting brings, which its row shows. */
    public const string WARNING = 'A check reads the whole video file once, which takes the computer\'s time and the drive\'s.';

    /** What the option does, the line under its name in the menu. */
    public function description(): string
    {
        return match ($this) {
            self::Off => 'No subtitle is checked against the speech unless a task or Bazarr asks.',
            self::WhenAsked => 'A subtitle is checked when you click Check Speech or Sync to Speech.',
            self::EveryNewSubtitle => 'A new subtitle is checked by itself when its timing check could not say.',
        };
    }

    /** The setting's value, with the default for a value it does not know. */
    public static function fromSetting(string $value): self
    {
        return self::tryFrom($value) ?? self::EveryNewSubtitle;
    }
}
