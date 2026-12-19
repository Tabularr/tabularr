<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Scripts;

use App\Core\Models\LogLevel;
use App\Core\Utils\NameMark;
use App\Core\Utils\SettingsPath;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\Models\TaskOrigin;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Scripts\ScriptTaskState;
use App\Tasks\System\ChangeMediaLocationSystemTask;
use App\Tasks\User\Find\FindTracksLongerThanVideo;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Tasks\UsesScriptTaskDatabase;

/**
 * The script half of the registry: only an On row runs, from the declaration the user
 * approved, a switch reaches another worker at its next request, a duplicate never replaces a
 * built-in task, and a script that is not On is refused by name.
 */
final class ScriptTaskCatalogTest extends TestCase
{
    use UsesScriptTaskDatabase;

    protected function setUp(): void
    {
        $this->openScriptTaskDatabase();
    }

    protected function tearDown(): void
    {
        $this->closeScriptTaskDatabase();
    }

    public function testOnlyASwitchedOnScriptIsInTheRegistry(): void
    {
        $this->recordScript('FindSampleFiles.php', '5d117bce', 'Find Sample Files');
        $this->recordScript('FindOther.php', '6e228cdf', 'Find Other Files');
        self::assertTrue($this->scripts->switchOn('FindSampleFiles.php', 'aa')->isSuccess());

        $registry = new TaskRegistry($this->scriptCatalog());
        $definition = $registry->get('5d117bce');

        self::assertNotNull($definition);
        self::assertSame(TaskOrigin::Script, $definition->getOrigin());
        self::assertSame('FindSampleFiles.php', $definition->getScriptFile());
        self::assertSame('Tabularr\ScriptTasks\FindSampleFiles', $definition->getClassName());
        self::assertSame(TaskDefinition::SCOPE_USER, $definition->getScope());
        self::assertSame($definition, $registry->forHandle('find-sample-files'));
        self::assertNull($registry->get('6e228cdf'));
        self::assertTrue($registry->isScript('6e228cdf'));
        self::assertFalse($registry->isScript(TaskKeys::of(FindTracksLongerThanVideo::class)));
        self::assertSame(TaskOrigin::BuiltIn, $registry->get(TaskKeys::of(FindTracksLongerThanVideo::class))?->getOrigin());
    }

    public function testASwitchReachesAnotherWorkerAtItsNextRequest(): void
    {
        $this->recordScript('FindSampleFiles.php', '5d117bce', 'Find Sample Files');
        $otherWorker = $this->workerCache();
        $registry = new TaskRegistry($this->scriptCatalog($otherWorker));
        self::assertNull($registry->get('5d117bce'));

        self::assertTrue($this->scripts->switchOn('FindSampleFiles.php', 'aa')->isSuccess());
        self::assertNull($registry->get('5d117bce'), 'The worker keeps its answer until its next request.');

        $otherWorker->beginRequest();
        self::assertNotNull($registry->get('5d117bce'));

        self::assertTrue($this->scripts->switchOff('FindSampleFiles.php')->isSuccess());
        $otherWorker->beginRequest();
        self::assertNull($registry->get('5d117bce'));
        self::assertSame('Find Sample Files is a script task that is switched off. Switch it on in ' . NameMark::of(SettingsPath::ScriptTasks->value) . '.', $registry->scriptLaunchRefusal('5d117bce'));
    }

    public function testTheRegistryServesTheApprovedDeclarationAndNotALaterProbe(): void
    {
        $this->recordScript('FindSampleFiles.php', '5d117bce', 'Find Sample Files', 'aa');
        self::assertTrue($this->scripts->switchOn('FindSampleFiles.php', 'aa')->isSuccess());
        $this->recordScript('FindSampleFiles.php', '5d117bce', 'Find Renamed Files', 'aa');

        $registry = new TaskRegistry($this->scriptCatalog());

        self::assertSame('Find Sample Files', $registry->get('5d117bce')?->getLabel());
        self::assertSame(['Find Sample Files'], array_map(static fn(TaskDefinition $definition): string => $definition->getLabel(), $registry->declaredScripts()));
    }

