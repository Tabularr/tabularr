<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Timing;

use App\MediaProcessing\Subtitles\Cues\Cue;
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
 * higher for a piece whose shift stands apart from the shifts of its neighbors, unless the shift
 * stands far above the scores of every shift far from it, which another video's subtitle never
 * does. A subtitle that is already in sync is never moved: an answer of one piece within half a
 * second of no change is no change, a fine step that leaps from a best shift of no change is
 * not taken, a run of lines listed after the dialogue that starts again earlier, such as a song,
 * is no second disc, and a subtitle the search would refuse is left as it is when the whole
 * file's best shift is no change.
 *
 * The method, each threshold, and the measurements behind them are the private design of
 * Subtitle Sync to Audio. A two-hour film of 1,600 lines takes about two seconds and under
 * 40 MB.
 */
final class SpeechAligner
{
    /** The fewest spoken lines a subtitle needs, because fewer lines line up by chance. */
    public const int MIN_SPOKEN_LINES = 40;

    /**
     * The most other lines a spoken line shares time with in {@see sharingTimeWithAll()}, because
     * a spoken line meets at most the line before it and the line after it, and a line over more
     * is a credit or a sign held on screen.
     */
    public const int MOST_LINES_BESIDE = 2;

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

    /**
     * The share of the lines of a disc's first piece that must start near the lines of the next
     * piece for the first piece to need {@see BLIP_PIECE_RATIO}, because two runs of one subtitle
     * never share a stretch of the video, and a chance peak can put an opening there.
     */
    public const float SHARED_STRETCH_SHARE = 0.5;

    /** How close to a line of the next piece a line must start to share its stretch, in ms. */
    public const int SHARED_LINE_MS = 5_000;

    /** The ratio a window needs to be sure, and a piece made from an unsure end window needs to stay. */
    public const float SURE_RATIO = 1.5;

    /** The share of the windows that must be sure, unless the whole file's ratio is at least {@see STRONG_RATIO}. */
    public const float MIN_SURE_SHARE = 0.55;

    /** A whole-file ratio that stands on its own, as on a film whose long songs leave many windows without speech. */
    public const float STRONG_RATIO = 2.0;

    /** The length of the windows a subtitle is split into to find its pieces. */
    public const int WINDOW_MS = 360_000;

    /** The length of the short windows whose clear shifts the pieces are chosen among too. */
    public const int SHORT_WINDOW_MS = 120_000;

    /** The fewest lines a sure window holds. */
    public const int SURE_WINDOW_LINES = 10;

    /** A line that starts this much before the latest line before it starts a second disc. */
    public const int DISC_BREAK_MS = 300_000;

    /** How far a second disc's first line may land before the first disc's last line ends, because a second disc can repeat a little of the first. */
    public const int DISC_OVERLAP_MS = 60_000;

    /**
     * How well, as a share of their own best score over the median, the lines of a second disc
     * that lands inside the first must score at their listed times to be taken for lines listed
     * out of order. A true second disc scores there no better than the median.
     */
    public const float IN_PLACE_SHARE = 0.25;

    /**
     * The most of the video the discs may span together, more than once over because a second
     * disc can repeat a little of the first. Discs that span more overlap, so the subtitle's
     * lines are out of order and not on two discs.
     */
    public const float MAX_DISC_COVERAGE = 1.25;

    /**
     * How near no change an answer of one piece at no speed change is left as no change, and how
     * near no change the whole file's best shift must be for a subtitle the search would refuse
     * to be left as it is, because a subtitle that is already right is never moved and often has
     * too little speech to be sure of.
     */
    public const int UNCHANGED_MS = 500;

    /**
     * How near no change an answer is left as no change for a check whose verdict New Subtitles
     * shows. A subtitle in sync measures up to about 200 ms early, because the fine step puts a
     * line on the onset of the speech, and one moved by half a second measures at least about
     * 300 ms, so a window midway between keeps the first in sync and never the second.
     */
    public const int VERDICT_UNCHANGED_MS = 250;

    /**
     * The most of a subtitle's lines, as a share, that the parts of an answer may put out of the
     * order of the file once their joins are mended. An answer whose parts cross over more lines
     * is refused, because such an answer is more often wrong than right, and a wrong one can
     * leave a subtitle that was nearly in sync far worse than it was.
     */
    public const float MAX_CROSSING_SHARE = 0.01;

    /** The ratio the whole file's best shift needs to leave a subtitle as it is. */
    public const float UNCHANGED_RATIO = 1.2;

