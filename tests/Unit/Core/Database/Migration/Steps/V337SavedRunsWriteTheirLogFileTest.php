<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\Migration\Steps\V337SavedRunsWriteTheirLogFile;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Utils\RowCast;
use App\Tasks\Execution\Models\MasterOptions;
use App\Tasks\Execution\TaskRegistry;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * Mirrors: src/Core/Database/Migration/Steps/V337SavedRunsWriteTheirLogFile.php
 *
 * V337 turns Write to Log File on where a saved run of fifteen tasks holds the old default, off,
 * which did nothing, and leaves every other task's choice.
 */
final class V337SavedRunsWriteTheirLogFileTest extends LibraryMutationDatabaseTest
{
    /** Find Mixed Resolution. */
    private const string FIND = '5b39c7e4';

    /** Embed Subtitles, where off is what a person chose. */
    private const string OTHER = '22da6dcb';

    public function testASavedRunThatHoldsTheOldDefaultTakesTheOptionOn(): void
    {
        $find = self::FIND;
        $other = self::OTHER;
        $this->exec("INSERT INTO task_presets (id, preset_name, task_key, options_json, uid) VALUES
            (1, 'Panel', '{$find}', '{\"write_log_file\":false,\"delay_seconds\":2}', 'a'),
            (2, 'Form', '{$find}', '{\"write_log_file\":\"0\"}', 'b'),
            (3, 'Out', '{$find}', '{\"delay_seconds\":2}', 'c'),
            (4, 'Chosen', '{$other}', '{\"write_log_file\":false}', 'd'),
            (5, 'Broken', '{$find}', '{\"write_log_file\":', 'e')");
        $this->exec("INSERT INTO schedules (id, schedule_name, task_key, options_json, next_due_at) VALUES (901, 'Old', '{$find}', '{\"write_log_file\":false}', '2026-12-16 00:00:00')");
        $this->exec("INSERT INTO jobs (id, task_key, status, options_json) VALUES
            (1, '{$find}', 'queued', '{\"write_log_file\":false}'),
            (2, '{$find}', 'completed', '{\"write_log_file\":false}'),
            (3, '{$other}', 'completed', '{\"write_log_file\":false}')");
        $this->exec("INSERT INTO job_settings (job_id, settings_json) VALUES
            (2, '{\"write_log_file\":{\"value\":false,\"source\":\"task\"}}'),
            (3, '{\"write_log_file\":{\"value\":true,\"source\":\"settings\"}}')");

        $this->applyTwice();

        self::assertSame(
            ['{"write_log_file":true,"delay_seconds":2}', '{"write_log_file":true}', '{"delay_seconds":2}', '{"write_log_file":false}', '{"write_log_file":'],
            $this->column('SELECT options_json AS held FROM task_presets ORDER BY id'),
            'A left-out option, another task, and a row the step cannot read stay.',
        );
        self::assertSame(['{"write_log_file":true}'], $this->column('SELECT options_json AS held FROM schedules WHERE id = 901'));
        self::assertSame(
            ['{"write_log_file":true}', '{"write_log_file":true}', '{"write_log_file":false}'],
            $this->column('SELECT options_json AS held FROM jobs ORDER BY id'),
            'Retry and Run for Real of a finished run repeat what it did, and it wrote its log file.',
        );
        self::assertSame(
            ['{"write_log_file":{"value":true,"source":"task"}}', '{"write_log_file":{"value":true,"source":"settings"}}'],
            $this->column('SELECT settings_json AS held FROM job_settings ORDER BY job_id'),
        );
    }

    /** A settings file or a preset JSON string from before the step is read as the step rewrote the stored rows. */
    public function testOptionsOfAnOlderFileAreReadTheSameWay(): void
    {
        self::assertSame(['write_log_file' => true], V337SavedRunsWriteTheirLogFile::options(self::FIND, ['write_log_file' => false]));
        self::assertSame(['delay_seconds' => 2], V337SavedRunsWriteTheirLogFile::options(self::FIND, ['delay_seconds' => 2]));
        self::assertSame(['write_log_file' => false], V337SavedRunsWriteTheirLogFile::options(self::OTHER, ['write_log_file' => false]));
    }

    /** Every task the step names offers the option and starts with it on, and no task starts with it off. */
    public function testTheTasksStartWithTheOptionOn(): void
    {
        $registry = new TaskRegistry();
        foreach (V337SavedRunsWriteTheirLogFile::TASKS as $key => $label) {
            $definition = $registry->get((string) $key);
            self::assertSame($label, $definition?->getLabel());
            self::assertContains('write_log_file', array_column($definition->getMasterOptionsSchema(), 'key'), $label);
        }
        foreach ($registry->all() as $definition) {
            self::assertTrue((bool) ($definition->getDefaultOptions()['write_log_file'] ?? true), $definition->getLabel());
        }
        self::assertContains('write_log_file', MasterOptions::keys());
    }

    private function applyTwice(): void
    {
        $step = new V337SavedRunsWriteTheirLogFile();
        self::assertSame(337, $step->targetVersion());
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
