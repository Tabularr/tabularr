<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Speech;

/**
 * How sure a check against the audio is of where the lines belong, in the words the Sync to Audio
 * step shows under How Sure, for the whole subtitle and for each part, each an answer to that
 * question.
 *
 * The words follow the ratio of the search, how much better the lines fit the place Tabularr
 * found than the best place at least two seconds away. Sure starts at {@see SURE_RATIO}, where
 * on the subtitle sync corpus an answer was right in 98 of 100 cases broken on purpose. Fairly
 * sure is an answer Tabularr took under that, which the corpus found right less often, so its
 * sentence asks a person to check a few lines. Not sure is a check that found no place clear
 * enough to move the lines to, the one the row's alert calls No sync found.
 */
enum SpeechCertainty: string
{
    /** The ratio from which an answer is Sure. */
    public const float SURE_RATIO = 5.0;

    case Sure = 'sure';
    case FairlySure = 'fairly_sure';
    case NotSure = 'not_sure';

    /**
     * How sure a whole check is: Not sure when it found no place to move the lines to, which the
     * step shows only for a check that lined the lines up far enough to measure a ratio.
     */
    public static function of(SpeechCheck $check): self
    {
        if ($check->refusal !== null || $check->profileRefusal !== null || $check->waiting) {
            return self::NotSure;
        }

        return $check->acceptedByStandout() ? self::FairlySure : self::ofRatio($check->ratio);
    }

    /** How sure an answer Tabularr took is at a ratio, such as the ratio of one part. */
    public static function ofRatio(float $ratio): self
    {
        return $ratio >= self::SURE_RATIO ? self::Sure : self::FairlySure;
    }

    public function label(): string
    {
        return match ($this) {
            self::Sure => 'Sure',
            self::FairlySure => 'Fairly sure',
            self::NotSure => 'Not sure',
        };
    }
}
