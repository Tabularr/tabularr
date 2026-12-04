<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\Migration\Steps\V238TaskOptionKeys;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Tasks\Execution\LaunchOptionSanitizer;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\User\Audio\FixIncompatibleAac;
use App\Tasks\User\Manage\SplitMultiEpisodeFile;
use App\Tasks\User\Subtitles\ExtractSubtitles;
use Tests\Support\LibraryMutationDatabaseTest;
use Tests\Support\Tasks\TaskKeys;

/** V238 stores every option under its new key, in every place a task's options are kept. */
final class V238TaskOptionKeysTest extends LibraryMutationDatabaseTest
{
    private const string OTHER_TASK = 'eb7dd9e5';

    public function testEveryStoredPlaceTakesTheNewKeys(): void
    {
        $split = TaskKeys::of(SplitMultiEpisodeFile::class);
        $aac = TaskKeys::of(FixIncompatibleAac::class);
        $this->exec("INSERT INTO task_presets (id, preset_name, task_key, options_json) VALUES
            (1, 'Old', '{$aac}', '{\"rename\":false,\"delay\":5,\"include_exts\":[\"mkv\"],\"audio_bitrate\":\"448k\",\"force\":true}'),
            (2, 'Split', '{$split}', '{\"force\":true,\"black_min_duration\":0.2}'),
            (3, 'New', '{$aac}', '{\"delay_seconds\":3}'),
            (4, 'Broken', '{$aac}', '{\"rename\":')");
        $this->exec("INSERT INTO schedules (id, schedule_name, task_key, options_json, next_due_at) VALUES
            (1, 'Nightly', '" . self::OTHER_TASK . "', '{\"logging\":true,\"verbose\":true,\"cleanup\":false,\"force\":false}', '2026-11-26 00:00:00')");
        $this->exec("INSERT INTO jobs (id, task_key, options_json) VALUES
            (1, '{$split}', '{\"force\":false,\"allow_unconfirmed_cuts\":true}'),
            (2, '" . TaskKeys::of(ExtractSubtitles::class) . "', '{\"overwrite_subtitles\":true,\"overwrite_existing\":false,\"hidden_subtitles\":true}')");
        $this->exec("INSERT INTO job_preset_snapshots (job_id, position, preset_name, task_key, options_json) VALUES
            (1, 0, 'Split', '{$split}', '{\"force\":true}')");
        $this->exec("INSERT INTO job_settings (job_id, settings_json) VALUES
            (1, '{\"delay\":{\"value\":30,\"source\":\"settings\"},\"force\":{\"value\":false,\"source\":\"settings\"}}')");

        $step = new V238TaskOptionKeys();
        self::assertSame([238, true], [$step->targetVersion(), $step->describe() !== '']);
        foreach ([1, 2] as $_) {
            self::assertSucceeded($step->apply($this->db, new SchemaDdlOperations($this->main, $this->logger), $this->logger));

            self::assertSame([
                '{"update_version_tag":false,"delay_seconds":5,"include_extensions":["mkv"],"audio_bitrate_kbps":448}',
                '{"allow_unconfirmed_cuts":true,"black_min_seconds":0.2}',
                '{"delay_seconds":3}',
                '{"rename":',
            ], array_column($this->rows('SELECT options_json FROM task_presets ORDER BY id'), 'options_json'));
            self::assertSame('{"write_log_file":true,"log_reasoning":true,"remove_temp_tracks":false}', $this->rows('SELECT options_json FROM schedules')[0]['options_json']);
            self::assertSame([
                '{"allow_unconfirmed_cuts":true}',
                '{"overwrite_existing":false,"hidden_files":true}',
            ], array_column($this->rows('SELECT options_json FROM jobs ORDER BY id'), 'options_json'));
            self::assertSame('{"allow_unconfirmed_cuts":true}', $this->rows('SELECT options_json FROM job_preset_snapshots')[0]['options_json']);
            self::assertSame(
                '{"delay_seconds":{"value":30,"source":"settings"},"allow_unconfirmed_cuts":{"value":false,"source":"settings"}}',
                $this->rows('SELECT settings_json FROM job_settings')[0]['settings_json'],
            );
        }
    }

    /** @return iterable<string, array{mixed, int}> */
    public static function bitrates(): iterable
    {
        yield 'kilobits' => ['448k', 448];
        yield 'capital and spaces' => [' 256K ', 256];
        yield 'megabits' => ['1.5M', 1500];
        yield 'bits' => ['384000', 384];
        yield 'number' => [640000, 640];
        yield 'blank matches the source' => ['', 0];
        yield 'unreadable matches the source' => ['loud', 0];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('bitrates')]
    public function testABitrateBecomesKbps(mixed $stored, int $kbps): void
    {
        self::assertSame($kbps, V238TaskOptionKeys::kbps($stored));
    }

    /** Run Task renames the options a browser remembered by the same table. */
    public function testTheBrowserRenamesByTheSameTable(): void
    {
        $script = (string) file_get_contents(__DIR__ . '/../../../../../../web/assets/js/app/task-picker.js');
        $start = strpos($script, 'const RENAMED_OPTION_KEYS = Object.freeze({');
        self::assertIsInt($start);
        $end = strpos($script, '});', $start);
        self::assertIsInt($end);
        preg_match_all('/^\s*([a-z_]+): "([a-z_]+)",$/m', substr($script, $start, $end - $start), $pairs, PREG_SET_ORDER);

        self::assertSame(V238TaskOptionKeys::RENAMES, array_column($pairs, 2, 1));
        self::assertStringContainsString('const SPLIT_TASK_KEY = "' . V238TaskOptionKeys::SPLIT_TASK . '";', $script);
    }

    /** Every new key is an option of some task, and no task still declares an old key. */
    public function testTheRenamesMatchTheCatalog(): void
    {
        $declared = [];
        foreach ((new TaskRegistry())->all() as $definition) {
            $declared += LaunchOptionSanitizer::fieldsByKey($definition);
        }
        foreach (V238TaskOptionKeys::RENAMES as $old => $new) {
            self::assertArrayHasKey($new, $declared, $old);
            self::assertArrayNotHasKey($old, $declared, $old);
        }
        self::assertArrayNotHasKey(V238TaskOptionKeys::FORCE, $declared);
        self::assertSame(TaskKeys::of(SplitMultiEpisodeFile::class), V238TaskOptionKeys::SPLIT_TASK);
    }
}
