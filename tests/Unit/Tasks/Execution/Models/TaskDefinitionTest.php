<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution\Models;

use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\Models\TaskResultProfile;
use App\Tasks\User\Manage\CopyFiles;
use App\Tasks\User\Manage\MoveFiles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\TaskKeys;

final class TaskDefinitionTest extends TestCase
{
    /** Definition serialization retains the fields used by run and staging controls. */
    public function testSerializedRunAndStagingFields(): void
    {
        $def = new TaskDefinition(
            key: 'copy',
            className: 'App\\Tasks\\User\\Copy',
            label: 'Copy',
            description: 'Copy files.',
            canRunParallel: false,
            allowDuplicateWhileRunning: false,
            parallelLimit: 1,
            scope: TaskDefinition::SCOPE_USER,
            optionsSchema: [],
            defaultOptions: [],
            sharedOptions: false,
            acceptedSharedOptions: ['dry_run'],
            notice: ['message' => 'Files are staged.', 'type' => 'info'],
            resultLayout: [['column' => 'file_path']],
            requiresPlan: true,
            planClass: \App\Tasks\Plans\CopyPlan::class,
        );
        $serialized = $def->toArray();

        self::assertFalse($def->acceptsOutsideLibraryPaths());
        self::assertTrue($def->writesFiles());
        self::assertFalse($def->stagesOutput());
        self::assertSame([
            ['message' => 'Files are staged.', 'type' => 'info'], [['column' => 'file_path']], true, true, false,
            \App\Tasks\Plans\CopyPlan::class,
        ], [$serialized['notice'], $serialized['result_layout'], $serialized['requires_plan'],
            $serialized['writes_files'], $serialized['stages_output'], $serialized['plan_class']]);
        self::assertSame(['dry_run'], array_column($def->getMasterOptionsSchema(), 'key'));
    }

    public function testGetKey(): void
    {
        $def = new TaskDefinition(
            key                       : 'a1b2c3d4',
            className                 : 'App\\Tasks\\User\\MyTask',
            label                     : 'My Task',
            description               : 'Does something',
            canRunParallel            : false,
            allowDuplicateWhileRunning: false,
            parallelLimit             : 1,
            scope                     : TaskDefinition::SCOPE_USER,
            optionsSchema             : [],
            defaultOptions            : [],
        );

        $this->assertSame('a1b2c3d4', $def->getKey());
    }

    /** @return iterable<string, array{string, string}> */
    public static function labelHandles(): iterable
    {
        yield 'words' => ['Check Video Integrity', 'check-video-integrity'];
        yield 'ampersand' => ['Scan & Update', 'scan-update'];
        yield 'colon' => ['Sync: Every Title', 'sync-every-title'];
        yield 'hyphen kept once' => ['Re-read Absolute Numbers', 're-read-absolute-numbers'];
        yield 'capitals and digits' => ['Convert To MP4', 'convert-to-mp4'];
        yield 'edge punctuation' => [' (Find) ', 'find'];
    }

    #[DataProvider('labelHandles')]
    public function testHandleIsTheLabelInKebabCase(string $label, string $handle): void
    {
        self::assertSame($handle, self::labeled($label)->handle());
        self::assertSame($handle, TaskDefinition::handleOf($label));
    }

    private static function labeled(string $label): TaskDefinition
    {
        return new TaskDefinition(
            key: 'a1b2c3d4',
            className: 'App\\Tasks\\User\\MyTask',
            label: $label,
            description: '',
            canRunParallel: false,
            allowDuplicateWhileRunning: false,
            parallelLimit: 1,
            scope: TaskDefinition::SCOPE_USER,
            optionsSchema: [],
            defaultOptions: [],
        );
    }

    public function testGetClassName(): void
    {
        $def = new TaskDefinition(
            key                       : 'test',
            className                 : 'App\\Tasks\\User\\Example',
            label                     : 'Example',
            description               : 'An example task',
            canRunParallel            : false,
            allowDuplicateWhileRunning: false,
            parallelLimit             : 1,
            scope                     : TaskDefinition::SCOPE_USER,
            optionsSchema             : [],
            defaultOptions            : [],
        );

        $this->assertSame('App\\Tasks\\User\\Example', $def->getClassName());
    }

