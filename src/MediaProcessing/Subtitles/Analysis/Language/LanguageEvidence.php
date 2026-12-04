<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Analysis\Language;

/**
 * Why a detection is as confident as it is.
 *
 * Only `Sufficient` can carry a reliable detection. Every other case explains a low
 * confidence to the caller, so a report can say "too little text" rather than show a number.
 */
enum LanguageEvidence: string
{
    /** The text is long enough and one language leads clearly. */
    case Sufficient = 'sufficient';

    /** The text holds too few letters or common words to judge. */
    case TooShort = 'too_short';

    /** A second language holds a large share of the lines, as in a dual-language subtitle. */
    case Mixed = 'mixed';

    /** The runner-up scores close to the leader, as close neighbors such as Danish and Norwegian can. */
    case Close = 'close';

    /** Few words match any known language of the script, so the text may be in a language the detector does not know. */
    case Unrecognized = 'unrecognized';

    /** Why a detection could not be trusted, as a phrase for a run log. */
    public function reason(): string
    {
        return match ($this) {
            self::Sufficient => 'enough text in one language',
            self::TooShort => 'too little text',
            self::Mixed => 'two languages share the lines',
            self::Close => 'two close languages score alike',
            self::Unrecognized => 'too few words of any known language',
        };
    }
}
