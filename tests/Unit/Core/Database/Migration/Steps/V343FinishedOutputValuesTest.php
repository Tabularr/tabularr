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
 * V343 moves every saved Auto-accept Output switch to Finished Output, on as Install and off as
 * Always Wait, and leaves no old key behind.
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

    public function testEverySavedRunMovesTheSwitchToTheNewValue(): void
    {
        $split = self::SPLIT;
        $this->exec("INSERT INTO task_presets (id, preset_name, task_key, options_json, uid) VALUES
            (1, 'Off', '{$split}', '{\"auto_accept\":false,\"delay_seconds\":2}', 'a'),
            (2, 'On', '{$split}', '{\"auto_accept\":true}', 'b'),
            (3, 'Text', '{$split}', '{\"auto_accept\":\"0\"}', 'c'),
            (4, 'Out', '{$split}', '{\"delay_seconds\":2}', 'd'),
            (5, 'Broken', '{$split}', '{\"auto_accept\":', 'e'),
            (6, 'List', '{$split}', '{\"auto_accept\":[1]}', 'f')");
        $this->exec("INSERT INTO schedules (id, schedule_name, task_key, options_json, next_due_at) VALUES (901, 'Night', '{$split}', '{\"auto_accept\":1}', '2026-12-17 00:00:00')");
        $this->exec("INSERT INTO jobs (id, task_key, status, options_json) VALUES
            (1, '{$split}', 'queued', '{\"auto_accept\":false}'),
            (2, '{$split}', 'completed', '{\"auto_accept\":true}')");
        $this->exec("INSERT INTO job_preset_snapshots (job_id, position, preset_name, task_key, options_json) VALUES (2, 0, 'On', '{$split}', '{\"auto_accept\":true}')");
        $this->exec("INSERT INTO job_settings (job_id, settings_json) VALUES
            (1, '{\"auto_accept\":{\"value\":false,\"source\":\"task\"}}'),
            (2, '{\"auto_accept\":{\"value\":true,\"source\":\"settings\"}}')");

        $this->applyTwice();

        self::assertSame(
            ['{"delay_seconds":2,"finished_output":"always-wait"}', '{"finished_output":"install"}', '{"finished_output":"always-wait"}', '{"delay_seconds":2}', '{"auto_accept":', '{}'],
            $this->column('SELECT options_json AS held FROM task_presets ORDER BY id'),
            'A row without the switch and a row the step cannot read stay, and a value that is neither on nor off goes.',
        );
        self::assertSame(['{"finished_output":"install"}'], $this->column('SELECT options_json AS held FROM schedules WHERE id = 901'));
        self::assertSame(['{"finished_output":"always-wait"}', '{"finished_output":"install"}'], $this->column('SELECT options_json AS held FROM jobs ORDER BY id'));
        self::assertSame(['{"finished_output":"install"}'], $this->column('SELECT options_json AS held FROM job_preset_snapshots'));
        self::assertSame(
            ['{"finished_output":{"value":"always-wait","source":"task"}}', '{"finished_output":{"value":"install","source":"settings"}}'],
            $this->column('SELECT settings_json AS held FROM job_settings ORDER BY job_id'),
        );
    }

    /** A settings file or a preset JSON string from before the step is read as the step rewrote the stored rows. */
    public function testAnOlderFileIsReadTheSameWay(): void
    {
        self::assertSame(['delay_seconds' => 2, 'finished_output' => 'always-wait'], V343FinishedOutputValues::options(['auto_accept' => false, 'delay_seconds' => 2]));
        self::assertSame(['finished_output' => 'install'], V343FinishedOutputValues::options(['auto_accept' => 'true']));
        self::assertSame(['delay_seconds' => 2], V343FinishedOutputValues::options(['delay_seconds' => 2]));
        self::assertSame(['tasks.default_finished_output', 'always-wait'], V343FinishedOutputValues::setting('tasks.default_auto_accept', 'false'));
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
