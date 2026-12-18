<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Tasks\Execution\Models\JobLifecycle;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\SavedTaskOptions;
use App\Tasks\Execution\TaskOptionHistory;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJob;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\StubsTaskRegistry;

/**
 * Mirrors: src/Tasks/Execution/SavedTaskOptions.php
 *
 * Saved options are read through what each option declares it was before, so a renamed option, a
 * renamed value, and a changed default need no schema step, and a run that started keeps the
 * values it ran with.
 */
final class SavedTaskOptionsTest extends TestCase
{
    use StubsTaskRegistry;

    private const string TASK = 'aa11bb22';

    public function testTheAutoAcceptSwitchReadsAsFinishedOutput(): void
    {
        $definition = self::definition();

        self::assertSame(['delay' => 2, 'finished_output' => 'always-wait'], SavedTaskOptions::forRun($definition, ['auto_accept' => false, 'delay' => 2], 0));
        self::assertSame(['finished_output' => 'install'], SavedTaskOptions::forRun($definition, ['auto_accept' => true], 0));
        self::assertSame(['finished_output' => 'install'], SavedTaskOptions::forRun($definition, ['auto_accept' => 'true'], 0));
        self::assertSame(['finished_output' => 'always-wait'], SavedTaskOptions::forRun($definition, ['auto_accept' => '0'], 0));
        self::assertSame(['finished_output' => 'install'], SavedTaskOptions::asRan($definition, ['auto_accept' => 1]));
        self::assertSame(['finished_output' => 'install'], SavedTaskOptions::forRun(null, ['auto_accept' => 1], 0), 'A master option reads the same for a task this version lacks.');
    }

    public function testTheCurrentNameWinsOverAnEarlierOne(): void
    {
        self::assertSame(
            ['finished_output' => 'wait-when-unsure'],
            SavedTaskOptions::forRun(self::definition(), ['auto_accept' => true, 'finished_output' => 'wait-when-unsure'], 0),
        );
    }

    public function testAValueThatIsNeitherOnNorOffGoes(): void
    {
        self::assertSame([], SavedTaskOptions::forRun(self::definition(), ['auto_accept' => [1]], 0));
    }

    public function testARenamedOptionAndARenamedValueReadUnderTheirNamesNow(): void
    {
        $definition = self::definition();

        self::assertSame(['kinds' => ['subtitle', 'audio'], 'mode' => 'fast'], self::sorted(SavedTaskOptions::forRun($definition, ['old_mode' => 'quick', 'kinds' => ['subs', 'audio']], 0)));
        self::assertSame(['mode' => 'fast'], SavedTaskOptions::asRan($definition, ['old_mode' => 'quick']));
        self::assertSame([], SavedTaskOptions::forRun($definition, ['gone' => true], 0), 'An earlier name whose value means nothing now goes.');
    }

    public function testAFollowedDefaultDropsTheOldDefaultASavedSetHolds(): void
    {
        $definition = self::changedDefaults();

        self::assertSame(['extra_work' => false], SavedTaskOptions::forRun($definition, ['retries' => 3, 'extra_work' => false], 0), 'The Run Task panel saved the old default nobody chose.');
        self::assertSame(['retries' => 5], SavedTaskOptions::forRun($definition, ['retries' => 5], 2), 'A value a person chose stays.');
        self::assertSame(['retries' => 3], SavedTaskOptions::forRun($definition, ['retries' => 3], 2), 'A set saved after the change chose the old value.');
        self::assertSame(['retries' => 3], SavedTaskOptions::asRan($definition, ['retries' => 3]), 'A run that started keeps what it ran with.');
    }

    public function testAKeptDefaultFillsTheOldDefaultWhereASetLeavesItOut(): void
    {
        $definition = self::changedDefaults();

        self::assertSame(['extra_work' => true], SavedTaskOptions::forRun($definition, [], 0));
        self::assertSame(['extra_work' => false], SavedTaskOptions::forRun($definition, ['extra_work' => false], 0));
        self::assertSame([], SavedTaskOptions::forRun($definition, [], 2), 'A set saved after the change runs with the new default.');
        self::assertSame([], SavedTaskOptions::forRun($definition, [], 0, false), 'A schedule with presets takes the option from its presets.');
        self::assertSame([], SavedTaskOptions::asRan($definition, []));
    }

