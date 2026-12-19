<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Analysis\Language;

/**
 * How a subtitle's language tag compares with the language its text reads as.
 *
 * `Mislabeled` and `Untagged` are the two a report flags. The other four leave the
 * subtitle alone and say why.
 */
enum LanguageTagVerdict: string
{
    /** The text reads reliably as the tagged language. */
    case Matches = 'matches';

    /** The text reads reliably as a language other than the tagged one. */
    case Mislabeled = 'mislabeled';

    /** The subtitle carries no language tag and its text reads reliably as one language. */
    case Untagged = 'untagged';

    /** The text is too short, mixed or close to judge. */
    case Undetermined = 'undetermined';

    /** The tag names a language the detector cannot read, so no comparison is made. */
    case Unchecked = 'unchecked';

    /** The subtitle has no visible text, so nothing in it can disagree with its tag. */
    case Blank = 'blank';

    /** Whether a report lists the subtitle. */
    public function isFlagged(): bool
    {
        return $this === self::Mislabeled || $this === self::Untagged;
    }
}
