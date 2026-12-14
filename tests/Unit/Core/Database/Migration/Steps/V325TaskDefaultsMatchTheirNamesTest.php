<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\Migration\Steps\V325TaskDefaultsMatchTheirNames;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Utils\RowCast;
use App\Tasks\Contracts\Task;
use App\Tasks\User\Check\CheckSubtitleLanguages;
use App\Tasks\User\Convert\CleanTrackTitles;
use App\Tasks\User\Rename\StripSpecialCharacters;
use App\Tasks\User\Subtitles\ConvertAssToSrt;
use App\Tasks\User\Subtitles\ConvertVttToSrt;
use App\Tasks\User\Subtitles\FixEmbeddedSubtitles;
use App\Tasks\User\Subtitles\FixSubtitleFiles;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * V325 keeps the extra work of every saved run of the seven tasks whose defaults turned off: a
 * preset or a stored run that leaves an option out takes the old default, a schedule or trigger
 * with no preset gets one, and a chosen value and another task stay.
 */
final class V325TaskDefaultsMatchTheirNamesTest extends LibraryMutationDatabaseTest
{
    /** Check Actual Subtitle Language. */
    private const string CHECK = '1a61c5be';

    /** Fix Subtitle Files. */
    private const string FIX = 'dca621c0';

    /** Remove Subtitles in Other Languages, which the step leaves alone. */
    private const string OTHER = '5cf91dee';

