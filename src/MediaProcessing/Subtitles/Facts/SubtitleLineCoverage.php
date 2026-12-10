<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Facts;

/**
 * Whether a subtitle should run the whole video, which {@see SubtitleTimingFit} asks before it
 * says that cues stopping early need a look, and whether a subtitle nobody marked as forced has
 * so few lines that it may be one.
 *
 * A forced subtitle shows only the lines a viewer would not understand otherwise, such as signs
 * and dialogue in another language, so it may end long before the video does. A track titled
 * as signs, songs, or forced does the same whether or not its forced flag is set, because many
 * releases leave the flag off. A subtitle file's name is not read for such a word, because the
 * name starts with the video's own title, and a film may be called "Signs".
 *
 * A forced subtitle that neither its flag nor its title marks is told by how few spoken lines
 * it has, as {@see mayBeForced()} says. The thresholds were set on the subtitle sync corpus, the
 * private plans/SUBTITLE_SYNC_CORPUS.md, whose 18,066 text tracks name their forced flags: the
 * rule finds 686 of the 717 tracks marked forced there, 96%, and flags none of the 17,256 full
 * tracks, where a full track's spoken lines are at most 2.4 times fewer than another full track's
 * in its language, and never fewer than 3.6 a minute.
 */
final class SubtitleLineCoverage
{
    /** A title word that names a subtitle of some lines. */
    private const string SOME_LINES_TITLE = '/\b(?:signs?|songs?|forced)\b/i';

    /** How many times a subtitle's spoken lines another subtitle in its language must have for the subtitle to be called forced. */
    public const int SIBLING_RATIO = 3;

    /** The spoken lines a minute of the video under which a subtitle with no other subtitle in its language to compare with is called forced. */
    public const float LINES_PER_MINUTE = 2.0;

    /**
     * @param bool $forced whether the subtitle is forced, by its flag or its file name
     * @param string $trackTitle a track's title, or '' for a subtitle file
     */
    public static function runsTheWholeVideo(bool $forced, string $trackTitle = ''): bool
    {
        return !$forced && preg_match(self::SOME_LINES_TITLE, $trackTitle) !== 1;
    }

    /**
     * Whether a subtitle that should run the whole video has so few spoken lines that it may be
     * a forced subtitle: when another subtitle in its language has at least
     * {@see SIBLING_RATIO} times its lines, and when there is none, when it has fewer than
     * {@see LINES_PER_MINUTE} lines a minute of the video. A subtitle with no video length and no
     * other subtitle to compare with is not judged.
     *
     * @param int|null $videoMs the video's length, or null when no scan has read it
     */
    public static function mayBeForced(SubtitleLineCounts $counts, ?int $videoMs): bool
    {
        if ($counts->siblingLines !== null) {
            return $counts->siblingLines >= self::SIBLING_RATIO * max(1, $counts->spokenLines);
        }
        if ($videoMs === null || $videoMs <= 0) {
            return false;
        }

        return $counts->spokenLines * 60_000 < self::LINES_PER_MINUTE * $videoMs;
    }
}
