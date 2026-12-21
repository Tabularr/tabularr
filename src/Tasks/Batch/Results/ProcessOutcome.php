<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Results;

use App\Core\ScriptTaskApi;
use App\Library\FileUse\FileUseCause;
use App\Library\FileUse\FileUseVerdict;
use App\Tasks\Staging\StagedFile;

/**
 * Immutable outcome returned by processItem: exactly one execution {@see ItemResolution},
 * zero or more orthogonal effects, the optional OutputFile list, trash files and
 * write-run-history toggle, and an optional {@see FileReport} saying in words what happened
 * to the file.
 *
 * The type keeps two questions apart. The resolution says whether the candidate was
 * evaluated, skipped or failed. The effects say whether evaluation changed, matched or
 * predicted a change, and are valid only on an evaluated resolution.
 *
 * The named constructors and `ProcessOutcomeEffectInvariantsRule` enforce five invariants:
 * - exactly one resolution, which is a required typed field;
 * - effects only alongside `ItemResolution::Evaluated`;
 * - metadata facts survive Evaluated and Failed, and are dropped on Skipped;
 * - `changed` and `wouldChange` are mutually exclusive, being a real run and a dry run;
 * - `changed` carries evidence, which is a recorded FileReplacement, a declared OutputFile,
 *   or at least one {@see MetadataChangeFact}. The evidence says where the change landed
 *   and the task's result profile words it, so there is no second effect flag for non-file
 *   work.
 *
 * A staged outcome is evaluated with its verified outputs held for the user rather than
 * installed. It carries no other effect and no outputs, so nothing after an install runs
 * for it. A `reviewReason` says why a task staged an output it was unsure of or holds for a
 * look, which it may do whatever Finished Output says. See docs/TASK_ENGINE.md "Staged output".
 *
 * Prefer the named constructors for the common cases, and use
 * {@see ProcessOutcomeBuilder} when a processor accumulates effects or outputs.
 */
