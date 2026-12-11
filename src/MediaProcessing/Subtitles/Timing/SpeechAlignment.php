<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Timing;

/**
 * What {@see SpeechAligner} found for one subtitle against one speech profile: a change in parts,
 * or a refusal with its reason, and the figures a person is shown either way.
 *
 * The parts are those of a {@see SubtitleSyncChange}, in the order of the stretches of the video
 * they move, each listing its lines numbered from 1 in the order of the cue list, so a subtitle
 * whose lines are not in time order, as an ASS file stored by style, gets parts whose lines are
 * scattered through the file. A line that no part covers is taken out of the subtitle by the sync,
 * because it belongs to a scene the video lacks or lands outside the video, and
 * {@see removedLines()} lists them by number. A refusal holds no parts. A subtitle that spans only
 * part of the video, such as one disc of two, is lined up when its shift is clearly best, and
 * {@see coversOnlyPart()} says so, for the note the Sync to Audio step shows.
 *
 * The figures are the ones the refusal callout and the Sync to Audio step show: `spokenLines`,
 * the lines left after sound descriptions and lyrics are taken out; `coverage`, the share of the
 * video the spoken lines span, disc by disc, before any change; `ratio`, how clearly the deciding
 * search's best shift beats the best one at least two seconds away, against `requiredRatio`;
 * `speedsTried`, the speeds the whole-file search tried; `bestOffsetMs` and `bestFactor`, the
 * best place the whole-file search found, which a refusal names too; `sureShare`, the share of the
 * subtitle's six-minute windows that lined up clearly on their own; `agreeShare`, the share of
 * those windows whose own best shift agrees with the piece they belong to, clear or not; and
 * `crossingLines`, for a refusal of parts that cross, how many lines they would put out of the
 * order of the file.
 */
final readonly class SpeechAlignment
{
    /** The parts as the change a writer applies, or null for a refusal. */
    private ?SubtitleSyncChange $change;

    /**
     * @param list<SubtitleSyncPart> $parts In the order of the stretches of the video they move.
     * @param list<float> $partRatios Each part's ratio, in the order of the parts.
     * @param list<SubtitleSpeed> $speedsTried
     */
    private function __construct(
        public int $lineCount,
        public array $parts,
        public array $partRatios,
        public ?SpeechRefusal $refusal,
        public int $spokenLines,
        public float $coverage,
        public float $ratio,
        public float $requiredRatio,
        public array $speedsTried,
        public float $sureShare,
        public float $agreeShare,
        public int $bestOffsetMs,
        public float $bestFactor,
        public int $crossingLines = 0,
    ) {
        $change = $parts === [] ? null : SubtitleSyncChange::inParts($parts);
        $this->change = $change !== null && $change->isSuccess() ? $change->getValue() : null;
    }

    /**
     * A change in parts.
     *
     * @param list<SubtitleSyncPart> $parts
     * @param list<float> $partRatios
     * @param list<SubtitleSpeed> $speedsTried
     */
    public static function lined(int $lineCount, array $parts, array $partRatios, int $spokenLines, float $coverage, float $ratio, float $requiredRatio, array $speedsTried, float $sureShare, float $agreeShare, int $bestOffsetMs, float $bestFactor): self
    {
        return new self($lineCount, $parts, $partRatios, null, $spokenLines, $coverage, $ratio, $requiredRatio, $speedsTried, $sureShare, $agreeShare, $bestOffsetMs, $bestFactor);
    }

    /**
     * A refusal and the figures that explain it.
     *
     * @param list<SubtitleSpeed> $speedsTried
     */
    public static function refused(int $lineCount, SpeechRefusal $refusal, int $spokenLines, float $coverage, float $ratio, float $requiredRatio, array $speedsTried, float $sureShare, float $agreeShare, int $bestOffsetMs, float $bestFactor): self
    {
        return new self($lineCount, [], [], $refusal, $spokenLines, $coverage, $ratio, $requiredRatio, $speedsTried, $sureShare, $agreeShare, $bestOffsetMs, $bestFactor);
    }

    /**
     * The refusal of a subtitle whose video has only a dub, which the caller that picks the audio
     * track makes before any profile is read, because the aligner never sees a track's language.
     */
    public static function dubOnly(int $lineCount): self
    {
        return new self($lineCount, [], [], SpeechRefusal::DubOnly, 0, 0.0, 0.0, 0.0, [], 0.0, 0.0, 0, 1.0);
    }

    /**
     * The same answer with other parts, as {@see SpeechAligner} mends them so no line of one part
     * starts at or after a line of a later part.
     *
     * @param list<SubtitleSyncPart> $parts
     * @param list<float> $partRatios
     */
    public function withParts(array $parts, array $partRatios): self
    {
        return new self($this->lineCount, $parts, $partRatios, $this->refusal, $this->spokenLines, $this->coverage, $this->ratio, $this->requiredRatio, $this->speedsTried, $this->sureShare, $this->agreeShare, $this->bestOffsetMs, $this->bestFactor);
    }

    /**
     * The refusal of this answer, because its parts cross over too many lines: this many lines
     * would start before a line of another part that the file lists above them.
     */
    public function crossing(int $crossingLines): self
    {
        return new self($this->lineCount, [], [], SpeechRefusal::PartsCross, $this->spokenLines, $this->coverage, $this->ratio, $this->requiredRatio, $this->speedsTried, $this->sureShare, $this->agreeShare, $this->bestOffsetMs, $this->bestFactor, $crossingLines);
    }

    public function isRefused(): bool
    {
        return $this->refusal !== null;
    }

    /** Whether the subtitle was lined up though its lines span less than {@see SpeechAligner::MIN_COVERAGE} of the video. */
    public function coversOnlyPart(): bool
    {
        return $this->refusal === null && $this->coverage < SpeechAligner::MIN_COVERAGE;
    }

    /**
     * The numbers of the lines no part covers, counted from 1, which the sync takes out.
     *
     * @return list<int>
     */
    public function removedLines(): array
    {
        if ($this->refusal !== null) {
            return [];
        }

        return $this->change()?->takenOut($this->lineCount) ?? [];
    }

    /** The part that covers the line with this number, counted from 1, or null when the sync takes the line out. */
    public function partOf(int $line): ?SubtitleSyncPart
    {
        return $this->change()?->partOf($line);
    }

    /** The change in parts a writer applies, or null for a refusal. */
    public function change(): ?SubtitleSyncChange
    {
        return $this->change;
    }
}
