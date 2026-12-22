<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\Migration\RuntimeSteps\R65TaskCatalogHandles;
use App\Core\Database\Migration\Steps\V254TaskCatalogNames;
use App\Core\Database\Migration\Steps\V271LockTaskNames;
use App\Core\Database\Migration\Steps\V302ShortenLongPaths;
use App\Core\Database\Migration\Steps\V310EpisodeOrderGroupRules;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Utils\Cast;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\TaskRegistry;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * V254 renames what the app named after the renamed tasks and nothing a person named, and
 * splits each stored row of Add Locking Tags by the kinds of tag it asked for.
 */
final class V254TaskCatalogNamesTest extends LibraryMutationDatabaseTest
{
    private const string GROUPS = V254TaskCatalogNames::RELEASE_GROUPS;
    private const string SERVICES = V254TaskCatalogNames::STREAMING_SERVICES;

    /** The tasks of the step's table that were renamed again later, by key, with the name they have now. */
    private const array RENAMED_AGAIN = [
        '09d9afa7' => 'Export Table View as CSV',
        '5ae46524' => 'Convert ASS Subtitles to SRT Tracks',
        '4f522198' => 'Convert VTT Subtitles to SRT Tracks',
    ];

    public function testTheNamesTheAppGaveFollowTheLabels(): void
    {
        $this->exec("INSERT INTO schedules (schedule_name, kind, system_key, task_key, next_due_at) VALUES
            ('Sync Recent Changes', 'system', 'recent-changes', '8f33f57a', '2026-11-25 00:00:00'),
            ('File Cleanup', 'user', NULL, 'aa11a5b7', '2026-11-25 00:00:00'),
            ('My File Cleanup', 'system', 'file-cleanup', 'aa11a5b7', '2026-11-25 00:00:00')");
        $this->exec("INSERT INTO triggers (name, source, task_key, uid) VALUES
            ('Sonarr: Sync Title Folder Name', 'sonarr', '79c42c09', 'a1'), ('Sync Title Folder Name, mine', 'sonarr', '79c42c09', 'a2')");
        foreach ([['a3596770', 'Default - Sync MediaInfo'], ['0dd0c39e', 'Schedule - Split Multi-Episode File - 20260101-000000'],
            ['5cf91dee', 'Default - Remove Non-English Subtitles'], ['5cf91dee', 'Default - Remove Subtitles in Other Languages'], ['5cf91dee', 'English only'],
            ['180674e4', 'Default - Shorten Filenames']] as $i => [$key, $name]) {
            $this->exec(sprintf("INSERT INTO task_presets (preset_name, task_key, uid) VALUES ('%s', '%s', 'u%d')", $name, $key, $i));
        }

        $this->applyTwice();

        self::assertSame(['Get Recent Changes from Managers and Servers', 'File Cleanup', 'My File Cleanup'], $this->column('SELECT schedule_name AS v FROM schedules ORDER BY id'));
        self::assertSame(['Sonarr: Rename Title Folders to Match Media Manager', 'Sync Title Folder Name, mine'], $this->column('SELECT name AS v FROM triggers ORDER BY id'));
        self::assertSame(
            ['Default - Read Missing MediaInfo', 'Schedule - Split Multi-Episode Files - 20260101-000000', 'Default - Remove Non-English Subtitles', 'Default - Remove Subtitles in Other Languages', 'English only',
                'Default - Shorten Long Filenames'],
            $this->column('SELECT preset_name AS v FROM task_presets ORDER BY id'),
            'A preset whose new name its task already has keeps the old one.',
        );
    }

    public function testATagPresetOfBothKindsHasATwinAndOneOfStreamingServicesMoves(): void
    {
        $this->preset(1, 'Both', ['release_groups' => ['-grp'], 'streaming_platforms' => ['nf'], 'opt_out_tag' => 'skip', 'add_release_group_tags' => true, 'remove_duplicate_release_group_tags' => false]);
        $this->preset(2, 'Services', ['release_groups' => ['-grp'], 'streaming_platforms' => ['nf'], 'add_release_group_tags' => false]);
        $this->preset(3, 'Groups', ['release_groups' => ['-grp'], 'streaming_platforms' => ['nf'], 'add_platform_tags' => false]);
        $this->preset(4, 'Default - Add Locking Tags', ['skip_processed' => false]);

        $this->applyTwice();

        self::assertSame([
            ['Both', self::GROUPS, '{"release_groups":["-grp"],"opt_out_tag":"skip","remove_duplicate_release_group_tags":false}'],
            ['Services', self::SERVICES, '{"streaming_services":["nf"]}'],
            ['Groups', self::GROUPS, '{"release_groups":["-grp"]}'],
            ['Default - Add Release Group Tags', self::GROUPS, '{"skip_processed":false}'],
            ['Both', self::SERVICES, '{"streaming_services":["nf"],"opt_out_tag":"skip"}'],
        ], array_map(static fn(array $row): array => array_values($row), $this->rows('SELECT preset_name, task_key, options_json FROM task_presets ORDER BY id')));
    }

    public function testAScheduleAndATriggerOfBothKindsBecomeOneOfEach(): void
    {
        $this->preset(1, 'Both', ['release_groups' => ['-grp'], 'streaming_platforms' => ['nf']]);
        $this->exec("INSERT INTO schedules (id, schedule_name, kind, task_key, options_json, enabled, next_due_at, last_job_id) VALUES
            (1, 'Weekly tags', 'user', '" . self::GROUPS . "', '{}', 1, '2026-11-25 00:00:00', 9),
            (2, 'Own options', 'user', '" . self::GROUPS . "', '{\"release_groups\":[\"-a\"],\"streaming_platforms\":[\"amzn\"]}', 0, '2026-11-25 00:00:00', NULL)");
        $this->exec('INSERT INTO schedule_task_presets (schedule_id, position, preset_id) VALUES (1, 0, 1)');
        $this->exec("INSERT INTO triggers (id, name, source, task_key, is_enabled, uid, retired_hook_path) VALUES (5, 'Sonarr: Add Locking Tags', 'sonarr', '" . self::GROUPS . "', 1, 'old', '/hooks/triggers/5')");
        $this->exec('INSERT INTO trigger_task_presets (trigger_id, position, preset_id) VALUES (5, 0, 1)');

        $this->applyTwice();

        self::assertSame([
            [1, 'Weekly tags', self::GROUPS, '{}', 1, 9],
            [2, 'Own options', self::GROUPS, '{"release_groups":["-a"]}', 0, null],
            [3, 'Weekly tags (Streaming Services)', self::SERVICES, '{}', 1, null],
            [4, 'Own options (Streaming Services)', self::SERVICES, '{"streaming_services":["amzn"]}', 0, null],
        ], array_map(static fn(array $row): array => array_values($row), $this->rows('SELECT id, schedule_name, task_key, options_json, enabled, last_job_id FROM schedules ORDER BY id')));
        self::assertSame([[1, 1], [3, 2]], array_map(static fn(array $row): array => array_values($row), $this->rows('SELECT schedule_id, preset_id FROM schedule_task_presets ORDER BY schedule_id')));

        $triggers = $this->rows('SELECT id, name, task_key, is_enabled, uid, retired_hook_path FROM triggers ORDER BY id');
        self::assertSame([5, 'Sonarr: Add Release Group Tags', self::GROUPS, 1, 'old', '/hooks/triggers/5'], array_values($triggers[0]));
        self::assertSame(['Sonarr: Add Streaming Service Tags', self::SERVICES, 0, null], [$triggers[1]['name'], $triggers[1]['task_key'], $triggers[1]['is_enabled'], $triggers[1]['retired_hook_path']]);
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', \App\Core\Utils\Cast::toString($triggers[1]['uid']), 'The twin trigger has a URL of its own.');
        self::assertSame([[5, 1], [\App\Core\Utils\Cast::toInt($triggers[1]['id']), 2]], array_map(static fn(array $row): array => array_values($row), $this->rows('SELECT trigger_id, preset_id FROM trigger_task_presets ORDER BY trigger_id')));
    }

    /**
     * A run refuses a preset of another task, so after the split every schedule and trigger is
     * linked only to presets of its own task. A schedule that tagged release groups from one
     * preset and streaming services from another keeps the first and its twin takes the second,
     * and an option both halves read, such as the opt-out tag, goes with both: the half that
     * loses the preset is linked to a preset of its own task that holds those options.
     */
    public function testEveryScheduleAndTriggerIsLinkedOnlyToPresetsOfItsOwnTask(): void
    {
        $this->preset(1, 'Groups', ['release_groups' => ['-grp'], 'opt_out_tag' => 'skip']);
        $this->preset(2, 'Services', ['streaming_platforms' => ['nf']]);
        $this->preset(3, 'Extensions', ['include_extensions' => ['mkv']]);
        $this->exec("INSERT INTO schedules (id, schedule_name, kind, task_key, options_json, enabled, next_due_at) VALUES
            (1, 'Two presets', 'user', '" . self::GROUPS . "', '{}', 1, '2026-11-25 00:00:00'),
            (2, 'Own services', 'user', '" . self::GROUPS . "', '{\"streaming_platforms\":[\"amzn\"]}', 1, '2026-11-25 00:00:00')");
        $this->exec('INSERT INTO schedule_task_presets (schedule_id, position, preset_id) VALUES (1, 0, 1), (1, 1, 2), (1, 2, 3), (2, 0, 3)');
        $this->exec("INSERT INTO triggers (id, name, source, task_key, is_enabled, uid) VALUES (5, 'On import', 'sonarr', '" . self::GROUPS . "', 1, 'old')");
        $this->exec('INSERT INTO trigger_task_presets (trigger_id, position, preset_id) VALUES (5, 0, 2), (5, 1, 1)');

        $this->applyTwice();

        $scheduleLinks = $this->rows('SELECT s.schedule_name AS owner, s.task_key AS task, p.task_key AS preset_task, p.preset_name AS preset, p.options_json AS options
            FROM schedule_task_presets l JOIN schedules s ON s.id = l.schedule_id JOIN task_presets p ON p.id = l.preset_id ORDER BY s.id, l.position');
        $triggerLinks = $this->rows('SELECT s.name AS owner, s.task_key AS task, p.task_key AS preset_task, p.preset_name AS preset, p.options_json AS options
            FROM trigger_task_presets l JOIN triggers s ON s.id = l.trigger_id JOIN task_presets p ON p.id = l.preset_id ORDER BY s.id, l.position');
        foreach ([...$scheduleLinks, ...$triggerLinks] as $link) {
            self::assertSame($link['task'], $link['preset_task'], sprintf('"%s" is linked to the preset "%s" of another task.', Cast::toString($link['owner']), Cast::toString($link['preset'])));
        }
        $told = static function (array $rows): array {
            $lines = [];
            foreach ($rows as $row) {
                $row = Cast::toStringKeyedArray($row);
                $lines[] = [$row['owner'] ?? null, $row['preset'] ?? null, $row['options'] ?? null];
            }

            return $lines;
        };
        self::assertSame([
            ['Two presets', 'Groups', '{"release_groups":["-grp"],"opt_out_tag":"skip"}'],
            ['Two presets', 'Extensions', '{"include_extensions":["mkv"]}'],
            ['Own services', 'Extensions', '{"include_extensions":["mkv"]}'],
            ['Two presets (Streaming Services)', 'Groups', '{"opt_out_tag":"skip"}'],
            ['Two presets (Streaming Services)', 'Services', '{"streaming_services":["nf"]}'],
            ['Two presets (Streaming Services)', 'Extensions', '{"include_extensions":["mkv"]}'],
        ], $told($scheduleLinks));
        self::assertSame([self::GROUPS, self::SERVICES, self::SERVICES], array_column($this->rows('SELECT task_key FROM schedules ORDER BY id'), 'task_key'));
        self::assertSame([
            ['On import', 'Groups', '{"release_groups":["-grp"],"opt_out_tag":"skip"}'],
            ['On import (Streaming Services)', 'Services', '{"streaming_services":["nf"]}'],
            ['On import (Streaming Services)', 'Groups', '{"opt_out_tag":"skip"}'],
        ], $told($triggerLinks));
    }

    /**
     * A run reads the options of its first preset under its own, so a schedule or trigger whose
     * first preset, or whose own options, switched Add Release Group Tags off only removed
     * duplicate tags. Add Release Group Tags has no such switch and always adds the tags, so each
     * such row that stays under it is turned off with a sentence that says why, and one that was
     * off already gets the sentence too. A row that moves whole to Add Streaming Service Tags,
     * and one whose first preset adds release group tags, keeps running.
     */
    public function testAScheduleOrTriggerThatAddedNoReleaseGroupTagsIsTurnedOffWithItsReason(): void
    {
        $this->preset(1, 'Dedupe only', ['release_groups' => ['-grp'], 'add_release_group_tags' => false]);
        $this->preset(2, 'Both off', ['release_groups' => ['-grp'], 'streaming_platforms' => ['nf'], 'add_release_group_tags' => false, 'add_platform_tags' => false]);
        $this->preset(3, 'Groups', ['release_groups' => ['-grp'], 'add_release_group_tags' => true]);
        $this->preset(4, 'Services only', ['release_groups' => ['-grp'], 'streaming_platforms' => ['nf'], 'add_release_group_tags' => false]);
        $this->exec("INSERT INTO schedules (id, schedule_name, kind, task_key, options_json, enabled, next_due_at) VALUES
            (1, 'Dedupe weekly', 'user', '" . self::GROUPS . "', '{}', 1, '2026-11-25 00:00:00'),
            (2, 'Both off, paused', 'user', '" . self::GROUPS . "', '{}', 0, '2026-11-25 00:00:00'),
            (3, 'Own switch', 'user', '" . self::GROUPS . "', '{\"release_groups\":[\"-a\"],\"add_release_group_tags\":\"false\"}', 1, '2026-11-25 00:00:00'),
            (4, 'Tags first', 'user', '" . self::GROUPS . "', '{}', 1, '2026-11-25 00:00:00'),
            (5, 'Own switch on', 'user', '" . self::GROUPS . "', '{\"add_release_group_tags\":true}', 1, '2026-11-25 00:00:00'),
            (6, 'Services weekly', 'user', '" . self::GROUPS . "', '{}', 1, '2026-11-25 00:00:00')");
        $this->exec('INSERT INTO schedule_task_presets (schedule_id, position, preset_id) VALUES (1, 0, 1), (2, 0, 2), (4, 0, 3), (4, 1, 1), (5, 0, 1), (6, 0, 4)');
        $this->exec("INSERT INTO triggers (id, name, source, task_key, is_enabled, uid) VALUES
            (7, 'Sonarr: Add Locking Tags', 'sonarr', '" . self::GROUPS . "', 1, 't7'),
            (8, 'Radarr: Add Locking Tags', 'radarr', '" . self::GROUPS . "', 1, 't8')");
        $this->exec('INSERT INTO trigger_task_presets (trigger_id, position, preset_id) VALUES (7, 0, 1), (8, 0, 4)');

        $this->applyTwice();

        $schedules = [];
        foreach ($this->rows('SELECT schedule_name, task_key, enabled, off_reason FROM schedules WHERE id <= 6 ORDER BY id') as $row) {
            $schedules[] = array_values($row);
        }
        $turnedOff = static fn(string $source): string => 'Tabularr turned this off when it was updated, because ' . $source
            . ' had the Add Release Group Tags switch off when this task was Add Locking Tags, and the task Add Release Group Tags always adds release group tags in Sonarr and Radarr. Turn it on again only if it should add them.';
        self::assertSame([
            ['Dedupe weekly', self::GROUPS, 0, $turnedOff('its preset "Dedupe only"')],
            ['Both off, paused', self::GROUPS, 0, 'This stays off, because its preset "Both off" had the Add Release Group Tags switch off when this task was Add Locking Tags, and the task Add Release Group Tags always adds release group tags in Sonarr and Radarr. Turn it on only if it should add them.'],
            ['Own switch', self::GROUPS, 0, $turnedOff('its own options')],
            ['Tags first', self::GROUPS, 1, null],
            ['Own switch on', self::GROUPS, 1, null],
            ['Services weekly', self::SERVICES, 1, null],
        ], $schedules);
        self::assertSame([
            ['Sonarr: Add Release Group Tags', 0, $turnedOff('its preset "Dedupe only"')],
            ['Radarr: Add Streaming Service Tags', 1, null],
        ], array_map(static fn(array $row): array => array_values($row), $this->rows('SELECT name, is_enabled, off_reason FROM triggers ORDER BY id')));
    }

    /**
     * A settings file written after the split holds no switch of Add Locking Tags, so its rows
     * come out as they went in, and so do the rows of an old file once they are split.
     */
    public function testAFileWrittenAfterTheSplitIsLeftAsItIs(): void
    {
        $presets = [
            ['preset_name' => 'Both', 'task_key' => self::GROUPS, 'uid' => 'u1', 'options' => ['release_groups' => ['-grp'], 'streaming_platforms' => ['nf'], 'add_platform_tags' => true]],
            ['preset_name' => 'Dedupe', 'task_key' => self::GROUPS, 'options' => ['release_groups' => ['-grp'], 'add_release_group_tags' => 'false']],
            ['preset_name' => 'Other', 'task_key' => '5eb1adbc', 'options' => ['streaming_platforms' => ['nf']]],
        ];
        $schedules = [
            ['schedule_name' => 'Weekly', 'task_key' => self::GROUPS, 'presets' => [['uid' => 'u1', 'name' => 'Both']]],
            ['schedule_name' => 'Old names', 'task_key' => self::GROUPS, 'preset_names' => ['Dedupe']],
        ];

        $once = V254TaskCatalogNames::splitFilePresets($presets);
        $twice = V254TaskCatalogNames::splitFilePresets($once['rows']);
        self::assertSame($once['rows'], $twice['rows']);
        self::assertSame([], $twice['notes']);
        self::assertSame($presets[2], $once['rows'][3], 'A preset of another task is left as it is.');
        foreach ([true, false] as $portable) {
            $rows = V254TaskCatalogNames::splitFileRows($schedules, 'schedule_name', $portable, $once['index'], false);
            $again = V254TaskCatalogNames::splitFileRows($rows['rows'], 'schedule_name', $portable, $twice['index'], false);
            self::assertSame($rows['rows'], $again['rows']);
            self::assertSame([], $again['notes']);
        }
        $old = V254TaskCatalogNames::splitFileRows($schedules, 'schedule_name', false, $once['index'], false);
        self::assertSame(['old names' => 'its preset "Dedupe"'], $old['off'], 'A row that names its presets by name alone is read too.');
    }

    /**
     * Each new label is the task's label now, unless the task was renamed again later, which
     * `RENAMED_AGAIN` or schema step 271, 301, or 310 names, and the runtime step gives its events the handle
     * of the step's label.
     */
    public function testTheNewLabelsAreTheTasksLabels(): void
    {
        $registry = new TaskRegistry();
        foreach (V254TaskCatalogNames::LABELS as $key => [$old, $new]) {
            self::assertSame(self::RENAMED_AGAIN[$key] ?? V310EpisodeOrderGroupRules::TASK_LABELS[$key][1] ?? V271LockTaskNames::LABELS[$key][1] ?? V302ShortenLongPaths::LABELS[$key][1] ?? $new, $registry->get($key)?->getLabel(), $key);
            self::assertSame(TaskDefinition::handleOf($new), R65TaskCatalogHandles::HANDLES[TaskDefinition::handleOf($old)] ?? null, $old);
        }
        self::assertCount(count(V254TaskCatalogNames::LABELS), R65TaskCatalogHandles::HANDLES);
        self::assertSame(V254TaskCatalogNames::SERVICES_LABEL, $registry->get(self::SERVICES)?->getLabel());
    }

    /** @param array<string, mixed> $options */
    private function preset(int $id, string $name, array $options): void
    {
        $this->exec(sprintf(
            "INSERT INTO task_presets (id, preset_name, task_key, options_json, uid) VALUES (%d, '%s', '%s', '%s', 'u%d')",
            $id,
            $name,
            self::GROUPS,
            json_encode($options, JSON_THROW_ON_ERROR),
            $id,
        ));
    }

    /** @return list<mixed> */
    private function column(string $sql): array
    {
        return array_column($this->rows($sql), 'v');
    }

    private function applyTwice(): void
    {
        $step = new V254TaskCatalogNames();
        self::assertSame(254, $step->targetVersion());
        foreach ([1, 2] as $_) {
            self::assertSucceeded($step->apply($this->db, new SchemaDdlOperations($this->main, $this->logger), $this->logger));
        }
    }
}