    /**
     * How far the fine step may move a subtitle whose whole-file best shift is no change before
     * the move is taken for a stray peak of the fine signal and the subtitle is left as it is.
     */
    public const int FINE_LEAP_MS = 500;

    /** How far the fine step moves a piece from its coarse shift either way. */
    public const int FINE_WINDOW_MS = 1_500;

    /** The part of each line's start the fine step scores, because a line appears when its speech starts and lingers after it ends. */
    public const int FINE_SPAN_MS = 1_000;

    /** The longest stretch whose own shift a drift is fitted through. */
    public const int DRIFT_STRETCH_MS = 300_000;

    /** The shortest stretch whose own shift a drift is fitted through, which a short episode's are. */
    public const int MIN_DRIFT_STRETCH_MS = 120_000;

    /** The fewest lines a stretch needs to count in a drift's fit. */
    public const int MIN_DRIFT_STRETCH_LINES = 15;

    /** The least a piece's drift moves its last stretch from its first, below which no drift is kept. */
    public const int MIN_DRIFT_MS = 400;

    /** How near the fitted drift three quarters of a piece's stretches must lie. */
    public const int DRIFT_FIT_MS = 400;

    /**
     * The share by which a drift must raise a piece's fine score, and a third of it the whole
     * file's coarse score, because a chance slope raises a score a little too.
     */
    public const float DRIFT_GAIN = 0.03;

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

    /** The shifts at least this far from the best are the ones its standout is measured against. */
    public const int CHANCE_MS = 10_000;

    /**
     * How many spreads of the far shifts' scores the whole file's best must stand above their mean
     * for a subtitle the ratios would refuse to be lined up all the same, as {@see SpeechSearch}
     * measures it. Another video's subtitle reached 5.4 on the corpus, and 4.3 where a window
     * agreed with its best.
     */
    public const float STANDOUT = 5.0;

    /**
     * The standout that makes a piece of several clear whatever its ratio, higher than
     * {@see STANDOUT} because a piece of few lines stands out by chance more easily than a whole file.
     */
    public const float PIECE_STANDOUT = 7.0;

    /**
     * The ratio an answer reports needing when it was taken for its standout rather than its ratio,
     * which no ratio falls under. The step then says why it was taken instead of naming a ratio.
     */
    public const float STANDOUT_NEEDS_NO_RATIO = 1.0;

    /** How near the whole file's best change a window's own best shift must lie to agree with a standout. */
    public const int STANDOUT_AGREE_MS = 500;

    /**
     * The share of the spoken lines that the pieces the search found must place within
     * {@see STANDOUT_AGREE_MS} of a change taken for its standout. On the subtitle sync corpus every
     * right answer of the standout path had at least 73% of its lines in such pieces, while seven
     * wrong ones, subtitles with ad breaks or steps of a second or two, had 47% or fewer, because
     * the pieces had put most of their lines somewhere else.
     */
    public const float STANDOUT_PIECES_SHARE = 0.5;

    /**
     * How many times as well as its runner-up a window's own best shift must score for the window
     * to have a place of its own, which a change taken for its standout must not leave at chance.
     * A window of lines the speech fits nowhere scores its best barely above the runner-up.
     */
    public const float OWN_PLACE_RATIO = 1.1;

    /**
     * How many spreads above chance a change taken for its standout must score the lines of a
     * window whose own best shift lies elsewhere, or that window may need a place of its own. A
     * sure window, whose own best shift beats its runner-up by {@see SURE_RATIO}, may need one
     * however well the change scores it, because a step of a second or two leaves the change on
     * the slope of the window's own peak, where it still scores well above chance.
     */
    public const float OWN_PLACE_FIT = 1.5;

    /**
     * How many spreads higher above chance a window's own best shift must stand than the change
     * taken for its standout for the window to need a place of its own. On the subtitle sync
     * corpus, the windows left at chance in the subtitles in parts that the standout path answered
     * wrongly stood up to about 8 spreads higher, and a window of loosely timed lines over sparse
     * speech, which the change was right for, stood 2.9 higher. A sure window of a subtitle with
     * steps of two seconds stood 3.4 to 5.1 higher, and the only sure window of a right answer that
     * disagreed with it, 1.7.
     */
    public const float OWN_PLACE_GAP = 3.2;

    /** The largest ratio reported, which stands for a search whose every other shift scores the same. */
    public const float RATIO_CAP = 1000.0;

