<?php

declare(strict_types=1);

namespace Tests\PHPStan\data;

use App\Tasks\Batch\Results\MetadataChangeFact;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\ProcessOutcomeBuilder;

final class ProcessOutcomeEffectInvariantsFixture
{
    public function effectOnSkipped(): ProcessOutcome
    {
        // Flagged: an effect on a non-evaluated (skipped) resolution.
        return (new ProcessOutcomeBuilder())
            ->markSkipped()
            ->markChanged()
            ->build();
    }

    public function effectOnFailed(): ProcessOutcome
    {
        // Flagged: an effect on a non-evaluated (failed) resolution.
        return (new ProcessOutcomeBuilder())
            ->markFailed()
            ->markMatched()
            ->build();
    }

    public function changedAndWouldChange(): ProcessOutcome
    {
        // Flagged: changed and would_change are mutually exclusive.
        return (new ProcessOutcomeBuilder())
            ->markChanged()
            ->markWouldChange()
            ->build();
    }

    public function factOnWouldChange(): ProcessOutcome
    {
        // Flagged: a dry run must not record a fact that never happened.
        return (new ProcessOutcomeBuilder())
            ->markWouldChange()
            ->recordMetadataChange(MetadataChangeFact::mediaManagerTagAdded('-flux'))
            ->build();
    }

    public function factOnSkipped(): ProcessOutcome
    {
        // Flagged: a skipped outcome writes no history.
        return (new ProcessOutcomeBuilder())
            ->markSkipped()
            ->recordMetadataChange(MetadataChangeFact::mediaManagerTagAdded('-flux'))
            ->build();
    }

    public function factOnEvaluated(): ProcessOutcome
    {
        // Allowed: a fact on the default (evaluated) resolution.
        return (new ProcessOutcomeBuilder())
            ->recordMetadataChange(MetadataChangeFact::mediaManagerTagAdded('-flux'))
            ->build();
    }

    public function effectOnEvaluated(): ProcessOutcome
    {
        // Allowed: an effect plus a modifier on the default (evaluated) resolution.
        return (new ProcessOutcomeBuilder())
            ->markChanged()
            ->markNeedsUpdate()
            ->build();
    }

    public function skippedOnly(): ProcessOutcome
    {
        // Allowed: a resolution with no effect.
        return (new ProcessOutcomeBuilder())
            ->markSkipped()
            ->build();
    }

    public function conditionalEffect(bool $cond): ProcessOutcome
    {
        // Allowed: the effect is conditional, not unconditional.
        return (new ProcessOutcomeBuilder())
            ->markSkipped()
            ->markChanged($cond)
            ->build();
    }

    public function factOnFailed(): ProcessOutcome
    {
        // Allowed: an accepted change remains true after a later failure.
        return (new ProcessOutcomeBuilder())
            ->recordMetadataChange(MetadataChangeFact::mediaManagerTagAdded('-flux'))
            ->markFailed()
            ->build();
    }
}