#[ScriptTaskApi('What processItem() returns inside its Result.')]
final readonly class ProcessOutcome
{
    /**
     * @param OutputFile[] $outputs
     * @param string[] $trashFiles
     * @param list<MetadataChangeFact> $metadataChanges
     * @param list<StagedFile> $stagedFiles
     */
    public function __construct(
        public ItemResolution $resolution,
        public bool  $changed = false,
        public bool  $matched = false,
        public bool  $wouldChange = false,
        public bool  $needsUpdate = false,
        public bool  $writeRunHistory = true,
        public array $outputs = [],
        public array $trashFiles = [],
        public bool  $deferred = false,
        public ?FileUseCause $deferredCause = null,
        public array $metadataChanges = [],
        public bool  $readOnly = false,
        public ?FileReport $report = null,
        public array $stagedFiles = [],
        public ?string $reviewReason = null,
        public ?string $deferredConnectionType = null,
        public string $deferredReason = '',
        public ?string $protectedBy = null,
    ) {}

    /**
     * The same outcome with a report of what happened to the file. The report changes no
     * accounting, so it is valid on every resolution: a failure's report is its reason and
     * a skip's is why. A task gives its own reason as a declared {@see TaskSkip}.
     */
    public function withReport(FileReport|TaskSkip|null $report): self
    {
        $report = $report instanceof TaskSkip ? $report->report() : $report;

        return new self(
            resolution     : $this->resolution,
            changed        : $this->changed,
            matched        : $this->matched,
            wouldChange    : $this->wouldChange,
            needsUpdate    : $this->needsUpdate,
            writeRunHistory: $this->writeRunHistory,
            outputs        : $this->outputs,
            trashFiles     : $this->trashFiles,
            deferred       : $this->deferred,
            deferredCause  : $this->deferredCause,
            metadataChanges: $this->metadataChanges,
            readOnly       : $this->readOnly,
            report         : $report,
            stagedFiles    : $this->stagedFiles,
            reviewReason   : $this->reviewReason,
            deferredConnectionType: $this->deferredConnectionType,
            deferredReason: $this->deferredReason,
            protectedBy    : $this->protectedBy,
        );
    }

    /**
     * The same staged outcome, marked as needing a look for `$reason`, such as a cut placed
     * where no black screen was found. The Staged Files page shows the reason on the row.
     */
    public function needingALook(string $reason): self
    {
        return new self(
            resolution     : $this->resolution,
            changed        : $this->changed,
            matched        : $this->matched,
            wouldChange    : $this->wouldChange,
            needsUpdate    : $this->needsUpdate,
            writeRunHistory: $this->writeRunHistory,
            outputs        : $this->outputs,
            trashFiles     : $this->trashFiles,
            deferred       : $this->deferred,
            deferredCause  : $this->deferredCause,
            metadataChanges: $this->metadataChanges,
            readOnly       : $this->readOnly,
            report         : $this->report,
            stagedFiles    : $this->stagedFiles,
            reviewReason   : $reason,
            deferredConnectionType: $this->deferredConnectionType,
            deferredReason: $this->deferredReason,
            protectedBy    : $this->protectedBy,
        );
    }

    /**
     * Evaluated with no effect. The task ran and the item was already in the desired state
     * for a mutation, did not match for a finder, or was inspected successfully. A task
     * returns {@see unchanged()} instead, so the file says why, and this bare form is the
     * engine's fallback.
     */
    public static function evaluated(): self
    {
        return new self(ItemResolution::Evaluated);
    }

    /**
     * Evaluated with no effect, and the report says why: what a mutation found already
     * right, what a finder measured short of its threshold, or what an inspection checked.
     */
    public static function unchanged(FileReport|TaskSkip $report): self
    {
        return new self(ItemResolution::Evaluated, report: $report instanceof TaskSkip ? $report->report() : $report);
    }

    /**
     * Evaluated, with a persistent intended change to the file accomplished. `needsUpdate`
     * rides along for a task whose change requires a downstream Servarr or media refresh.
     *
     * For a change that landed on the records about the file rather than the file itself,
     * use {@see metadataChanged()}: the same `changed` effect with different evidence.
     */
    public static function changed(bool $needsUpdate = false): self
    {
        return new self(ItemResolution::Evaluated, changed: true, needsUpdate: $needsUpdate);
    }

    /**
     * Evaluated, with a persistent intended change to the file's metadata accomplished: a
     * Servarr tag, a corrected language, a written sidecar.
     *
     * It is identical in accounting to {@see changed()}, because the run did what it exists
     * to do and must not report as an inspection. The facts are the evidence, and they are
     * what the durable event log records.
     */
    public static function metadataChanged(MetadataChangeFact ...$facts): self
    {
        return new self(
            ItemResolution::Evaluated,
            changed: true,
            metadataChanges: array_values($facts),
        );
    }

    /** Evaluated, and a finder or report condition was true. */
    public static function matched(): self
    {
        return new self(ItemResolution::Evaluated, matched: true);
    }

    /** Evaluated in a dry run: a real run would change something. */
    public static function wouldChange(): self
    {
        return new self(ItemResolution::Evaluated, wouldChange: true);
    }

    /**
     * Evaluated in a live run whose Finished Output holds it: the outputs passed verification and wait
     * at their temp paths for Accept or Reject. The batch processor records them in
     * `staged_outputs` and runs none of the post-install work.
     */
    public static function staged(StagedFile $file, StagedFile ...$more): self
    {
        return new self(ItemResolution::Evaluated, stagedFiles: [$file, ...array_values($more)]);
    }

    /** Intentionally not evaluated, by eligibility, filtering or locking. */
    public static function skipped(): self
    {
        return new self(ItemResolution::Skipped);
    }

    /**
     * Not evaluated because something else is using the file right now. The run wanted this
     * item and could not have it.
     *
     * It is accounting-identical to {@see skipped()}, carrying the same resolution and the
     * same `result_skipped` column, but the two mean opposite things about the run. An
     * ordinary skip is the task working correctly, where the filter did not match or the
     * file was already processed. A deferral is work the run failed to accomplish and must
     * be re-run to finish.
     *
     * Collapsing them lets a run that touched nothing because every file was mid-write
     * finalize as an unremarkable `Completed`, indistinguishable from a filter that matched
     * nothing. Only this flag survives far enough for
     * {@see \App\Tasks\Execution\Models\TaskRunSummary} to say which happened.
     *
     * It is unrelated to {@see \App\Tasks\Batch\Progress\DeferredResolutionBuffer}, which
     * writes an inconsequential outcome lightly and gathers its status message. That buffer is
     * one of this flag's downstream consumers, because a deferral is a skip and skips are what it
     * takes. This is deferred work, and that is a gathered message.
     */
    public static function deferred(?FileUseCause $cause = null, ?string $connectionType = null, string $reason = ''): self
    {
        return new self(
            ItemResolution::Skipped,
            deferred: true,
            deferredCause: $cause,
            deferredConnectionType: $cause?->carriesConnectionType() === true ? $connectionType : null,
            deferredReason: $reason,
        );
    }

    /** Preserve the deciding check in the file report and the run tally. */
    public static function deferredFor(FileUseVerdict $verdict): self
    {
        return self::deferred($verdict->cause, connectionType: $verdict->connectionType, reason: $verdict->reason)
            ->withReport(FileReport::summary('Deferred: ' . $verdict->describe())->withCode(FileUseCheckReport::code($verdict->cause)));
    }

    /**
     * Not evaluated because the app may not write this file: library access is read only,
     * either for the whole install or for the library the file sits in.
     *
     * It is accounting-identical to {@see skipped()} and sits beside {@see deferred()} as
     * the second named subset of the skip bucket. The two are different answers to the same
     * question about a run that accomplished nothing. A deferral says the file was busy and
     * the next run will get it. This says the user chose not to let the app write there, so
     * the next run will skip it again, and a run reporting "0 checked, 40 skipped" without
     * saying which reads as a filter that matched nothing.
     *
     * See docs/LIBRARY_ACCESS.md "What the user sees".
     */
    public static function skippedReadOnly(): self
    {
        return new self(ItemResolution::Skipped, readOnly: true);
    }

    /**
     * Not evaluated because a title tag safety policy protects the file from this run. It is
     * the third named subset of the skip bucket, beside {@see skippedReadOnly()}, and the run's
     * closing sentence names the policy.
     */
    public static function skippedProtected(string $policyName): self
    {
        return new self(ItemResolution::Skipped, protectedBy: $policyName, report: FileReport::protectedBy($policyName));
    }

    /** Evaluation was attempted but ended in an item-level error. */
    public static function failed(): self
    {
        return new self(ItemResolution::Failed);
    }

    /** The row lane reports the result independently of the monitor's resolution. */
    public function lane(): string
    {
        if ($this->isFailed()) {
            return 'failed';
        }
        if ($this->isDeferred()) {
            return 'deferred';
        }
        return match (JobFileEffect::fromOutcome($this)) {
            JobFileEffect::Changed, JobFileEffect::Staged => 'updated',
            default => 'unchanged',
        };
    }

    public function isEvaluated(): bool
    {
        return $this->resolution === ItemResolution::Evaluated;
    }

    public function isSkipped(): bool
    {
        return $this->resolution === ItemResolution::Skipped;
    }

    /** Whether this skip is work the run was denied, rather than work it declined. */
    public function isDeferred(): bool
    {
        return $this->deferred && $this->resolution === ItemResolution::Skipped;
    }

    /** Whether this skip is one the read-only setting refused. */
    public function isSkippedReadOnly(): bool
    {
        return $this->readOnly && $this->resolution === ItemResolution::Skipped;
    }

    public function isFailed(): bool
    {
        return $this->resolution === ItemResolution::Failed;
    }

    /** Whether the outputs wait for the user instead of being installed. */
    public function isStaged(): bool
    {
        return $this->stagedFiles !== [] && $this->resolution === ItemResolution::Evaluated;
    }

    /** Whether any effect flag is set. It is meaningful only on an evaluated outcome. */
    public function hasEffect(): bool
    {
        return $this->changed || $this->matched || $this->wouldChange || $this->isStaged();
    }

    /** Whether this outcome carries non-file evidence for its `changed` effect. */
    public function hasMetadataChanges(): bool
    {
        return $this->metadataChanges !== [];
    }
}