    /**
     * The text of an ASS drawing: a move to a point, then only the letters of drawing commands
     * and numbers, which no spoken line is.
     */
    private const string DRAWING = '/^\s*m\s+-?[\d.]+\s+-?[\d.]+(?:\s+(?:[mnlbspc]|-?[\d.]+))*\s*$/i';

    /**
     * An ASS override that places, moves, or clips an event, draws, or times karaoke, which marks
     * a sign or a song's effect rather than a spoken line.
     */
    private const string EFFECT_TAG = '/\{[^}]*\\\\(?:pos|move|i?clip|p[1-9]|k[fo]?\d|K\d)/';

    /**
     * Lines a cue list up with a speech profile.
     *
     * @param string $profile One byte for each hundredth of a second, as {@see SpeechSignals} reads it.
     * @param list<SubtitleSpeed>|null $speeds The speeds to try, as a person chose them, or null for
     *     {@see speedsFor()}. No change is always tried, and Custom never is, because it has no factor of its own.
     * @param bool $speechLinesOnly Whether only the lines that overlap no other line in time are lined up, as {@see check()} asks,
     *     or, when fewer than {@see MIN_SPOKEN_LINES} overlap none, the lines {@see sharingTimeWithAll()} leaves.
     * @param int $unchangedMs How near no change an answer is left as no change, {@see UNCHANGED_MS} unless {@see check()} asks for less.
     */
    public function align(string $profile, CueList $cues, ?array $speeds = null, bool $speechLinesOnly = false, int $unchangedMs = self::UNCHANGED_MS): SpeechAlignment
    {
        [$starts, $ends, $positions] = self::spokenLines($cues, $speechLinesOnly ? self::overlapping($cues) : []);
        if ($speechLinesOnly && count($starts) < self::MIN_SPOKEN_LINES) {
            // Every spoken line shares time with another, which signs beside the dialogue never
            // make of a whole subtitle, so the lines are read as standing out from the rest.
            [$starts, $ends, $positions] = self::spokenLines($cues, self::sharingTimeWithAll($cues));
            $ends = self::endingAtTheNextLine($starts, $ends);
        }
        $lineCount = $cues->count();
        $spoken = count($starts);
        $speeds = $speeds === null ? self::speedsFor() : self::chosen($speeds);
        if ($spoken < self::MIN_SPOKEN_LINES) {
            return SpeechAlignment::refused($lineCount, SpeechRefusal::TooFewLines, $spoken, 0.0, 0.0, self::ONE_PIECE_RATIO, $speeds, 0.0, 0.0, 0, 1.0);
        }
        $durationMs = strlen($profile) * SpeechSignals::FRAME_MS;
        $breaks = self::discBreaks($starts);
        $coverage = self::coverage($starts, $ends, $breaks, $durationMs);
        $kept = self::withoutShortDiscs($breaks, $spoken);
        if ($breaks !== [] && ($coverage > self::MAX_DISC_COVERAGE || $kept !== $breaks)) {
            // Discs that together span more than the video overlap in time, so the lines are
            // out of order, as when a subtitle lists its signs after its dialogue, and are
            // searched in the order they are spoken. A disc of fewer lines than a subtitle needs is
            // no disc either, as when a subtitle lists its opening song or a credit after the
            // dialogue, and its lines are sorted into the disc beside it.
            $discOf = [];
            $disc = 0;
            $boundaries = $coverage > self::MAX_DISC_COVERAGE ? [] : array_flip($kept);
            foreach (array_keys($starts) as $i) {
                $disc += isset($boundaries[$i]) ? 1 : 0;
                $discOf[] = $disc;
            }
            $order = array_keys($starts);
            usort($order, static fn(int $a, int $b): int => [$discOf[$a], $starts[$a], $a] <=> [$discOf[$b], $starts[$b], $b]);
            $starts = array_map(static fn(int $i): int => $starts[$i], $order);
            $ends = array_map(static fn(int $i): int => $ends[$i], $order);
            $positions = array_map(static fn(int $i): int => $positions[$i], $order);
            $discs = array_map(static fn(int $i): int => $discOf[$i], $order);
            $breaks = [];
            foreach ($discs as $i => $disc) {
                if ($i > 0 && $disc !== $discs[$i - 1]) {
                    $breaks[] = $i;
                }
            }
            $coverage = self::coverage($starts, $ends, $breaks, $durationMs);
        }
        if ($coverage < self::MIN_PART_COVERAGE) {
            return SpeechAlignment::refused($lineCount, SpeechRefusal::CoversTooLittle, $spoken, $coverage, 0.0, self::ONE_PIECE_RATIO, $speeds, 0.0, 0.0, 0, 1.0);
        }

        // On one disc, a line that is no spoken line takes the part of the spoken line nearest it in
        // time, so a sign an ASS subtitle lists after its dialogue moves with the lines it is shown with.
        $lineStartsMs = $breaks === [] ? array_map(static fn(Cue $cue): int => $cue->startMs, $cues->cues) : [];
        $search = new SpeechSearch(SpeechSignals::fromProfile($profile), $starts, $ends, $positions, $unchangedMs, array_values($lineStartsMs));
        $alignment = $search->answer($lineCount, $breaks, $coverage, $speeds);
        if ($alignment->isRefused() || count($alignment->parts) < 2) {
            return $alignment;
        }

        $discStarts = array_map(static fn(int $i): int => $positions[$i] + 1, $breaks);
        $mended = $alignment->withParts(SpeechJoins::inOrder($alignment->parts, $cues, $discStarts), $alignment->partRatios);
        $change = $mended->change();
        $crossing = $change === null ? 0 : SpeechJoins::crossingLines($change, $cues);

        return $crossing > self::MAX_CROSSING_SHARE * $lineCount ? $mended->crossing($crossing) : $mended;
    }

