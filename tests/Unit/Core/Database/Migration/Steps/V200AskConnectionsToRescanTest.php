<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V200AskConnectionsToRescan;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationDatabaseSnapshot;
use Tests\Support\MigrationFailureConnection;

/**
 * V200 joins the two rescan tasks and the two after-run options. Each stored row keeps asking
 * what it asked, applying twice changes nothing, and a failing statement leaves the v197
 * database as it was.
 */
final class V200AskConnectionsToRescanTest extends TestCase
{
    private MigrationFailureConnection $db;

    protected function setUp(): void
    {
        $this->db = new MigrationFailureConnection(':memory:');
        $this->db->exec(<<<'SQL'
            CREATE TABLE jobs (id INTEGER PRIMARY KEY, task_key TEXT, options_json TEXT, plan_json TEXT, progress_stages_json TEXT);
            CREATE TABLE schedules (id INTEGER PRIMARY KEY, kind TEXT NOT NULL DEFAULT 'user', task_key TEXT, options_json TEXT NOT NULL DEFAULT '{}');
            CREATE TABLE schedule_task_presets (schedule_id INTEGER, position INTEGER, preset_id INTEGER, PRIMARY KEY (schedule_id, position));
            CREATE TABLE task_presets (id INTEGER PRIMARY KEY, preset_name TEXT NOT NULL, task_key TEXT NOT NULL, description TEXT, options_json TEXT NOT NULL DEFAULT '{}', uid TEXT);
            CREATE UNIQUE INDEX idx_task_presets_task_name ON task_presets(task_key, preset_name COLLATE NOCASE);
            CREATE TABLE job_preset_snapshots (job_id INTEGER, position INTEGER, task_key TEXT, options_json TEXT);
            CREATE TABLE triggers (id INTEGER PRIMARY KEY, name TEXT, task_key TEXT NOT NULL);
            CREATE TABLE trigger_task_presets (trigger_id INTEGER, position INTEGER, preset_id INTEGER, PRIMARY KEY (trigger_id, position), UNIQUE (trigger_id, preset_id));
            CREATE TABLE task_processed_files (task_key TEXT, media_file_id INTEGER, status TEXT, PRIMARY KEY (task_key, media_file_id));
            CREATE TABLE job_settings (job_id INTEGER PRIMARY KEY, settings_json TEXT NOT NULL);
            CREATE TABLE app_settings (id INTEGER PRIMARY KEY, setting_key TEXT, setting_value TEXT);
            INSERT INTO schedules (id, task_key, options_json) VALUES
                (1, '3cde026f', '[]'), (2, 'eb7dd9e5', '{"check_file_use":true}'), (3, 'bb3ab062', '{"scan_gates":"scan"}'), (4, '3cde026f', 'not json');
            INSERT INTO task_presets (id, preset_name, task_key, options_json) VALUES
                (1, 'Servers', '3cde026f', '{"delay":5}'),
                (2, 'Both On', '4c0462e8', '{"update_media_manager":true,"notify_media_servers":true,"delay":1.0}'),
                (3, 'Both Off', '4c0462e8', '{"update_media_manager":false,"notify_media_servers":false}'),
                (4, 'Servers Only', '4c0462e8', '{"update_media_manager":false,"notify_media_servers":true}'),
                (5, 'Managers Only', '4c0462e8', '{"update_media_manager":"1"}'),
                (6, 'Text Off', '4c0462e8', '{"update_media_manager":0,"notify_media_servers":"0"}'),
                (8, 'Managers Off', '4c0462e8', '{"update_media_manager":false}'),
                (9, 'Servers Off', '4c0462e8', '{"notify_media_servers":false}'),
                (10, 'Hidden Half', '79c42c09', '{"notify_media_servers":false}'),
                (11, 'Nightly', 'eb7dd9e5', '{}'),
                (12, 'nightly', '3cde026f', '{}'),
                (13, 'Media Servers Only', 'eb7dd9e5', '{}'),
                (7, 'A Path', '4c0462e8', '{"include_paths":["\"update_media_manager\""]}');
            INSERT INTO job_preset_snapshots VALUES (1, 0, '3cde026f', '{}');
            INSERT INTO triggers (id, name, task_key) VALUES (1, 'Bare Servers', '3cde026f'), (2, 'With Preset', '3cde026f'), (3, 'Bare Managers', 'eb7dd9e5'), (4, 'Other', '4c0462e8');
            INSERT INTO trigger_task_presets VALUES (2, 0, 1);
            INSERT INTO task_processed_files VALUES ('3cde026f', 1, 'processed'), ('eb7dd9e5', 1, 'processed'), ('3cde026f', 2, 'processed');
            INSERT INTO app_settings (id, setting_key, setting_value) VALUES
                (1, 'task_picker.pinned_tasks', '{"order":"manual","task_keys":["eb7dd9e5","4c0462e8","3cde026f"]}'),
                (2, 'other', '3cde026f');
            INSERT INTO job_settings VALUES
                (1, '{"delay":{"value":0,"source":"settings"},"update_media_manager":{"value":false,"source":"settings"},"notify_media_servers":{"value":true,"source":"task"}}'),
                (2, '{"notify_media_servers":{"value":false,"source":"task"}}');
            INSERT INTO jobs (id, task_key, options_json, plan_json, progress_stages_json) VALUES
                (1, 'eb7dd9e5', NULL, NULL, NULL),
                (2, '61183c70', '{}', '{"update_media_manager":true,"notify_media_servers":false,"entries":[{"path":"/a","note":{}}]}',
                 '{"stages":[{"key":"process","label":"Process files","state":"done"},{"key":"servarr","label":"Rescan in media managers","state":"skipped","note":""},{"key":"media_servers","label":"Rescan in media servers","state":"done","note":""},{"key":"finish","label":"Finish","state":"done"}],"tail":""}'),
                (3, '61183c70', '{}', NULL, '{"stages":[{"key":"media_servers","label":"Rescan in Media Servers","state":"skipped","note":""}],"tail":"x"}'),
                (4, 'bb3ab062', '{}', NULL, '{"stages":[{"key":"servarr","label":"Sonarr, Radarr and Lidarr","state":"done"}],"tail":""}');
            SQL);
    }

