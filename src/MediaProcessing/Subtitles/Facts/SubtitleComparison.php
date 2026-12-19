<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Facts;

use App\Core\Utils\NameMark;
use App\Core\Utils\DurationFormatter;
use App\MediaProcessing\Subtitles\Timing\SubtitleSpeed;
use App\MediaProcessing\Subtitles\Timing\SubtitleTimingComparison;
use App\MediaProcessing\Subtitles\Timing\SubtitleTimingMatch;
use App\MediaProcessing\Subtitles\Timing\SubtitleTimingMethod;

/**
 * How a subtitle's timing compares with a subtitle track inside its video, and the words a row of
 * New Subtitles and Edit Subtitles' strip say about it.
 *
 * The words always name the subtitle compared with, such as "the English subtitle inside the
 * video", because the answer is only as right as that subtitle's own timing. They never say a
 * subtitle is in sync: a subtitle that lines up says how closely its lines start with the other
 * one's, and one that does not says how far off it is and which Basic Sync change lines it up.
 * A comparison that is not sure says so and tells the person to judge the timing on the video.
 * A video with no track to compare with shows nothing, because most videos have none, and a row
 * says something about the timing only when a comparison ran or is still to come.
 */
final readonly class SubtitleComparison
{
    /**
     * An offset smaller than this is not called late or early, because two subtitles timed by
     * different people start their lines this far apart without anyone noticing.
     */
    public const int NOTICEABLE_OFFSET_MS = 300;

    /**
     * @param string $referenceName the subtitle compared with, as a sentence names it, such as "the English subtitle inside the video"
     * @param string $referenceKey the subtitle compared with, as {@see SubtitleComparisonService} keys it
     * @param SubtitleTimingMatch|null $match what the comparison found, or null when it did not run
     * @param int $comparedAt when the comparison ran, as a Unix time, or 0 when it did not
     * @param SubtitleLineCounts|null $lines what the comparison counted of the subtitle's lines beside the
     *     tracks inside the video, or null when it has not counted them, as before it ran
     */
    public function __construct(
        public SubtitleComparisonStatus $status,
        public string $referenceName = '',
        public string $referenceKey = '',
        public ?SubtitleTimingMatch $match = null,
        public int $comparedAt = 0,
        public ?SubtitleLineCounts $lines = null,
    ) {}

    /** The same answer with what the comparison counted of the subtitle's lines. */
    public function withLines(SubtitleLineCounts $lines): self
    {
        return new self($this->status, $this->referenceName, $this->referenceKey, $this->match, $this->comparedAt, $lines);
    }

    /** A subtitle Tabularr has not compared yet with the track inside the video it has to compare it with. */
    public static function pending(): self
    {
        return new self(SubtitleComparisonStatus::Pending);
    }

    /** A subtitle whose comparison waits for `$referenceName` to be extracted from the video. */
    public static function waiting(string $referenceName): self
    {
        return new self(SubtitleComparisonStatus::Waiting, $referenceName);
    }

    /** A subtitle with no track to compare it with, whose lines Tabularr has not counted yet. */
    public static function uncounted(): self
    {
        return new self(SubtitleComparisonStatus::Uncounted);
    }

    /** A track with no other track to compare it with, whose lines are counted once it is extracted from the video. */
    public static function counting(): self
    {
        return new self(SubtitleComparisonStatus::Counting);
    }

    /** A subtitle whose video has no track to compare it with. */
    public static function noReference(int $comparedAt): self
    {
        return new self(SubtitleComparisonStatus::NoReference, comparedAt: $comparedAt);
    }

    /** What a comparison with `$referenceName` found, sure or not. */
    public static function of(SubtitleTimingMatch $match, string $referenceName, string $referenceKey, int $comparedAt): self
    {
        return new self($match->found ? SubtitleComparisonStatus::Found : SubtitleComparisonStatus::Unsure, $referenceName, $referenceKey, $match, $comparedAt);
    }

    /**
     * The Basic Sync change that lines the subtitle up, when the comparison found one that moves
     * its lines noticeably, or null.
     *
     * @return array{offset: int, speed: SubtitleSpeed}|null
     */
    public function basicSync(): ?array
    {
        $match = $this->match;
        if ($this->status !== SubtitleComparisonStatus::Found || $match === null) {
            return null;
        }
        $noticeable = abs($match->offsetMs) >= self::NOTICEABLE_OFFSET_MS;
        if ($match->speed === SubtitleSpeed::None && !$noticeable) {
            return null;
        }

        // A speed change with an offset too small to notice opens with no offset, as its sentence
        // names only the speed.
        return ['offset' => $noticeable ? $match->offsetMs : 0, 'speed' => $match->speed];
    }

    /** Whether the row asks for a look, which a subtitle that a Basic Sync change lines up does. */
    public function warns(): bool
    {
        return $this->basicSync() !== null;
    }

    /** Whether the comparison has not answered yet, which the row draws muted and asks for again. */
    public function isPending(): bool
    {
        return !$this->status->isSettled();
    }

    /** Whether the row shows the comparison's label as a plain note, which a comparison that is not sure is. */
    public function isNote(): bool
    {
        return $this->status === SubtitleComparisonStatus::Unsure;
    }

    /** Whether the comparison did not run because one of the two subtitles has too few spoken lines. */
    public function hadTooFewLines(): bool
    {
        return $this->status === SubtitleComparisonStatus::Unsure && $this->match?->method === null;
    }

    /**
     * Whether a row shows the comparison at all, which it does unless the video has nothing to
     * compare the subtitle with.
     */
    public function shows(): bool
    {
        return $this->status !== SubtitleComparisonStatus::NoReference && !$this->status->countsLinesOnly();
    }

    /** Whether the subtitle has nothing to be compared with and its lines are still to be counted, which a row says on its own. */
    public function countsLinesOnly(): bool
    {
        return $this->status->countsLinesOnly();
    }

    /**
     * Whether the comparison ended with no spoken line to read, because the subtitle holds none or
     * because its text cannot be read, as that of a track of a video whose tracks no tool extracts.
     */
    public function readNoLines(): bool
    {
        return $this->status === SubtitleComparisonStatus::NoReference && $this->lines === null;
    }

    /** What a row says while the lines of its subtitle are still to be counted. */
    public function countingSentence(): string
    {
        return $this->status === SubtitleComparisonStatus::Counting
            ? 'Tabularr is extracting this subtitle from the video to count its lines, and this row changes when that is done.'
            : 'Tabularr has not counted the lines of this subtitle yet.';
    }

    /**
     * The row's short label, whose tooltip is {@see sentence()}. The label never names the
     * subtitle compared with, because CODING_STANDARDS "Alert labels" gives it three words, and
     * the sentence names it.
     */
    public function label(): string
    {
        return match ($this->status) {
            SubtitleComparisonStatus::Pending => 'Timing check waiting',
            SubtitleComparisonStatus::Waiting => 'Timing check running',
            SubtitleComparisonStatus::NoReference, SubtitleComparisonStatus::Uncounted, SubtitleComparisonStatus::Counting => '',
            SubtitleComparisonStatus::Unsure => $this->hadTooFewLines() ? 'Too few lines' : 'Timing unclear',
            SubtitleComparisonStatus::Found => $this->foundLabel(),
        };
    }

    /**
     * The whole sentence about the comparison, which the label's tooltip and Edit Subtitles' strip
     * show, and empty for a video with nothing to compare with, whose row shows no comparison.
     */
    public function sentence(): string
    {
        $reference = $this->referenceName;
        $judge = 'Review plays it on the video, where you can judge its timing yourself.';

        return match ($this->status) {
            SubtitleComparisonStatus::Pending => 'Tabularr has not compared the timing of this subtitle with the subtitle track inside the video yet.',
            SubtitleComparisonStatus::Waiting => 'Tabularr is extracting ' . $reference . ' to compare the timing of this subtitle with it, and this row changes when that is done.',
            SubtitleComparisonStatus::NoReference, SubtitleComparisonStatus::Uncounted, SubtitleComparisonStatus::Counting => '',
            SubtitleComparisonStatus::Unsure => $this->match?->method === null
                ? 'Tabularr did not compare the timing of this subtitle with ' . $reference . ', because one of the two has fewer than ' . SubtitleTimingComparison::MIN_AGREEING . ' spoken lines. ' . $judge
                : 'Tabularr compared this subtitle with ' . $reference . ', but no single offset lines up enough of their lines to say how far apart they are, which happens when the two were made for different cuts of the video or split their lines differently. ' . $judge,
            SubtitleComparisonStatus::Found => $this->foundSentence($reference, true),
        };
    }

    /**
     * What Basic Sync in Edit Subtitles says about the comparison above its controls, or an
     * empty string when it says nothing: a comparison that is not sure, that had nothing to
     * compare with, or that has not run tells the person nothing they can act on there.
     */
    public function syncNote(): string
    {
        return match ($this->status) {
            SubtitleComparisonStatus::Waiting => 'Tabularr is extracting ' . $this->referenceName . ' to compare the timing of this subtitle with it, and fills in the offset and speed it finds when that is done.',
            SubtitleComparisonStatus::Found => $this->foundSentence($this->referenceName, false),
            default => '',
        };
    }

    private function foundLabel(): string
    {
        $match = $this->match;
        if ($match === null) {
            return '';
        }
        if ($match->speed !== SubtitleSpeed::None) {
            return 'Speed ' . $match->speed->label();
        }
        if (abs($match->offsetMs) < self::NOTICEABLE_OFFSET_MS) {
            return 'Lines up';
        }
        $way = $match->offsetMs < 0 ? ' late' : ' early';
        $label = 'Runs ' . DurationFormatter::alertLabel($match->offsetMs, true) . $way;

        // Minutes and seconds with "early" run a character past a label's room, so that label keeps the minutes.
        return strlen($label) <= 20 ? $label : 'Runs ' . DurationFormatter::alertLabelCoarse($match->offsetMs, true) . $way;
    }

    /**
     * The sentence of a sure answer. `$opensBasicSync` adds that the row's Basic Sync button opens
     * with the change filled in, which New Subtitles says and Basic Sync itself does not.
     */
    private function foundSentence(string $reference, bool $opensBasicSync): string
    {
        $match = $this->match;
        if ($match === null) {
            return '';
        }
        $partner = $match->method === SubtitleTimingMethod::Text ? 'the same line there' : 'a line there';
        $agreeing = $match->agreeing . ' of its ' . $match->subjectLines . ' spoken lines start within half a second of ' . $partner;
        $moved = abs($match->offsetMs) < self::NOTICEABLE_OFFSET_MS ? '' : DurationFormatter::offsetWords($match->offsetMs) . ($match->offsetMs < 0 ? ' earlier' : ' later');
        $watch = 'so you can watch it on the video before you apply it.';

        $rates = $match->speed->rates();
        if ($rates !== null) {
            [$from, $to] = $rates;

            return 'This subtitle runs at another speed than ' . $reference . '. With the speed changed from ' . $from . ' to ' . $to . ' frames per second'
                . ($moved === '' ? '' : ' and the lines moved ' . $moved) . ', ' . $agreeing . '.'
                . ($opensBasicSync ? NameMark::fromStars(' *Basic Sync* opens with that speed') . ($moved === '' ? '' : ' and offset') . ' filled in, ' . $watch : '');
        }
        if ($moved === '') {
            $within = (int) round(abs($match->offsetMs) / 100) === 0 ? 'at the same moments as ' : 'within about ' . DurationFormatter::offsetWords($match->offsetMs) . ' of ';

            return 'The lines of this subtitle start ' . $within . $reference . ': ' . $agreeing . '.';
        }

        return 'This subtitle is about ' . DurationFormatter::offsetWords($match->offsetMs) . ($match->offsetMs < 0 ? ' late' : ' early') . ' against ' . $reference
            . '. Moved ' . $moved . ', ' . $agreeing . '.' . ($opensBasicSync ? NameMark::fromStars(' *Basic Sync* opens with that offset filled in, ') . $watch : '');
    }
}