    public function testGetLabel(): void
    {
        $def = new TaskDefinition(
            key                       : 'test',
            className                 : 'App\\Tasks\\User\\Test',
            label                     : 'Test Label',
            description               : 'Desc',
            canRunParallel            : false,
            allowDuplicateWhileRunning: false,
            parallelLimit             : 1,
            scope                     : TaskDefinition::SCOPE_USER,
            optionsSchema             : [],
            defaultOptions            : [],
        );

        $this->assertSame('Test Label', $def->getLabel());
    }

    public function testGetDescription(): void
    {
        $def = new TaskDefinition(
            key                       : 'test',
            className                 : 'App\\Tasks\\User\\Test',
            label                     : 'Test',
            description               : 'A detailed description',
            canRunParallel            : false,
            allowDuplicateWhileRunning: false,
            parallelLimit             : 1,
            scope                     : TaskDefinition::SCOPE_USER,
            optionsSchema             : [],
            defaultOptions            : [],
        );

        $this->assertSame('A detailed description', $def->getDescription());
    }

    public function testDefaultScopeIsUser(): void
    {
        $def = new TaskDefinition(
            key                       : 'test',
            className                 : 'App\\Tasks\\User\\Test',
            label                     : 'Test',
            description               : 'Desc',
            canRunParallel            : false,
            allowDuplicateWhileRunning: false,
            parallelLimit             : 1,
            scope                     : 'invalid_scope',
            optionsSchema             : [],
            defaultOptions            : [],
        );

        $this->assertSame(TaskDefinition::SCOPE_USER, $def->getScope());
    }

    public function testScopeSystem(): void
    {
        $def = new TaskDefinition(
            key                       : 'system-task',
            className                 : 'App\\Tasks\\System\\SysTask',
            label                     : 'System Task',
            description               : 'System-level operation',
            canRunParallel            : false,
            allowDuplicateWhileRunning: false,
            parallelLimit             : 1,
            scope                     : TaskDefinition::SCOPE_SYSTEM,
            optionsSchema             : [],
            defaultOptions            : [],
        );

        $this->assertSame(TaskDefinition::SCOPE_SYSTEM, $def->getScope());
        $this->assertTrue($def->isSystemTask());
    }

    public function testScopeUserIsNotSystem(): void
    {
        $def = new TaskDefinition(
            key                       : 'user-task',
            className                 : 'App\\Tasks\\User\\UserTask',
            label                     : 'User Task',
            description               : 'User operation',
            canRunParallel            : false,
            allowDuplicateWhileRunning: false,
            parallelLimit             : 1,
            scope                     : TaskDefinition::SCOPE_USER,
            optionsSchema             : [],
            defaultOptions            : [],
        );

        $this->assertSame(TaskDefinition::SCOPE_USER, $def->getScope());
        $this->assertFalse($def->isSystemTask());
    }

    public function testParallelLimitMinimumIsOne(): void
    {
        $def = new TaskDefinition(
            key                       : 'test',
            className                 : 'App\\Tasks\\User\\Test',
            label                     : 'Test',
            description               : 'Desc',
            canRunParallel            : false,
            allowDuplicateWhileRunning: false,
            parallelLimit             : 0,
            scope                     : TaskDefinition::SCOPE_USER,
            optionsSchema             : [],
            defaultOptions            : [],
        );

        $this->assertSame(1, $def->getParallelLimit());
    }

    public function testParallelLimitNegativeIsRaisedToOne(): void
    {
        $def = new TaskDefinition(
            key                       : 'test',
            className                 : 'App\\Tasks\\User\\Test',
            label                     : 'Test',
            description               : 'Desc',
            canRunParallel            : false,
            allowDuplicateWhileRunning: false,
            parallelLimit             : -5,
            scope                     : TaskDefinition::SCOPE_USER,
            optionsSchema             : [],
            defaultOptions            : [],
        );

        $this->assertSame(1, $def->getParallelLimit());
    }

    public function testParallelLimitPreservesValidValue(): void
    {
        $def = new TaskDefinition(
            key                       : 'test',
            className                 : 'App\\Tasks\\User\\Test',
            label                     : 'Test',
            description               : 'Desc',
            canRunParallel            : false,
            allowDuplicateWhileRunning: false,
            parallelLimit             : 4,
            scope                     : TaskDefinition::SCOPE_USER,
            optionsSchema             : [],
            defaultOptions            : [],
        );

        $this->assertSame(4, $def->getParallelLimit());
    }

