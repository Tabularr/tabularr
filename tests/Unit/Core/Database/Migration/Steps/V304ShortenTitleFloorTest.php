<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\Migration\Steps\V304ShortenTitleFloor;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Tasks\User\Rename\ShortenFilenames;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * V304 gives every saved run of Shorten Long Paths for Windows that held the old default of
 * Fewest Characters Kept in the Title, 20, the new default of 12, keeps any number a person chose,
 * and leaves the show's and the folder's floors, another task's options, and a run that started.
 */
final class V304ShortenTitleFloorTest extends LibraryMutationDatabaseTest
{
    private const string TASK = V304ShortenTitleFloor::TASK_KEY;

    private const string OTHER_TASK = 'eb7dd9e5';

    public function testASavedRunThatHeldTheOldDefaultTakesTheNewOne(): void
    {
        $task = self::TASK;
        $other = self::OTHER_TASK;
        $this->exec("INSERT INTO task_presets (id, preset_name, task_key, options_json, uid) VALUES
            (1, 'Defaults', '{$task}', '{\"fewest_title_characters\":20,\"fewest_show_title_characters\":20,\"fewest_folder_title_characters\":20}', 'a'),
            (2, 'Chosen', '{$task}', '{\"fewest_title_characters\":15}', 'b'),
            (3, 'As text', '{$task}', '{\"fewest_title_characters\":\"20\",\"dry_run\":true}', 'c'),
            (4, 'Other', '{$other}', '{\"fewest_title_characters\":20}', 'd'),
            (5, 'Broken', '{$task}', '{\"fewest_title_characters\":', 'e'),
            (6, 'Without it', '{$task}', '{\"shorten_title_folder\":true}', 'f')");
        $this->exec("INSERT INTO schedules (id, schedule_name, task_key, options_json, next_due_at) VALUES
            (1, 'Nightly', '{$task}', '{\"fewest_title_characters\":20,\"dry_run\":true}', '2026-12-06 00:00:00')");
        $this->exec("INSERT INTO jobs (id, task_key, status, options_json) VALUES
            (1, '{$task}', 'queued', '{\"fewest_title_characters\":20}'),
            (2, '{$task}', 'completed', '{\"fewest_title_characters\":20}'),
            (3, '{$task}', 'running', '{\"fewest_title_characters\":20}')");
        $this->exec("INSERT INTO job_preset_snapshots (job_id, position, preset_name, task_key, options_json) VALUES
            (1, 0, 'Defaults', '{$task}', '{\"fewest_title_characters\":20}'),
            (2, 0, 'Defaults', '{$task}', '{\"fewest_title_characters\":20}')");
        $this->exec("INSERT INTO triggers (id, name, source, task_key) VALUES (1, 'Sonarr: Shorten Long Paths for Windows', 'sonarr', '{$task}')");
        $this->exec('INSERT INTO trigger_task_presets (trigger_id, position, preset_id) VALUES (1, 0, 1)');

        $this->applyTwice();

        self::assertSame(
            [
                '{"fewest_title_characters":12,"fewest_show_title_characters":20,"fewest_folder_title_characters":20}',
                '{"fewest_title_characters":15}',
                '{"fewest_title_characters":12,"dry_run":true}',
                '{"fewest_title_characters":20}',
                '{"fewest_title_characters":',
                '{"shorten_title_folder":true}',
            ],
            array_column($this->rows('SELECT options_json FROM task_presets ORDER BY id'), 'options_json'),
            'The old default takes the new one, and a chosen number, another task, and a row the step cannot read stay.',
        );
        self::assertSame('{"fewest_title_characters":12,"dry_run":true}', $this->rows('SELECT options_json FROM schedules')[0]['options_json']);
        self::assertSame(
            ['{"fewest_title_characters":12}', '{"fewest_title_characters":20}', '{"fewest_title_characters":20}'],
            array_column($this->rows('SELECT options_json FROM jobs ORDER BY id'), 'options_json'),
            'A run that started or finished keeps what it ran with.',
        );
        self::assertSame(
            ['{"fewest_title_characters":12}', '{"fewest_title_characters":20}'],
            array_column($this->rows('SELECT options_json FROM job_preset_snapshots ORDER BY job_id'), 'options_json'),
        );
        self::assertSame([['preset_id' => 1]], $this->rows('SELECT preset_id FROM trigger_task_presets'), 'the trigger runs the preset that now holds 12');
    }

    /**
     * A row the step does not change keeps every byte, as a person who edited it by hand wrote it,
     * because the step writes only a row whose options it changes.
     */
    public function testARowTheStepLeavesKeepsEveryByte(): void
    {
        $task = self::TASK;
        $handEdited = '{"fewest_title_characters": 15, "x": 1.0, "name": "caf\u00e9"}';
        $this->exec("INSERT INTO task_presets (id, preset_name, task_key, options_json, uid) VALUES (1, 'By hand', '{$task}', '" . $handEdited . "', 'a')");

        $this->applyTwice();

        self::assertSame($handEdited, $this->rows('SELECT options_json FROM task_presets')[0]['options_json']);
    }

    /** The step's numbers are the task's own defaults, so the step moves a stored value to what a new run takes. */
    public function testTheStepsDefaultsAreTheTasks(): void
    {
        self::assertSame(ShortenFilenames::DEFAULT_FEWEST_TITLE_CHARACTERS, V304ShortenTitleFloor::NEW_DEFAULT);
        self::assertSame(ShortenFilenames::OPTION_FEWEST_TITLE_CHARACTERS, V304ShortenTitleFloor::OPTION);
        self::assertSame(['fewest_title_characters' => 12, 'x' => 1], V304ShortenTitleFloor::options(self::TASK, ['fewest_title_characters' => 20, 'x' => 1]));
        self::assertSame(['fewest_title_characters' => 20], V304ShortenTitleFloor::options(self::OTHER_TASK, ['fewest_title_characters' => 20]));
    }

    private function applyTwice(): void
    {
        $step = new V304ShortenTitleFloor();
        self::assertSame([304, true], [$step->targetVersion(), $step->describe() !== '']);
        foreach ([1, 2] as $_) {
            self::assertSucceeded($step->apply($this->db, new SchemaDdlOperations($this->main, $this->logger), $this->logger));
        }
    }
}
