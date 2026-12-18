<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\Migration\Steps\V348GeneratedNamesAndOptionVersions;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Utils\RowCast;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * Mirrors: src/Core/Database/Migration/Steps/V348GeneratedNamesAndOptionVersions.php
 *
 * V348 marks every name Tabularr made from a task's name at schema 347, so a later task rename
 * reaches it with no step, and leaves every name a person gave unmarked. Every saved set of
 * options reads as the first options version.
 */
final class V348GeneratedNamesAndOptionVersionsTest extends LibraryMutationDatabaseTest
{
    /** Split Multi-Episode Files. */
    private const string SPLIT = '0dd0c39e';

    protected function setUp(): void
    {
        parent::setUp();
        $this->exec('DELETE FROM task_presets');
        $this->exec('DELETE FROM schedules');
        $this->exec('DELETE FROM triggers');
    }

    public function testEachGeneratedPresetNameIsMarkedAndAPersonsIsNot(): void
    {
        $split = self::SPLIT;
        $this->exec("INSERT INTO task_presets (id, preset_name, task_key, uid) VALUES
            (1, 'Default - Split Multi-Episode Files', '{$split}', 'a'),
            (2, 'Schedule - Split Multi-Episode Files - 20260101-120000', '{$split}', 'b'),
            (3, 'Preset - Split Multi-Episode Files - 20261217-235959', '{$split}', 'c'),
            (4, 'Split Multi-Episode Files', '{$split}', 'd'),
            (5, 'Preset - Split Multi-Episode Files - mine', '{$split}', 'e'),
            (6, 'Default - Split Multi-Episode Files', 'ee55ff66', 'f')");

        $this->applyTwice();

        self::assertSame(
            ['1 default|Default - |', '2 schedule|Schedule - | - 20260101-120000', '3 preset|Preset - | - 20261217-235959', '4 ||', '5 ||', '6 ||'],
            $this->column("SELECT id || ' ' || COALESCE(name_kind, '') || '|' || name_prefix || '|' || name_suffix AS held FROM task_presets ORDER BY id"),
            'A name a person gave and a task this version does not know stay unmarked.',
        );
    }

    public function testOnlyASeededScheduleNamedAsItsTaskIsMarked(): void
    {
        $split = self::SPLIT;
        $this->exec("INSERT INTO schedules (id, schedule_name, kind, system_key, task_key, next_due_at) VALUES
            (1, 'Split Multi-Episode Files', 'system', 'split', '{$split}', '2026-12-18 00:00:00'),
            (2, 'Split Multi-Episode Files', 'user', NULL, '{$split}', '2026-12-18 00:00:00'),
            (3, 'Split Multi-Episode Files', 'system', 'title-tag-sync:4', '{$split}', '2026-12-18 00:00:00'),
            (4, 'Nightly split', 'system', 'other', '{$split}', '2026-12-18 00:00:00')");

        $this->applyTwice();

        self::assertSame(['1 task', '2 ', '3 ', '4 '], $this->column("SELECT id || ' ' || COALESCE(name_kind, '') AS held FROM schedules ORDER BY id"));
    }

    public function testATriggerNameTheWizardOfferedIsMarkedWithItsSourceAndNumber(): void
    {
        $split = self::SPLIT;
        $this->exec("INSERT INTO triggers (id, uid, name, source, task_key) VALUES
            (1, 'u1', 'Sonarr: Split Multi-Episode Files', 'sonarr', '{$split}'),
            (2, 'u2', 'Sonarr: Split Multi-Episode Files 2', 'sonarr', '{$split}'),
            (3, 'u3', 'Custom Command: Split Multi-Episode Files', 'script', '{$split}'),
            (4, 'u4', 'Radarr: Split Multi-Episode Files', 'sonarr', '{$split}'),
            (5, 'u5', 'Sonarr: Split Multi-Episode Files 1', 'sonarr', '{$split}')");

        $this->applyTwice();

        self::assertSame(
            ['1 trigger|Sonarr: |', '2 trigger|Sonarr: | 2', '3 trigger|Custom Command: |', '4 ||', '5 ||'],
            $this->column("SELECT id || ' ' || COALESCE(name_kind, '') || '|' || name_prefix || '|' || name_suffix AS held FROM triggers ORDER BY id"),
        );
    }

    /**
     * A name Tabularr made under a label the task had in a released version, such as Rename to
     * Episode Order in 0.1.0, is marked too, so it takes the label the task has now.
     */
    public function testANameMadeUnderAnEarlierLabelIsMarked(): void
    {
        $this->exec("INSERT INTO task_presets (id, preset_name, task_key, uid) VALUES
            (1, 'Preset - Rename to Episode Order - 20261201-080000', '3b3ffe32', 'a'),
            (2, 'Default - Split Multi-Episode File', '" . self::SPLIT . "', 'b'),
            (3, 'Preset - Rename to Episode Order - 20261201-080000', '" . self::SPLIT . "', 'c')");
        $this->exec("INSERT INTO triggers (id, uid, name, source, task_key) VALUES
            (1, 'u1', 'Sonarr: Set Episode Order in Plex 2', 'sonarr', '79e7bc1a')");

        $this->applyTwice();

        self::assertSame(
            ['1 preset|Preset - | - 20261201-080000', '2 default|Default - |', '3 ||'],
            $this->column("SELECT id || ' ' || COALESCE(name_kind, '') || '|' || name_prefix || '|' || name_suffix AS held FROM task_presets ORDER BY id"),
            'An earlier label of another task is a name a person gave.',
        );
        self::assertSame(['trigger|Sonarr: | 2'], $this->column("SELECT name_kind || '|' || name_prefix || '|' || name_suffix AS held FROM triggers"));
    }

    public function testNoEarlierLabelIsATaskLabelNow(): void
    {
        foreach (V348GeneratedNamesAndOptionVersions::EARLIER_LABELS as $key => $labels) {
            self::assertArrayHasKey($key, V348GeneratedNamesAndOptionVersions::LABELS);
            self::assertNotContains(V348GeneratedNamesAndOptionVersions::LABELS[$key], $labels);
        }
    }

    public function testEverySavedSetOfOptionsReadsAsTheFirstVersion(): void
    {
        $this->applyTwice();

        foreach (['task_presets', 'schedules', 'triggers', 'jobs', 'job_preset_snapshots'] as $table) {
            $default = $this->rows("SELECT dflt_value AS held FROM pragma_table_info('{$table}') WHERE name = 'options_version'");
            self::assertSame('0', RowCast::string($default[0]['held'] ?? null), $table);
        }
    }

    private function applyTwice(): void
    {
        $step = new V348GeneratedNamesAndOptionVersions();
        self::assertSame(348, $step->targetVersion());
        self::assertNotSame('', $step->describe());
        foreach ([1, 2] as $_) {
            $result = $step->apply($this->db, new SchemaDdlOperations($this->main, $this->logger), $this->logger);
            self::assertTrue($result->isSuccess(), $result->getMessage());
        }
    }

    /** @return list<string> */
    private function column(string $sql): array
    {
        return array_map(static fn(array $row): string => RowCast::string($row['held']), $this->rows($sql));
    }
}