    public function testCanRunParallel(): void
    {
        $defTrue = new TaskDefinition(
            key          : 'para1',
            className: 'App\\Tasks\\User\\P1',
            label: 'P1',
            description  : 'd',
            canRunParallel: true,
            allowDuplicateWhileRunning: false,
            parallelLimit: 1,
            scope: TaskDefinition::SCOPE_USER,
            optionsSchema: [],
            defaultOptions: [],
        );
        $this->assertTrue($defTrue->canRunParallel());

        $defFalse = new TaskDefinition(
            key          : 'para2',
            className: 'App\\Tasks\\User\\P2',
            label: 'P2',
            description  : 'd',
            canRunParallel: false,
            allowDuplicateWhileRunning: false,
            parallelLimit: 1,
            scope: TaskDefinition::SCOPE_USER,
            optionsSchema: [],
            defaultOptions: [],
        );
        $this->assertFalse($defFalse->canRunParallel());
    }

    public function testAllowDuplicateWhileRunning(): void
    {
        $def = new TaskDefinition(
            key          : 'dup',
            className: 'App\\Tasks\\User\\D',
            label: 'D',
            description  : 'd',
            canRunParallel: false,
            allowDuplicateWhileRunning: true,
            parallelLimit: 1,
            scope: TaskDefinition::SCOPE_USER,
            optionsSchema: [],
            defaultOptions: [],
        );

        $this->assertTrue($def->allowDuplicateWhileRunning());
    }

    public function testOptionsSchema(): void
    {
        $schema = [['key' => 'timeout', 'type' => 'number']];
        $def = new TaskDefinition(
            key          : 'opts',
            className: 'App\\Tasks\\User\\O',
            label: 'O',
            description  : 'd',
            canRunParallel: false,
            allowDuplicateWhileRunning: false,
            parallelLimit: 1,
            scope: TaskDefinition::SCOPE_USER,
            optionsSchema: $schema,
            defaultOptions: [],
        );

        $this->assertSame($schema, $def->getOptionsSchema());
    }

    public function testDefaultOptions(): void
    {
        $defaults = ['file_time_limit_seconds' => 3600];
        $def = new TaskDefinition(
            key          : 'defs',
            className: 'App\\Tasks\\User\\Df',
            label: 'Df',
            description  : 'd',
            canRunParallel: false,
            allowDuplicateWhileRunning: false,
            parallelLimit: 1,
            scope: TaskDefinition::SCOPE_USER,
            optionsSchema: [],
            defaultOptions: $defaults,
        );

        $this->assertSame($defaults, $def->getDefaultOptions());
    }

    public function testDefaultFeatureFlags(): void
    {
        $def = new TaskDefinition(
            key          : 'flags',
            className: 'App\\Tasks\\User\\F',
            label: 'F',
            description  : 'd',
            canRunParallel: false,
            allowDuplicateWhileRunning: false,
            parallelLimit: 1,
            scope: TaskDefinition::SCOPE_USER,
            optionsSchema: [],
            defaultOptions: [],
        );

        $this->assertSame('fa-bolt', $def->getIcon());
        $this->assertSame('general', $def->getCategory());
        $this->assertTrue($def->supportsMultiSelect());
        $this->assertFalse($def->offersUndo());
    }

    public function testCustomFeatureFlags(): void
    {
        $def = new TaskDefinition(
            key                : 'custom',
            className: 'App\\Tasks\\User\\C',
            label: 'C',
            description        : 'd',
            canRunParallel: false,
            allowDuplicateWhileRunning: false,
            parallelLimit      : 1,
            scope: TaskDefinition::SCOPE_USER,
            optionsSchema      : [],
            defaultOptions: [],
            icon               : 'fa-star',
            category: 'maintenance',
            supportsMultiSelect: false,
            offersUndo: true,
        );

        $this->assertSame('fa-star', $def->getIcon());
        $this->assertSame('maintenance', $def->getCategory());
        $this->assertFalse($def->supportsMultiSelect());
        $this->assertTrue($def->offersUndo());
    }

    public function testResultColumns(): void
    {
        $columns = [
            ['key' => 'total', 'label' => 'Total', 'type' => 'number', 'scope' => 'file'],
        ];
        $def = new TaskDefinition(
            key          : 'cols',
            className: 'App\\Tasks\\User\\Col',
            label: 'Col',
            description  : 'd',
            canRunParallel: false,
            allowDuplicateWhileRunning: false,
            parallelLimit: 1,
            scope: TaskDefinition::SCOPE_USER,
            optionsSchema: [],
            defaultOptions: [],
            resultColumns: $columns,
        );

        $this->assertSame($columns, $def->getResultColumns());
    }

