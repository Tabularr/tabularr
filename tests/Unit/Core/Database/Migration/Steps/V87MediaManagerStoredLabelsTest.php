<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V122RescanStageLabels;
use App\Core\Database\Migration\Steps\V133TaskKeys;
use App\Core\Database\Migration\Steps\V254TaskCatalogNames;
use App\Core\Database\Migration\Steps\V87MediaManagerStoredLabels;
use App\Core\Database\Migration\Steps\V93TaskIdRenames;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Logging\LoggerInterface;
use App\Core\Progress\Stage;
use App\Tasks\Contracts\Task;
use App\Tasks\User\Manage\UpdateMediaManagerFileLanguages;
use App\Tasks\User\Rename\RenameFilesInMediaManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationDatabaseSnapshot;
use Tests\Support\MigrationFailureConnection;

/**
 * V87 rewrites the default preset texts and stage labels the app stored with "Arr" or
 * "Servarr" to the wording the code writes today.
 *
 * A preset text the user changed stays, a stage label is matched with its key, so the same
 * words elsewhere in a payload stay, and applying the step twice changes nothing.
 */
final class V87MediaManagerStoredLabelsTest extends TestCase
{
    private MigrationFailureConnection $db;

    protected function setUp(): void
    {
        $this->db = new MigrationFailureConnection(':memory:');
        $this->db->exec('CREATE TABLE task_presets (id INTEGER PRIMARY KEY, preset_name TEXT NOT NULL, task_id TEXT NOT NULL, description TEXT)');
        $this->db->exec('CREATE TABLE jobs (id INTEGER PRIMARY KEY, progress_stages TEXT)');
    }

