<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\Migration\Steps\V306AudioLanguagesKeepDefault;
use App\Core\Database\Migration\Steps\V324EnglishDefaultsKeepEnm;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Tasks\User\Audio\RemoveNonEnglishAudio;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * V306 takes `und` out of every saved run of Remove Audio in Other Languages that held the old
 * default of Audio Languages to Keep, keeps any list a person chose, and leaves another task's
 * options and a run that started.
 */
final class V306AudioLanguagesKeepDefaultTest extends LibraryMutationDatabaseTest
{
    private const string TASK = V306AudioLanguagesKeepDefault::TASK_KEY;

    /** Remove Subtitles in Other Languages, whose saved runs schema step 305 moved. */
    private const string OTHER_TASK = '5cf91dee';

    public function testASavedRunThatHeldTheOldDefaultTakesTheNewOne(): void
    {
        $task = self::TASK;
        $other = self::OTHER_TASK;
        $this->exec("INSERT INTO task_presets (id, preset_name, task_key, options_json, uid) VALUES
            (1, 'Defaults', '{$task}', '{\"languages_to_keep\":[\"en\",\"und\",\"mul\"],\"remove_untagged\":false}', 'a'),
            (2, 'Chosen', '{$task}', '{\"languages_to_keep\":[\"en\",\"und\"]}', 'b'),
            (3, 'Reordered', '{$task}', '{\"languages_to_keep\":[\"MUL\",\"en\",\"und\"]}', 'c'),
            (4, 'Other', '{$other}', '{\"languages_to_keep\":[\"en\",\"und\",\"mul\"]}', 'd'),
            (5, 'Broken', '{$task}', '{\"languages_to_keep\":', 'e'),
            (6, 'Without it', '{$task}', '{\"remove_untagged\":true}', 'f')");
        $this->exec("INSERT INTO schedules (id, schedule_name, task_key, options_json, next_due_at) VALUES
            (1, 'Nightly', '{$task}', '{\"languages_to_keep\":[\"en\",\"und\",\"mul\"],\"dry_run\":true}', '2026-12-06 00:00:00')");
        $this->exec("INSERT INTO jobs (id, task_key, status, options_json) VALUES
            (1, '{$task}', 'queued', '{\"languages_to_keep\":[\"en\",\"und\",\"mul\"]}'),
            (2, '{$task}', 'completed', '{\"languages_to_keep\":[\"en\",\"und\",\"mul\"]}'),
            (3, '{$task}', 'running', '{\"languages_to_keep\":[\"en\",\"und\",\"mul\"]}')");
        $this->exec("INSERT INTO job_preset_snapshots (job_id, position, preset_name, task_key, options_json) VALUES
            (1, 0, 'Defaults', '{$task}', '{\"languages_to_keep\":[\"en\",\"und\",\"mul\"]}'),
            (2, 0, 'Defaults', '{$task}', '{\"languages_to_keep\":[\"en\",\"und\",\"mul\"]}')");

        $this->applyTwice();

        self::assertSame(
            [
                '{"languages_to_keep":["en","mul"],"remove_untagged":false}',
                '{"languages_to_keep":["en","und"]}',
                '{"languages_to_keep":["en","mul"]}',
                '{"languages_to_keep":["en","und","mul"]}',
                '{"languages_to_keep":',
                '{"remove_untagged":true}',
            ],
            array_column($this->rows('SELECT options_json FROM task_presets ORDER BY id'), 'options_json'),
            'The old default takes the new one, and a chosen list, another task, and a row the step cannot read stay.',
        );
        self::assertSame('{"languages_to_keep":["en","mul"],"dry_run":true}', $this->rows('SELECT options_json FROM schedules')[0]['options_json']);
        self::assertSame(
            ['{"languages_to_keep":["en","mul"]}', '{"languages_to_keep":["en","und","mul"]}', '{"languages_to_keep":["en","und","mul"]}'],
            array_column($this->rows('SELECT options_json FROM jobs ORDER BY id'), 'options_json'),
            'A run that started or finished keeps what it ran with.',
        );
        self::assertSame(
            ['{"languages_to_keep":["en","mul"]}', '{"languages_to_keep":["en","und","mul"]}'],
            array_column($this->rows('SELECT options_json FROM job_preset_snapshots ORDER BY job_id'), 'options_json'),
        );
    }

    /**
     * A row the step does not change keeps every byte, as a person who edited it by hand wrote it,
     * because the step reads the row only to find the old default and writes only a row that held it.
     */
    public function testARowTheStepLeavesKeepsEveryByte(): void
    {
        $task = self::TASK;
        $handEdited = '{"languages_to_keep": ["de", "und"], "x": 1.0, "name": "caf\u00e9"}';
        $this->exec("INSERT INTO task_presets (id, preset_name, task_key, options_json, uid) VALUES (1, 'By hand', '{$task}', '" . $handEdited . "', 'a')");
        $this->exec("INSERT INTO jobs (id, task_key, status, options_json) VALUES (1, '{$task}', 'queued', '" . $handEdited . "')");

        $this->applyTwice();

        self::assertSame($handEdited, $this->rows('SELECT options_json FROM task_presets')[0]['options_json']);
        self::assertSame($handEdited, $this->rows('SELECT options_json FROM jobs')[0]['options_json']);
    }

    /**
     * The step's new list is the one schema step 324 reads as its old default, and 324 writes the
     * task's own default, so a stored list moves to what a new run takes.
     */
    public function testTheStepsNewDefaultIsTheTasks(): void
    {
        self::assertSame(V306AudioLanguagesKeepDefault::NEW_DEFAULT, V324EnglishDefaultsKeepEnm::DEFAULT_LISTS[self::TASK]['languages_to_keep']['old'], 'Schema step 324 moves the list this step wrote.');
        self::assertSame(RemoveNonEnglishAudio::DEFAULT_LANGUAGES_TO_KEEP, V324EnglishDefaultsKeepEnm::DEFAULT_LISTS[self::TASK]['languages_to_keep']['new']);
        self::assertNotContains('und', RemoveNonEnglishAudio::DEFAULT_LANGUAGES_TO_KEEP, 'Remove Undetermined Audio decides und before the list is read.');
        self::assertSame(['languages_to_keep' => ['en', 'mul'], 'x' => 1], V306AudioLanguagesKeepDefault::options(self::TASK, ['languages_to_keep' => ['en', 'und', 'mul'], 'x' => 1]));
        self::assertSame(['languages_to_keep' => ['en', 'und', 'mul']], V306AudioLanguagesKeepDefault::options(self::OTHER_TASK, ['languages_to_keep' => ['en', 'und', 'mul']]));
        self::assertSame(['languages_to_keep' => 'en,und,mul'], V306AudioLanguagesKeepDefault::options(self::TASK, ['languages_to_keep' => 'en,und,mul']), 'A list the panel never stores stays as it is.');
    }

    private function applyTwice(): void
    {
        $step = new V306AudioLanguagesKeepDefault();
        self::assertSame([306, true], [$step->targetVersion(), $step->describe() !== '']);
        foreach ([1, 2] as $_) {
            self::assertSucceeded($step->apply($this->db, new SchemaDdlOperations($this->main, $this->logger), $this->logger));
        }
    }
}
