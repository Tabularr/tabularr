<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V116DefaultTrackNumber;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Cast;
use PHPUnit\Framework\TestCase;

/** Every Edit Tracks preset on First track or Forced track moves to Track number 1. */
final class V116DefaultTrackNumberTest extends TestCase
{
    private const string SEED = '{"track_recipe":{"version":2,"text":{"order":{"mode":"sort","rules":[{"by":"forced","direction":"first"}]},"default":{"mode":"forced"}}}}';

    public function testTheSeedIsDeletedAndOtherPresetsMoveToTrackNumberOne(): void
    {
        $db = $this->database();
        $this->insert($db, 1, 'Forced subtitles default', 'edit-tracks', self::SEED);
        $this->insert($db, 2, 'Anime subtitles', 'edit-tracks', '{"skip_processed":true,"track_recipe":{"version":2,"text":{"default":{"mode":"forced"}}}}');
        $this->insert($db, 3, 'English subtitles default', 'edit-tracks', '{"track_recipe":{"version":2,"text":{"default":{"mode":"first"}}}}');
        $this->insert($db, 4, 'Forced subtitles default', 'clean-video-subtitles', self::SEED);
        $this->insert($db, 5, 'Broken', 'edit-tracks', 'not json');
        $this->insert($db, 6, 'Every type', 'edit-tracks', '{"track_recipe":{"version":2,"video":{"default":{"mode":"first"}},"audio":{"default":{"mode":"first"},"names":{"mode":"clear"}},"text":{"default":{"mode":"none"}}}}');

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('info')->with(self::stringContains('"Anime subtitles"'));
        $result = (new V116DefaultTrackNumber())->apply($db, $this->ddl($db), $logger);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertNull($this->options($db, 1));
        self::assertSame('{"skip_processed":true,"track_recipe":{"version":2,"text":{"default":{"mode":"position","position":1}}}}', $this->options($db, 2));
        self::assertSame('{"track_recipe":{"version":2,"text":{"default":{"mode":"position","position":1}}}}', $this->options($db, 3));
        self::assertSame(self::SEED, $this->options($db, 4));
        self::assertSame('not json', $this->options($db, 5));
        self::assertSame('{"track_recipe":{"version":2,"video":{"default":{"mode":"position","position":1}},"audio":{"default":{"mode":"position","position":1},"names":{"mode":"clear"}},"text":{"default":{"mode":"none"}}}}', $this->options($db, 6));
        $db->close();
    }

    /** A schedule that names the seed keeps it, so the seed moves to Track number 1 instead. */
    public function testASeedAScheduleNamesIsKeptOnTrackNumberOne(): void
    {
        $db = $this->database();
        $this->insert($db, 1, 'Forced subtitles default', 'edit-tracks', self::SEED);
        self::assertTrue($db->exec('INSERT INTO schedule_task_presets (schedule_id, preset_id) VALUES (9, 1)'));

        $result = (new V116DefaultTrackNumber())->apply($db, $this->ddl($db), self::createStub(LoggerInterface::class));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(
            '{"track_recipe":{"version":2,"text":{"order":{"mode":"sort","rules":[{"by":"forced","direction":"first"}]},"default":{"mode":"position","position":1}}}}',
            $this->options($db, 1),
        );
        $db->close();
    }

    public function testASecondRunChangesNothing(): void
    {
        $db = $this->database();
        $this->insert($db, 2, 'Anime subtitles', 'edit-tracks', '{"track_recipe":{"version":2,"text":{"default":{"mode":"forced"}}}}');
        $step = new V116DefaultTrackNumber();
        $logger = self::createStub(LoggerInterface::class);
        self::assertTrue($step->apply($db, $this->ddl($db), $logger)->isSuccess());
        $once = $this->options($db, 2);

        self::assertTrue($step->apply($db, $this->ddl($db), $logger)->isSuccess());

        self::assertSame($once, $this->options($db, 2));
        $db->close();
    }

    public function testAFailedStatementRollsBackAndFails(): void
    {
        $db = new SqliteConnection(':memory:');
        self::assertTrue($db->exec('CREATE TABLE task_presets (id INTEGER PRIMARY KEY, preset_name TEXT, task_id TEXT, options_json TEXT)'));
        // No schedule_task_presets table, so the delete fails after nothing was written.
        self::assertTrue($db->exec("INSERT INTO task_presets VALUES (1, 'Forced subtitles default', 'edit-tracks', '" . self::SEED . "')"));

        $result = (new V116DefaultTrackNumber())->apply($db, $this->ddl($db), self::createStub(LoggerInterface::class));

        self::assertTrue($result->isFailure());
        self::assertStringStartsWith('Could not migrate Edit Tracks presets: ', $result->getMessage());
        self::assertSame(self::SEED, Cast::toString($db->querySingle('SELECT options_json FROM task_presets WHERE id = 1')));
        $db->close();
    }

    private function database(): SqliteConnection
    {
        $db = new SqliteConnection(':memory:');
        self::assertTrue($db->exec('CREATE TABLE task_presets (id INTEGER PRIMARY KEY, preset_name TEXT, task_id TEXT, description TEXT, options_json TEXT)'));
        self::assertTrue($db->exec('CREATE TABLE schedule_task_presets (schedule_id INTEGER, preset_id INTEGER)'));

        return $db;
    }

    private function ddl(SqliteConnection $db): SchemaDdlOperations
    {
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);

        return new SchemaDdlOperations($main, self::createStub(LoggerInterface::class));
    }

    private function insert(SqliteConnection $db, int $id, string $name, string $task, string $json): void
    {
        $statement = $db->prepare("INSERT INTO task_presets VALUES (:id, :name, :task, '', :json)");
        self::assertNotFalse($statement);
        $statement->bindValue(':id', $id, SQLITE3_INTEGER);
        $statement->bindValue(':name', $name, SQLITE3_TEXT);
        $statement->bindValue(':task', $task, SQLITE3_TEXT);
        $statement->bindValue(':json', $json, SQLITE3_TEXT);
        self::assertNotFalse($statement->execute());
        $statement->close();
    }

    private function options(SqliteConnection $db, int $id): ?string
    {
        $value = $db->querySingle('SELECT options_json FROM task_presets WHERE id = ' . $id);

        return $value === null ? null : Cast::toString($value);
    }
}
