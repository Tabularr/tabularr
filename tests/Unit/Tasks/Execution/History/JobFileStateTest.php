<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution\History;

use App\Tasks\Batch\Results\JobFileEffect;
use App\Tasks\Execution\History\JobFileState;
use App\Tasks\Execution\History\TaskMonitorTab;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** A written result maps to one state, and each resolved state to one monitor tab. */
final class JobFileStateTest extends TestCase
{
    /** @return iterable<string, array{string, ?JobFileEffect, ?bool, JobFileState}> */
    public static function results(): iterable
    {
        yield 'failed' => ['failed', null, null, JobFileState::Failed];
        yield 'errored, an older failure word' => [' Errored ', JobFileEffect::Changed, true, JobFileState::Failed];
        yield 'skipped outranks a deferral' => ['skipped', JobFileEffect::Deferred, null, JobFileState::Skipped];
        yield 'queued' => ['queued', null, null, JobFileState::Queued];
        yield 'processing' => ['processing', null, null, JobFileState::Processing];
        yield 'staged' => ['evaluated', JobFileEffect::Staged, null, JobFileState::Staged];
        yield 'changed' => ['evaluated', JobFileEffect::Changed, false, JobFileState::Changed];
        yield 'would change' => ['evaluated', JobFileEffect::WouldChange, null, JobFileState::Changed];
        yield 'matched' => ['evaluated', null, true, JobFileState::Changed];
        yield 'rejected' => ['evaluated', JobFileEffect::Rejected, null, JobFileState::Unchanged];
        yield 'no effect' => ['evaluated', null, false, JobFileState::Unchanged];
        yield 'completed, an older success word' => ['completed', JobFileEffect::Changed, null, JobFileState::Changed];
    }

    #[DataProvider('results')]
    public function testAResultTakesOneState(string $status, ?JobFileEffect $effect, ?bool $matched, JobFileState $expected): void
    {
        self::assertSame($expected, JobFileState::fromResult($status, $effect, $matched));
    }

    public function testTheStoredCodesNeverMove(): void
    {
        self::assertSame(
            ['Queued' => 0, 'Processing' => 1, 'Changed' => 2, 'Unchanged' => 3, 'Skipped' => 4, 'Failed' => 5, 'Staged' => 6],
            array_combine(array_column(JobFileState::cases(), 'name'), array_column(JobFileState::cases(), 'value')),
        );
    }

    public function testEachResolvedStateHasItsTabAndWord(): void
    {
        $tabs = [];
        foreach (JobFileState::cases() as $state) {
            $tabs[$state->name] = [$state->tab(), $state->isResolved(), $state->isNoOp(), $state->statusWord()];
        }

        self::assertSame([
            'Queued'     => [null, false, false, 'queued'],
            'Processing' => [null, false, false, 'processing'],
            'Changed'    => [TaskMonitorTab::Changed, true, false, 'evaluated'],
            'Unchanged'  => [TaskMonitorTab::Unchanged, true, true, 'evaluated'],
            'Skipped'    => [TaskMonitorTab::Skipped, true, true, 'skipped'],
            'Failed'     => [TaskMonitorTab::Failed, true, false, 'failed'],
            'Staged'     => [TaskMonitorTab::Staged, true, false, 'evaluated'],
        ], $tabs);
    }
}
