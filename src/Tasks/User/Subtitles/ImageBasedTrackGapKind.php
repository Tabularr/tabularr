<?php

declare(strict_types=1);

namespace App\Tasks\User\Subtitles;

/**
 * Why {@see ImageBasedTrackReader} cannot read an image-based subtitle track, which the task that
 * asked names with a skip reason it declares itself.
 */
enum ImageBasedTrackGapKind
{
    /** A VobSub track of a VOB or an MPG file, which holds neither its language nor its colors, with no IFO file that gives them. */
    case ProgramStream;
    /** A track tagged undetermined, whose language picks no model. */
    case Undetermined;
    /** A track in a language the run's languages leave out. */
    case LeftOut;
    /** A track in a language Tabularr has no Tesseract model of. */
    case NoModel;
    /** A track whose language's model is not installed. */
    case ModelNotInstalled;
}
