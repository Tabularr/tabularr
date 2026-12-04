<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Downloads;

/**
 * The failure reason of a request a subtitle manager answered with an error of its own, as
 * opposed to one it did not answer or refused for a wrong API key, which every other request
 * shares.
 *
 * `Declined` is an action it declined with its own short reason, such as Bazarr's "Subtitles file
 * not found or permission issue.". {@see SubtitleManagerRequestRunner} counts it as a warning
 * rather than a failure of Ask the Subtitle Manager, because the New Subtitles row already says
 * why, while a subtitle manager that does not answer still fails the task, so the Health page says
 * so.
 *
 * `Errored` is any other error status it answered, such as HTTP 500 for the history of one
 * episode. A read of many subtitles leaves out only the subtitle whose request it was and goes on
 * with the others, which the same error may not touch.
 */
enum SubtitleManagerRefusal
{
    case Declined;
    case Errored;
}
