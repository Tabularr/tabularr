<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Api;

use App\Tasks\Execution\Models\TaskPreset;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\System\UpdateLibraryStatisticsSystemTask;
use App\Tasks\User\Subtitles\CleanSubtitleFiles;
use App\Web\Api\LaunchScope;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\TaskKeys;

/** The scope a launch from outside the app asks for, read the same way by the API and a script trigger. */
final class LaunchScopeTest extends TestCase
{
    /** @return array<string, array{mixed, bool|null}> */
    public static function runAllFields(): array
    {
        return [
            'absent' => [null, false],
            'JSON true' => [true, true],
            'JSON false' => [false, false],
            'form true' => ['true', true],
            'form True with spaces' => [' True ', true],
            'form 1' => ['1', true],
            'form false' => ['false', false],
            'form 0' => ['0', false],
            'an empty form field' => ['', false],
            'the integer 1' => [1, true],
            'the integer 0' => [0, false],
            'a word' => ['yes', null],
            'another integer' => [2, null],
            'a list' => [['true'], null],
            'a float' => [1.0, null],
        ];
    }

    #[DataProvider('runAllFields')]
    public function testRunAllReadsABooleanOrTheTextAFormFieldSpellsItWith(mixed $raw, ?bool $expected): void
    {
        self::assertSame($expected, LaunchScope::runAllFromField($raw));
    }

    /** @return array<string, array{mixed, bool|null}> */
    public static function jsonRunAllValues(): array
    {
        return [
            'absent' => [null, false],
            'true' => [true, true],
            'false' => [false, false],
            'the text true' => ['true', null],
            'the integer 1' => [1, null],
            'the integer 0' => [0, null],
            'an empty string' => ['', null],
        ];
    }

    /** A JSON body's runAll is read as `POST /api/v1/jobs` reads it, a boolean or absent. */
    #[DataProvider('jsonRunAllValues')]
    public function testAJsonBodysRunAllIsABooleanAsTheApiReadsIt(mixed $raw, ?bool $expected): void
    {
        self::assertSame($expected, LaunchScope::runAllFromField($raw, jsonBody: true));
    }

    /** @return array<string, array{string, bool, bool, string|null}> */
    public static function scopes(): array
    {
        $batch = TaskKeys::of(CleanSubtitleFiles::class);
        $report = TaskKeys::of(UpdateLibraryStatisticsSystemTask::class);

        return [
            'paths' => [$batch, true, false, null],
            'runAll' => [$batch, false, true, null],
            'neither' => [$batch, false, false, 'targetPaths required'],
            'both' => [$batch, true, true, 'runAll conflict'],
            'a report with neither' => [$report, false, false, null],
            'a report with runAll' => [$report, false, true, null],
            'a report with both' => [$report, true, true, 'runAll conflict'],
            'an unknown task with neither, which the launch refuses' => ['abcdef12', false, false, null],
        ];
    }

    #[DataProvider('scopes')]
    public function testATaskThatNeedsATargetTakesPathsOrRunAllAndNeverBoth(string $taskKey, bool $namesPaths, bool $runAll, ?string $refusal): void
    {
        $problem = LaunchScope::refusal((new TaskRegistry())->get($taskKey), $namesPaths, $runAll, '/');

        self::assertSame($refusal, $problem === null ? null : ltrim($problem->errors[0]->field, '/') . ' ' . $problem->errors[0]->code);
        self::assertSame($refusal === null ? null : 400, $problem?->status());
    }

    /** @return array<string, array{string, array<string, mixed>, array<string, mixed>, string|null}> */
    public static function optionScopes(): array
    {
        $scan = TaskKeys::scan('scan');
        $batch = TaskKeys::of(CleanSubtitleFiles::class);

        return [
            'a scan with no scope' => [$scan, [], [], 'targetPaths required'],
            'a scan whose options run every library' => [$scan, [], ['run_all' => true], null],
            'a scan whose options name a library' => [$scan, [], ['library_ids' => [3]], null],
            'a scan whose options name libraries as text' => [$scan, [], ['library_ids' => '3, 4'], null],
            'a scan whose options name no library' => [$scan, [], ['library_ids' => [], 'run_all' => false], 'targetPaths required'],
            'a scan whose options name no valid library' => [$scan, [], ['library_ids' => ['x', 0]], 'targetPaths required'],
            'a scan whose preset runs every library' => [$scan, ['run_all' => true], [], null],
            'a scan whose preset names a library' => [$scan, ['library_ids' => ['7']], [], null],
            'a scan whose call turns its preset run_all off' => [$scan, ['run_all' => true], ['run_all' => false], 'targetPaths required'],
            'a batch task whose options say run_all, which it does not declare' => [$batch, [], ['run_all' => true], 'targetPaths required'],
            'a batch task whose preset says run_all' => [$batch, ['run_all' => true], [], 'targetPaths required'],
        ];
    }

    /**
     * A scan takes its scope from the options or the preset as its worker does, a run_all or
     * a library id, and a task that does not declare them takes none from them.
     *
     * @param array<string, mixed> $presetOptions
     * @param array<string, mixed> $options
     */
    #[DataProvider('optionScopes')]
    public function testAScanTakesItsScopeFromItsOptionsOrPreset(string $taskKey, array $presetOptions, array $options, ?string $refusal): void
    {
        $presets = [];
        if ($presetOptions !== []) {
            $preset = TaskPreset::fromRow(['id' => 1, 'task_key' => $taskKey, 'options_json' => json_encode($presetOptions, JSON_THROW_ON_ERROR)])->getValue();
            self::assertInstanceOf(TaskPreset::class, $preset);
            $presets[] = $preset;
        }

        $problem = LaunchScope::refusal((new TaskRegistry())->get($taskKey), false, false, '/', $presets, $options);

        self::assertSame($refusal, $problem === null ? null : ltrim($problem->errors[0]->field, '/') . ' ' . $problem->errors[0]->code);
    }

    /**
     * A task that takes files out of the library runs on the titles a caller names, so runAll
     * is refused, and the answer to a call that names nothing does not offer it.
     */
    public function testATaskThatTakesFilesOutRefusesRunAllAndNeverOffersIt(): void
    {
        $definition = (new TaskRegistry())->get(TaskKeys::of(\App\Tasks\User\Manage\MoveToTrash::class));

        $whole = LaunchScope::refusal($definition, false, true, '/');
        self::assertNotNull($whole);
        self::assertSame('/runAll', $whole->errors[0]->field);
        self::assertSame('unsupported', $whole->errors[0]->code);
        self::assertStringContainsString('a run over every library takes every title', $whole->errors[0]->message);

        $none = LaunchScope::refusal($definition, false, false, '/');
        self::assertNotNull($none);
        self::assertSame('/targetPaths', $none->errors[0]->field);
        self::assertStringNotContainsString('runAll', $none->errors[0]->message);
    }

    /** A form's fields are named bare, and a JSON body's by pointer. */
    public function testTheFieldIsNamedTheWayTheRequestNamesIt(): void
    {
        $definition = (new TaskRegistry())->get(TaskKeys::of(CleanSubtitleFiles::class));

        self::assertSame('targetPaths', LaunchScope::refusal($definition, false, false, '')?->errors[0]->field);
        self::assertSame('/runAll', LaunchScope::refusal($definition, true, true, '/')?->errors[0]->field);
    }
}