    public function testToArrayReturnsAllFields(): void
    {
        $def = new TaskDefinition(
            key                       : 'full',
            className: 'App\\Tasks\\User\\Full',
            label: 'Full Task',
            description               : 'A complete task',
            canRunParallel: true,
            allowDuplicateWhileRunning: false,
            parallelLimit: 3,
            scope                     : TaskDefinition::SCOPE_SYSTEM,
            optionsSchema             : [['key' => 'allow_unconfirmed_cuts', 'type' => 'checkbox']],
            defaultOptions            : ['allow_unconfirmed_cuts' => false],
            icon                      : 'fa-cog',
            category: 'system',
            supportsMultiSelect       : true,
            offersUndo              : false,
            resultColumns             : [['key' => 'count', 'label' => 'Count', 'type' => 'number', 'scope' => 'group']],
        );

        /** @var array<string, mixed> $arr */
        $arr = $def->toArray();

        $this->assertSame('full', $arr['key']);
        $this->assertSame('full-task', $arr['handle']);
        $this->assertSame('App\\Tasks\\User\\Full', $arr['class_name']);
        $this->assertSame('Full Task', $arr['label']);
        $this->assertSame('A complete task', $arr['description']);
        $this->assertSame('fa-cog', $arr['icon']);
        $this->assertSame('system', $arr['category']);
        $this->assertTrue($arr['supports_multi_select']);
        $this->assertTrue($arr['can_run_parallel']);
        $this->assertFalse($arr['allow_duplicate_while_running']);
        $this->assertSame(3, $arr['parallel_limit']);
        $this->assertSame(TaskDefinition::SCOPE_SYSTEM, $arr['scope']);
        $this->assertSame([['key' => 'allow_unconfirmed_cuts', 'type' => 'checkbox']], $arr['options_schema']);
        $this->assertSame(['allow_unconfirmed_cuts' => false], $arr['default_options']);
        $this->assertFalse($arr['offers_undo']);
        /** @phpstan-ignore argument.type */
        $this->assertCount(1, $arr['result_columns']);
        // System scope forces the System profile in the serialized shape.
        $this->assertSame('system', $arr['result_profile']);
        $this->assertTrue($arr['task_picker_eligible']);
    }

    public function testTaskPickerEligibilityIsIndependentOfScope(): void
    {
        $def = new TaskDefinition(
            key          : 'system-scan',
            className: 'App\\Tasks\\X',
            label: 'Scan',
            description  : 'd',
            canRunParallel: false,
            allowDuplicateWhileRunning: false,
            parallelLimit: 1,
            scope: TaskDefinition::SCOPE_SYSTEM,
            optionsSchema: [],
            defaultOptions: [],
            showInTaskPicker: true,
        );

        $this->assertTrue($def->isTaskPickerEligible());
    }

    public function testRequiredPlanAlwaysExcludesTaskFromPicker(): void
    {
        $def = new TaskDefinition(
            key          : TaskKeys::of(MoveFiles::class),
            className: 'App\\Tasks\\X',
            label: 'Move',
            description  : 'd',
            canRunParallel: false,
            allowDuplicateWhileRunning: false,
            parallelLimit: 1,
            scope: TaskDefinition::SCOPE_USER,
            optionsSchema: [],
            defaultOptions: [],
            requiresPlan : true,
            showInTaskPicker: true,
        );

        $this->assertFalse($def->isTaskPickerEligible());
        $this->assertFalse($def->toArray()['task_picker_eligible']);
    }

    public function testResultProfileDefaultsToMutationForUserTasks(): void
    {
        $def = new TaskDefinition(
            key          : 'edits',
            className: 'App\\Tasks\\User\\Edits',
            label: 'Edits',
            description  : 'd',
            canRunParallel: true,
            allowDuplicateWhileRunning: false,
            parallelLimit: 2,
            scope: TaskDefinition::SCOPE_USER,
            optionsSchema: [],
            defaultOptions: [],
        );

        $this->assertSame(TaskResultProfile::Mutation, $def->getResultProfile());
        $this->assertSame('modified', $def->getChangeVerb());
        $this->assertSame('processed', $def->getProcessedVerb());
        $this->assertSame('modified', $def->toArray()['change_verb']);
        $this->assertSame('processed', $def->toArray()['processed_verb']);
    }

