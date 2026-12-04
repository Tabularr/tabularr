<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\Migration\Steps\V254TaskCatalogNames;
use App\Core\Database\Migration\Steps\V262TagRowsThatAddNoGroups;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Utils\Cast;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * V262 finishes what step 254 left on a database that ran it before step 254 turned off the
 * rows that add release group tags now and linked each row only to presets of its own task.
 *
 * Step 254 left no switch in the options, so the step reads the last run of each row from before
 * the split: a schedule's own run, or else the run its first preset last took part in, when that
 * preset was not changed after it. A row with no such run is left as it is.
 */
final class V262TagRowsThatAddNoGroupsTest extends LibraryMutationDatabaseTest
{
    private const string GROUPS = V254TaskCatalogNames::RELEASE_GROUPS;
    private const string SERVICES = V254TaskCatalogNames::STREAMING_SERVICES;

    public function testARowWhoseLastRunAddedNoReleaseGroupTagsIsTurnedOff(): void
    {
        $this->asBeforeTheStep();
        $this->preset(1, 'Dedupe only', self::GROUPS, ['release_groups' => ['-grp']], '2026-11-20 00:00:00');
        $this->preset(2, 'Tags', self::GROUPS, ['release_groups' => ['-grp']], '2026-11-20 00:00:00');
        $this->preset(3, 'Changed since', self::GROUPS, ['release_groups' => ['-grp']], '2026-11-26 00:00:00');
        $this->preset(4, 'Never ran', self::GROUPS, ['release_groups' => ['-grp']], '2026-11-20 00:00:00');
        $this->job(1, null, '2026-11-25 01:00:00', ['release_groups' => ['-grp'], 'add_release_group_tags' => false], [1]);
        $this->job(2, null, '2026-11-25 02:00:00', ['release_groups' => ['-grp'], 'add_release_group_tags' => true], [2]);
        $this->job(3, null, '2026-11-25 03:00:00', ['release_groups' => ['-grp'], 'add_release_group_tags' => false], [3]);
        // A run after the split carries no switch, so it says nothing about the time before.
        $this->job(4, null, '2026-11-28 03:00:00', ['release_groups' => ['-grp']], [1]);
        $this->exec("INSERT INTO schedules (id, schedule_name, kind, task_key, options_json, enabled, next_due_at, updated_at) VALUES
            (1, 'Dedupe weekly', 'user', '" . self::GROUPS . "', '{}', 1, '2026-12-01 00:00:00', '2026-11-28 00:00:00'),
            (2, 'Tags weekly', 'user', '" . self::GROUPS . "', '{}', 1, '2026-12-01 00:00:00', '2026-11-28 00:00:00'),
            (3, 'Changed weekly', 'user', '" . self::GROUPS . "', '{}', 1, '2026-12-01 00:00:00', '2026-11-28 00:00:00'),
            (4, 'Own options', 'user', '" . self::GROUPS . "', '{\"release_groups\":[\"-a\"]}', 1, '2026-12-01 00:00:00', '2026-11-28 00:00:00'),
            (5, 'Own switch over Tags', 'user', '" . self::GROUPS . "', '{}', 0, '2026-12-01 00:00:00', '2026-11-28 00:00:00'),
            (6, 'Never ran weekly', 'user', '" . self::GROUPS . "', '{}', 1, '2026-12-01 00:00:00', '2026-11-28 00:00:00')");
        $this->exec('INSERT INTO schedule_task_presets (schedule_id, position, preset_id) VALUES (1, 0, 1), (2, 0, 2), (3, 0, 3), (5, 0, 2), (6, 0, 4)');
        $this->job(5, 4, '2026-11-25 04:00:00', ['release_groups' => ['-a'], 'add_release_group_tags' => false], []);
        $this->job(6, 5, '2026-11-25 05:00:00', ['release_groups' => ['-grp'], 'add_release_group_tags' => false], [2], ['release_groups' => ['-grp'], 'add_release_group_tags' => true]);
        $this->exec("INSERT INTO triggers (id, name, source, task_key, is_enabled, uid) VALUES
            (1, 'Sonarr: Add Release Group Tags', 'sonarr', '" . self::GROUPS . "', 1, 't1'),
            (2, 'Radarr: Add Release Group Tags', 'radarr', '" . self::GROUPS . "', 1, 't2'),
            (3, 'No presets', 'sonarr', '" . self::GROUPS . "', 1, 't3')");
        $this->exec('INSERT INTO trigger_task_presets (trigger_id, position, preset_id) VALUES (1, 0, 1), (2, 0, 2)');

        $this->applyTwice();

        $turnedOff = static fn(string $source): string => V254TaskCatalogNames::offReason($source, true);
        self::assertSame([
            ['Dedupe weekly', 0, $turnedOff('its preset "Dedupe only"')],
            ['Tags weekly', 1, null],
            ['Changed weekly', 1, null],
            ['Own options', 0, $turnedOff('its own options')],
            ['Own switch over Tags', 0, V254TaskCatalogNames::offReason('its own options', false)],
            ['Never ran weekly', 1, null],
        ], $this->table('SELECT schedule_name, enabled, off_reason FROM schedules ORDER BY id'));
        self::assertSame([
            ['Sonarr: Add Release Group Tags', 0, $turnedOff('its preset "Dedupe only"')],
            ['Radarr: Add Release Group Tags', 1, null],
            ['No presets', 1, null],
        ], $this->table('SELECT name, is_enabled, off_reason FROM triggers ORDER BY id'));
        self::assertSame([1, 2, 3, 4], array_map(static fn(array $row): int => Cast::toInt($row[0]), $this->table('SELECT id FROM task_presets ORDER BY id')), 'No preset is added or removed.');
    }

    /**
     * A database that ran step 254 after it turned such rows off has the column already, and
     * the step leaves its rows to what step 254 decided, because step 254 read the switch itself.
     */
    public function testADatabaseThatRanTheStepWithTheColumnIsLeftAsStep254Decided(): void
    {
        $this->preset(1, 'Dedupe only', self::GROUPS, ['release_groups' => ['-grp']], '2026-11-20 00:00:00');
        $this->job(1, null, '2026-11-25 01:00:00', ['release_groups' => ['-grp'], 'add_release_group_tags' => false], [1]);
        $this->exec("INSERT INTO triggers (id, name, source, task_key, is_enabled, uid) VALUES (1, 'Tags', 'sonarr', '" . self::GROUPS . "', 1, 't1')");
        $this->exec('INSERT INTO trigger_task_presets (trigger_id, position, preset_id) VALUES (1, 0, 1)');

        $this->applyTwice();

        self::assertSame([['Tags', 1, null]], $this->table('SELECT name, is_enabled, off_reason FROM triggers'));
    }

    /**
     * Step 254 before its repair left a schedule or trigger linked to a preset of the other
     * task, which every run refuses. Each such link goes to the preset of the same name in the
     * row's own task, as step 254 named a twin, or else to a new preset of its own task with the
     * options both tasks read, or is removed when that preset set none.
     */
    public function testEveryLinkToAPresetOfTheOtherTaskGoesToAPresetOfItsOwnTask(): void
    {
        $this->preset(1, 'Groups', self::GROUPS, ['release_groups' => ['-grp'], 'opt_out_tag' => 'skip'], '2026-11-20 00:00:00');
        $this->preset(2, 'Services', self::SERVICES, ['streaming_services' => ['nf'], 'opt_out_tag' => 'skip'], '2026-11-20 00:00:00');
        $this->preset(3, 'Both', self::GROUPS, ['release_groups' => ['-grp']], '2026-11-20 00:00:00');
        $this->preset(4, 'Both', self::SERVICES, ['streaming_services' => ['nf']], '2026-11-20 00:00:00');
        $this->preset(5, 'Bare services', self::SERVICES, ['streaming_services' => ['amzn']], '2026-11-20 00:00:00');
        $this->exec("INSERT INTO schedules (id, schedule_name, kind, task_key, options_json, enabled, next_due_at) VALUES
            (1, 'Two presets', 'user', '" . self::GROUPS . "', '{}', 1, '2026-12-01 00:00:00'),
            (2, 'Two presets (Streaming Services)', 'user', '" . self::SERVICES . "', '{}', 1, '2026-12-01 00:00:00'),
            (3, 'Both twin', 'user', '" . self::SERVICES . "', '{}', 1, '2026-12-01 00:00:00')");
        $this->exec('INSERT INTO schedule_task_presets (schedule_id, position, preset_id) VALUES (1, 0, 1), (1, 1, 2), (1, 2, 5), (2, 0, 1), (2, 1, 2), (3, 0, 3), (3, 1, 4)');
        $this->exec("INSERT INTO triggers (id, name, source, task_key, is_enabled, uid) VALUES (1, 'On import', 'sonarr', '" . self::SERVICES . "', 0, 't1')");
        $this->exec('INSERT INTO trigger_task_presets (trigger_id, position, preset_id) VALUES (1, 0, 3)');

        $this->applyTwice();

        $links = $this->table('SELECT s.schedule_name AS owner, s.task_key AS task, p.task_key AS preset_task, p.preset_name AS preset, p.options_json AS options FROM schedule_task_presets l
            JOIN schedules s ON s.id = l.schedule_id JOIN task_presets p ON p.id = l.preset_id ORDER BY s.id, l.position');
        foreach ($links as [$owner, $task, $presetTask, $preset]) {
            self::assertSame($task, $presetTask, sprintf('"%s" is linked to the preset "%s" of another task.', Cast::toString($owner), Cast::toString($preset)));
        }
        self::assertSame([
            ['Two presets', 'Groups', '{"release_groups":["-grp"],"opt_out_tag":"skip"}'],
            ['Two presets', 'Services', '{"opt_out_tag":"skip"}'],
            ['Two presets (Streaming Services)', 'Groups', '{"opt_out_tag":"skip"}'],
            ['Two presets (Streaming Services)', 'Services', '{"streaming_services":["nf"],"opt_out_tag":"skip"}'],
            ['Both twin', 'Both', '{"streaming_services":["nf"]}'],
        ], array_map(static fn(array $link): array => [$link[0], $link[3], $link[4]], $links));
        self::assertSame([[1, 0, 4]], $this->table('SELECT trigger_id, position, preset_id FROM trigger_task_presets'), 'The trigger takes the twin of its preset.');
        self::assertSame([[0, 1], [1, 6]], $this->table('SELECT position, preset_id FROM schedule_task_presets WHERE schedule_id = 1 ORDER BY position'), 'The links keep their order without a gap.');
    }

    /** Drops the column the step adds, as on a database that ran step 254 before its repair. */
    private function asBeforeTheStep(): void
    {
        $this->exec('ALTER TABLE schedules DROP COLUMN off_reason');
        $this->exec('ALTER TABLE triggers DROP COLUMN off_reason');
    }

    /** @param array<string, mixed> $options */
    private function preset(int $id, string $name, string $task, array $options, string $updatedAt): void
    {
        $statement = $this->db->prepare('INSERT INTO task_presets (id, preset_name, task_key, options_json, uid, updated_at) VALUES (:id, :name, :task, :options, :uid, :updated)');
        self::assertNotFalse($statement);
        $statement->bindValue(':id', $id, SQLITE3_INTEGER);
        $statement->bindValue(':name', $name, SQLITE3_TEXT);
        $statement->bindValue(':task', $task, SQLITE3_TEXT);
        $statement->bindValue(':options', json_encode($options, JSON_THROW_ON_ERROR), SQLITE3_TEXT);
        $statement->bindValue(':uid', 'u' . $id, SQLITE3_TEXT);
        $statement->bindValue(':updated', $updatedAt, SQLITE3_TEXT);
        self::assertNotFalse($statement->execute());
    }

    /**
     * A finished run of Add Release Group Tags with the options it ran with and a snapshot of
     * each of its presets as the run read it.
     *
     * @param array<string, mixed> $options
     * @param list<int> $presetIds
     * @param array<string, mixed>|null $presetOptions what each preset held, when not the run's options
     */
    private function job(int $id, ?int $scheduleId, string $createdAt, array $options, array $presetIds, ?array $presetOptions = null): void
    {
        $json = json_encode($options, JSON_THROW_ON_ERROR);
        $statement = $this->db->prepare("INSERT INTO jobs (id, task_key, status, schedule_id, options_json, created_at) VALUES (:id, :task, 'completed', :schedule, :options, :created)");
        self::assertNotFalse($statement);
        $statement->bindValue(':id', $id, SQLITE3_INTEGER);
        $statement->bindValue(':task', self::GROUPS, SQLITE3_TEXT);
        $statement->bindValue(':schedule', $scheduleId, $scheduleId === null ? SQLITE3_NULL : SQLITE3_INTEGER);
        $statement->bindValue(':options', $json, SQLITE3_TEXT);
        $statement->bindValue(':created', $createdAt, SQLITE3_TEXT);
        self::assertNotFalse($statement->execute());
        foreach ($presetIds as $position => $presetId) {
            $this->exec(sprintf(
                "INSERT INTO job_preset_snapshots (job_id, position, source_preset_id, preset_name, task_key, options_json, created_at) VALUES (%d, %d, %d, 'p', '%s', '%s', '%s')",
                $id,
                $position,
                $presetId,
                self::GROUPS,
                json_encode($presetOptions ?? $options, JSON_THROW_ON_ERROR),
                $createdAt,
            ));
        }
    }

    /** @return list<list<mixed>> */
    private function table(string $sql): array
    {
        return array_map(static fn(array $row): array => array_values($row), $this->rows($sql));
    }

    private function applyTwice(): void
    {
        $step = new V262TagRowsThatAddNoGroups();
        self::assertSame(262, $step->targetVersion());
        foreach ([1, 2] as $_) {
            self::assertSucceeded($step->apply($this->db, new SchemaDdlOperations($this->main, $this->logger), $this->logger));
        }
    }
}
