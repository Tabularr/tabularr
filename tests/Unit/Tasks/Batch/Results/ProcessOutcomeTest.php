<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Batch\Results;

use App\Library\FileUse\FileUseCause;
use App\Library\FileUse\FileUseVerdict;
use App\Tasks\Batch\Results\DeferredOutcomeClassifier;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\ItemResolution;
use App\Tasks\Batch\Results\JobFileEffect;
use App\Tasks\Batch\Results\OutputFile;
use App\Tasks\Batch\Results\OutputKind;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Staging\StagedFile;
use App\Tasks\Staging\StagedFileRole;
use PHPUnit\Framework\TestCase;

final class ProcessOutcomeTest extends TestCase
{
    public function testAProcessingConnectionSurvivesDeferralAndOutcomeCopies(): void
    {
        $verdict = FileUseVerdict::inUse('probe', 'Queued', FileUseCause::ProcessingQueue, connectionType: 'fakeprocessor');
        $outcome = ProcessOutcome::deferredFor($verdict);

        foreach ([$outcome, $outcome->withReport(FileReport::summary('Busy')), $outcome->needingALook('Review')] as $copy) {
            self::assertTrue($copy->isDeferred());
            self::assertSame(FileUseCause::ProcessingQueue, $copy->deferredCause);
            self::assertSame('fakeprocessor', $copy->deferredConnectionType);
        }
        self::assertSame('Deferred: Queued (probe)', $outcome->report?->summary);
    }

    public function testEvaluatedHasNoEffects(): void
    {
        $outcome = ProcessOutcome::evaluated();

        $this->assertSame(ItemResolution::Evaluated, $outcome->resolution);
        $this->assertTrue($outcome->isEvaluated());
        $this->assertFalse($outcome->isSkipped());
        $this->assertFalse($outcome->isFailed());
        $this->assertFalse($outcome->changed);
        $this->assertFalse($outcome->matched);
        $this->assertFalse($outcome->wouldChange);
        $this->assertFalse($outcome->hasEffect());
    }

    /**
 * A deferral must account EXACTLY like a skip. Same resolution, same
 * `result_skipped` column. While still being distinguishable, because the
 * two say opposite things about the run: a skip is the task declining work,
 * a deferral is the task being denied it.
 */
    public function testDeferredAccountsAsASkipButStaysDistinguishable(): void
    {
        $outcome = ProcessOutcome::deferred();

        $this->assertSame(ItemResolution::Skipped, $outcome->resolution);
        $this->assertTrue($outcome->isSkipped());
        $this->assertTrue($outcome->isDeferred());
        $this->assertFalse($outcome->isEvaluated());
        $this->assertFalse($outcome->isFailed());
        $this->assertFalse($outcome->hasEffect());
    }

    public function testAnOrdinarySkipIsNotADeferral(): void
    {
        $outcome = ProcessOutcome::skipped();

        $this->assertTrue($outcome->isSkipped());
        $this->assertFalse($outcome->isDeferred());
    }

    /**
     * The second named subset of the skip bucket, and the same reasoning as the first. A
     * deferral is work the run will get next time, and this is work it will be refused
     * again until the user changes the setting. Collapsing either into a plain skip makes
     * a run that accomplished nothing read as a filter that matched nothing.
     */
    public function testAReadOnlySkipAccountsAsASkipButStaysDistinguishable(): void
    {
        $outcome = ProcessOutcome::skippedReadOnly();

        $this->assertSame(ItemResolution::Skipped, $outcome->resolution);
        $this->assertTrue($outcome->isSkipped());
        $this->assertTrue($outcome->isSkippedReadOnly());
        $this->assertFalse($outcome->isDeferred(), 'the two subsets are not each other');
        $this->assertFalse($outcome->isEvaluated());
        $this->assertFalse($outcome->isFailed());
        $this->assertFalse($outcome->hasEffect());
    }

    public function testAnOrdinarySkipIsNotAReadOnlyRefusal(): void
    {
        $outcome = ProcessOutcome::skipped();

        $this->assertTrue($outcome->isSkipped());
        $this->assertFalse($outcome->isSkippedReadOnly());
    }

    public function testChangedIsEvaluatedWithChangedEffect(): void
    {
        $outcome = ProcessOutcome::changed();

        $this->assertTrue($outcome->isEvaluated());
        $this->assertTrue($outcome->changed);
        $this->assertFalse($outcome->wouldChange);
        $this->assertFalse($outcome->needsUpdate);
        $this->assertTrue($outcome->hasEffect());
    }

    public function testChangedCanCarryNeedsUpdate(): void
    {
        $outcome = ProcessOutcome::changed(needsUpdate: true);

        $this->assertTrue($outcome->changed);
        $this->assertTrue($outcome->needsUpdate);
    }

