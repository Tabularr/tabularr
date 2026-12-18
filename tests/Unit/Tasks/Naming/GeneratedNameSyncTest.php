<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Naming;

use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Tasks\Naming\GeneratedNameSync;
use Tests\Support\LibraryMutationDatabaseTest;
use Tests\Support\Tasks\StubsTaskRegistry;

/**
 * Mirrors: src/Tasks/Naming/GeneratedNameSync.php
 *
 * A renamed task gives its new label to every name Tabularr made from it when the app starts,
 * with no schema step, and a name a person gave stays as they wrote it.
 */
final class GeneratedNameSyncTest extends LibraryMutationDatabaseTest
{
    use StubsTaskRegistry;

    private const string TASK = 'aa11bb22';
    private const string OTHER = 'cc33dd44';

    protected function setUp(): void
    {
        parent::setUp();
        $this->exec('DELETE FROM task_presets');
        $this->exec('DELETE FROM schedules');
        $this->exec('DELETE FROM triggers');
    }

    public function testEveryGeneratedNameTakesTheLabelItsTaskHasNow(): void
    {
        $task = self::TASK;
        $this->exec("INSERT INTO task_presets (id, preset_name, task_key, uid, name_kind, name_prefix, name_suffix) VALUES
            (1, 'Preset - Old Name - 20261217-000000', '{$task}', 'a', 'preset', 'Preset - ', ' - 20261217-000000'),
            (2, 'Default - Old Name', '{$task}', 'b', 'default', 'Default - ', ''),
            (3, 'Preset - Old Name - 20261218-000000', '{$task}', 'c', NULL, '', '')");
        $this->exec("INSERT INTO schedules (id, schedule_name, kind, system_key, task_key, next_due_at, name_kind) VALUES
            (1, 'Old Name', 'system', 'old', '{$task}', '2026-12-18 00:00:00', 'task'),
            (2, 'Old Name', 'user', NULL, '{$task}', '2026-12-18 00:00:00', NULL)");
        $this->exec("INSERT INTO triggers (id, uid, name, source, task_key, name_kind, name_prefix, name_suffix) VALUES
            (1, 'u1', 'Sonarr: Old Name', 'sonarr', '{$task}', 'trigger', 'Sonarr: ', ''),
            (2, 'u2', 'Sonarr: Old Name 2', 'sonarr', '{$task}', 'trigger', 'Sonarr: ', ' 2'),
            (3, 'u3', 'Radarr: Old Name', 'radarr', '{$task}', NULL, '', '')");

        $written = $this->sync()->sync();

        self::assertTrue($written->isSuccess(), $written->getMessage());
        self::assertSame(5, $written->getValue());
        self::assertSame(
            ['Preset - New Name - 20261217-000000', 'Default - New Name', 'Preset - Old Name - 20261218-000000'],
            $this->column('SELECT preset_name AS held FROM task_presets ORDER BY id'),
            'A preset name a person typed in the same shape has no kind and stays.',
        );
        self::assertSame(['New Name', 'Old Name'], $this->column('SELECT schedule_name AS held FROM schedules ORDER BY id'));
        self::assertSame(['Sonarr: New Name', 'Sonarr: New Name 2', 'Radarr: Old Name'], $this->column('SELECT name AS held FROM triggers ORDER BY id'));

        $again = $this->sync()->sync();
        self::assertTrue($again->isSuccess(), $again->getMessage());
        self::assertSame(0, $again->getValue(), 'A second start finds every name drawn already.');
    }

    public function testANameAnotherRowHoldsStaysUntilThatNameIsFree(): void
    {
        $task = self::TASK;
        $this->exec("INSERT INTO task_presets (id, preset_name, task_key, uid, name_kind, name_prefix, name_suffix) VALUES
            (1, 'Default - New Name', '{$task}', 'a', NULL, '', ''),
            (2, 'Default - Old Name', '{$task}', 'b', 'default', 'Default - ', '')");
        $this->exec("INSERT INTO triggers (id, uid, name, source, task_key, name_kind, name_prefix, name_suffix) VALUES
            (1, 'u1', 'sonarr: new name', 'sonarr', '" . self::OTHER . "', NULL, '', ''),
            (2, 'u2', 'Sonarr: Old Name', 'sonarr', '{$task}', 'trigger', 'Sonarr: ', '')");

        $written = $this->sync()->sync();

        self::assertTrue($written->isSuccess(), $written->getMessage());
        self::assertSame(['Default - New Name', 'Default - Old Name'], $this->column('SELECT preset_name AS held FROM task_presets ORDER BY id'));
        self::assertSame(['sonarr: new name', 'Sonarr: Old Name'], $this->column('SELECT name AS held FROM triggers ORDER BY id'), 'A trigger name is unique in any case.');

        $this->exec('DELETE FROM task_presets WHERE id = 1');
        $this->exec('DELETE FROM triggers WHERE id = 1');
        $freed = $this->sync()->sync();
        self::assertTrue($freed->isSuccess(), $freed->getMessage());

        self::assertSame(['Default - New Name'], $this->column('SELECT preset_name AS held FROM task_presets'));
        self::assertSame(['Sonarr: New Name'], $this->column('SELECT name AS held FROM triggers'));
    }

    public function testAPresetNameIsUniqueOnlyWithinItsTask(): void
    {
        $this->exec("INSERT INTO task_presets (id, preset_name, task_key, uid, name_kind, name_prefix, name_suffix) VALUES
            (1, 'Default - New Name', '" . self::OTHER . "', 'a', NULL, '', ''),
            (2, 'Default - Old Name', '" . self::TASK . "', 'b', 'default', 'Default - ', '')");

        $written = $this->sync()->sync();

        self::assertTrue($written->isSuccess(), $written->getMessage());
        self::assertSame(['Default - New Name', 'Default - New Name'], $this->column('SELECT preset_name AS held FROM task_presets ORDER BY id'));
    }

    public function testARowOfATaskThisVersionDoesNotKnowKeepsItsName(): void
    {
        $this->exec("INSERT INTO task_presets (id, preset_name, task_key, uid, name_kind, name_prefix, name_suffix) VALUES
            (1, 'Default - Gone', 'ee55ff66', 'a', 'default', 'Default - ', '')");

        $written = $this->sync()->sync();

        self::assertTrue($written->isSuccess(), $written->getMessage());
        self::assertSame(0, $written->getValue());
        self::assertSame(['Default - Gone'], $this->column('SELECT preset_name AS held FROM task_presets'));
    }

    private function sync(): GeneratedNameSync
    {
        return new GeneratedNameSync(
            $this->main,
            $this->factory,
            $this->logger,
            new ResultHandler($this->logger),
            $this->registryOf(self::userTask(self::TASK, self::class, 'New Name'), self::userTask(self::OTHER, self::class, 'Other Task')),
        );
    }

    /** @return list<string> */
    private function column(string $sql): array
    {
        return array_map(static fn(array $row): string => RowCast::string($row['held']), $this->rows($sql));
    }
}
