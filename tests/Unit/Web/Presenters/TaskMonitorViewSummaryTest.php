<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\System\ExportAsCsvSystemTask;
use App\Web\Presenters\TaskMonitorSidePanel;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;

/**
 * The Task Monitor shows an Export Table View as CSV run's Table View as the words Run Task showed
 * for it, its filter, sort, and columns, rather than the table's long query string, which ran
 * over its own label. A run launched without those words, as one from the API can be, still shows
 * the query string, and the words never get a row of their own.
 */
final class TaskMonitorViewSummaryTest extends TestCase
{
    use AssertsResults;

    private const string QUERY = 'filter_preset_id=7&temp_filters=%5B%5D&sort=size&dir=desc&column_preset_id=3';

    private const string WORDS = 'Filter: HEVC Only. Sort: Size, descending. Columns: Filename, Size.';

    public function testTheTableViewShowsTheWordsRunTaskShowed(): void
    {
        self::assertSame(['Table View' => self::WORDS], self::rows([
            ExportAsCsvSystemTask::OPTION_VIEW         => self::QUERY,
            ExportAsCsvSystemTask::OPTION_VIEW_SUMMARY => self::WORDS,
        ]));
    }

    public function testARunWithoutTheWordsShowsTheQueryString(): void
    {
        self::assertSame(['Table View' => self::QUERY], self::rows([ExportAsCsvSystemTask::OPTION_VIEW => self::QUERY]));
    }

    /**
     * @param array<string, string> $options
     * @return array<string, string>
     */
    private static function rows(array $options): array
    {
        $definition = (new TaskRegistry())->forClass(ExportAsCsvSystemTask::class)?->toArray() ?? [];
        $definition['options_schema'] = array_values(array_filter(
            is_array($definition['options_schema'] ?? null) ? $definition['options_schema'] : [],
            static fn(mixed $field): bool => is_array($field) && ($field['key'] ?? '') !== 'run_time_limit_seconds',
        ));
        $job = self::assertSucceeded(TaskJob::fromRow(['id' => 7, 'task_key' => '09d9afa7', 'status' => 'completed', 'options_json' => json_encode($options)]));
        $rows = TaskMonitorSidePanel::build($job, $definition)['groups'][0]['rows'] ?? [];

        return array_column($rows, 'value', 'label');
    }
}
