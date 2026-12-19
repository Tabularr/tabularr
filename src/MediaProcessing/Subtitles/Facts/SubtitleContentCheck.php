<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Facts;

use App\Core\Utils\NameMark;
use App\Core\Utils\CountFormatter;

/**
 * One check Tabularr runs on a subtitle's content when the subtitle arrives, whose finding a row of
 * New Subtitles shows as an alert: the label names the problem in at most three words, and the
 * label's tooltip gives the count, one example, and the step of Edit Subtitles that changes it.
 *
 * A new check is a case here with its words, and the reader that counts it:
 * {@see SubtitleContentFactsReader} counts {@see Ads} with the cleaner, and
 * {@see SubtitleFixChecks} counts the checks that Fix Subtitles answers, by the reason the fixer
 * gives each change.
 */
enum SubtitleContentCheck: string
{
    /**
     * Cues the cleaner would remove as advertisements, with the cleaning the Fix tasks run, which
     * keeps every credit of the people or the company that made the subtitle.
     */
    case Ads = 'ads';

    /**
     * Cues that credit the people or the company that made the subtitle, which Clean removes and
     * the Fix tasks keep. A subtitle from a disc or a streaming service holds such credits, so
     * this finding raises no alert and its sentence follows the cleaner's in the row's tooltip.
     */
    case Credits = 'credits';

    /**
     * Cues that hold a line longer than the wrap length of Fix Subtitles, measured as Fix measures
     * a line, without its brackets, parentheses, quotation marks, slashes, music notes, and tags,
     * so the count is the cues Fix wraps and a plain count of characters can be higher.
     */
    case LongLines = 'long_lines';

    /**
     * Cues that hold a mistake no correct subtitle holds, which Repair Text Errors of Fix
     * Subtitles or the text corrections of the cleaner would repair, such as a malformed timing
     * line that the cleaner removes before Fix wraps a line.
     */
    case TextErrors = 'text_errors';

    /** The alert's short label, which follows CODING_STANDARDS "Alert labels". */
    public function label(): string
    {
        return match ($this) {
            self::Ads => 'Ads found',
            self::Credits => 'Credits',
            self::LongLines => 'Long lines',
            self::TextErrors => 'Text errors',
        };
    }

    /**
     * The alert's whole sentence for its tooltip: how many cues the check found, one of them as
     * an example, and where a person changes them.
     *
     * @param string $example the text of one cue the check found, on one line, or empty
     * @param bool $inEditSubtitles whether the sentence stands in Edit Subtitles, where Clean and Fix are named without the dialog the person is already in
     */
    public function sentence(int $count, string $example, bool $inEditSubtitles = false): string
    {
        $clean = $inEditSubtitles ? 'Clean' : 'Clean in Edit Subtitles';
        $fix = $inEditSubtitles ? 'Fix' : 'Fix in Edit Subtitles';
        $such = $example === '' ? '' : ', such as "' . $example . '"';
        $asIn = $example === '' ? '' : ', as in "' . $example . '"';
        $them = $count === 1 ? 'it' : 'them';

        return match ($this) {
            self::Ads => 'The cleaner would remove ' . CountFormatter::withNoun($count, 'cue as an advertisement', 'cues as advertisements') . $such . '. ' . $clean . ' removes ' . $them . '.',
            self::Credits => 'The subtitle credits the people or the company that made it in ' . CountFormatter::withNoun($count, 'cue', 'cues') . $such . ', which ' . $clean . NameMark::fromStars(' removes and Fix keeps unless *Remove Subtitle Credits* is on.'),
            self::LongLines => CountFormatter::withNoun($count, 'cue holds', 'cues hold') . ' a line that is longer than the wrap length as Fix measures it, leaving out brackets, quotation marks, and music notes' . $such . '. ' . $fix . ' wraps ' . $them . NameMark::fromStars(' when *Wrap Long Lines* is on.'),
            self::TextErrors => CountFormatter::withNoun($count, 'cue holds', 'cues hold') . ' a text error, such as a character that a wrong encoding broke, a letter that OCR misread, an escape code, or the timing line of another cue' . $asIn . '. ' . $fix . ' repairs ' . $them . NameMark::fromStars(' when *Repair Text Errors* and *Subtitle Cleaning* are on.'),
        };
    }
}
