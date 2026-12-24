<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Tasks\Execution\History\JobSettingsRepository;
use App\Tasks\Execution\Models\RunSettingSource;
use App\Tasks\Execution\RepeatedRunOptions;
use App\Tasks\Execution\TaskOptionHistory;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\User\Convert\Remux;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Tasks\TaskKeys;

/**
 * Mirrors: src/Tasks/Execution/RepeatedRunOptions.php
 *
 * A new run that repeats another follows the Finished Output setting unless a person chose the
 * value the earlier run had.
 */
final class RepeatedRunOptionsTest extends TestCase
{
    use AssertsResults;

    /** @return iterable<string, array{string, string|null, int, array<string, mixed>}> */
    public static function runs(): iterable
    {
        yield 'a value the run had by default' => ['install', 'install', TaskOptionHistory::VERSION, ['delay_seconds' => 4]];
        yield 'a value a person chose' => ['install', 'always-wait', TaskOptionHistory::VERSION, ['delay_seconds' => 4, 'finished_output' => 'install']];
        yield 'an earlier run a person chose Install for' => ['install', 'always-wait', 0, ['delay_seconds' => 4, 'finished_output' => 'install']];
        yield 'an earlier run that recorded no default' => ['install', null, 0, ['delay_seconds' => 4]];
        yield 'an earlier run that waited by default' => ['always-wait', 'always-wait', 0, ['delay_seconds' => 4]];
    }

    /** @param array<string, mixed> $expected */
    #[DataProvider('runs')]
    public function testOnlyAValueAPersonChoseIsRepeated(string $ran, ?string $recorded, int $version, array $expected): void
    {
        $settings = self::createStub(JobSettingsRepository::class);
        $settings->method('forJob')->willReturn(Result::successWithArray($recorded === null ? [] : ['finished_output' => ['value' => $recorded, 'source' => RunSettingSource::Settings]]));
        $job = self::assertSucceeded(TaskJob::fromRow([
            'id' => 7,
            'trigger_source' => 'manual',
            'origin' => 'manual',
            'task_key' => TaskKeys::of(Remux::class),
            'status' => 'completed',
            'options_json' => json_encode(['delay_seconds' => 4, 'finished_output' => $ran]),
            'options_version' => $version,
        ]));

        $options = (new RepeatedRunOptions(new TaskRegistry(), $settings, self::createStub(ResultHandler::class)))->of($job);

        ksort($options);
        self::assertSame($expected, $options);
    }
}
