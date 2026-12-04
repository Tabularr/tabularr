<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution\History;

use App\Core\Database\SqliteConnection;
use App\Tasks\Execution\History\JobFileState;
use App\Tasks\Execution\History\TaskMonitorTab;
use App\Tasks\Execution\Models\TaskResultProfile;
use App\Tasks\Execution\Models\TaskResultWording;
use PHPUnit\Framework\TestCase;

/** The task monitor's tabs are named in the task's own words and select the states that map to them. */
final class TaskMonitorTabTest extends TestCase
{
    public function testAFinderNamesItsTabsAfterItsResultWords(): void
    {
        $find = TaskResultWording::forProfile(TaskResultProfile::Finder);
        $check = TaskResultWording::forProfile(TaskResultProfile::Finder, resultWords: ['match' => 'Flagged', 'not_match' => 'Not flagged']);

        self::assertSame(['Found', 'Not a match'], [
            TaskMonitorTab::Changed->label(TaskResultProfile::Finder, $find, false),
            TaskMonitorTab::Unchanged->label(TaskResultProfile::Finder, $find, false),
        ]);
        self::assertSame(['Flagged', 'Not flagged'], [
            TaskMonitorTab::Changed->label(TaskResultProfile::Finder, $check, true),
            TaskMonitorTab::Unchanged->label(TaskResultProfile::Finder, $check, true),
        ]);
    }

    public function testAnInspectionHasNoChangedTab(): void
    {
        $wording = TaskResultWording::forProfile(TaskResultProfile::Inspection);

        self::assertNull(TaskMonitorTab::Changed->label(TaskResultProfile::Inspection, $wording, false));
        self::assertSame('Processed', TaskMonitorTab::Unchanged->label(TaskResultProfile::Inspection, $wording, false));
    }

    /** Each tab's predicate selects exactly the listed states whose tab it is, and All selects every state. */
    public function testEachPredicateSelectsTheStatesOfItsTab(): void
    {
        $db = new SqliteConnection(':memory:');
        $db->exec('CREATE TABLE job_listed_files (state INTEGER, job_file_id INTEGER)');
        $db->exec("ATTACH DATABASE ':memory:' AS runtime");
        $db->exec('CREATE TABLE runtime.job_files (id INTEGER PRIMARY KEY, effect TEXT)');
        foreach (JobFileState::cases() as $state) {
            $db->exec('INSERT INTO job_listed_files VALUES (' . $state->value . ', NULL)');
        }

        foreach (TaskMonitorTab::cases() as $tab) {
            if ($tab === TaskMonitorTab::Blocked || $tab === TaskMonitorTab::Deferred) {
                // Their files come out of the skipped and the unchanged ones.
                continue;
            }
            $expected = array_values(array_map(
                static fn(JobFileState $state): int => $state->value,
                array_filter(JobFileState::cases(), static fn(JobFileState $state): bool => $tab === TaskMonitorTab::All || $state->tab() === $tab),
            ));
            $selected = $db->querySingle('SELECT json_group_array(state) FROM (SELECT state FROM job_listed_files l WHERE '
                . ($tab->predicate() ?? '1') . ' ORDER BY state)');

            self::assertSame(json_encode($expected), $selected, $tab->value);
        }
    }

    /** A skipped file whose row records the effect deferred is Deferred's and no longer Skipped's or Blocked's. */
    public function testADeferredSkipIsDeferredsAlone(): void
    {
        $db = new SqliteConnection(':memory:');
        $db->exec('CREATE TABLE job_listed_files (state INTEGER, job_file_id INTEGER)');
        $db->exec("ATTACH DATABASE ':memory:' AS runtime");
        $db->exec('CREATE TABLE runtime.job_files (id INTEGER PRIMARY KEY, effect TEXT)');
        $db->exec("INSERT INTO runtime.job_files VALUES (1, 'deferred'), (2, NULL)");
        $db->exec('INSERT INTO job_listed_files VALUES (4, 1), (4, 2), (4, NULL), (3, NULL)');

        $count = static fn(TaskMonitorTab $tab): mixed => $db->querySingle('SELECT COUNT(1) FROM job_listed_files l WHERE ' . $tab->predicate());
        self::assertSame([1, 2, 3], [$count(TaskMonitorTab::Deferred), $count(TaskMonitorTab::Skipped), $count(TaskMonitorTab::Blocked)]);
    }
}
