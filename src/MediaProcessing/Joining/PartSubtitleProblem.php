<?php

declare(strict_types=1);

namespace App\MediaProcessing\Joining;

/** Why the parts' subtitle files cannot be joined, so the parts are left whole. */
enum PartSubtitleProblem
{
    /** A subtitle file holds images, which cannot be joined. */
    case Images;

    /** A part has an audio file of its own. */
    case ExternalAudio;

    /** A text format whose times the app cannot move. */
    case UnknownFormat;

    /** Some parts have the subtitle file and some do not. */
    case MissingFromPart;

    /** The text holds no cue times. */
    case NoTiming;

    /** A part starts past the largest offset its times can be moved by. */
    case TooLate;

    /** The files' styles or layout differ, so one file cannot hold both. */
    case StylesDiffer;

    /** The file could not be read. */
    case Unreadable;

    /** The file is not UTF-8, and its code page cannot be told. */
    case UnknownEncoding;
}