    /**
     * The positions of the cues that share some time with another cue. A plain subtitle that
     * shows a sign or a song beside the dialogue does so in a cue that overlaps it, so the cues
     * that overlap no other are the lines that are spoken, and a check judged by them alone is
     * not led astray by the timing of the rest.
     *
     * @return array<int, true>
     */
    public static function overlapping(CueList $cues): array
    {
        $order = [];
        foreach ($cues->cues as $position => $cue) {
            $order[] = [$cue->startMs, max($cue->startMs, $cue->endMs), $position];
        }
        sort($order);
        $overlapping = [];
        $furthestEnd = PHP_INT_MIN;
        foreach ($order as $at => [$start, $end, $position]) {
            $next = $order[$at + 1] ?? null;
            if ($start < $furthestEnd || ($next !== null && $next[0] < $end)) {
                $overlapping[$position] = true;
            }
            $furthestEnd = max($furthestEnd, $end);
        }

        return $overlapping;
    }

    /**
     * The starts, the ends, and the positions of the spoken lines, in the order of the cue list,
     * leaving out the positions `$besides` names.
     *
     * @param array<int, true> $besides
     * @return array{list<int>, list<int>, list<int>}
     */
    private static function spokenLines(CueList $cues, array $besides): array
    {
        $starts = [];
        $ends = [];
        $positions = [];
        foreach ($cues->cues as $position => $cue) {
            // A sign, a karaoke line, or a drawing is no speech, and a subtitle with effects can
            // hold thousands of them. The commands of a drawing are left as a cue's text when its
            // tags are taken out, so they are told by their shape too. An ASS Comment event is
            // shown by no player, so it moves with the spoken line nearest it in time.
            if (isset($besides[$position]) || !self::maySpeak($cue)) {
                continue;
            }
            $starts[] = $cue->startMs;
            $ends[] = max($cue->startMs, $cue->endMs);
            $positions[] = $position;
        }

        return [$starts, $ends, $positions];
    }

    /**
     * The ends of lines, each cut at the start of the next line in time when it is held into it,
     * because the time a line is held after the next one starts is the next one's speech.
     *
     * @param list<int> $starts
     * @param list<int> $ends
     * @return list<int>
     */
    private static function endingAtTheNextLine(array $starts, array $ends): array
    {
        $order = array_keys($starts);
        usort($order, static fn(int $a, int $b): int => [$starts[$a], $a] <=> [$starts[$b], $b]);
        foreach ($order as $at => $line) {
            $next = $order[$at + 1] ?? null;
            if ($next !== null && $starts[$next] > $starts[$line] && $ends[$line] > $starts[$next]) {
                $ends[$line] = $starts[$next];
            }
        }

        return $ends;
    }

    /** Whether a cue is a line a player shows with words and no sign's or drawing's markup. */
    private static function maySpeak(Cue $cue): bool
    {
        return $cue->shown
            && DialogueCues::textKey($cue) !== ''
            && preg_match(self::EFFECT_TAG, $cue->markup) !== 1
            && preg_match(self::DRAWING, $cue->text) !== 1;
    }

