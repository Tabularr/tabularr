<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Facts;

/**
 * Whether a subtitle should run the whole video, which {@see SubtitleTimingFit} asks before it
 * says that cues stopping early need a look.
 *
 * A forced subtitle shows only the lines a viewer would not understand otherwise, such as signs
 * and dialogue in another language, so it may end long before the video does. A track titled
 * as signs, songs, or forced does the same whether or not its forced flag is set, because many
 * releases leave the flag off. A subtitle file's name is not read for such a word, because the
 * name starts with the video's own title, and a film may be called "Signs".
 */
final class SubtitleLineCoverage
{
    /** A title word that names a subtitle of some lines. */
    private const string SOME_LINES_TITLE = '/\b(?:signs?|songs?|forced)\b/i';

    /**
     * @param bool $forced whether the subtitle is forced, by its flag or its file name
     * @param string $trackTitle a track's title, or '' for a subtitle file
     */
    public static function runsTheWholeVideo(bool $forced, string $trackTitle = ''): bool
    {
        return !$forced && preg_match(self::SOME_LINES_TITLE, $trackTitle) !== 1;
    }
}
