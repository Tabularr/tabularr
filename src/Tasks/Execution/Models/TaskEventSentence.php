<?php

declare(strict_types=1);

namespace App\Tasks\Execution\Models;

use App\Core\Utils\CountFormatter;

/**
 * Builds the concise, action-naming sentence stored for a batch-task outcome.
 *
 * The job log keeps the engine's full counter transcript. An event names the task the user
 * chose, uses its declared result verb, and states only the meaningful outcome. The files the
 * task monitor lists under Blocked are never counted as checked, and the sentence names them,
 * because a check that did not run is never told as a clean result. The files it lists under
 * Skipped are named too, as the run's own line names them, so the sentence counts every file.
 */
final class TaskEventSentence
{
    public static function forSummary(TaskRunSummary $summary, TaskDefinition $definition): string
    {
        // The connections the run could not read lead, as they lead the run's own line.
        return $summary->led(self::counted($summary, $definition));
    }

    private static function counted(TaskRunSummary $summary, TaskDefinition $definition): string
    {
        if ($summary->runTimeLimitReachedSeconds > 0 || $summary->listNotWritten !== '' || $summary->stoppedAtStart !== '') {
            return $summary->countsMessage();
        }

        $label = $definition->getLabel();
        if ($summary->closingSentence !== null && trim($summary->closingSentence) !== '') {
            // A system task's run whose line is only its count, as a library scan that met nothing
            // to say, names the task, as a user task's run does.
            $words = $summary->words;
            if ($words->profile === TaskResultProfile::System && $words->row !== ''
                && trim($summary->closingSentence) === SystemTaskCount::sentenceOf(SystemTaskCount::clauses($summary->changed, $summary->total, $summary->failed, $words, $summary->matched))) {
                return sprintf("'%s' finished: %s", $label, lcfirst(trim($summary->closingSentence)));
            }

            return trim($summary->closingSentence);
        }

        // A task that reports by season or title, or names what happened to the rows it left
        // alone, says so here as its run line does. A summary that arrives without the words
        // takes the task's own.
        $worded = ($summary->words->noun === '' && $summary->words->blocked === '' ? $summary->inWords($definition->getResultWording()) : $summary)->countedInWords();
        if ($worded !== null) {
            return sprintf("'%s' finished: %s", $label, $worded);
        }

        $checked = $summary->checkedFiles() + max(0, $summary->failed);
        // The skipped and the blocked files, as "1 file was skipped, and 2 files were blocked".
        $leftOut = array_values(array_filter([$summary->skippedFiles(), $summary->blockedFiles()], static fn(string $clause): bool => $clause !== ''));
        $blocked = self::clauses($leftOut);
        // They follow a sentence that names an outcome as a sentence of their own.
        $andBlocked = $blocked === '' ? '' : ' ' . ucfirst($blocked) . '.';
        if ($summary->failed > 0) {
            $failure = self::files($summary->failed, 'failed');
            if ($summary->changed > 0) {
                return sprintf(
                    "'%s' finished with %s; %s.",
                    $label,
                    $failure,
                    self::partOfWhole($summary->changed, $checked, $definition->getChangeVerb()),
                ) . $andBlocked;
            }

            return sprintf("'%s' finished with %s.", $label, $failure) . $andBlocked;
        }

        if ($summary->changed > 0) {
            return sprintf(
                "'%s' finished: %s.",
                $label,
                self::partOfWhole($summary->changed, $checked, $definition->getChangeVerb()),
            ) . $andBlocked;
        }

        if ($summary->wouldChange > 0) {
            return sprintf(
                "Dry run of '%s' finished: %s.",
                $label,
                self::partOfWhole($summary->wouldChange, $checked, 'would be ' . $definition->getChangeVerb()),
            ) . $andBlocked;
        }

        // A finder counts its matches in its own words, as its run summary does.
        if ($summary->matched > 0) {
            return sprintf(
                "'%s' finished: %s %s of %s %s.",
                $label,
                CountFormatter::format(min($summary->matched, $checked)),
                $definition->getChangeVerb(),
                CountFormatter::format($checked),
                $definition->getProcessedVerb(),
            ) . $andBlocked;
        }

        // A run that processed nothing says why, as its own line does, because "0 files were
        // checked" reads as a filter that matched nothing.
        if ($summary->accomplishedNothingBecauseFilesWereBusy()
            || $summary->accomplishedNothingBecauseTheLibraryIsReadOnly()
            || $summary->accomplishedNothingBecauseFilesAreOutsideEveryLibrary()
            || $summary->accomplishedNothingBecauseFilesAreProtected()
            || $summary->scopeIncomplete) {
            return sprintf("'%s' finished: %s", $label, lcfirst($summary->countsMessage()));
        }

        $outcome = match ($definition->getResultProfile()) {
            TaskResultProfile::Finder => 'no matches were found',
            TaskResultProfile::Metadata => 'no changes were needed',
            default => 'nothing was changed',
        };

        if ($leftOut !== []) {
            return $checked === 0
                ? sprintf("'%s' finished: %s.", $label, self::clauses(['nothing was checked', ...$leftOut]))
                : sprintf("'%s' finished: %s; %s.", $label, self::clauses([CountFormatter::withNoun($checked, 'file was', 'files were') . ' checked', ...$leftOut]), $outcome);
        }

        return sprintf(
            "'%s' finished: %s checked; %s.",
            $label,
            CountFormatter::withNoun($checked, 'file was', 'files were'),
            $outcome,
        );
    }

    /**
     * Clauses joined as one sentence, with a comma before the "and" of the last, as in "nothing was
     * checked, and 3 files were blocked", because each clause has a verb of its own.
     *
     * @param list<string> $clauses
     */
    private static function clauses(array $clauses): string
    {
        $last = array_pop($clauses);

        return $last === null ? '' : ($clauses === [] ? $last : implode(', ', $clauses) . ', and ' . $last);
    }

    private static function partOfWhole(int $part, int $whole, string $verb): string
    {
        if ($part >= $whole) {
            return self::files($whole, $verb);
        }

        return CountFormatter::format($part) . ' of ' . CountFormatter::format($whole) . ' files ' . $verb;
    }

    private static function files(int $count, string $verb): string
    {
        return CountFormatter::withNoun($count, 'file', 'files') . ' ' . $verb;
    }
}
