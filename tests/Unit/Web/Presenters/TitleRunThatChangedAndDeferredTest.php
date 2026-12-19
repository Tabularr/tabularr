<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Tasks\Execution\Models\TaskResultProfile;
use App\Tasks\Execution\Models\TaskResultWording;
use App\Tasks\Jobs\TaskJob;
use App\Web\Presenters\TaskResultPresenter;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;

/**
 * A title run whose title changed one file and deferred another ends that title deferred, because
 * a unit's tab is the worst of its files', and its row on the Tasks page counts the title as
 * changed beside the deferred one rather than say that nothing was checked.
 */
final class TitleRunThatChangedAndDeferredTest extends TestCase
{
    use AssertsResults;

    public function testTheRowCountsTheTitleThatChanged(): void
    {
        $parts = (new TaskResultPresenter())->summaryPartsForJob($this->job('{"deferred":1,"also_changed":1}'), TaskResultProfile::Mutation, TaskResultWording::forProfile(TaskResultProfile::Mutation));

        self::assertNotContains('Nothing checked', $parts);
        self::assertSame(['1 title modified', '1 deferred'], $parts);
    }

    public function testATitleThatChangedNothingStillReadsAsNothingChecked(): void
    {
        $parts = (new TaskResultPresenter())->summaryPartsForJob($this->job('{"deferred":1}'), TaskResultProfile::Mutation, TaskResultWording::forProfile(TaskResultProfile::Mutation));

        self::assertSame('Nothing checked', $parts[0]);
    }

    private function job(string $units): TaskJob
    {
        return self::assertSucceeded(TaskJob::fromRow([
            'id'               => 8,
            'task_key'         => 'b03d51b3',
            'status'           => 'completed',
            'result_total'     => 2,
            'result_evaluated' => 1,
            'result_skipped'   => 1,
            'result_deferred'  => 1,
            'result_changed'   => 1,
            'report_unit'      => 'title',
            'unit_counts_json' => $units,
        ]));
    }
}
