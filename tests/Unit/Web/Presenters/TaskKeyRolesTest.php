<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\TaskRegistry;
use App\Web\Presenters\TaskKeyRoles;
use PHPUnit\Framework\TestCase;

/**
 * The role map the layout renders as `#task-keys`: every role names a task the registry
 * holds, the scan family is the registry's, and the JavaScript tests' copy is this map.
 */
final class TaskKeyRolesTest extends TestCase
{
    private const string FIXTURE = __DIR__ . '/../../../js/support/task-keys-fixture.js';

    public function testEveryRoleNamesARegisteredTask(): void
    {
        $registry = new TaskRegistry();

        foreach ((new TaskKeyRoles($registry))->map() as $role => $keys) {
            foreach (is_array($keys) ? $keys : [$keys] as $key) {
                self::assertNotNull($registry->get($key), 'The role ' . $role . ' names no task.');
            }
        }
    }

    public function testTheScanFamilyIsTheRegistrysInItsOrder(): void
    {
        $registry = new TaskRegistry();

        self::assertSame(
            array_map(static fn(TaskDefinition $definition): string => $definition->getKey(), $registry->scanFamily()),
            (new TaskKeyRoles($registry))->map()['scanFamily'],
        );
    }

    /** A list role and an unknown role have no single key. */
    public function testKeyAnswersOnlyForASingleTaskRole(): void
    {
        $registry = new TaskRegistry();
        $roles = new TaskKeyRoles($registry);

        self::assertSame($registry->scanKeyFor('scan'), $roles->key('libraryScan'));
        self::assertSame('', $roles->key('scanFamily'));
        self::assertSame('', $roles->key('noSuchRole'));
    }

    /** `tests/js/support/task-keys-fixture.js` is what the JavaScript tests install as the page's map. */
    public function testTheJavaScriptFixtureIsTheMap(): void
    {
        $source = (string) file_get_contents(self::FIXTURE);
        self::assertSame(1, preg_match('/export const TASK_KEYS = (\{.*?\n\});/s', $source, $match), 'The fixture no longer declares TASK_KEYS.');

        self::assertSame((new TaskKeyRoles(new TaskRegistry()))->map(), json_decode($match[1] ?? '', true, flags: JSON_THROW_ON_ERROR));
    }
}
