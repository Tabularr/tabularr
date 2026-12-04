<?php

declare(strict_types=1);

namespace Tests\Integration\Tasks\Execution;

use App\Core\Database\SqliteRunnerFactory;
use App\Core\Utils\Cast;
use App\Tasks\Execution\TaskCatalogTable;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\User\Convert\Remux;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\CreatesMigratedJobDatabase;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Tasks\UsesScriptTaskDatabase;

/**
 * `runtime.tasks` on a migrated database: the boot sync writes the registry once, leaves a
 * matching table alone, and replaces a table that drifted, so SQL over `jobs` can name a task.
 */
final class TaskCatalogTableTest extends TestCase
{
    use CreatesMigratedJobDatabase;
    use UsesScriptTaskDatabase;

    private TaskRegistry $registry;
    private TaskCatalogTable $catalog;

    protected function setUp(): void
    {
        $this->createJobDatabase();
        $this->registry = new TaskRegistry();
        $this->catalog = new TaskCatalogTable($this->library, new SqliteRunnerFactory(), $this->logger, $this->registry);
    }

    protected function tearDown(): void
    {
        $this->closeJobDatabase();
    }

    public function testTheFirstSyncWritesEveryTaskAndTheNextWritesNothing(): void
    {
        self::assertSame([count($this->registry->all()), 0], [$this->sync(), $this->sync()]);
        self::assertSame(count($this->registry->all()), $this->db->querySingle('SELECT COUNT(*) FROM runtime.tasks'));
        self::assertSame(
            ['remux', 'Remux', 'convert'],
            $this->row("SELECT handle, label, category FROM runtime.tasks WHERE task_key = '" . TaskKeys::of(Remux::class) . "'"),
        );
    }

    /** A task whose label changed, and a key no task holds any more, are both put right. */
    public function testATableThatDriftedIsRewritten(): void
    {
        $this->sync();
        $remux = TaskKeys::of(Remux::class);
        $this->db->exec("UPDATE runtime.tasks SET label = 'Old label' WHERE task_key = '" . $remux . "'");
        $this->db->exec("INSERT INTO runtime.tasks VALUES ('ffffffff', 'retired-task', 'Retired Task', 'convert')");

        self::assertSame(count($this->registry->all()), $this->sync());
        self::assertSame(['Remux'], $this->row("SELECT label FROM runtime.tasks WHERE task_key = '" . $remux . "'"));
        self::assertSame(0, $this->db->querySingle("SELECT COUNT(*) FROM runtime.tasks WHERE task_key = 'ffffffff'"));
    }

    /** The table exists to name the task of a stored job in plain SQL. */
    public function testAJobJoinsToItsTasksLabel(): void
    {
        $this->sync();
        $this->db->exec("INSERT INTO jobs (id, task_key, status) VALUES (3, '" . TaskKeys::of(Remux::class) . "', 'completed')");

        self::assertSame(['Remux'], $this->row('SELECT t.label FROM jobs j JOIN runtime.tasks t ON t.task_key = j.task_key WHERE j.id = 3'));
    }

    /** Every script the folder declared names its jobs, whether it is on, off or gone from the folder. */
    public function testEveryDeclaredScriptKeepsALabelForItsJobs(): void
    {
        $this->openScriptTaskDatabase();
        $this->recordScript('FindSampleFiles.php', '5d117bce', 'Find Sample Files');
        $this->recordScript('FindOther.php', '6e228cdf', 'Find Other Files');
        $this->switchOnScript('FindSampleFiles.php');
        self::assertTrue($this->scripts->markMissing(['FindSampleFiles.php'])->isSuccess());
        $this->catalog = new TaskCatalogTable($this->library, new SqliteRunnerFactory(), $this->logger, new TaskRegistry($this->scriptCatalog()));

        self::assertSame(count($this->registry->all()) + 2, $this->sync());
        self::assertSame(['find-sample-files', 'Find Sample Files', 'find'], $this->row("SELECT handle, label, category FROM runtime.tasks WHERE task_key = '5d117bce'"));
        self::assertSame(['Find Other Files'], $this->row("SELECT label FROM runtime.tasks WHERE task_key = '6e228cdf'"));
        $this->closeScriptTaskDatabase();
    }

    /** The rows the sync wrote, asserting it succeeded. */
    private function sync(): int
    {
        $synced = $this->catalog->sync();
        self::assertTrue($synced->isSuccess(), $synced->getMessage());

        return $synced->getValue();
    }

    /** @return list<string> */
    private function row(string $sql): array
    {
        $row = $this->db->querySingle($sql, true);
        self::assertIsArray($row, $sql);

        return array_values(array_map(Cast::toString(...), $row));
    }
}
