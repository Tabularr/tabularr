<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\Migration\Steps\V324EnglishDefaultsKeepEnm;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleCleaningOptions;
use App\Tasks\Contracts\Task;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\User\Audio\RemoveNonEnglishAudio;
use App\Tasks\User\Subtitles\AddSrtTrackFromAssOrVtt;
use App\Tasks\User\Subtitles\CleanEmbeddedSubtitles;
use App\Tasks\User\Subtitles\CleanSubtitleFiles;
use App\Tasks\User\Subtitles\ConvertAssToSrt;
use App\Tasks\User\Subtitles\ConvertVttToSrt;
use App\Tasks\User\Subtitles\CoverBurnedInSubtitles;
use App\Tasks\User\Subtitles\EmbedSubtitles;
use App\Tasks\User\Subtitles\ExtractSubtitles;
use App\Tasks\User\Subtitles\FixEmbeddedSubtitles;
use App\Tasks\User\Subtitles\FixSubtitleFiles;
use App\Tasks\User\Subtitles\RemoveNonEnglishSubtitles;
use App\Tasks\User\Subtitles\TrimSubtitlesToVideoDuration;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * V324 adds `enm` beside `en` to every saved run that held an English default the step names, keeps
 * any list a person chose or that already holds `enm`, and leaves another task's options and a run
 * that started.
 */
final class V324EnglishDefaultsKeepEnmTest extends LibraryMutationDatabaseTest
{
    /** The keys of the tasks added after this step, Convert Image-Based Subtitles to SRT Files and to SRT Tracks. */
    private const array ADDED_AFTER_THE_STEP = ['e3d29fdc', 'fe2ebb3f'];

    /** Remove Subtitles in Other Languages. */
    private const string KEEP_TASK = '5cf91dee';

    /** Convert Embedded ASS to SRT, which holds a track list and a cleaning list. */
    private const string CONVERT_TASK = '5ae46524';

    /** Check Subtitle Languages, whose default the step leaves. */
    private const string OTHER_TASK = '1a61c5be';