    public function testEmptyChangeVerbResolvesPerProfile(): void
    {
        $metadata = new TaskDefinition(
            key          : 'tags',
            className: 'App\\Tasks\\User\\Tags',
            label: 'Tags',
            description  : 'd',
            canRunParallel: true,
            allowDuplicateWhileRunning: false,
            parallelLimit: 2,
            scope: TaskDefinition::SCOPE_USER,
            optionsSchema: [],
            defaultOptions: [],
            resultProfile: TaskResultProfile::Metadata,
        );
        $this->assertSame('updated', $metadata->getChangeVerb());

        $finder = new TaskDefinition(
            key          : 'find',
            className: 'App\\Tasks\\User\\Find\\Find',
            label: 'Find',
            description  : 'd',
            canRunParallel: true,
            allowDuplicateWhileRunning: false,
            parallelLimit: 2,
            scope: TaskDefinition::SCOPE_USER,
            optionsSchema: [],
            defaultOptions: [],
            resultProfile: TaskResultProfile::Finder,
        );
        $this->assertSame('found', $finder->getChangeVerb());
        $this->assertSame(['match' => 'Found', 'related' => 'Related', 'not_match' => 'Not a match'], $finder->toArray()['result_words']);
        $this->assertSame('checked', $finder->getProcessedVerb());
        $this->assertSame('Found', $finder->getResultWording()->match);
    }

    public function testDeclaredVerbsAreKept(): void
    {
        $def = new TaskDefinition(
            key          : TaskKeys::of(CopyFiles::class),
            className: 'App\\Tasks\\User\\Copy',
            label: 'Copy',
            description  : 'd',
            canRunParallel: true,
            allowDuplicateWhileRunning: false,
            parallelLimit: 2,
            scope: TaskDefinition::SCOPE_USER,
            optionsSchema: [],
            defaultOptions: [],
            changeVerb   : 'copied',
            processedVerb: 'examined',
        );

        $this->assertSame('copied', $def->getChangeVerb());
        $this->assertSame('examined', $def->getProcessedVerb());
        $wording = $def->getResultWording();
        $this->assertSame('copied', $wording->changed);
        $this->assertSame('examined', $wording->processed);
    }

    public function testTheResultSnapshotCarriesTheProfileWordsAndLayout(): void
    {
        $def = new TaskDefinition(
            key          : 'find',
            className: 'App\\Tasks\\User\\Find\\Find',
            label: 'Find',
            description  : 'd',
            canRunParallel: true,
            allowDuplicateWhileRunning: false,
            parallelLimit: 2,
            scope: TaskDefinition::SCOPE_USER,
            optionsSchema: [],
            defaultOptions: [],
            resultProfile: TaskResultProfile::Finder,
            resultLayout: [['column' => 'file.filename'], ['result' => 'size']],
            resultWords: ['match' => 'Abnormal'],
        );

        $snapshot = $def->getResultSnapshot();
        $this->assertSame(TaskResultProfile::Finder, $snapshot->profile);
        $this->assertSame($def->getResultWording(), $snapshot->wording);
        $this->assertSame([['column' => 'file.filename'], ['result' => 'size']], $snapshot->layout);
    }

    public function testResultProfileHonorsExplicitValueForUserTasks(): void
    {
        $def = new TaskDefinition(
            key          : 'find',
            className: 'App\\Tasks\\User\\Find\\Find',
            label: 'Find',
            description  : 'd',
            canRunParallel: true,
            allowDuplicateWhileRunning: false,
            parallelLimit: 2,
            scope: TaskDefinition::SCOPE_USER,
            optionsSchema: [],
            defaultOptions: [],
            resultProfile: TaskResultProfile::Finder,
        );

        $this->assertSame(TaskResultProfile::Finder, $def->getResultProfile());
    }

    public function testSystemScopeForcesSystemProfileEvenWhenDeclaredOtherwise(): void
    {
        // Scope-authoritative override, mirroring mutatesFiles(): a system task
        // always reports the System profile regardless of the declared value.
        $def = new TaskDefinition(
            key          : 'system-scan',
            className: 'App\\Tasks\\X',
            label: 'Scan',
            description  : 'd',
            canRunParallel: false,
            allowDuplicateWhileRunning: false,
            parallelLimit: 1,
            scope: TaskDefinition::SCOPE_SYSTEM,
            optionsSchema: [],
            defaultOptions: [],
            resultProfile: TaskResultProfile::Mutation,
        );

        $this->assertSame(TaskResultProfile::System, $def->getResultProfile());
    }

