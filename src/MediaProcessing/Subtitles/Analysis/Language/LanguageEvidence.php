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

    /** The subtitle has no visible text, by {@see \App\MediaProcessing\Subtitles\Cues\CueList::isBlank()}, so no language was read. */
    case Blank = 'blank';

    /** Why a detection could not be trusted, as a phrase for a run log. */
    public function reason(): string
    {
        return match ($this) {
            self::Sufficient => 'enough text in one language',
            self::TooShort => 'too little text',
            self::Mixed => 'two languages share the lines',
            self::Close => 'two close languages score alike',
            self::Unrecognized => 'too few words of any known language',
            self::Blank => 'no visible text',
        };
    }

    /**
     * Why a detection that is not reliable leaves the language open, as a clause a person reads
     * after "because", such as "there is too little text to tell". The tasks that set a language
     * from the text name it when they leave a subtitle for a person to choose.
     */
    public function whyUnsure(): string
    {
        return match ($this) {
            self::Sufficient => 'the text does not read clearly enough as one language',
            self::TooShort => 'there is too little text to tell',
            self::Mixed => 'two languages share the lines',
            self::Close => 'two close languages read alike in it',
            self::Unrecognized => 'too few of its words belong to a language Tabularr knows',
            self::Blank => 'it has no visible text',
        };
    }
}