    public function testItTargetsTwoHundred(): void
    {
        self::assertSame(200, (new V200AskConnectionsToRescan())->targetVersion());
    }

    public function testEachStoredRowOfARescanTaskKeepsTheHalfItAsked(): void
    {
        $this->apply();

        self::assertSame([
            [1, 'eb7dd9e5', '{"ask_media_managers":false}'],
            [2, 'eb7dd9e5', '{"check_file_use":true,"ask_media_servers":false}'],
            [3, 'bb3ab062', '{"scan_gates":"scan"}'],
            [4, 'eb7dd9e5', '{"ask_media_managers":false}'],
        ], $this->rows('SELECT id, task_key, options_json FROM schedules ORDER BY id'));
        self::assertSame([['eb7dd9e5', '{"delay":5,"ask_media_managers":false}']], $this->rows('SELECT task_key, options_json FROM task_presets WHERE id = 1'));
        self::assertSame([['eb7dd9e5', '{"ask_media_managers":false}']], $this->rows('SELECT task_key, options_json FROM job_preset_snapshots'));
        self::assertSame([['eb7dd9e5', '{"ask_media_servers":false}']], $this->rows('SELECT task_key, options_json FROM jobs WHERE id = 1'));
        self::assertSame([['eb7dd9e5', 1], ['eb7dd9e5', 2]], $this->rows('SELECT task_key, media_file_id FROM task_processed_files ORDER BY media_file_id'));
        self::assertSame(
            [[1, '{"order":"manual","task_keys":["eb7dd9e5","4c0462e8"]}'], [2, '3cde026f']],
            $this->rows('SELECT id, setting_value FROM app_settings ORDER BY id'),
        );
    }