    public function testMatchedIsEvaluatedWithMatchedEffect(): void
    {
        $outcome = ProcessOutcome::matched();

        $this->assertTrue($outcome->isEvaluated());
        $this->assertTrue($outcome->matched);
        $this->assertFalse($outcome->changed);
        $this->assertTrue($outcome->hasEffect());
    }

    public function testWouldChangeIsEvaluatedWithWouldChangeEffect(): void
    {
        $outcome = ProcessOutcome::wouldChange();

        $this->assertTrue($outcome->isEvaluated());
        $this->assertTrue($outcome->wouldChange);
        $this->assertFalse($outcome->changed);
        $this->assertTrue($outcome->hasEffect());
    }

    public function testSkipped(): void
    {
        $outcome = ProcessOutcome::skipped();

        $this->assertSame(ItemResolution::Skipped, $outcome->resolution);
        $this->assertTrue($outcome->isSkipped());
        $this->assertFalse($outcome->isEvaluated());
        $this->assertFalse($outcome->hasEffect());
    }

    public function testFailed(): void
    {
        $outcome = ProcessOutcome::failed();

        $this->assertSame(ItemResolution::Failed, $outcome->resolution);
        $this->assertTrue($outcome->isFailed());
        $this->assertFalse($outcome->isEvaluated());
    }

    public function testOutputsAndTrashDefaultEmpty(): void
    {
        $outcome = ProcessOutcome::evaluated();

        $this->assertSame([], $outcome->outputs);
        $this->assertSame([], $outcome->trashFiles);
        $this->assertTrue($outcome->writeRunHistory);
    }

    public function testConstructorCarriesOutputsAndTrash(): void
    {
        $output = new OutputFile('/tmp/sidecar.srt', OutputKind::Add);
        $outcome = new ProcessOutcome(
            resolution: ItemResolution::Evaluated,
            changed   : true,
            outputs   : [$output],
            trashFiles: ['/tmp/old.mkv'],
        );

        $this->assertSame([$output], $outcome->outputs);
        $this->assertSame(['/tmp/old.mkv'], $outcome->trashFiles);
    }

    /**
     * A staged outcome is evaluated with its outputs held: no `changed`, no outputs for the
     * reconciler and no rescan, so nothing after an install runs for it. It is still an
     * effect, so it is written at once rather than batched with the no-ops.
     */
    public function testStagedHoldsItsFilesAndClaimsNoInstall(): void
    {
        $file = new StagedFile('/tv/.tmp/a.mkv', '/tv/a.mkv', StagedFileRole::Replacement);

        $outcome = ProcessOutcome::staged($file)->withReport(FileReport::summary('Converted'));

        $this->assertTrue($outcome->isEvaluated());
        $this->assertTrue($outcome->isStaged());
        $this->assertTrue($outcome->hasEffect());
        $this->assertFalse($outcome->changed);
        $this->assertFalse($outcome->needsUpdate);
        $this->assertSame([], $outcome->outputs);
        $this->assertSame([$file], $outcome->stagedFiles, 'withReport keeps the staged files');
        $this->assertSame(JobFileEffect::Staged, JobFileEffect::fromOutcome($outcome));
        $this->assertFalse(DeferredOutcomeClassifier::isDeferrable($outcome, false));
    }

    public function testOnlyAnEvaluatedOutcomeIsStaged(): void
    {
        $file = new StagedFile('/tv/.tmp/a.mkv', '/tv/a.mkv', StagedFileRole::Replacement);

        $this->assertFalse(ProcessOutcome::evaluated()->isStaged());
        $this->assertFalse((new ProcessOutcome(ItemResolution::Failed, stagedFiles: [$file]))->isStaged());
    }

    public function testLaneSeparatesResolutionFromWhatHappenedToTheFile(): void
    {
        $cases = [
            [ProcessOutcome::failed(), 'failed'],
            [ProcessOutcome::deferred(), 'deferred'],
            [ProcessOutcome::changed(), 'updated'],
            [ProcessOutcome::staged(new StagedFile('/tmp/a.mkv', '/tv/a.mkv', StagedFileRole::Replacement)), 'updated'],
            [ProcessOutcome::wouldChange(), 'unchanged'],
            [ProcessOutcome::evaluated(), 'unchanged'],
            [ProcessOutcome::matched(), 'unchanged'],
            [ProcessOutcome::skipped(), 'unchanged'],
        ];
        foreach ($cases as [$outcome, $lane]) {
            self::assertSame($lane, $outcome->lane());
        }
        $verdict = \App\Library\FileUse\FileUseVerdict::inUse('Tdarr', 'Tdarr has it staged or queued');
        $outcome = ProcessOutcome::deferredFor($verdict)->withReport(FileReport::summary('Busy'));
        self::assertSame('Tdarr has it staged or queued', $outcome->deferredReason);
        self::assertSame('deferred', $outcome->lane());
    }

}