    /** Failed statements leave every schema object and row at the previous version. */
    #[DataProvider('failureStatements')]
    public function testFailurePreservesThePreviousDatabase(string $operation, string $statement): void
    {
        $this->db->exec("INSERT INTO task_presets (id, preset_name, task_id, description) VALUES
            (1, 'Default - Rename Arr Media Files', 'rename-arr-media-files', 'Rename media files using Arr metadata.')");
        $this->db->exec(<<<'SQL'
            INSERT INTO jobs (id, progress_stages) VALUES (1, '{"key":"servarr","label":"Servarr"}');
            SQL);
        $this->db->exec('PRAGMA user_version = 86');
        if ($operation === 'trigger') {
            $this->db->exec($statement);
        } else {
            $this->db->failNext($operation, $statement);
        }
        $before = MigrationDatabaseSnapshot::read($this->db);
        $logger = self::createStub(LoggerInterface::class);
        $library = self::createStub(MainDatabase::class);
        $library->method('getDb')->willReturn($this->db);

        $result = (new V87MediaManagerStoredLabels())->apply($this->db, new SchemaDdlOperations($library, $logger), $logger);

        self::assertTrue($result->isFailure(), $result->getMessage());
        self::assertStringContainsString('migration_failure_probe', $result->getMessage());
        if ($statement !== 'BEGIN IMMEDIATE') {
            self::assertSame($before, MigrationDatabaseSnapshot::read($this->db));
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function failureStatements(): iterable
    {
        yield 'begin' => ['exec', 'BEGIN IMMEDIATE'];
        yield 'prepare-1' => ['prepare', 'UPDATE task_presets SET description'];
        yield 'trigger-2' => ['trigger', 'CREATE TRIGGER reject_description BEFORE UPDATE OF description ON task_presets BEGIN SELECT RAISE(ABORT, \'migration_failure_probe\'); END'];
        yield 'prepare-3' => ['prepare', 'UPDATE jobs SET progress_stages'];
        yield 'trigger-4' => ['trigger', 'CREATE TRIGGER reject_stages BEFORE UPDATE ON jobs BEGIN SELECT RAISE(ABORT, \'migration_failure_probe\'); END'];
        yield 'commit' => ['exec', 'COMMIT'];
    }

    public function testNullDescriptionsAndCaseVariantLabelsSurviveRepeatedRuns(): void
    {
        $this->db->exec(<<<'SQL'
            INSERT INTO task_presets (id, preset_name, task_id, description) VALUES
                (1, 'default - Rename Arr Media Files', 'rename-arr-media-files', NULL);
            INSERT INTO jobs (id, progress_stages) VALUES
                (1, '[{"key":"servarr","label":"Servarr"},{"key":"servarr","label":"Servarr"},{"key":"Servarr","label":"Servarr"}]');
            SQL);

        $this->apply();
        $snapshot = MigrationDatabaseSnapshot::read($this->db);
        $this->apply();
        self::assertSame($snapshot, MigrationDatabaseSnapshot::read($this->db));

        self::assertSame([[1, 'default - Rename Arr Media Files', null]], $this->rows('SELECT id, preset_name, description FROM task_presets'));
        self::assertSame('[{"key":"servarr","label":"Managers"},{"key":"servarr","label":"Managers"},{"key":"Servarr","label":"Servarr"}]', $this->db->querySingle('SELECT progress_stages FROM jobs'));
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testItTargetsEightySeven(): void
    {
        self::assertSame(87, (new V87MediaManagerStoredLabels())->targetVersion());
    }

    /** The description is the one the task had then. Nothing generates these presets now, so it stays as V87 wrote it. */
    public function testEveryNewPresetNameIsTheOneTheTaskDeclares(): void
    {
        // V87 ran on the ids of its day, which V93 renamed and V133 turned into keys.
        $oldIds = [
            RenameFilesInMediaManager::class         => 'rename-arr-media-files',
            UpdateMediaManagerFileLanguages::class => 'update-arr-file-languages',
        ];
        foreach ($oldIds as $class => $oldId) {
            $task = (new \ReflectionClass($class))->getAttributes(Task::class)[0]->newInstance();
            self::assertSame($task->key, V133TaskKeys::keyFor(V93TaskIdRenames::TASK_IDS[$oldId]));
            $texts = V87MediaManagerStoredLabels::GENERATED_PRESETS[$oldId];

            self::assertSame('Default - ' . (V254TaskCatalogNames::LABELS[$task->key][0] ?? $task->label), $texts['name'][1]);
            self::assertNotSame($texts['description'][0], $texts['description'][1]);
        }
    }

    /**
     * The batch stage tokens V87 produced are the ones V122 renames again. The scan's one
     * Managers stage was split into a Sonarr, a Radarr and a Lidarr stage, and the rows V87
     * rewrote keep rendering from their stored label.
     */
    public function testEveryNewBatchStageTokenIsTheOneV122Renames(): void
    {
        $tokens = array_values(V87MediaManagerStoredLabels::STAGE_TOKENS);

        self::assertSame(
            [$tokens[1], $tokens[2]],
            array_keys(V122RescanStageLabels::STAGE_TOKENS),
        );
    }

    public function testDefaultPresetTextsAreRenamedAndTypedOnesStay(): void
    {
        $this->db->exec(<<<'SQL'
            INSERT INTO task_presets (id, preset_name, task_id, description) VALUES
                (1, 'Default - Rename Arr Media Files', 'rename-arr-media-files', 'Rename media files using Arr metadata.'),
                (2, 'Default - Update Arr File Languages', 'update-arr-file-languages', 'Update Arr file language metadata.'),
                (3, 'My Arr rename', 'rename-arr-media-files', 'Rename media files using Arr metadata.'),
                (4, 'Default - Rename Arr Media Files', 'move-files', 'Rename media files using Arr metadata.');
            SQL);

        $this->apply();
        $this->apply();

        self::assertSame(
            [
                [1, 'Default - Rename Files in Media Manager', 'Rename media files using Sonarr/Radarr metadata.'],
                [2, 'Default - Update Media Manager File Languages', 'Update Sonarr/Radarr file language metadata.'],
                [3, 'My Arr rename', 'Rename media files using Sonarr/Radarr metadata.'],
                [4, 'Default - Rename Arr Media Files', 'Rename media files using Arr metadata.'],
            ],
            $this->rows('SELECT id, preset_name, description FROM task_presets ORDER BY id'),
        );
    }

    public function testStageLabelsAreRenamedWithTheirKey(): void
    {
        $this->db->exec(<<<'SQL'
            INSERT INTO jobs (id, progress_stages) VALUES
                (1, '{"stages":[{"key":"mediainfo","label":"Mediainfo"},{"key":"servarr","label":"Servarr","state":"done"}],"tail":"Servarr"}'),
                (2, '{"stages":[{"key":"servarr","label":"Update Sonarr\/Radarr\/Lidarr"},{"key":"media_servers","label":"Notify Plex\/Jellyfin\/Emby"}]}'),
                (3, '{"stages":[{"key":"plex","label":"Plex"}],"tail":"\"key\":\"servarr\""}'),
                (4, NULL);
            SQL);

        $this->apply();
        $this->apply();

        self::assertSame(
            [
                [1, '{"stages":[{"key":"mediainfo","label":"Mediainfo"},{"key":"servarr","label":"Managers","state":"done"}],"tail":"Servarr"}'],
                [2, '{"stages":[{"key":"servarr","label":"Update media managers"},{"key":"media_servers","label":"Update media servers"}]}'],
                [3, '{"stages":[{"key":"plex","label":"Plex"}],"tail":"\"key\":\"servarr\""}'],
                [4, null],
            ],
            $this->rows('SELECT id, progress_stages FROM jobs ORDER BY id'),
        );
    }

    public function testAMissingTableIsSkipped(): void
    {
        $this->db->exec('DROP TABLE task_presets');
        $this->db->exec('DROP TABLE jobs');

        $this->apply();

        self::assertSame(0, $this->db->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE name IN ('task_presets', 'jobs')"));
    }

    private function apply(): void
    {
        $logger = self::createStub(LoggerInterface::class);
        $library = self::createStub(MainDatabase::class);
        $library->method('getDb')->willReturn($this->db);

        $result = (new V87MediaManagerStoredLabels())->apply($this->db, new SchemaDdlOperations($library, $logger), $logger);

        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /** @return list<list<mixed>> */
    private function rows(string $sql): array
    {
        $rows = [];
        $result = $this->db->query($sql);
        self::assertNotFalse($result);
        while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            $rows[] = $row;
        }

        return $rows;
    }
}