    /** A trigger stores no options, so one with no preset gets the preset that holds them. */
    public function testATriggerWithNoPresetGetsOneForTheHalfItAsked(): void
    {
        $this->apply();

        self::assertSame([
            ['Bare Servers', 'eb7dd9e5', 'Media Servers Only (2)', '{"ask_media_managers":false}'],
            ['With Preset', 'eb7dd9e5', 'Servers', '{"delay":5,"ask_media_managers":false}'],
            ['Bare Managers', 'eb7dd9e5', 'Media Managers Only', '{"ask_media_servers":false}'],
            ['Other', '4c0462e8', null, null],
        ], $this->rows('SELECT t.name, t.task_key, p.preset_name, p.options_json FROM triggers t
            LEFT JOIN trigger_task_presets l ON l.trigger_id = t.id LEFT JOIN task_presets p ON p.id = l.preset_id ORDER BY t.id'));
        self::assertSame([[32]], $this->rows("SELECT DISTINCT length(uid) FROM task_presets WHERE description IS NOT NULL"));
    }

    /** Both tasks may hold a preset of one name, and the joined task may not. */
    public function testAPresetNameBothTasksHoldTakesANumber(): void
    {
        $this->apply();

        self::assertSame([
            [1, 'Servers'], [11, 'Nightly'], [12, 'nightly (2)'], [13, 'Media Servers Only'],
        ], $this->rows("SELECT id, preset_name FROM task_presets WHERE task_key = 'eb7dd9e5' AND id < 14 ORDER BY id"));
    }

    public function testABundleRowIsJoinedAsAStoredOneIs(): void
    {
        self::assertSame(
            ['task_key' => 'eb7dd9e5', 'options' => ['delay' => 5, 'ask_media_managers' => false]],
            V200AskConnectionsToRescan::withJoinedTask(['task_key' => '3cde026f', 'options' => ['delay' => 5]]),
        );
        self::assertSame(
            ['task_key' => 'eb7dd9e5', 'options' => ['ask_media_servers' => false]],
            V200AskConnectionsToRescan::withJoinedTask(['task_key' => 'eb7dd9e5', 'options' => null]),
        );
        self::assertSame(['task_key' => 'eb7dd9e5', 'name' => 'Hook'], V200AskConnectionsToRescan::withJoinedTask(['task_key' => '3cde026f', 'name' => 'Hook']));
        foreach ([
            [true, ['update_media_manager' => false, 'notify_media_servers' => true]],
            [true, ['update_media_manager' => false]],
            [true, ['notify_media_servers' => 0]],
            [false, ['update_media_manager' => false, 'notify_media_servers' => false]],
        ] as [$on, $options]) {
            self::assertSame(['ask_connections_to_rescan' => $on], V200AskConnectionsToRescan::withJoinedTask(['task_key' => '4c0462e8', 'options' => $options])['options']);
        }
        self::assertSame(['ask_connections_to_rescan' => false], V200AskConnectionsToRescan::withJoinedTask(['task_key' => '79c42c09', 'options' => ['notify_media_servers' => false]])['options']);
        self::assertSame(['delay' => 1], V200AskConnectionsToRescan::withJoinedTask(['task_key' => '4c0462e8', 'options' => ['delay' => 1]])['options']);
    }

    /** Saving a schedule in its dialog clears the options it holds itself. */
    public function testAScheduleWithNoPresetGetsOneForTheHalfItAsked(): void
    {
        $this->apply();

        self::assertSame([
            [1, 'Media Servers Only (2)', '{"ask_media_managers":false}'],
            [2, 'Media Managers Only', '{"ask_media_servers":false}'],
            [4, 'Media Servers Only (2)', '{"ask_media_managers":false}'],
        ], $this->rows('SELECT l.schedule_id, p.preset_name, p.options_json FROM schedule_task_presets l JOIN task_presets p ON p.id = l.preset_id ORDER BY 1'));
    }

    public function testTheTwoAfterRunOptionsBecomeOneThatIsOnWhenEitherWas(): void
    {
        $this->apply();

        self::assertSame([
            [2, '{"delay":1.0,"ask_connections_to_rescan":true}'],
            [3, '{"ask_connections_to_rescan":false}'],
            [4, '{"ask_connections_to_rescan":true}'],
            [5, '{"ask_connections_to_rescan":true}'],
            [6, '{"ask_connections_to_rescan":false}'],
            [7, '{"include_paths":["\"update_media_manager\""]}'],
            [8, '{"ask_connections_to_rescan":true}'],
            [9, '{"ask_connections_to_rescan":true}'],
            [10, '{"ask_connections_to_rescan":false}'],
        ], $this->rows('SELECT id, options_json FROM task_presets WHERE id BETWEEN 2 AND 10 ORDER BY id'));
        self::assertSame(
            [['{"entries":[{"path":"/a","note":{}}],"ask_connections_to_rescan":true}']],
            $this->rows('SELECT plan_json FROM jobs WHERE id = 2'),
        );
        self::assertSame([
            [1, '{"delay":{"value":0,"source":"settings"},"ask_connections_to_rescan":{"value":true,"source":"settings"}}'],
            [2, '{"ask_connections_to_rescan":{"value":false,"source":"task"}}'],
        ], $this->rows('SELECT job_id, settings_json FROM job_settings ORDER BY job_id'));
    }

    public function testTheTwoStagesOfAFinishedRunBecomeOneWhateverTheirCase(): void
    {
        $this->apply();

        self::assertSame([
            [2, '{"stages":[{"key":"process","label":"Process files","state":"done"},{"key":"connections","label":"Ask Connections to Rescan","state":"done","note":""},{"key":"finish","label":"Finish","state":"done"}],"tail":""}'],
            [3, '{"stages":[{"key":"connections","label":"Ask Connections to Rescan","state":"skipped","note":""}],"tail":"x"}'],
            [4, '{"stages":[{"key":"servarr","label":"Sonarr, Radarr and Lidarr","state":"done"}],"tail":""}'],
        ], $this->rows('SELECT id, progress_stages_json FROM jobs WHERE id > 1 ORDER BY id'));
    }

    public function testASecondRunChangesNothing(): void
    {
        $this->apply();
        $once = MigrationDatabaseSnapshot::read($this->db);

        self::assertTrue($this->run200()->isSuccess());
        self::assertSame($once, MigrationDatabaseSnapshot::read($this->db));
    }

    /** The last write fails after every other one ran, and the rollback undoes them. */
    public function testFailurePreservesThePreviousDatabase(): void
    {
        $this->db->failNext('prepare', 'UPDATE jobs SET progress_stages_json');
        $before = MigrationDatabaseSnapshot::read($this->db);

        self::assertTrue($this->run200()->isFailure());
        self::assertSame($before, MigrationDatabaseSnapshot::read($this->db));
    }

    public function testADatabaseWithNoneOfTheTablesIsLeftAlone(): void
    {
        $this->db = new MigrationFailureConnection(':memory:');

        self::assertTrue($this->run200()->isSuccess());
    }

    private function apply(): void
    {
        $result = $this->run200();
        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /** @return Result<null> */
    private function run200(): Result
    {
        $logger = self::createStub(LoggerInterface::class);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);

        return (new V200AskConnectionsToRescan())->apply($this->db, new SchemaDdlOperations($main, $logger), $logger);
    }

    /** @return list<list<int|string|null>> */
    private function rows(string $sql): array
    {
        $result = $this->db->query($sql);
        self::assertNotFalse($result);
        $rows = [];
        while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            $rows[] = array_map(static fn(mixed $value): int|string|null => is_int($value) || $value === null ? $value : Cast::toString($value), $row);
        }

        return $rows;
    }
}