    public function testAScriptHoldingABuiltInKeyOrNameIsLeftOutAndTheBuiltInRuns(): void
    {
        $builtInKey = TaskKeys::of(FindTracksLongerThanVideo::class);
        $this->recordScript('TakesAKey.php', $builtInKey, 'Takes a Key');
        $this->recordScript('TakesAName.php', '7f339d0a', 'Find Tracks Longer Than Video');
        $this->switchOnScript('TakesAKey.php');
        $this->switchOnScript('TakesAName.php');

        $registry = new TaskRegistry($this->scriptCatalog());

        self::assertSame(FindTracksLongerThanVideo::class, $registry->get($builtInKey)?->getClassName());
        self::assertNull($registry->get('7f339d0a'));
        self::assertSame(FindTracksLongerThanVideo::class, $registry->forHandle('find-tracks-longer-than-video')?->getClassName());
        self::assertCount(2, array_filter(
            $this->scriptLogger->messagesAt(LogLevel::Warning),
            static fn(string $message): bool => str_contains($message, 'Find Tracks Longer Than Video already has its key or name'),
        ));
    }

    public function testAKeyNoScriptHoldsIsRefusedAsUnknown(): void
    {
        $registry = new TaskRegistry($this->scriptCatalog());

        self::assertNull($registry->scriptLaunchRefusal('0f0f0f0f'));
        self::assertNull($registry->scriptLaunchRefusal(TaskKeys::of(FindTracksLongerThanVideo::class)));
        self::assertFalse($registry->isScript('0f0f0f0f'));
    }

    public function testAFailedRowStillHoldsItsKeyForTheHistory(): void
    {
        $this->recordScript('FindSampleFiles.php', '5d117bce', 'Find Sample Files');
        $this->scriptDb->exec("UPDATE script_tasks SET state = '" . ScriptTaskState::Failed->value . "'");

        $catalog = $this->scriptCatalog();

        self::assertTrue($catalog->holdsKey('5d117bce'));
        self::assertSame('Find Sample Files', $catalog->labelOf('5d117bce'));
    }

    /** Change Media Location waits for every task, and every task waits for it, scripts included. */
    public function testAScriptConflictsWithATaskThatConflictsWithEveryBuiltInTask(): void
    {
        $this->recordScript('FindSampleFiles.php', '5d117bce', 'Find Sample Files');
        $this->switchOnScript('FindSampleFiles.php');
        $registry = new TaskRegistry($this->scriptCatalog());
        $move = $registry->forClass(ChangeMediaLocationSystemTask::class);
        $script = $registry->get('5d117bce');
        self::assertNotNull($move);
        self::assertNotNull($script);

        self::assertContains($move->getKey(), $registry->conflictingTaskKeys($script));
        self::assertContains('5d117bce', $registry->conflictingTaskKeys($move));
        self::assertNotContains('5d117bce', $registry->conflictingTaskKeys($registry->get(TaskKeys::of(FindTracksLongerThanVideo::class)) ?? $move));

        // A script task also waits while Optimize Databases holds the databases.
        $optimize = $registry->forClass(\App\Tasks\System\DatabaseOptimizeSystemTask::class);
        self::assertNotNull($optimize);
        self::assertContains($optimize->getKey(), $registry->conflictingTaskKeys($script));
        self::assertContains('5d117bce', $registry->conflictingTaskKeys($optimize));
    }

    public function testTwoBuiltInTasksWithOneKeyStopTheBuild(): void
    {
        $refuse = new \ReflectionMethod(TaskRegistry::class, 'refuseDuplicateKeys');
        $first = new TaskDefinition('0a0a0a0a', 'A', 'First Task', '', true, false, 1, TaskDefinition::SCOPE_USER, [], []);
        $second = new TaskDefinition('0a0a0a0a', 'B', 'Second Task', '', true, false, 1, TaskDefinition::SCOPE_USER, [], []);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('The tasks First Task and Second Task share the key 0a0a0a0a.');

        $refuse->invoke(null, [$first, $second]);
    }
}
