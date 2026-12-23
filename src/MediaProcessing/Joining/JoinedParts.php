<?php

declare(strict_types=1);

namespace App\MediaProcessing\Joining;

/**
 * Parts joined into one temp file that is not installed yet.
 *
 * `$warnings` holds mkvmerge's own warnings, such as two parts whose codec data differs. `$leftOut`
 * names the tracks of a part mkvmerge left out, or is ''. `$starts` and `$durationSeconds` are
 * those of the parts joined whole. A join that Trim at the Joins cut stretches out of keeps the
 * stretches it kept in `$kept`, each a start and an end in seconds of the parts joined whole, and
 * the temp file holds only those, one after another, `$trimmedSeconds` long. `$kept` is empty for
 * a join that cut nothing out. Its times count from the start of the joined file's video, as the marks of
 * Trim at the Joins do, and `$videoStart` is where that video starts in the file, in seconds, because the
 * chapters, the subtitles, and `$starts` count from the start of the file. `$starts` holds the first
 * picture of each part, where mkvmerge marks it and the dialog draws the join, and `$zeros` where each
 * part's own file starts, which its subtitles and its chapters count from and which comes before its
 * first picture in a part whose video starts after its sound. `$placed` holds where each stretch kept
 * starts in the file the trim wrote, read from its pictures, or is empty for stretches that follow
 * one another by their lengths alone. `$trimNote` says how Exact Cuts cut the stretches, such as the
 * seconds it re-encoded at each mark, or is ''.
 */
final readonly class JoinedParts
{
    /**
     * @param list<float> $starts Where each part starts in the joined file, in seconds.
     * @param list<string> $warnings
     * @param list<array{float, float}> $kept
     * @param list<float> $placed Where each stretch of `$kept` starts in the trimmed file, in seconds from its start.
     * @param list<float>|null $zeros Where the start of each part's own file is in the joined file, in seconds, or null where that is `$starts`.
     */
    public function __construct(
        public string $tempPath,
        public array  $starts,
        public float  $durationSeconds,
        public array  $warnings,
        public string $leftOut = '',
        public array  $kept = [],
        public float  $trimmedSeconds = 0.0,
        public string $trimNote = '',
        public float  $videoStart = 0.0,
        public array  $placed = [],
        public ?array $zeros = null,
    ) {}

    /**
     * The same join whose temp file `$tempPath` holds only the stretches `$kept`, `$seconds` long,
     * with what `$note` says of how they were cut, where the video of the parts joined whole starts
     * `$videoStart` seconds into the file, and each stretch at the time `$placed` gives it.
     *
     * @param list<array{float, float}> $kept
     * @param list<float> $placed
     */
    public function trimmedTo(string $tempPath, array $kept, float $seconds, string $note = '', float $videoStart = 0.0, array $placed = []): self
    {
        return new self($tempPath, $this->starts, $this->durationSeconds, $this->warnings, $this->leftOut, $kept, $seconds, $note, $videoStart, $placed, $this->zeros);
    }

    /**
     * Where the times of each part's own subtitles and chapters count from in the joined file, in seconds.
     *
     * @return list<float>
     */
    public function ownStarts(): array
    {
        return $this->zeros ?? $this->starts;
    }

    /** The length of the file the join writes, which is shorter than the parts after a trim. */
    public function outputSeconds(): float
    {
        return $this->kept === [] ? $this->durationSeconds : $this->trimmedSeconds;
    }

    /**
     * The stretches kept, each a start and an end in seconds from the start of the file. A stretch from
     * the first picture on holds what the file has before it too, as the trim writes it.
     *
     * @return list<array{float, float}>
     */
    public function keptInFile(): array
    {
        $inFile = fn(float $seconds): float => min($this->durationSeconds, $seconds + $this->videoStart);

        return array_map(static fn(array $stretch): array => [$stretch[0] <= 0.0005 ? 0.0 : $inFile($stretch[0]), $inFile($stretch[1])], $this->kept);
    }

    /**
     * Where a time `$seconds` of the parts joined whole, from the start of the file, is in the file the join writes. A time in a
     * stretch cut out lands where the next stretch kept starts, so a part that starts in it still
     * has a place, and a time past the last stretch kept lands at the end. mkvmerge starts a stretch where
     * the sound of the one before it ends, a few hundredths after its last picture, so a stretch that was
     * found in the file counts from there, and one that was not from the lengths before it.
     */
    public function outputTime(float $seconds): float
    {
        if ($this->kept === []) {
            return $seconds;
        }
        $before = 0.0;
        foreach ($this->keptInFile() as $index => [$from, $to]) {
            $at = $this->placed[$index] ?? $before;
            if ($seconds < $from) {
                return $at;
            }
            if ($seconds <= $to) {
                return $at + ($seconds - $from);
            }
            $before = $at + $to - $from;
        }

        return $before;
    }

    /** The length of the part at this index, in seconds. */
    public function lengthOf(int $index): float
    {
        return max(0.0, ($this->starts[$index + 1] ?? $this->durationSeconds) - ($this->starts[$index] ?? 0.0));
    }
}