    public function testAPresetThatLeavesAnOptionOutTakesTheOldDefault(): void
    {
        $check = self::CHECK;
        $fix = self::FIX;
        $other = self::OTHER;
        $this->exec("INSERT INTO task_presets (id, preset_name, task_key, options_json, uid) VALUES
            (1, 'Old', '{$check}', '{\"languages\":[\"en\"]}', 'a'),
            (2, 'Off', '{$check}', '{\"backup_to_trash\":false}', 'b'),
            (3, 'Fix half', '{$fix}', '{\"clean_first\":false}', 'c'),
            (4, 'Other', '{$other}', '{\"keep_forced\":true}', 'd'),
            (5, 'Broken', '{$check}', '{\"languages\":', 'e'),
            (6, 'Empty', '{$check}', '[]', 'f')");
        $this->exec("INSERT INTO jobs (id, task_key, status, options_json) VALUES
            (1, '{$check}', 'queued', '{}'),
            (2, '{$check}', 'completed', '{}'),
            (3, '{$check}', 'running', '{}')");
        $this->exec("INSERT INTO job_preset_snapshots (job_id, position, preset_name, task_key, options_json) VALUES
            (1, 0, 'Old', '{$check}', '{}'),
            (2, 0, 'Old', '{$check}', '{}')");

        $this->applyTwice();

        self::assertSame(
            [
                '{"languages":["en"],"backup_to_trash":true}',
                '{"backup_to_trash":false}',
                '{"clean_first":false,"remove_advertisements":true}',
                '{"keep_forced":true}',
                '{"languages":',
                '{"backup_to_trash":true}',
            ],
            array_column($this->rows('SELECT options_json FROM task_presets ORDER BY id'), 'options_json'),
            'A left-out option takes the old default, and a held value, another task, and a row the step cannot read stay.',
        );
        self::assertSame(
            ['{"backup_to_trash":true}', '{"backup_to_trash":true}', '{"backup_to_trash":true}'],
            array_column($this->rows('SELECT options_json FROM jobs ORDER BY id'), 'options_json'),
            'A run that started or finished holds the option it ran with, so Retry and Run for Real repeat what it did.',
        );
        self::assertSame(
            ['{"backup_to_trash":true}', '{"backup_to_trash":true}'],
            array_column($this->rows('SELECT options_json FROM job_preset_snapshots ORDER BY job_id'), 'options_json'),
        );
    }

    /**
     * A run the queue claimed whose worker had not started when the update stopped the app goes
     * back to the queue after the restart, so it runs every file still, and it takes the old
     * default as a waiting run does.
     */
    public function testARunClaimedBeforeItsWorkerStartedTakesTheOldDefault(): void
    {
        $check = self::CHECK;
        $this->exec("INSERT INTO jobs (id, task_key, status, options_json) VALUES (1, '{$check}', 'starting', '{}')");
        $this->exec("INSERT INTO job_preset_snapshots (job_id, position, preset_name, task_key, options_json) VALUES (1, 0, 'Old', '{$check}', '{}')");

        $this->applyTwice();

        self::assertSame(['{"backup_to_trash":true}'], array_column($this->rows('SELECT options_json FROM jobs'), 'options_json'));
        self::assertSame(['{"backup_to_trash":true}'], array_column($this->rows('SELECT options_json FROM job_preset_snapshots'), 'options_json'));
    }

    /** A file written before the update holds its options as the stored rows did, so an import reads them as the step rewrote those. */
    public function testOptionsOfAnOlderFileTakeTheOldDefaultsTheyLeaveOut(): void
    {
        self::assertSame(
            ['languages' => ['en'], 'backup_to_trash' => true],
            V325TaskDefaultsMatchTheirNames::options(self::CHECK, ['languages' => ['en']]),
        );
        self::assertSame(
            ['clean_first' => false, 'remove_advertisements' => true],
            V325TaskDefaultsMatchTheirNames::options(self::FIX, ['clean_first' => false]),
            'A value the file holds stays.',
        );
        self::assertSame(['keep_forced' => true], V325TaskDefaultsMatchTheirNames::options(self::OTHER, ['keep_forced' => true]));
    }

    public function testAScheduleOrTriggerWithNoPresetGetsOneThatHoldsTheOldDefaults(): void
    {
        $fix = self::FIX;
        $check = self::CHECK;
        $other = self::OTHER;
        $this->exec("INSERT INTO task_presets (id, preset_name, task_key, options_json, uid) VALUES
            (1, 'Mine', '{$fix}', '{\"clean_first\":false,\"remove_advertisements\":false}', 'a'),
            (2, 'subtitle cleaning and advertisements', '{$fix}', '{\"clean_first\":true,\"remove_advertisements\":true}', 'b')");
        $this->exec("INSERT INTO schedules (id, schedule_name, kind, task_key, options_json, next_due_at) VALUES
            (1, 'Bare', 'user', '{$fix}', '{}', '2026-12-14 00:00:00'),
            (2, 'Preset', 'user', '{$fix}', '{}', '2026-12-14 00:00:00'),
            (3, 'Other', 'user', '{$other}', '{}', '2026-12-14 00:00:00'),
            (4, 'Check', 'user', '{$check}', '{}', '2026-12-14 00:00:00')");
        $this->exec('INSERT INTO schedule_task_presets (schedule_id, position, preset_id) VALUES (2, 0, 1)');
        $this->exec("INSERT INTO triggers (id, name, source, task_key, uid) VALUES
            (1, 'Sonarr: Fix Subtitle Files', 'sonarr', '{$fix}', 't1'),
            (2, 'Radarr: Remove', 'radarr', '{$other}', 't2')");

        $this->applyTwice();

        $made = $this->rows("SELECT id, preset_name, options_json, description FROM task_presets WHERE id > 2 ORDER BY id");
        self::assertSame(
            [
                [$check, 'Copy Flagged to Trash', '{"backup_to_trash":true}'],
                [$fix, 'Subtitle Cleaning and Advertisements (2)', '{"clean_first":true,"remove_advertisements":true}'],
            ],
            array_map(fn(array $row): array => [$this->taskOf(RowCast::int($row['id'] ?? null)), $row['preset_name'] ?? null, $row['options_json'] ?? null], $made),
            'One preset per task, named after its options with the first free name, holds the old defaults.',
        );
        self::assertSame(
            [
                'Copy Flagged to Trash is on, as it was by default in earlier versions of Tabularr. The schedules and triggers of this task that had no preset use this preset, so they keep doing what they did.',
                'Subtitle Cleaning and Advertisements are on, as they were by default in earlier versions of Tabularr. The schedules and triggers of this task that had no preset use this preset, so they keep doing what they did.',
            ],
            array_column($made, 'description'),
            'The description names the options the preset turns on, whatever free name the preset took.',
        );
        self::assertSame($made[0]['description'], V325TaskDefaultsMatchTheirNames::presetDescription($check));
        self::assertSame(
            [['1', '4'], ['2', '1'], ['4', '3']],
            array_map(static fn(array $row): array => [RowCast::string($row['schedule_id'] ?? null), RowCast::string($row['preset_id'] ?? null)], $this->rows('SELECT schedule_id, preset_id FROM schedule_task_presets ORDER BY schedule_id')),
            'A schedule with a preset keeps it, and a schedule of another task gets none.',
        );
        self::assertSame(
            [['1', '4']],
            array_map(static fn(array $row): array => [RowCast::string($row['trigger_id'] ?? null), RowCast::string($row['preset_id'] ?? null)], $this->rows('SELECT trigger_id, preset_id FROM trigger_task_presets')),
            'The Fix trigger shares its task\'s preset, and a trigger of another task gets none.',
        );
    }

    /** The step lists each task by its key, the options that turned off, and nothing else. */
    public function testTheStepsTasksAndOptionsAreTheOnesWhoseDefaultsTurnedOff(): void
    {
        $classes = [
            CheckSubtitleLanguages::class => ['backup_to_trash'],
            ConvertAssToSrt::class         => ['clean_subtitle_text'],
            ConvertVttToSrt::class         => ['clean_subtitle_text'],
            FixSubtitleFiles::class        => ['clean_first', 'remove_advertisements'],
            FixEmbeddedSubtitles::class    => ['clean_first', 'remove_advertisements'],
            CleanTrackTitles::class        => ['clean_container_title'],
            StripSpecialCharacters::class  => ['transliterate_accents'],
        ];
        $expected = [];
        foreach ($classes as $class => $options) {
            $task = (new \ReflectionClass($class))->getAttributes(Task::class)[0]->newInstance();
            $expected[$task->key] = array_fill_keys($options, true);
            foreach ($options as $option) {
                self::assertFalse($task->defaults[$option], $task->label . ' leaves ' . $option . ' off by default now, so the step keeps it on for what was saved.');
            }
        }
        self::assertSame($expected, V325TaskDefaultsMatchTheirNames::OLD_DEFAULTS);
        self::assertSame(array_keys($expected), array_keys(V325TaskDefaultsMatchTheirNames::PRESET_NAMES));
    }

    private function taskOf(int $presetId): string
    {
        return RowCast::string($this->rows("SELECT task_key FROM task_presets WHERE id = {$presetId}")[0]['task_key'] ?? null);
    }

    private function applyTwice(): void
    {
        $step = new V325TaskDefaultsMatchTheirNames();
        self::assertSame([325, true], [$step->targetVersion(), $step->describe() !== '']);
        foreach ([1, 2] as $_) {
            self::assertSucceeded($step->apply($this->db, new SchemaDdlOperations($this->main, $this->logger), $this->logger));
        }
    }
}
