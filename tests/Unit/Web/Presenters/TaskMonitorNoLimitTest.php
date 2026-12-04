<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Core\Utils\Cast;
use App\Tasks\Execution\Models\MasterOptions;
use App\Tasks\Execution\Models\RunSettingSource;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJob;
use App\Web\Presenters\TaskMonitorSidePanel;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;

/**
 * A time limit of 0 means that the run or the file has no limit, so the Task Monitor's run
 * settings say No Limit rather than "0 seconds", and an empty one says the same. Any other
 * number keeps its unit. The rule follows the field's declared zero label, so every time limit
 * the tasks and the master options declare reads the same.
 */
final class TaskMonitorNoLimitTest extends TestCase
{
    use AssertsResults;

    public function testATimeLimitOfZeroOrNoneSaysNoLimit(): void
    {
        foreach (['run_time_limit_seconds', 'file_time_limit_seconds'] as $key) {
            self::assertSame(
                ['No Limit', 'No Limit', 'No Limit', '90 seconds'],
                [self::value($key, 0), self::value($key, '0'), self::value($key, ''), self::value($key, 90)],
                $key,
            );
        }
    }

    public function testAnotherNumberOfSecondsStillSaysZeroSeconds(): void
    {
        self::assertSame('0 seconds', self::value('delay_seconds', 0, ''));
    }

    /** Every time limit the tasks or the master options declare carries the zero label. */
    public function testEveryDeclaredTimeLimitCarriesTheNoLimitLabel(): void
    {
        $fields = MasterOptions::SCHEMA;
        foreach ((new TaskRegistry())->all() as $definition) {
            foreach ($definition->getOptionsSchema() as $field) {
                $fields[] = $field;
            }
        }
        $limits = array_values(array_filter($fields, static fn(mixed $field): bool => \is_array($field) && \in_array($field['key'] ?? '', ['run_time_limit_seconds', 'file_time_limit_seconds'], true)));

        self::assertGreaterThan(10, count($limits));
        foreach ($limits as $field) {
            self::assertSame(MasterOptions::UNLIMITED_LABEL, $field['zero_label'] ?? null, Cast::toString($field['key'] ?? ''));
        }
    }

    private static function value(string $key, mixed $value, string $zeroLabel = MasterOptions::UNLIMITED_LABEL): string
    {
        $definition = ['options_schema' => [['key' => $key, 'type' => 'number', 'label' => 'Limit', 'min' => 0, 'unit' => 'seconds', 'zero_label' => $zeroLabel]]];
        $job = self::assertSucceeded(TaskJob::fromRow(['id' => 7, 'task_key' => 'strip-subtitles', 'status' => 'completed', 'options_json' => json_encode([$key => $value])]));
        $rows = TaskMonitorSidePanel::build($job, $definition, [$key => ['value' => $value, 'source' => RunSettingSource::Task]])['groups'][0]['rows'] ?? [];

        return $rows[0]['value'] ?? '';
    }
}