    /**
     * The positions to leave out of a subtitle whose every spoken line shares time with another,
     * as {@see overlapping()} finds, which no subtitle of signs beside the dialogue is.
     *
     * Only the lines that may be spoken count, so a Comment event no player shows never sets a
     * line aside. Lines with the same start and end, as a subtitle in two languages shows, are one
     * line, and only the first of them is lined up. A line that shares time with more than
     * {@see MOST_LINES_BESIDE} others, as a credit over the whole video does, is left out, and
     * its time is no reason to leave out the lines under it. Two of the rest share time only when
     * it is more than half of the shorter one, so a line held a moment into the next, as a
     * broadcast or a rolling caption holds it, stays a spoken line, and a sign shown over most
     * of a line still sets both aside.
     *
     * @return array<int, true>
     */
    public static function sharingTimeWithAll(CueList $cues): array
    {
        $besides = [];
        $lines = [];
        $seen = [];
        foreach ($cues->cues as $position => $cue) {
            if (!self::maySpeak($cue)) {
                continue;
            }
            $span = [$cue->startMs, max($cue->startMs, $cue->endMs)];
            $key = $span[0] . ':' . $span[1];
            if (isset($seen[$key])) {
                $besides[$position] = true;
                continue;
            }
            $seen[$key] = true;
            $lines[] = [...$span, $position];
        }
        sort($lines);

        // Each line's neighbors in time, by the share of the shorter line they hold.
        $beside = [];
        $count = count($lines);
        for ($i = 0; $i < $count; $i++) {
            [$start, $end, $position] = $lines[$i];
            for ($j = $i + 1; $j < $count && $lines[$j][0] < $end; $j++) {
                [$otherStart, $otherEnd, $other] = $lines[$j];
                $shared = min($end, $otherEnd) - $otherStart;
                $shorter = min($end - $start, $otherEnd - $otherStart);
                if ($shared > 0 && $shared * 2 > $shorter) {
                    $beside[$position][$other] = true;
                    $beside[$other][$position] = true;
                }
            }
        }

        $over = [];
        foreach ($beside as $position => $others) {
            if (count($others) > self::MOST_LINES_BESIDE) {
                $over[$position] = true;
                $besides[$position] = true;
            }
        }
        foreach ($beside as $position => $others) {
            if (!isset($over[$position]) && array_diff_key($others, $over) !== []) {
                $besides[$position] = true;
            }
        }

        return $besides;
    }

    /**
     * The speeds worth trying: no change, and each conversion between 25 frames a second and
     * 23.976 or 24, whatever the video's own rate, because a subtitle meets a video of another
     * release at any rate, as a PAL subtitle meets a 29.97 video made from film. The 1001 ratio
     * between 23.976 and 24 is no speed tried here, because across a cut its small slope scores
     * a little better than no change; the steady drift fold finds it from the shifts of many
     * stretches instead and snaps to it.
     *
     * @return list<SubtitleSpeed>
     */
    public static function speedsFor(): array
    {
        return [
            SubtitleSpeed::None,
            SubtitleSpeed::PalToFilm,
            SubtitleSpeed::FilmToPal,
            SubtitleSpeed::PalToCinema,
            SubtitleSpeed::CinemaToPal,
        ];
    }

    /**
     * The speeds a person chose, with no change first, each once, and without Custom.
     *
     * @param list<SubtitleSpeed> $speeds
     * @return non-empty-list<SubtitleSpeed>
     */
    public static function chosen(array $speeds): array
    {
        $chosen = [SubtitleSpeed::None];
        foreach ($speeds as $speed) {
            if ($speed !== SubtitleSpeed::Custom && !in_array($speed, $chosen, true)) {
                $chosen[] = $speed;
            }
        }

        return $chosen;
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
     * The disc breaks left when each disc of fewer than {@see MIN_SPOKEN_LINES} spoken lines, fewer
     * than a whole subtitle needs, joins the disc before it, or the disc after it when it is the
     * first. A second disc holds about half a film's lines, so a short run of lines that starts
     * again earlier is a song or signs listed after the dialogue, whose own search finds a chance
     * peak where no one speaks.
     *
     * @param list<int> $breaks
     * @return list<int>
     */
    private static function withoutShortDiscs(array $breaks, int $spoken): array
    {
        while ($breaks !== []) {
            $bounds = [0, ...$breaks, $spoken];
            $short = null;
            for ($d = 0; $d + 1 < count($bounds); $d++) {
                if ($bounds[$d + 1] - $bounds[$d] < self::MIN_SPOKEN_LINES) {
                    $short = $d;
                    break;
                }
            }
            if ($short === null) {
                return $breaks;
            }
            array_splice($breaks, max(0, $short - 1), 1);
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
