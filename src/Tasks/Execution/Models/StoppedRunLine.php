<?php

declare(strict_types=1);

namespace App\Tasks\Execution\Models;

use App\Core\Utils\CountFormatter;

/**
 * What a run did before a Cancel or its time limit stopped it, in the task's own words, so the
 * canceled line and the time-limit line say the same of the same counts.
 *
 * A task that changes files counts its changes, or in a dry run the files it found that would
 * change, in its own noun and change verb. A finder or an inspection counts the files it checked,
 * because what it found is no change. A failed file is one the run went through, and it was neither
 * changed nor checked. {@see TaskRunSummary} words the time-limit line with it, and
 * {@see \App\Web\Presenters\TaskResultPresenter} the canceled line.
 */
final readonly class StoppedRunLine
{
    /**
     * @param int $goneThrough how many files, or units, the run went through, the skipped and the failed ones too
     * @param int $count how many of them it checked or changed
     * @param string $none what the line says of a run that checked or changed none, as "before any file was modified"
     * @param string $did what the line says of the others, as "3 files were modified"
     * @param string $verb what happened to a counted file, as "were modified"
     * @param bool $countsFiles whether `$count` counts the same things as `$goneThrough`, rather than the task's own noun
     */
    private function __construct(
        private int $goneThrough,
        private int $count,
        private string $none,
        private string $did,
        private string $verb,
        private bool $countsFiles,
        private TaskResultWording $words,
    ) {}

    /**
     * @param TaskResultWording $words the words of what the run went through
     * @param TaskResultWording|null $changeWords the words of what it changed, where a season or title
     *        run went through files and changed titles, or null for the same words
     */
    public static function of(
        TaskResultProfile $profile,
        TaskResultWording $words,
        int $evaluated,
        int $failed,
        int $skipped,
        int $changed,
        bool $dryRun,
        ?TaskResultWording $changeWords = null,
    ): self {
        $evaluated = max(0, $evaluated);
        $goneThrough = $evaluated + max(0, $failed) + max(0, $skipped);
        if ($profile === TaskResultProfile::Finder || $profile === TaskResultProfile::Inspection) {
            $verb = self::was($evaluated) . $words->processed;

            return new self($goneThrough, $evaluated, 'before any ' . $words->itemNoun(1) . ' was ' . $words->processed, $words->items($evaluated) . ' ' . $verb, $verb, true, $words);
        }
        $changeWords ??= $words;
        $changed = max(0, $changed);
        $one = $changeWords->noun !== '' ? $changeWords->noun : $changeWords->itemNoun(1);
        $counted = $changeWords->counted(CountFormatter::format($changed), $changed);
        $countsFiles = $counted === '' && $changeWords->unit === $words->unit;
        if ($counted === '') {
            $counted = $changeWords->items($changed);
        }
        if ($dryRun) {
            $verb = 'would be ' . $changeWords->changed;

            return new self($goneThrough, $changed, 'before it found any ' . $one . ' that ' . $verb, 'it found ' . $counted . ' that ' . $verb, $verb, false, $words);
        }
        $verb = self::was($changed) . $changeWords->changed;

        return new self($goneThrough, $changed, 'before any ' . $one . ' was ' . $changeWords->changed, $counted . ' ' . $verb, $verb, $countsFiles, $words);
    }

    /** "Canceled after going through 40 files, and 3 files were modified." */
    public function canceled(): string
    {
        if ($this->goneThrough <= $this->count) {
            return 'Canceled ' . ($this->count === 0 ? $this->none : 'after ' . $this->did) . '.';
        }

        return 'Canceled after going through ' . $this->words->items($this->goneThrough) . $this->ending();
    }

    /**
     * "Stopped after 1 minute, the time limit per run, after going through 47 of 247 files, and 3
     * files were modified.", where `$stopped` is the part before the counts.
     */
    public function stopped(string $stopped, int $whole): string
    {
        if ($this->goneThrough === 0) {
            return $stopped . ', ' . $this->none . '.';
        }
        $part = CountFormatter::format($this->goneThrough) . ' of ' . $this->words->items($whole);
        if ($this->countsFiles && $this->goneThrough <= $this->count) {
            return $stopped . ', after ' . $part . ' ' . $this->verb . '.';
        }

        return $stopped . ', after going through ' . $part . $this->ending();
    }

    private function ending(): string
    {
        return $this->count === 0 ? ', ' . $this->none . '.' : ', and ' . $this->did . '.';
    }

    private static function was(int $count): string
    {
        return $count === 1 ? 'was ' : 'were ';
    }
}
