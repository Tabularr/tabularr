<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\TaskRegistry;
use PHPUnit\Framework\TestCase;
use TaskKeysLock;
use Tests\Support\Temp\CreatesTemporaryDirectories;

require_once __DIR__ . '/../../../../tools/task-keys-lock.php';

/**
 * Holds every registered task key to `tools/task-keys.json`. A key edited by hand then fails
 * here, before any stored row loses its task. See docs/TASK_ENGINE.md "Task identity".
 */
final class TaskKeysLockTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string MINT = 'Mint one with `php tools/new-task-key.php <task name>`.';

    public function testEveryRegisteredTaskHasAKeyOfTheDeclaredShape(): void
    {
        foreach ((new TaskRegistry())->all() as $id => $definition) {
            self::assertMatchesRegularExpression(TaskDefinition::KEY_PATTERN, $definition->getKey(), $id . ' has no valid key. ' . self::MINT);
        }
    }

    public function testNoTwoTasksShareAKey(): void
    {
        $owners = [];
        foreach ((new TaskRegistry())->all() as $id => $definition) {
            $owners[$definition->getKey()][] = $id;
        }

        self::assertSame([], array_filter($owners, static fn(array $ids): bool => count($ids) > 1));
    }

    public function testEveryRegisteredKeyIsIssuedAndNotRetired(): void
    {
        $lock = TaskKeysLock::read();
        foreach ((new TaskRegistry())->all() as $id => $definition) {
            $key = $definition->getKey();
            self::assertArrayHasKey($key, $lock->issued, $id . ' declares ' . $key . ', which the lock never issued. ' . self::MINT);
            self::assertNotContains($key, $lock->retired, $id . ' declares the retired key ' . $key . '. ' . self::MINT);
        }
    }

    public function testEveryIssuedKeyIsRegisteredOrRetired(): void
    {
        $lock = TaskKeysLock::read();
        $registered = array_map(static fn(TaskDefinition $definition): string => $definition->getKey(), (new TaskRegistry())->all());

        $orphans = array_diff(array_keys($lock->issued), $registered, $lock->retired);

        self::assertSame([], array_values($orphans), 'Each key belongs to no task. Declare it on its task, or move it to "retired" when the task is gone.');
    }

    public function testEveryRetiredKeyWasIssuedOnce(): void
    {
        $lock = TaskKeysLock::read();

        self::assertSame([], array_values(array_diff($lock->retired, array_keys($lock->issued))));
        self::assertSame(array_values(array_unique($lock->retired)), $lock->retired);
    }

    /** The retired keys ship in the registry, because `tools/` ships in no package and the probe refuses them. */
    public function testTheRegistryShipsEveryRetiredKeyWithItsIssuedName(): void
    {
        $lock = TaskKeysLock::read();
        $expected = [];
        foreach ($lock->retired as $key) {
            $expected[$key] = $lock->issued[$key] ?? '';
        }

        self::assertSame($expected, TaskRegistry::RETIRED_KEYS);
    }

    public function testMintReturnsAKeyOfTheDeclaredShapeThatWasNeverIssued(): void
    {
        $lock = TaskKeysLock::read();
        for ($i = 0; $i < 200; $i++) {
            $key = $lock->mint();
            self::assertMatchesRegularExpression(TaskDefinition::KEY_PATTERN, $key);
            self::assertArrayNotHasKey($key, $lock->issued);
        }
    }

    public function testKeyPatternRefusesAKeyWithNoLetter(): void
    {
        self::assertDoesNotMatchRegularExpression(TaskDefinition::KEY_PATTERN, '12345678');
        self::assertDoesNotMatchRegularExpression(TaskDefinition::KEY_PATTERN, 'A3F9C21E');
        self::assertDoesNotMatchRegularExpression(TaskDefinition::KEY_PATTERN, 'a3f9c21');
        self::assertMatchesRegularExpression(TaskDefinition::KEY_PATTERN, '1234567a');
    }

    public function testIssueAppendsOneKeyAndWriteKeepsTheRest(): void
    {
        $path = $this->createTemporaryDirectory('task-keys-lock') . '/task-keys.json';
        file_put_contents($path, "{\n    \"issued\": {\n        \"0a1b2c3d\": \"old-task\"\n    },\n    \"retired\": [\n        \"0a1b2c3d\"\n    ]\n}\n");
        $lock = TaskKeysLock::read($path);

        $lock->issue('4e5f6a7b', 'New Task')->write($path);

        $reread = TaskKeysLock::read($path);
        self::assertSame(['0a1b2c3d' => 'old-task', '4e5f6a7b' => 'New Task'], $reread->issued);
        self::assertSame(['0a1b2c3d'], $reread->retired);
        self::assertStringEndsWith("]\n}\n", (string) file_get_contents($path));
    }

    public function testIssueRefusesAKeyIssuedBefore(): void
    {
        $path = $this->createTemporaryDirectory('task-keys-lock') . '/task-keys.json';
        file_put_contents($path, '{"issued": {"0a1b2c3d": "old-task"}, "retired": ["0a1b2c3d"]}');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('issued before, for old-task');

        TaskKeysLock::read($path)->issue('0a1b2c3d', 'New Task');
    }
}
