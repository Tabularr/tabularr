<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Timing;

use App\MediaProcessing\Subtitles\Cues\CueList;

/**
 * Lines a subtitle up with the speech of its video, from a speech profile of one audio track and
 * the subtitle's cue list, with no file, database, or media tool.
 *
 * The score of a change is the coarse signal of {@see SpeechSignals} summed under every spoken
 * line after the change, where a spoken line is a cue with words a person reads, so a cue of
 * styling or an ASS drawing alone is left out. The search refuses at once when the subtitle has
 * too few spoken lines or spans a small part of the video, and lines up a subtitle that spans
 * part of the video, such as one disc of two, only when its shift is clearly best. It then finds
 * one shift and speed for the whole file at a tenth of a second, folds a steady drift into the
 * speed, splits the subtitle into windows of about six minutes to find cuts, ad breaks, and a
 * second disc, joins the windows that agree into pieces, sets each join at the line that scores
 * best with a bonus for a long pause, and takes out the lines of a scene the video lacks. Every
 * piece is searched again on its own lines, set to the hundredth of a second with the fine
 * signal, and given a drift of its own when one fits. The answer is refused whenever a piece's
 * best shift does not beat the best shift at least two seconds away by a clear ratio, which is
 * higher for a piece whose shift stands apart from the shifts of its neighbors.
 *
 * The method, each threshold, and the measurements behind them are the private design of
 * Subtitle Sync to Speech. A two-hour film of 1,600 lines takes about two seconds and under
 * 40 MB.
 */
final class SpeechAligner
{
    /** The fewest spoken lines a subtitle needs, because fewer lines line up by chance. */
    public const int MIN_SPOKEN_LINES = 40;

    /**
     * The share of the video the subtitle's lines must span, disc by disc, to be searched with no
     * more doubt than any other. A subtitle that spans less, such as one disc of two, is lined up
     * only when its whole-file ratio reaches {@see PART_RATIO}.
     */
    public const float MIN_COVERAGE = 0.55;

    /** The smallest share of the video the subtitle's lines must span, disc by disc, to be searched at all. */
    public const float MIN_PART_COVERAGE = 0.2;

    /** The whole-file ratio a subtitle that spans less than {@see MIN_COVERAGE} of the video needs. */
    public const float PART_RATIO = 1.7;

    /** The farthest the search moves a subtitle either way. */
    public const int MAX_SHIFT_MS = 300_000;

    /** Two shifts closer than this are the same answer, so a rival is at least this far from the best. */
    public const int RIVAL_MS = 2_000;

    /** The ratio one piece for the whole file must reach. */
    public const float ONE_PIECE_RATIO = 1.4;

    /** The ratio each of several pieces must reach. */
    public const float PIECE_RATIO = 1.3;

    /**
     * The ratio a piece of several needs when its shift stands apart from the shift of each
     * neighbor, because the few lines of a short piece reach a ratio of 1.3 to 1.5 by chance.
     */
    public const float APART_PIECE_RATIO = 1.8;

    /**
     * The ratio a piece needs whose shift stands apart from the shift its two neighbors share,
     * because no cut or ad break returns to the shift before it and a chance peak does.
     */
    public const float BLIP_PIECE_RATIO = 3.0;

    /** The ratio a window needs to be sure, and a piece made from an unsure end window needs to stay. */
    public const float SURE_RATIO = 1.5;

    /** The share of the windows that must be sure, unless the whole file's ratio is at least {@see STRONG_RATIO}. */
    public const float MIN_SURE_SHARE = 0.55;

    /** A whole-file ratio that stands on its own, as on a film whose long songs leave many windows without speech. */
    public const float STRONG_RATIO = 2.0;

    /** The length of the windows a subtitle is split into to find its pieces. */
    public const int WINDOW_MS = 360_000;

    /** The fewest lines a sure window holds. */
    public const int SURE_WINDOW_LINES = 10;

    /** A line that starts this much before the latest line before it starts a second disc. */
    public const int DISC_BREAK_MS = 300_000;

