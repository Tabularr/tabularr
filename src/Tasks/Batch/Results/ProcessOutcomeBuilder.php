<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Results;

use App\Core\ScriptTaskApi;

/**
 * Mutable builder for {@see ProcessOutcome}. A processor accumulates a resolution and its
 * effects fluently, and build() returns the immutable value.
 *
 * build() normalizes. Effects are dropped unless the resolution is Evaluated, so a Skipped
 * or Failed outcome cannot carry a stray effect. Metadata facts survive Evaluated and Failed
 * because accepted changes remain true after a later failure. Skipped drops facts because
 * it writes no history. `changed` and `wouldChange` must not both be set, which
 * `ProcessOutcomeEffectInvariantsRule` catches statically, and `changed` wins when both are
 * set at build() time.
 */
#[ScriptTaskApi('Builds an outcome with its evidence.')]
final class ProcessOutcomeBuilder
{
    private ItemResolution $resolution = ItemResolution::Evaluated;
    private bool $changed = false;
    private bool $matched = false;
    private bool $wouldChange = false;
    private bool $needsUpdate = false;
    private bool $writeRunHistory = true;

    /** @var OutputFile[] */
    private array $outputs = [];

    /** @var string[] */
    private array $trashFiles = [];

    /** @var list<MetadataChangeFact> */
    private array $metadataChanges = [];

    private ?FileReport $report = null;

    public function resolve(ItemResolution $resolution): self
    {
        $this->resolution = $resolution;
        return $this;
    }

    /** Convenience: set the resolution to Evaluated. */
    public function markEvaluated(): self
    {
        $this->resolution = ItemResolution::Evaluated;
        return $this;
    }

    /** Convenience: set the resolution to Skipped. */
    public function markSkipped(): self
    {
        $this->resolution = ItemResolution::Skipped;
        return $this;
    }

    /** Convenience: set the resolution to Failed. */
    public function markFailed(): self
    {
        $this->resolution = ItemResolution::Failed;
        return $this;
    }

    public function markChanged(bool $value = true): self
    {
        $this->changed = $value;
        return $this;
    }

    public function markMatched(bool $value = true): self
    {
        $this->matched = $value;
        return $this;
    }

    public function markWouldChange(bool $value = true): self
    {
        $this->wouldChange = $value;
        return $this;
    }

    /**
     * Record one durable metadata change this item received, such as a Servarr tag, a
     * corrected field or a written sidecar, and mark an evaluated item changed.
     *
     * The two are one action on purpose. On an evaluated item, a fact that did not make
     * the run count as work would be a fact nobody reads, and a `changed` with no evidence
     * is the false claim the effect contract prevents. Call it once per distinct change, so
     * two tags on one title are two facts.
     *
     * Never call it on a dry run, which uses {@see markWouldChange()}, for an already
     * satisfied state, or after a failed attempt.
     */
    public function recordMetadataChange(MetadataChangeFact $fact): self
    {
        $this->metadataChanges[] = $fact;
        $this->changed = true;
        return $this;
    }

    /** Say in words what happened to the file, for the task monitor. */
    public function report(FileReport $report): self
    {
        $this->report = $report;
        return $this;
    }

    public function markNeedsUpdate(bool $value = true): self
    {
        $this->needsUpdate = $value;
        return $this;
    }

    public function disableRunHistory(): self
    {
        $this->writeRunHistory = false;
        return $this;
    }

    /** Append an output file. A multi-output task calls it once per output. */
    public function withOutput(OutputFile $output): self
    {
        $this->outputs[] = $output;
        return $this;
    }

    /**
     * @param OutputFile[] $outputs
     */
    public function withOutputs(array $outputs): self
    {
        $this->outputs = $outputs;
        return $this;
    }

    /**
     * @param string[] $trashFiles
     */
    public function withTrashFiles(array $trashFiles): self
    {
        $this->trashFiles = $trashFiles;
        return $this;
    }

    /**
     * Build the immutable ProcessOutcome from the accumulated state, normalizing
     * effects to false when the resolution is not Evaluated.
     */
    public function build(): ProcessOutcome
    {
        $evaluated = $this->resolution === ItemResolution::Evaluated;

        return new ProcessOutcome(
            resolution     : $this->resolution,
            changed        : $evaluated && $this->changed,
            matched        : $evaluated && $this->matched,
            wouldChange    : $evaluated && $this->wouldChange && !$this->changed,
            needsUpdate    : $evaluated && $this->needsUpdate,
            writeRunHistory: $this->writeRunHistory,
            outputs        : $this->outputs,
            trashFiles     : $this->trashFiles,
            metadataChanges: $this->resolution !== ItemResolution::Skipped ? $this->metadataChanges : [],
            report         : $this->report,
        );
    }
}
