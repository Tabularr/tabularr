<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Results;

/**
 * The single predicate deciding whether a processed item's outcome is inconsequential, and
 * so may go through the lighter
 * {@see \App\Tasks\Batch\Progress\DeferredResolutionBuffer}, which writes it as the file
 * ends and sends its status message with others, or consequential, and must be written and
 * emitted through the full path immediately.
 *
 * Stateless and pure, so it is exhaustively table-testable. The sole caller is
 * {@see \App\Tasks\Batch\Processors\BatchItemProcessor::countAndPersistOutcome()}, which
 * supplies the item's trash-file state as a bool, because the predicate must not know about
 * TaskRunFile.
 */
final class DeferredOutcomeClassifier
{
    /**
     * An outcome is deferrable only when all three hold:
     *  - the resolution is Skipped, or Evaluated with no effect, meaning no changed, no
     *    matched, no wouldChange, nothing staged and no needsUpdate;
     *  - the item recorded no metadata change facts;
     *  - the item carries no trash files, because non-empty trash means work happened.
     *
     * Everything else is consequential: Failed, any effect flag, a metadata fact, or trash
     * present.
     */
    public static function isDeferrable(ProcessOutcome $outcome, bool $hasTrashFiles): bool
    {
        if ($outcome->isFailed()) {
            return false;
        }
        if ($outcome->hasEffect() || $outcome->needsUpdate) {
            return false;
        }
        // Metadata facts are evidence that work happened, and each one owes a durable
        // media_file_events row. The builder sets `changed` alongside them on evaluated
        // outcomes, so the check above already caught those. This covers an outcome
        // constructed directly, so a fact cannot be batched away with the no-ops.
        if ($outcome->hasMetadataChanges()) {
            return false;
        }
        if ($hasTrashFiles) {
            return false;
        }

        return $outcome->isSkipped() || $outcome->isEvaluated();
    }
}
