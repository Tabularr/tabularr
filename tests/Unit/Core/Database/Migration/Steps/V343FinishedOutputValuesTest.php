<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\Migration\Steps\V343FinishedOutputValues;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Utils\RowCast;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * Mirrors: src/Core/Database/Migration/Steps/V343FinishedOutputValues.php
 *
 * V343 moves the Auto-accept Output setting to Finished Output, on as Install and off as Always
 * Wait, and leaves no old key behind, while saved task options keep the switch as they stored it.
 */
final class V343FinishedOutputValuesTest extends LibraryMutationDatabaseTest
{
    /** Split Multi-Episode Files. */
    private const string SPLIT = '0dd0c39e';

    public function testTheSettingMovesWithItsValue(): void
    {
        $this->exec("INSERT INTO app_settings (setting_key, setting_value) VALUES ('tasks.default_auto_accept', '0')");

        $this->applyTwice();

        self::assertSame(['tasks.default_finished_output=always-wait'], $this->column("SELECT setting_key || '=' || setting_value AS held FROM app_settings WHERE setting_key LIKE 'tasks.default_%accept%' OR setting_key = 'tasks.default_finished_output'"));
    }

    public function testASettingOfOnBecomesInstall(): void
    {
        $this->exec("INSERT INTO app_settings (setting_key, setting_value) VALUES ('tasks.default_auto_accept', '1')");

        $this->applyTwice();

        self::assertSame(['install'], $this->column("SELECT setting_value AS held FROM app_settings WHERE setting_key = 'tasks.default_finished_output'"));
        self::assertSame([], $this->column("SELECT setting_value AS held FROM app_settings WHERE setting_key = 'tasks.default_auto_accept'"));
    }

    /**
     * The saved options keep the switch as they stored it, because Finished Output declares it as
     * its earlier name and the options reader reads it, which SavedTaskOptionsTest holds.
     */
    public function testSavedOptionsStayAsTheyWereStored(): void
    {
        $split = self::SPLIT;
        $this->exec("INSERT INTO task_presets (id, preset_name, task_key, options_json, uid) VALUES (1, 'Off', '{$split}', '{\"auto_accept\":false}', 'a')");
        $this->exec("INSERT INTO schedules (id, schedule_name, task_key, options_json, next_due_at) VALUES (901, 'Night', '{$split}', '{\"auto_accept\":1}', '2026-12-17 00:00:00')");
        $this->exec("INSERT INTO jobs (id, task_key, status, options_json) VALUES (1, '{$split}', 'completed', '{\"auto_accept\":true}')");
        $this->exec("INSERT INTO job_settings (job_id, settings_json) VALUES (1, '{\"auto_accept\":{\"value\":true,\"source\":\"settings\"}}')");

        $this->applyTwice();

        self::assertSame(['{"auto_accept":false}'], $this->column('SELECT options_json AS held FROM task_presets'));
        self::assertSame(['{"auto_accept":1}'], $this->column('SELECT options_json AS held FROM schedules WHERE id = 901'));
        self::assertSame(['{"auto_accept":true}'], $this->column('SELECT options_json AS held FROM jobs'));
        self::assertSame(['{"auto_accept":{"value":true,"source":"settings"}}'], $this->column('SELECT settings_json AS held FROM job_settings'));
    }

    /** A settings file from before the step gives its setting as the step moves a stored one. */
    public function testAnOlderFileIsReadTheSameWay(): void
    {
        self::assertSame(['tasks.default_finished_output', 'always-wait'], V343FinishedOutputValues::setting('tasks.default_auto_accept', 'false'));
        self::assertSame(['tasks.default_finished_output', 'install'], V343FinishedOutputValues::setting('tasks.default_auto_accept', 'true'));
        self::assertSame(['tasks.default_skip_processed', '1'], V343FinishedOutputValues::setting('tasks.default_skip_processed', '1'));
    }

    private function applyTwice(): void
    {
        $step = new V343FinishedOutputValues();
        self::assertSame(343, $step->targetVersion());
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