    public function testASavedRunThatHeldAnOldDefaultTakesTheNewOne(): void
    {
        $keep = self::KEEP_TASK;
        $convert = self::CONVERT_TASK;
        $other = self::OTHER_TASK;
        $this->exec("INSERT INTO task_presets (id, preset_name, task_key, options_json, uid) VALUES
            (1, 'Defaults', '{$keep}', '{\"languages_to_keep\":[\"en\",\"mul\"],\"remove_untagged\":false}', 'a'),
            (2, 'Chosen', '{$keep}', '{\"languages_to_keep\":[\"en\",\"de\"]}', 'b'),
            (3, 'Reordered', '{$keep}', '{\"languages_to_keep\":[\"MUL\",\"en\"]}', 'c'),
            (4, 'Has it', '{$keep}', '{\"languages_to_keep\":[\"enm\",\"en\",\"mul\"]}', 'd'),
            (5, 'Other', '{$other}', '{\"languages\":[\"en\",\"und\"]}', 'e'),
            (6, 'Broken', '{$keep}', '{\"languages_to_keep\":', 'f'),
            (7, 'Both', '{$convert}', '{\"languages\":[\"en\"],\"cleaning_languages\":[\"und\",\"en\"]}', 'g'),
            (8, 'One', '{$convert}', '{\"languages\":[\"en\",\"ja\"],\"cleaning_languages\":[\"en\",\"und\"]}', 'h')");
        $this->exec("INSERT INTO schedules (id, schedule_name, task_key, options_json, next_due_at) VALUES
            (1, 'Nightly', '{$keep}', '{\"languages_to_keep\":[\"en\",\"mul\"],\"dry_run\":true}', '2026-12-14 00:00:00')");
        $this->exec("INSERT INTO jobs (id, task_key, status, options_json) VALUES
            (1, '{$keep}', 'queued', '{\"languages_to_keep\":[\"en\",\"mul\"]}'),
            (2, '{$keep}', 'completed', '{\"languages_to_keep\":[\"en\",\"mul\"]}'),
            (3, '{$keep}', 'running', '{\"languages_to_keep\":[\"en\",\"mul\"]}')");
        $this->exec("INSERT INTO job_preset_snapshots (job_id, position, preset_name, task_key, options_json) VALUES
            (1, 0, 'Defaults', '{$keep}', '{\"languages_to_keep\":[\"en\",\"mul\"]}'),
            (2, 0, 'Defaults', '{$keep}', '{\"languages_to_keep\":[\"en\",\"mul\"]}')");

        $this->applyTwice();

        self::assertSame(
            [
                '{"languages_to_keep":["en","enm","mul"],"remove_untagged":false}',
                '{"languages_to_keep":["en","de"]}',
                '{"languages_to_keep":["en","enm","mul"]}',
                '{"languages_to_keep":["enm","en","mul"]}',
                '{"languages":["en","und"]}',
                '{"languages_to_keep":',
                '{"languages":["en","enm"],"cleaning_languages":["en","enm","und"]}',
                '{"languages":["en","ja"],"cleaning_languages":["en","enm","und"]}',
            ],
            array_column($this->rows('SELECT options_json FROM task_presets ORDER BY id'), 'options_json'),
            'An old default takes the new one, and a chosen list, a list that holds enm, another task, and a row the step cannot read stay.',
        );
        self::assertSame('{"languages_to_keep":["en","enm","mul"],"dry_run":true}', $this->rows('SELECT options_json FROM schedules')[0]['options_json']);
        self::assertSame(
            ['{"languages_to_keep":["en","enm","mul"]}', '{"languages_to_keep":["en","mul"]}', '{"languages_to_keep":["en","mul"]}'],
            array_column($this->rows('SELECT options_json FROM jobs ORDER BY id'), 'options_json'),
            'A run that started or finished keeps what it ran with.',
        );
        self::assertSame(
            ['{"languages_to_keep":["en","enm","mul"]}', '{"languages_to_keep":["en","mul"]}'],
            array_column($this->rows('SELECT options_json FROM job_preset_snapshots ORDER BY job_id'), 'options_json'),
        );
    }

    /** A row the step does not change keeps every byte, as a person who edited it by hand wrote it. */
    public function testARowTheStepLeavesKeepsEveryByte(): void
    {
        $task = self::KEEP_TASK;
        $handEdited = '{"languages_to_keep": ["de", "mul"], "x": 1.0, "name": "café"}';
        $this->exec("INSERT INTO task_presets (id, preset_name, task_key, options_json, uid) VALUES (1, 'By hand', '{$task}', '" . $handEdited . "', 'a')");

        $this->applyTwice();

        self::assertSame($handEdited, $this->rows('SELECT options_json FROM task_presets')[0]['options_json']);
    }

    /**
     * Each new list is the task's own default, so a stored list moves to what a new run takes, and
     * every task the step names is the task its key names.
     */
    public function testEachNewListIsTheTasksDefault(): void
    {
        $defaults = [
            RemoveNonEnglishSubtitles::class    => ['languages_to_keep' => RemoveNonEnglishSubtitles::DEFAULT_LANGUAGES_TO_KEEP],
            RemoveNonEnglishAudio::class        => ['languages_to_keep' => RemoveNonEnglishAudio::DEFAULT_LANGUAGES_TO_KEEP],
            ConvertAssToSrt::class              => ['languages' => ConvertAssToSrt::DEFAULT_LANGUAGES, 'cleaning_languages' => SubtitleCleaningOptions::DEFAULT_LANGUAGES],
            ConvertVttToSrt::class              => ['languages' => ConvertVttToSrt::DEFAULT_LANGUAGES, 'cleaning_languages' => SubtitleCleaningOptions::DEFAULT_LANGUAGES],
            ExtractSubtitles::class             => ['languages' => ExtractSubtitles::DEFAULT_LANGUAGES, 'cleaning_languages' => SubtitleCleaningOptions::DEFAULT_LANGUAGES],
            TrimSubtitlesToVideoDuration::class => ['languages' => TrimSubtitlesToVideoDuration::DEFAULT_LANGUAGES],
            CleanEmbeddedSubtitles::class       => ['cleaning_languages' => SubtitleCleaningOptions::DEFAULT_LANGUAGES],
            CleanSubtitleFiles::class           => ['cleaning_languages' => SubtitleCleaningOptions::DEFAULT_LANGUAGES],
            EmbedSubtitles::class               => ['cleaning_languages' => SubtitleCleaningOptions::DEFAULT_LANGUAGES],
            FixSubtitleFiles::class             => ['cleaning_languages' => SubtitleCleaningOptions::DEFAULT_LANGUAGES],
            FixEmbeddedSubtitles::class         => ['cleaning_languages' => SubtitleCleaningOptions::DEFAULT_LANGUAGES],
            CoverBurnedInSubtitles::class       => ['cleaning_languages' => SubtitleCleaningOptions::DEFAULT_LANGUAGES],
            AddSrtTrackFromAssOrVtt::class      => ['languages' => ConvertAssToSrt::DEFAULT_LANGUAGES, 'cleaning_languages' => SubtitleCleaningOptions::DEFAULT_LANGUAGES],
        ];
        $named = [];
        foreach ($defaults as $class => $options) {
            $task = (new \ReflectionClass($class))->getAttributes(Task::class)[0]->newInstance();
            $named[$task->key] = array_map(static fn(array $list): array => $list['new'], V324EnglishDefaultsKeepEnm::DEFAULT_LISTS[$task->key] ?? []);
            self::assertSame($options, $named[$task->key], $class);
            foreach (array_keys($options) as $option) {
                self::assertSame($options[$option], $task->defaults[$option] ?? null, $class . ' declares the list as its default of ' . $option);
            }
        }
        self::assertSame(array_keys(V324EnglishDefaultsKeepEnm::DEFAULT_LISTS), array_keys($named));
        self::assertSame(['languages_to_keep' => ['en', 'enm', 'mul'], 'x' => 1], V324EnglishDefaultsKeepEnm::options(self::KEEP_TASK, ['languages_to_keep' => ['en', 'mul'], 'x' => 1]));
        self::assertSame(['languages_to_keep' => 'en,mul'], V324EnglishDefaultsKeepEnm::options(self::KEEP_TASK, ['languages_to_keep' => 'en,mul']), 'A list the panel never stores stays as it is.');
    }

    /**
     * Every task whose default of an option is one of the new lists is a task the step names with
     * that option, so no saved run of a task that shares a default, such as Fix Embedded Subtitles
     * with Fix Subtitle Files, keeps an old list that leaves `enm` out where a new run lists it.
     */
    public function testEveryTaskThatDefaultsToANewListIsNamed(): void
    {
        $newLists = [];
        foreach (V324EnglishDefaultsKeepEnm::DEFAULT_LISTS as $options) {
            foreach ($options as $lists) {
                $newLists[] = $lists['new'];
            }
        }
        $missing = [];
        foreach ((new TaskRegistry())->all() as $definition) {
            // A task added after this step had no saved run for the step to change.
            if (in_array($definition->getKey(), self::ADDED_AFTER_THE_STEP, true)) {
                continue;
            }
            // A default that became an English list after this step declares the default it had,
            // which saved runs keep, so this step had no list of it to change.
            $later = [];
            foreach ($definition->getDeclaredOptionsSchema() as $field) {
                if (is_array($field) && is_string($field['key'] ?? null) && ($field['earlier_defaults'] ?? []) !== []) {
                    $later[] = $field['key'];
                }
            }
            foreach ($definition->getDefaultOptions() as $option => $default) {
                if (in_array($option, $later, true)) {
                    continue;
                }
                if (in_array($default, $newLists, true) && (V324EnglishDefaultsKeepEnm::DEFAULT_LISTS[$definition->getKey()][$option]['new'] ?? null) !== $default) {
                    $missing[] = $definition->getKey() . ' ' . $option;
                }
            }
        }

        self::assertSame([], $missing);
    }

    private function applyTwice(): void
    {
        $step = new V324EnglishDefaultsKeepEnm();
        self::assertSame([324, true], [$step->targetVersion(), $step->describe() !== '']);
        foreach ([1, 2] as $_) {
            self::assertSucceeded($step->apply($this->db, new SchemaDdlOperations($this->main, $this->logger), $this->logger));
        }
    }
}
