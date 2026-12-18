<?php

declare(strict_types=1);

namespace App\Tasks\Execution\Models;

use App\Core\Utils\CountFormatter;

/**
 * The count of a system task's run, which the Task Dashboard writes under the run's results bar
 * as it writes a user task's: what the run changed of what it checked, as "1 of 12 titles
 * changed", in the task's own noun and verb.
 *
 * The run's line under the task's name never repeats it, so that line holds only what is not a
 * count: why the run ran, what it worked on, and an error's reason. The worker stores the count in
 * the run's result columns and its words in the run's result snapshot, and
 * {@see \App\Web\Presenters\TaskResultPresenter} words it with the same
 * {@see TaskResultWording::partOfWhole()} a user task's results go through, so the two kinds of
 * task cannot drift apart.
 *
 * `part` is what the run did to some of what it checked, as the titles it changed, and `whole`
 * is everything it checked, the failed ones included. A run whose part is its whole reads "32
 * posters saved", a run that changed nothing reads "12 connections checked" and "No changes
 * needed", and a run with nothing to check reads "No changes needed", as a user task's does.
 *
 * `added` is the share of the part that is new, which a library scan counts apart, so a first
 * scan reads "3,181 files added" rather than "3,181 files changed", and a scan that finds new
 * files and other changes reads "3 of 3,181 files added; 5 changed". The worker stores it in the
 * run's `result_matched` column, which no system run used before, so a run stored without it
 * reads as it did.
 */
final readonly class SystemTaskCount
{
    /** The clause of a run that changed nothing, which a user task's Metadata run writes too. */
    public const string NO_CHANGES = 'no changes needed';

    /** What happened to the part a run counts as new, as "3,181 files added". */
    public const string ADDED = 'added';

    /**
     * @param int $part What the run did to some of what it checked, in `$verb`.
     * @param int $whole Everything the run checked, `$failed` included.
     * @param string $noun What the count counts, in the singular, as "title".
     * @param string $nouns The plural of `$noun`, as "titles".
     * @param string $verb What happened to the part, as "changed" or "saved".
     * @param int $failed The part of `$whole` the run could not do.
     * @param string $checked What happened to the whole, as "checked" or "read".
     * @param int $added The share of `$part` that is new, as the files a library scan added.
     */
    public function __construct(
        public int $part,
        public int $whole,
        public string $noun,
        public string $nouns,
        public string $verb,
        public int $failed = 0,
        public string $checked = TaskResultWording::DEFAULT_FINDER_PROCESSED,
        public int $added = 0,
    ) {}

    /** A count whose part is its whole, as "32 posters saved". */
    public static function all(int $count, string $noun, string $nouns, string $verb, int $failed = 0): self
    {
        return new self($count, $count + max(0, $failed), $noun, $nouns, $verb, $failed);
    }

    /** The words the run's result snapshot stores, which the Task Dashboard reads the count in. */
    public function wording(): TaskResultWording
    {
        return new TaskResultWording(
            processed: $this->checked,
            changed: $this->verb,
            row: $this->noun,
            rows: $this->nouns,
            profile: TaskResultProfile::System,
        );
    }

    /** The whole the run's result columns store, which is never less than the part and the failed. */
    public function storedWhole(): int
    {
        return max($this->whole, max(0, $this->part) + max(0, $this->failed));
    }

    /**
     * The count as one sentence, as "1 of 12 titles changed.", for the places that read a run's
     * closing message whole: the notifications, the Events page, the task monitor, and the
     * Active Now card.
     */
    public function sentence(): string
    {
        return self::sentenceOf(self::clauses($this->part, $this->storedWhole(), $this->failed, $this->wording(), $this->added));
    }

    /**
     * The clauses of a system task's count, from the run's stored counts and words, as
     * ["1 of 12 titles changed", "2 failed"], each in lowercase where it starts with a word. A
     * part with new items in it leads with them, as ["3 of 3,181 files added", "5 changed"].
     *
     * @return list<string>
     */
    public static function clauses(int $part, int $whole, int $failed, TaskResultWording $wording, int $added = 0): array
    {
        $part = max(0, $part);
        $failed = max(0, $failed);
        $whole = max($whole, $part + $failed);
        $added = min(max(0, $added), $part);
        $checked = $whole - $failed;
        $clauses = [];
        if ($added > 0) {
            $clauses[] = $wording->partOfWhole($added, $whole, self::ADDED);
            if ($part > $added) {
                $clauses[] = CountFormatter::format($part - $added) . ' ' . $wording->changed;
            }
        } elseif ($part > 0) {
            $clauses[] = $wording->partOfWhole($part, $whole, $wording->changed);
        } elseif ($checked > 0) {
            $clauses[] = $wording->itemsDone($checked, $wording->processed);
            $clauses[] = self::NO_CHANGES;
        } elseif ($failed === 0) {
            $clauses[] = self::NO_CHANGES;
        }
        if ($failed > 0) {
            // A run whose every item failed names what failed, as "2 titles failed".
            $clauses[] = $clauses === [] ? $wording->itemsDone($failed, 'failed') : CountFormatter::format($failed) . ' failed';
        }

        return $clauses;
    }

    /**
     * Clauses joined into one sentence, as "1 of 12 titles changed; 2 failed.".
     *
     * @param list<string> $clauses
     */
    public static function sentenceOf(array $clauses): string
    {
        return ucfirst(implode('; ', $clauses)) . '.';
    }
}