    /**
     * The most of the video the discs may span together, more than once over because a second
     * disc can repeat a little of the first. Discs that span more overlap, so the subtitle's
     * lines are out of order and not on two discs.
     */
    public const float MAX_DISC_COVERAGE = 1.25;

    /** How far the fine step moves a piece from its coarse shift either way. */
    public const int FINE_WINDOW_MS = 1_500;

    /** The part of each line's start the fine step scores, because a line appears when its speech starts and lingers after it ends. */
    public const int FINE_SPAN_MS = 1_000;

    /** The length of the stretches whose own shifts a drift is fitted through. */
    public const int DRIFT_STRETCH_MS = 300_000;

    /** The cost, in the units of the coarse signal summed under a line, of moving from one shift to another between two lines. */
    public const float SWITCH_COST = 300.0;

    /** The weight of the bonus a move to another shift gets for the subtitle's pause before the line. */
    public const float SWITCH_PAUSE_BONUS = 15.0;

    /** Two shifts closer than this are one shift when the pieces are chosen. */
    public const int SAME_SHIFT_MS = 300;

    /** The best shifts each window proposes for the pieces. */
    public const int WINDOW_PEAKS = 3;

    /** How far a piece must stand apart from its neighbors' change to stay a piece of its own, as {@see SpeechSearch} measures it. */
    public const float MIN_SEPARATION = 0.5;

    /** The fewest spoken lines a piece of several holds, because a shorter piece places its shift by chance. */
    public const int MIN_PIECE_LINES = 20;

    /** The step, in coarse units, of the search for a subtitle that runs on past the end of the video. */
    public const int WIDE_STEP_UNITS = 10;

    /** How many lines either side of a join the join is searched again among. */
    public const int JOIN_REACH_LINES = 40;

    /** The weight of the bonus a join gets for the pause before it, in the units of a line's score. */
    public const float PAUSE_WEIGHT = 600.0;

    /** How far a stretch of the whole-file drift check is searched from the whole file's shift. */
    public const int DRIFT_SEARCH_MS = 20_000;

    /** The largest ratio reported, which stands for a search whose every other shift scores the same. */
    public const float RATIO_CAP = 1000.0;

    /**
     * The text of an ASS drawing: a move to a point, then only the letters of drawing commands
     * and numbers, which no spoken line is.
     */
    private const string DRAWING = '/^\s*m\s+-?[\d.]+\s+-?[\d.]+(?:\s+(?:[mnlbspc]|-?[\d.]+))*\s*$/i';

    /** The film rate of NTSC video, 24000/1001 frames a second. */
    private const float NTSC_FILM = 24000 / 1001;