    public function testAQueuedRunIsReadForItsRunAndAStartedOneAsItRan(): void
    {
        $registry = $this->registryOf(self::changedDefaults());
        $queued = self::job(JobLifecycle::Queued->value, ['retries' => 3, 'old_mode' => 'quick'], 0);
        $started = self::job(JobLifecycle::Running->value, ['retries' => 3, 'old_mode' => 'quick'], 0);
        $unread = self::job(JobLifecycle::Queued->value, ['retries' => 3], null);

        self::assertSame(['extra_work' => true, 'mode' => 'fast'], self::sorted(SavedTaskOptions::job($queued, $registry)->options));
        self::assertSame(['retries' => 3, 'mode' => 'fast'], SavedTaskOptions::job($started, $registry)->options);
        self::assertSame(['retries' => 3], SavedTaskOptions::job($unread, $registry)->options, 'A query that read no version reads the run as it ran.');
    }

    public function testRecordedDefaultsReadUnderTheirNamesNow(): void
    {
        self::assertSame(
            ['finished_output' => ['value' => 'install', 'source' => 'settings'], 'mode' => ['value' => 'fast', 'source' => 'task']],
            self::sorted(SavedTaskOptions::recordedDefaults(self::definition(), [
                'auto_accept' => ['value' => true, 'source' => 'settings'],
                'old_mode'    => ['value' => 'quick', 'source' => 'task'],
            ])),
        );
    }

    public function testTheShownSchemaHoldsNoHistory(): void
    {
        foreach (self::definition()->getOptionsSchema() as $field) {
            self::assertIsArray($field);
            self::assertArrayNotHasKey('earlier_keys', $field);
            self::assertArrayNotHasKey('earlier_values', $field);
            self::assertArrayNotHasKey('earlier_defaults', $field);
        }
        $declared = self::definition()->getDeclaredOptionsSchema()[0] ?? null;
        self::assertIsArray($declared);
        self::assertArrayHasKey('earlier_keys', $declared);
    }

    /** A task with a renamed option and renamed values. */
    private static function definition(): TaskDefinition
    {
        return new TaskDefinition(self::TASK, self::class, 'Test Task', '', true, false, 1, TaskDefinition::SCOPE_USER, [
            ['key' => 'mode', 'type' => 'select', 'earlier_keys' => ['old_mode' => TaskOptionHistory::SAME, 'gone' => TaskOptionHistory::NONE], 'earlier_values' => ['quick' => 'fast']],
            ['key' => 'kinds', 'type' => 'multiselect', 'earlier_values' => ['subs' => 'subtitle']],
        ], []);
    }

    /** A task with a default saved runs follow from version 1 and one they keep from version 2. */
    private static function changedDefaults(): TaskDefinition
    {
        return new TaskDefinition(self::TASK, self::class, 'Test Task', '', true, false, 1, TaskDefinition::SCOPE_USER, [
            ['key' => 'mode', 'type' => 'select', 'earlier_keys' => ['old_mode' => TaskOptionHistory::SAME], 'earlier_values' => ['quick' => 'fast']],
            ['key' => 'retries', 'type' => 'number', 'earlier_defaults' => [['version' => 1, 'value' => 3, 'saved' => TaskOptionHistory::FOLLOW]]],
            ['key' => 'extra_work', 'type' => 'boolean', 'earlier_defaults' => [['version' => 2, 'value' => true, 'saved' => TaskOptionHistory::KEEP]]],
        ], []);
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private static function sorted(array $options): array
    {
        ksort($options);

        return $options;
    }

    /** @param array<string, mixed> $options */
    private static function job(string $status, array $options, ?int $version): TaskJob
    {
        return TaskJob::fromRow([
            'id'              => 1,
            'task_key'        => self::TASK,
            'status'          => $status,
            'options_json'    => json_encode($options, JSON_THROW_ON_ERROR),
            ...($version === null ? [] : ['options_version' => $version]),
        ])->getValue();
    }

    /** Keeps the registry trait's stub type in step with the code it stands for. */
    public function testTheStubAnswersTheTask(): void
    {
        self::assertInstanceOf(TaskRegistry::class, $this->registryOf(self::definition()));
    }
}
