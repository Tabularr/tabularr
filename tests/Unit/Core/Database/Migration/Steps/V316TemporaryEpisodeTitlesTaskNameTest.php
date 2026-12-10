<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\RuntimeSteps\R109TemporaryEpisodeTitlesHandle;
use App\Core\Database\Migration\Steps\V316TemporaryEpisodeTitlesTaskName;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\TaskRegistry;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Mirrors: src/Core/Database/Migration/Steps/V316TemporaryEpisodeTitlesTaskName.php
 *
 * Rename Temporary Episode Names is Rename Temporary Episode Titles from v316 on, under the same key,
 * so its schedules and presets keep working. The presets and triggers Tabularr named after the old
 * name take the new one, a name a person gave stays, a name already taken is left, and a second run
 * changes nothing more.
 */
final class V316TemporaryEpisodeTitlesTaskNameTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string KEY = 'b5c1ca5e';

    private MainDatabase $main;

    private SqliteConnection $db;

    protected function setUp(): void
    {
        $dir = $this->createTemporaryDirectory('temporary-episode-titles');
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($dir);
        $logger = self::createStub(LoggerInterface::class);
        $this->main = new MainDatabase(new SystemMonotonicClock(), $config, $logger);
        $this->db = $this->main->getDb();
        (new CurrentSchema($this->main, new SchemaDdlOperations($this->main, $logger)))->create();
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testThePresetsAndTriggersTheAppNamedAfterTheTaskTakeItsNewName(): void
    {
        $presets = [
            'Default - Rename Temporary Episode Names',
            'Schedule - Rename Temporary Episode Names - 20261207-101500',
            'Rename Temporary Episode Names, my way',
            'Schedule - Rename Temporary Episode Names - 20261208-101500',
            'Schedule - Rename Temporary Episode Titles - 20261208-101500',
        ];
        foreach ($presets as $i => $name) {
            $this->exec(sprintf("INSERT INTO task_presets (preset_name, task_key, uid) VALUES ('%s', '%s', 'tba-%d')", $name, self::KEY, $i));
        }
        $this->exec("INSERT INTO task_presets (preset_name, task_key, uid) VALUES ('Default - Rename Temporary Episode Names', 'cff71ed8', 'other')");
        foreach (['Sonarr: Rename Temporary Episode Names', 'Sonarr: Rename Temporary Episode Names 2', 'My TBA run', 'Sonarr: Rename Temporary Episode Names, slowly'] as $name) {
            $this->exec(sprintf("INSERT INTO triggers (name, source, task_key) VALUES ('%s', 'sonarr', '%s')", $name, self::KEY));
        }

        foreach ([1, 2] as $_) {
            self::assertTrue($this->apply());
        }

        self::assertSame([
            'Default - Rename Temporary Episode Titles',
            'Schedule - Rename Temporary Episode Titles - 20261207-101500',
            'Rename Temporary Episode Names, my way',
            'Schedule - Rename Temporary Episode Names - 20261208-101500',
            'Schedule - Rename Temporary Episode Titles - 20261208-101500',
        ], $this->column("SELECT preset_name FROM task_presets WHERE uid LIKE 'tba-%' ORDER BY id"), 'a name a person gave stays, and so does one whose new name is taken');
        self::assertSame(['Default - Rename Temporary Episode Names'], $this->column("SELECT preset_name FROM task_presets WHERE uid = 'other'"), 'another task\'s preset stays');
        self::assertSame(
            ['Sonarr: Rename Temporary Episode Titles', 'Sonarr: Rename Temporary Episode Titles 2', 'My TBA run', 'Sonarr: Rename Temporary Episode Names, slowly'],
            $this->column('SELECT name FROM triggers WHERE task_key = \'' . self::KEY . '\' ORDER BY id'),
        );
    }

    /** The new name is the task's label under the same key, and the runtime step gives its events the handle of that label. */
    public function testTheNewNameIsTheTasksLabelAndItsEventsTakeTheNewHandle(): void
    {
        [$old, $new] = V316TemporaryEpisodeTitlesTaskName::TASK_LABELS[self::KEY];
        self::assertSame($new, (new TaskRegistry())->get(self::KEY)?->getLabel());
        self::assertSame([TaskDefinition::handleOf($old) => TaskDefinition::handleOf($new)], R109TemporaryEpisodeTitlesHandle::HANDLES);
    }

    private function apply(): bool
    {
        $logger = self::createStub(LoggerInterface::class);

        return (new V316TemporaryEpisodeTitlesTaskName())->apply($this->db, new SchemaDdlOperations($this->main, $logger), $logger)->isSuccess();
    }

    /** @return list<string> */
    private function column(string $sql): array
    {
        $result = $this->db->query($sql);
        self::assertNotFalse($result);
        $out = [];
        while (is_array($row = $result->fetchArray(SQLITE3_NUM))) {
            $out[] = RowCast::string($row[0] ?? null);
        }

        return $out;
    }

    private function exec(string $sql): void
    {
        self::assertTrue($this->db->exec($sql), $this->db->lastErrorMsg());
    }
}