    /**
     * Lines a cue list up with a speech profile.
     *
     * @param string $profile One byte for each hundredth of a second, as {@see SpeechSignals} reads it.
     * @param float|null $frameRate The video's frame rate, which picks the speeds tried, or null for none.
     */
    public function align(string $profile, CueList $cues, ?float $frameRate): SpeechAlignment
    {
        $starts = [];
        $ends = [];
        $positions = [];
        foreach ($cues->cues as $position => $cue) {
            // The commands of an ASS drawing are left as a cue's text when its tags are taken
            // out, and a subtitle with effects can hold thousands of them.
            if (DialogueCues::textKey($cue) === '' || preg_match(self::DRAWING, $cue->text) === 1) {
                continue;
            }
            $starts[] = $cue->startMs;
            $ends[] = max($cue->startMs, $cue->endMs);
            $positions[] = $position;
        }
        $lineCount = $cues->count();
        $spoken = count($starts);
        $speeds = self::speedsFor($frameRate);
        if ($spoken < self::MIN_SPOKEN_LINES) {
            return SpeechAlignment::refused($lineCount, SpeechRefusal::TooFewLines, $spoken, 0.0, 0.0, self::ONE_PIECE_RATIO, $speeds, 0.0, 0.0, 0, 1.0);
        }
        $durationMs = strlen($profile) * SpeechSignals::FRAME_MS;
        $breaks = self::discBreaks($starts);
        $coverage = self::coverage($starts, $ends, $breaks, $durationMs);
        if ($breaks !== [] && $coverage > self::MAX_DISC_COVERAGE) {
            // Discs that together span more than the video overlap in time, so the lines are
            // out of order, as when a subtitle lists its signs after its dialogue, and are
            // searched in the order they are spoken.
            $order = array_keys($starts);
            usort($order, static fn(int $a, int $b): int => [$starts[$a], $a] <=> [$starts[$b], $b]);
            $starts = array_map(static fn(int $i): int => $starts[$i], $order);
            $ends = array_map(static fn(int $i): int => $ends[$i], $order);
            $positions = array_map(static fn(int $i): int => $positions[$i], $order);
            $breaks = [];
            $coverage = self::coverage($starts, $ends, $breaks, $durationMs);
        }
        if ($coverage < self::MIN_PART_COVERAGE) {
            return SpeechAlignment::refused($lineCount, SpeechRefusal::CoversTooLittle, $spoken, $coverage, 0.0, self::ONE_PIECE_RATIO, $speeds, 0.0, 0.0, 0, 1.0);
        }

        $search = new SpeechSearch(SpeechSignals::fromProfile($profile), $starts, $ends, $positions);

        return $search->answer($lineCount, $breaks, $coverage, $speeds);
    }

    /**
     * The speeds worth trying for a video of this frame rate: no change, and each conversion from
     * another of 23.976, 24, and 25 frames a second to the video's own rate that changes the
     * length by more than 1%, because 24 to 23.976 is found as a drift. A video at another rate,
     * such as the 29.97 of television, or of no known rate tries the PAL conversion both ways,
     * because a subtitle made for a PAL release meets such a video too, and the 4% it changes the
     * length by is not mistaken for anything else.
     *
     * @return list<SubtitleSpeed>
     */
    public static function speedsFor(?float $frameRate): array
    {
        $rate = $frameRate === null ? null : match (true) {
            abs($frameRate - self::NTSC_FILM) < 0.01 => self::NTSC_FILM,
            abs($frameRate - 24.0) < 0.01 => 24.0,
            abs($frameRate - 25.0) < 0.01 => 25.0,
            default => null,
        };

        return match ($rate) {
            self::NTSC_FILM => [SubtitleSpeed::None, SubtitleSpeed::PalToFilm],
            24.0 => [SubtitleSpeed::None, SubtitleSpeed::PalToCinema],
            25.0 => [SubtitleSpeed::None, SubtitleSpeed::FilmToPal, SubtitleSpeed::CinemaToPal],
            default => [SubtitleSpeed::None, SubtitleSpeed::PalToFilm, SubtitleSpeed::FilmToPal],
        };
    }

    /**
     * The spoken lines that start a second disc: each starts more than {@see DISC_BREAK_MS}
     * before the latest line before it, which is what a second disc pasted after the first looks like.
     *
     * @param list<int> $starts
     * @return list<int>
     */
    private static function discBreaks(array $starts): array
    {
        $breaks = [];
        $latest = 0;
        foreach ($starts as $i => $start) {
            if ($i > 0 && $start < $latest - self::DISC_BREAK_MS) {
                $breaks[] = $i;
                $latest = $start;
            }
            $latest = max($latest, $start);
        }

        return $breaks;
    }

    /**
     * The share of the video the spoken lines span, disc by disc.
     *
     * @param list<int> $starts
     * @param list<int> $ends
     * @param list<int> $breaks
     */
    private static function coverage(array $starts, array $ends, array $breaks, int $durationMs): float
    {
        $span = 0;
        $from = 0;
        foreach ([...$breaks, count($starts)] as $next) {
            $span += max(0, $ends[$next - 1] - $starts[$from]);
            $from = $next;
        }

        return $durationMs > 0 ? $span / $durationMs : 0.0;
    }
}
