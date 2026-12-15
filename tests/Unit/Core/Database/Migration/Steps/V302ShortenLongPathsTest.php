<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\Migration\Steps\V302ShortenLongPaths;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Tasks\Execution\TaskRegistry;
use Tests\Support\BeforeTitleHistory;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * V302 renames what Tabularr named after Shorten Long Filenames and nothing a person named, drops
 * the options that counted words so each run takes the default that counts characters, and adds
 * the records of what the task shortened.
 */
final class V302ShortenLongPathsTest extends LibraryMutationDatabaseTest
{
    private const string TASK = V302ShortenLongPaths::TASK_KEY;

    private const string OTHER_TASK = 'eb7dd9e5';

    public function testThePresetsSchedulesAndTriggersTheAppNamedTakeTheNewLabel(): void
    {
        foreach ([
            [self::TASK, 'Default - Shorten Long Filenames'],
            [self::TASK, 'Schedule - Shorten Long Filenames - 20261201-101500'],
            [self::TASK, 'Shorten Long Filenames, every night'],
            [self::TASK, 'Schedule - Shorten Long Filenames - 20261201-111500'],
            [self::TASK, 'Schedule - Shorten Long Paths for Windows - 20261201-111500'],
            [self::OTHER_TASK, 'Default - Shorten Long Filenames'],
        ] as $i => [$key, $name]) {
            $this->exec(sprintf("INSERT INTO task_presets (preset_name, task_key, uid) VALUES ('%s', '%s', 'u%d')", $name, $key, $i));
        }
        foreach ([[self::TASK, 'Sonarr: Shorten Long Filenames'], [self::TASK, 'Sonarr: Shorten Long Filenames 2'], [self::TASK, 'Sonarr: Shorten Long Filenames today'], [self::TASK, 'My shortener']] as [$key, $name]) {
            $this->exec(sprintf("INSERT INTO triggers (name, source, task_key) VALUES ('%s', 'sonarr', '%s')", $name, $key));
        }
        $this->exec("INSERT INTO schedules (schedule_name, kind, system_key, task_key, next_due_at) VALUES
            ('Shorten Long Filenames', 'system', 'shorten', '" . self::TASK . "', '2026-12-06 00:00:00'),
            ('Shorten Long Filenames', 'user', NULL, '" . self::TASK . "', '2026-12-06 00:00:00')");

        $this->applyTwice();

        self::assertSame(
            [
                'Default - Shorten Long Paths for Windows',
                'Schedule - Shorten Long Paths for Windows - 20261201-101500',
                'Shorten Long Filenames, every night',
                'Schedule - Shorten Long Filenames - 20261201-111500',
                'Schedule - Shorten Long Paths for Windows - 20261201-111500',
                'Default - Shorten Long Filenames',
            ],
            array_column($this->rows('SELECT preset_name FROM task_presets ORDER BY id'), 'preset_name'),
            'A preset whose new name its task already has keeps its name, and another task\'s preset keeps its own.',
        );
        self::assertSame(
            ['Sonarr: Shorten Long Paths for Windows', 'Sonarr: Shorten Long Paths for Windows 2', 'Sonarr: Shorten Long Filenames today', 'My shortener'],
            array_column($this->rows('SELECT name FROM triggers ORDER BY id'), 'name'),
        );
        self::assertSame(
            ['Shorten Long Paths for Windows', 'Shorten Long Filenames'],
            array_column($this->rows('SELECT schedule_name FROM schedules ORDER BY id'), 'schedule_name'),
            'Only the system schedule is named after the task; a schedule a person named keeps its name.',
        );
    }

    /** A stored word count is removed from every place the task's options are kept, so the run takes the default in characters. */
    public function testTheOptionsThatCountedWordsAreDroppedEverywhere(): void
    {
        $task = self::TASK;
        $other = self::OTHER_TASK;
        $this->exec("INSERT INTO task_presets (id, preset_name, task_key, options_json, uid) VALUES
            (1, 'Mine', '{$task}', '{\"fewest_title_words\":2,\"fewest_show_title_words\":1,\"shorten_show_title\":true}', 'a'),
            (2, 'Words only', '{$task}', '{\"fewest_title_words\":4}', 'b'),
            (3, 'Other', '{$other}', '{\"fewest_title_words\":4}', 'c'),
            (4, 'Broken', '{$task}', '{\"fewest_title_words\":', 'd')");
        $this->exec("INSERT INTO schedules (id, schedule_name, task_key, options_json, next_due_at) VALUES
            (1, 'Nightly', '{$task}', '{\"fewest_show_title_words\":2,\"dry_run\":true}', '2026-12-06 00:00:00')");
        $this->exec("INSERT INTO jobs (id, task_key, options_json) VALUES
            (1, '{$task}', '{\"fewest_title_words\":3}'),
            (2, '{$other}', '{\"fewest_title_words\":3}')");
        $this->exec("INSERT INTO job_preset_snapshots (job_id, position, preset_name, task_key, options_json) VALUES
            (1, 0, 'Mine', '{$task}', '{\"fewest_title_words\":2,\"dry_run\":false}')");
        $this->exec("INSERT INTO job_settings (job_id, settings_json) VALUES
            (1, '{\"fewest_title_words\":{\"value\":3,\"source\":\"settings\"},\"dry_run\":{\"value\":false,\"source\":\"settings\"}}'),
            (2, '{\"fewest_title_words\":{\"value\":3,\"source\":\"settings\"}}')");

        $this->applyTwice();

        self::assertSame(
            ['{"shorten_show_title":true}', '{}', '{"fewest_title_words":4}', '{"fewest_title_words":'],
            array_column($this->rows('SELECT options_json FROM task_presets ORDER BY id'), 'options_json'),
        );
        self::assertSame('{"dry_run":true}', $this->rows('SELECT options_json FROM schedules')[0]['options_json']);
        self::assertSame(['{}', '{"fewest_title_words":3}'], array_column($this->rows('SELECT options_json FROM jobs ORDER BY id'), 'options_json'));
        self::assertSame('{"dry_run":false}', $this->rows('SELECT options_json FROM job_preset_snapshots')[0]['options_json']);
        self::assertSame(
            ['{"dry_run":{"value":false,"source":"settings"}}', '{"fewest_title_words":{"value":3,"source":"settings"}}'],
            array_column($this->rows('SELECT settings_json FROM job_settings ORDER BY job_id'), 'settings_json'),
        );
    }

    /** A database from before the step gains the reason a folder name is kept and the record of shortened names. */
    public function testTheReasonAndTheRecordOfShortenedNamesAreAdded(): void
    {
        $this->exec('DROP TABLE media_file_shortened_names');
        BeforeTitleHistory::main($this->db);
        $this->exec('ALTER TABLE media_title_folder_choices DROP COLUMN reason');

        $this->applyTwice();

        self::assertContains('reason', array_column($this->rows('PRAGMA table_info(media_title_folder_choices)'), 'name'));
        self::assertSame(
            ['file_path', 'shortened_from', 'shortened_at'],
            array_column($this->rows('PRAGMA table_info(media_file_shortened_names)'), 'name'),
        );
    }

    /** The new label is the task's label now, and an imported file's word counts are dropped for that task alone. */
    /**
     * A row the step does not change keeps every byte, as a person who edited it by hand wrote it,
     * because the step writes only a row whose options it changes.
     */
    public function testARowTheStepLeavesKeepsEveryByte(): void
    {
        $task = self::TASK;
        $handEdited = '{"nested": {"fewest_title_words": 3}, "x": 1.0, "name": "caf\u00e9"}';
        $this->exec("INSERT INTO task_presets (id, preset_name, task_key, options_json, uid) VALUES (1, 'By hand', '{$task}', '" . $handEdited . "', 'a')");

        $this->applyTwice();

        self::assertSame($handEdited, $this->rows('SELECT options_json FROM task_presets')[0]['options_json']);
    }

    public function testTheNewLabelIsTheTasksLabel(): void
    {
        foreach (V302ShortenLongPaths::LABELS as $key => [, $new]) {
            self::assertSame($new, (new TaskRegistry())->get($key)?->getLabel(), $key);
        }
        self::assertSame(['dry_run' => true], V302ShortenLongPaths::options(self::TASK, ['fewest_title_words' => 2, 'dry_run' => true]));
        self::assertSame(['fewest_title_words' => 2], V302ShortenLongPaths::options(self::OTHER_TASK, ['fewest_title_words' => 2]));
    }

    private function applyTwice(): void
    {
        $step = new V302ShortenLongPaths();
        self::assertSame([302, true], [$step->targetVersion(), $step->describe() !== '']);
        foreach ([1, 2] as $_) {
            self::assertSucceeded($step->apply($this->db, new SchemaDdlOperations($this->main, $this->logger), $this->logger));
        }
    }
}
