<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Execution\Models\TaskResultProfile;
use App\Web\Presenters\TaskMonitorRowStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The task monitor chooses every row's icon and colors in TaskMonitorRowStatus alone, so a status
 * without an icon, an icon color, or a result color fails here.
 */
final class TaskMonitorRowStatusTest extends TestCase
{
    private const string STYLESHEET = __DIR__ . '/../../../../web/assets/css/app/task-monitor.css';

    private const string VIEWS = __DIR__ . '/../../../../src/Web/Views/partials/';

    private const string OUTCOMES_DOC = __DIR__ . '/../../../../docs/TASK_OUTCOMES.md';

    /** Every status has an icon chosen in the enum, and the stylesheet colors its icon and its result line. */
    public function testEveryStatusHasAnIconAndBothColorsChosen(): void
    {
        $css = (string) file_get_contents(self::STYLESHEET);
        foreach (TaskMonitorRowStatus::cases() as $status) {
            self::assertNotSame('', $status->iconClasses(), $status->name . ' has no icon.');
            self::assertSame('tmr-' . $status->value, $status->rowClass(), $status->name . ' has a row class apart from its value.');
            self::assertMatchesRegularExpression(
                '~\.' . preg_quote($status->rowClass(), '~') . ' \.tmr-status-icon\b~',
                $css,
                $status->name . ' has no icon color in task-monitor.css.',
            );
            self::assertMatchesRegularExpression(
                '~\.tmr-result--' . preg_quote($status->value, '~') . '\b~',
                $css,
                $status->name . ' has no result color in task-monitor.css.',
            );
        }
    }

    /** The outcomes doc lists every status with its icon, so the reason each icon fits is written down. */
    public function testTheOutcomesDocListsEveryStatusWithItsIcon(): void
    {
        $doc = (string) file_get_contents(self::OUTCOMES_DOC);
        foreach (TaskMonitorRowStatus::cases() as $status) {
            $icon = (string) preg_replace('/^fa-solid /', '', $status->icon()->classes());
            self::assertMatchesRegularExpression(
                '~^\| `' . preg_quote($status->value, '~') . '` \| `' . preg_quote($icon, '~') . '` \|~m',
                $doc,
                $status->name . ' is not in the icon table of docs/TASK_OUTCOMES.md with ' . $icon . '.',
            );
        }
    }

    /** The monitor's views take their status icons from the enum and pick none of their own. */
    public function testTheMonitorViewsPickNoStatusIconOfTheirOwn(): void
    {
        foreach (['task-monitor-row.php', 'task-monitor-series.php'] as $view) {
            $source = (string) file_get_contents(self::VIEWS . $view);
            self::assertStringContainsString('TaskMonitorRowStatus', $source, $view . ' does not use the status enum.');
            self::assertDoesNotMatchRegularExpression('~Icon::Status\w+|fa-equals|fa-circle-check~', $source, $view . ' picks a status icon of its own.');
        }
    }

    /**
     * @return iterable<string, array{string, string, bool, TaskResultProfile, string, ?FileReport, bool, bool, TaskMonitorRowStatus}>
     */
    public static function outcomes(): iterable
    {
        $mutation = TaskResultProfile::Mutation;
        yield 'queued' => ['queued', '', false, $mutation, 'files', null, false, false, TaskMonitorRowStatus::Queued];
        yield 'processing' => ['running', '', false, $mutation, 'files', null, false, false, TaskMonitorRowStatus::Processing];
        yield 'failed' => ['failed', '', false, $mutation, 'files', null, false, false, TaskMonitorRowStatus::Failed];
        yield 'deferred' => ['skipped', 'deferred', false, $mutation, 'files', null, false, false, TaskMonitorRowStatus::Deferred];
        yield 'waiting in Staged Files' => ['skipped', '', false, $mutation, 'files', FileReport::summary(FileReport::REASON_STAGED), false, false, TaskMonitorRowStatus::WaitingInStaged];
        yield 'waiting in Staged Files from another task' => ['skipped', '', false, $mutation, 'files', FileReport::summary(sprintf(FileReport::REASON_STAGED_BY_OTHER_TASK, 'Add Stereo AAC Track'))->withCode(FileReport::CODE_STAGED_BY_OTHER_TASK), false, false, TaskMonitorRowStatus::WaitingInStaged];
        yield 'rejected skip' => ['skipped', '', false, $mutation, 'files', new FileReport('Rejected', [], FileReport::CODE_REJECTED), false, false, TaskMonitorRowStatus::Rejected];
        yield 'skipped' => ['skipped', '', false, $mutation, 'files', null, false, false, TaskMonitorRowStatus::Skipped];
        yield 'blocked' => ['skipped', '', false, $mutation, 'files', null, true, false, TaskMonitorRowStatus::Blocked];
        yield 'staged' => ['evaluated', 'staged', false, $mutation, 'files', null, false, false, TaskMonitorRowStatus::Staged];
        yield 'rejected output' => ['evaluated', 'rejected', false, $mutation, 'files', null, false, false, TaskMonitorRowStatus::Rejected];
        yield 'would change' => ['evaluated', 'would_change', false, $mutation, 'files', null, false, false, TaskMonitorRowStatus::WouldChange];
        yield 'check flagged' => ['evaluated', 'matched', true, TaskResultProfile::Finder, 'check', null, false, false, TaskMonitorRowStatus::Flagged];
        yield 'check passed' => ['evaluated', '', false, TaskResultProfile::Finder, 'check', null, false, false, TaskMonitorRowStatus::Passed];
        yield 'found' => ['evaluated', 'matched', true, TaskResultProfile::Finder, 'find', null, false, false, TaskMonitorRowStatus::Found];
        yield 'changed' => ['evaluated', 'changed', true, $mutation, 'files', null, false, false, TaskMonitorRowStatus::Changed];
        yield 'restored' => ['evaluated', 'changed', true, $mutation, 'files', null, false, true, TaskMonitorRowStatus::Restored];
        yield 'unchanged' => ['evaluated', '', false, $mutation, 'files', null, false, false, TaskMonitorRowStatus::Unchanged];
    }

    #[DataProvider('outcomes')]
    public function testEachOutcomeTakesItsStatus(
        string $status,
        string $effect,
        bool $changed,
        TaskResultProfile $profile,
        string $category,
        ?FileReport $report,
        bool $blocked,
        bool $restored,
        TaskMonitorRowStatus $expected,
    ): void {
        self::assertSame($expected, TaskMonitorRowStatus::of($status, $effect, $changed, $profile, $category, $report, $blocked, $restored));
    }
}
