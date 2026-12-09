<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Timing;

/**
 * What {@see SpeechAligner} found for one subtitle against one speech profile: a change in parts,
 * or a refusal with its reason, and the figures a person is shown either way.
 *
 * A line of the cue list that no part covers is taken out of the subtitle by the sync, because it
 * belongs to a scene the video lacks or lands outside the video, and {@see removedLines()} lists
 * them by number. A refusal holds no parts.
 *
 * The figures are the ones the refusal callout and the Sync to Speech step show: `spokenLines`,
 * the lines left after sound descriptions and lyrics are taken out; `coverage`, the share of the
 * video the spoken lines span, disc by disc, before any change; `ratio`, how clearly the deciding
 * search's best shift beats the best one at least two seconds away, against `requiredRatio`;
 * `speedsTried`, the speeds the whole-file search tried; `bestOffsetMs` and `bestFactor`, the
 * best place the whole-file search found, which a refusal names too; `sureShare`, the share of the
 * subtitle's six-minute windows that lined up clearly on their own; and `agreeShare`, the share
 * of those windows whose own best shift agrees with the piece they belong to, clear or not.
 */
final readonly class SpeechAlignment
{
    /**
     * @param list<SpeechAlignmentPart> $parts In the order of the cue list.
     * @param list<SubtitleSpeed> $speedsTried
     */
    private function __construct(
        public int $lineCount,
        public array $parts,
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
    ) {}

    /**
     * A change in parts.
     *
     * @param list<SpeechAlignmentPart> $parts
     * @param list<SubtitleSpeed> $speedsTried
     */
    public static function lined(int $lineCount, array $parts, int $spokenLines, float $coverage, float $ratio, float $requiredRatio, array $speedsTried, float $sureShare, float $agreeShare, int $bestOffsetMs, float $bestFactor): self
    {
        return new self($lineCount, $parts, null, $spokenLines, $coverage, $ratio, $requiredRatio, $speedsTried, $sureShare, $agreeShare, $bestOffsetMs, $bestFactor);
    }

    /**
     * A refusal and the figures that explain it.
     *
     * @param list<SubtitleSpeed> $speedsTried
     */
    public static function refused(int $lineCount, SpeechRefusal $refusal, int $spokenLines, float $coverage, float $ratio, float $requiredRatio, array $speedsTried, float $sureShare, float $agreeShare, int $bestOffsetMs, float $bestFactor): self
    {
        return new self($lineCount, [], $refusal, $spokenLines, $coverage, $ratio, $requiredRatio, $speedsTried, $sureShare, $agreeShare, $bestOffsetMs, $bestFactor);
    }

    /**
     * The refusal of a subtitle whose video has only a dub, which the caller that picks the audio
     * track makes before any profile is read, because the aligner never sees a track's language.
     */
    public static function dubOnly(int $lineCount): self
    {
        return new self($lineCount, [], SpeechRefusal::DubOnly, 0, 0.0, 0.0, 0.0, [], 0.0, 0.0, 0, 1.0);
    }

    public function isRefused(): bool
    {
        return $this->refusal !== null;
    }

    /**
     * The lines of the cue list that no part covers, counted from zero, which the sync takes out.
     *
     * @return list<int>
     */
    public function removedLines(): array
    {
        if ($this->refusal !== null) {
            return [];
        }
        $removed = [];
        for ($line = 0; $line < $this->lineCount; $line++) {
            if (!$this->partOf($line) instanceof SpeechAlignmentPart) {
                $removed[] = $line;
            }
        }

        return $removed;
    }

    /** The part that covers a line of the cue list, or null when the sync takes the line out. */
    public function partOf(int $line): ?SpeechAlignmentPart
    {
        foreach ($this->parts as $part) {
            if ($part->covers($line)) {
                return $part;
            }
        }

        return null;
    }
}
