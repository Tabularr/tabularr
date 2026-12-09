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

    /** The setting's value, with the default for a value it does not know. */
    public static function fromSetting(string $value): self
    {
        return self::tryFrom($value) ?? self::EveryNewSubtitle;
    }
}