    public function testScopeNormalizationIsCaseInsensitive(): void
    {
        $def = new TaskDefinition(
            key          : 'scoped',
            className: 'App\\Tasks\\User\\S',
            label: 'S',
            description  : 'd',
            canRunParallel: false,
            allowDuplicateWhileRunning: false,
            parallelLimit: 1,
            scope: '  SYSTEM  ',
            optionsSchema: [],
            defaultOptions: [],
        );

        $this->assertSame(TaskDefinition::SCOPE_SYSTEM, $def->getScope());
        $this->assertTrue($def->isSystemTask());
    }

    public function testMutatesFilesDefaultsTrueForUserTasks(): void
    {
        // Fail-closed: a user task is assumed to mutate files unless it opts out.
        $def = new TaskDefinition(
            key          : 'edits',
            className: 'App\\Tasks\\User\\Edits',
            label: 'Edits',
            description  : 'd',
            canRunParallel: true,
            allowDuplicateWhileRunning: false,
            parallelLimit: 2,
            scope: TaskDefinition::SCOPE_USER,
            optionsSchema: [],
            defaultOptions: [],
        );

        $this->assertTrue($def->mutatesFiles());
    }

    public function testMutatesFilesHonorsExplicitFalseForUserTasks(): void
    {
        $def = new TaskDefinition(
            key          : 'produces',
            className: 'App\\Tasks\\User\\Produces',
            label: 'Produces',
            description  : 'd',
            canRunParallel: true,
            allowDuplicateWhileRunning: false,
            parallelLimit: 2,
            scope: TaskDefinition::SCOPE_USER,
            optionsSchema: [],
            defaultOptions: [],
            mutatesFiles : false,
        );

        $this->assertFalse($def->mutatesFiles());
    }

    public function testSystemTasksAreAlwaysFileSafeEvenIfFlagIsTrue(): void
    {
        // System tasks are file read-only by nature. The getter overrides the flag.
        $def = new TaskDefinition(
            key          : TaskKeys::scan('scan'),
            className: 'App\\Tasks\\X',
            label: 'Scan',
            description  : 'd',
            canRunParallel: false,
            allowDuplicateWhileRunning: false,
            parallelLimit: 1,
            scope: TaskDefinition::SCOPE_SYSTEM,
            optionsSchema: [],
            defaultOptions: [],
            mutatesFiles : true,
        );

        $this->assertFalse($def->mutatesFiles());
    }

    /**
     * A task needs a target exactly when the engine hands it to BatchTaskAdapter, which
     * refuses a run naming no path and no run_all. runAll reaches a batch task and the scan
     * family, which declares run_all, and no other task.
     */
    public function testATaskNeedsATargetExactlyWhenItRunsThroughTheBatchAdapter(): void
    {
        $registry = new \App\Tasks\Execution\TaskRegistry();
        // The factory only hands the adapter on, so an instance built without its collaborators serves.
        $adapter = (new \ReflectionClass(\App\Tasks\Execution\BatchTaskAdapter::class))->newInstanceWithoutConstructor();
        $instantiator = self::createStub(\App\Tasks\Execution\Contracts\TaskInstantiator::class);
        $instantiator->method('instantiate')->willReturn(self::createStub(\App\Tasks\Execution\Contracts\ExecutableTask::class));
        $factory = new \App\Tasks\Execution\ExecutableTaskFactory($instantiator, $registry, $adapter);

        $needingTarget = 0;
        foreach ($registry->all() as $definition) {
            $created = $factory->create($definition->getKey())->getValue();
            self::assertIsArray($created);
            self::assertSame($created['task'] === $adapter, $definition->needsTarget(), $definition->getLabel());
            self::assertSame($definition->needsTarget() || $definition->getScanPreset() !== null, $definition->takesRunAll(), $definition->getLabel());
            $needingTarget += $definition->needsTarget() ? 1 : 0;
        }

        self::assertGreaterThan(0, $needingTarget);
        self::assertFalse($registry->get(TaskKeys::of(\App\Tasks\System\UpdateLibraryStatisticsSystemTask::class))?->needsTarget());
        self::assertTrue($registry->get(TaskKeys::scan('scan'))?->takesRunAll());
    }
}
