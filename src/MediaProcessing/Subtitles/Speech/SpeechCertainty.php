<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Speech;

/**
 * How sure a check against the audio is of where the lines belong, in the word the Sync to Audio
 * step shows under How Sure, for the whole subtitle and for each part.
 *
 * The word follows the ratio of the search, how much better the lines fit the place Tabularr
 * found than the best place at least two seconds away. Clear starts at {@see CLEAR_RATIO}, where
 * on the subtitle sync corpus an answer was right in 98 of 100 cases broken on purpose. Clear
 * Enough is an answer Tabularr took under that, which the corpus found right less often, so its
 * sentence asks a person to check a few lines. Unclear is a check that found no place clear
 * enough to move the lines to, the one the row's alert calls Audio sync unclear. The levels and
 * their figures are in the private notes' plans/SUBTITLE_SYNC_DESIGN.md "How sure the step says
 * it is".
 */
enum SpeechCertainty: string
{
    /** The ratio from which an answer is Clear. */
    public const float CLEAR_RATIO = 5.0;

    case Clear = 'clear';
    case ClearEnough = 'clear_enough';
    case Unclear = 'unclear';

    /**
     * How sure a whole check is: Unclear when it found no place to move the lines to, which the
     * step shows only for a check that lined the lines up far enough to measure a ratio.
     */
    public static function of(SpeechCheck $check): self
    {
        if ($check->refusal !== null || $check->profileRefusal !== null || $check->waiting) {
            return self::Unclear;
        }

        return $check->acceptedByStandout() ? self::ClearEnough : self::ofRatio($check->ratio);
    }

    /** How sure an answer Tabularr took is at a ratio, such as the ratio of one part. */
    public static function ofRatio(float $ratio): self
    {
        return $ratio >= self::CLEAR_RATIO ? self::Clear : self::ClearEnough;
    }

    public function label(): string
    {
        return match ($this) {
            self::Clear => 'Clear',
            self::ClearEnough => 'Clear enough',
            self::Unclear => 'Unclear',
        };
    }
}
