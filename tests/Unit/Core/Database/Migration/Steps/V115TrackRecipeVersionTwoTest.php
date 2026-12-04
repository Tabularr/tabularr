<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V115TrackRecipeVersionTwo;
use App\Core\Database\Migration\Steps\V116DefaultTrackNumber;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Cast;
use PHPUnit\Framework\TestCase;

/**
 * Every Edit Tracks preset ends on a version 2 recipe, and V115 followed by V116 gives a
 * seed the recipe it keeps. V116 deletes Forced subtitles default.
 */
final class V115TrackRecipeVersionTwoTest extends TestCase
{
    private const string SEED_V1 = '{"track_recipe":{"version":1,"change_steps":[],"ordering":{"video":{"priority_steps":[],"tie_breakers":[]},"audio":{"priority_steps":[{"id":"f1b5b1b8-1a5f-4a53-9a70-3b45e8c2d011","enabled":true,"match":{"kind":"group","combinator":"all","negated":false,"children":[{"kind":"condition","field":"language","operator":"equals","value":"en"}]}}],"tie_breakers":[]},"text":{"priority_steps":[],"tie_breakers":[]}},"safety":{"minimum_remaining":{"video":1,"audio":1,"text":0}}}}';

    /** The description and the options a seed has after both steps, which an upgraded install keeps. */
    private const array UPGRADED = [
        'english audio first' => [
            'Puts English audio first and makes the first audio track the default.',
            '{"track_recipe":{"version":2,"audio":{"order":{"mode":"sort","rules":[{"by":"language","values":["en"]}]},"default":{"mode":"position","position":1}}}}',
        ],
        'english subtitles default' => [
            'Puts English subtitles first and makes the first subtitle the default.',
            '{"track_recipe":{"version":2,"text":{"order":{"mode":"sort","rules":[{"by":"language","values":["en"]}]},"default":{"mode":"position","position":1}}}}',
        ],
    ];

    public function testSeedsTakeTheirVersionTwoRecipeAndOtherVersionOneRecipesAreEmptied(): void
    {
        $db = $this->database();
        $this->insert($db, 1, 'English audio first', 'edit-tracks', self::SEED_V1);
        $this->insert($db, 2, 'Forced subtitles default', 'edit-tracks', self::SEED_V1);
        $this->insert($db, 3, 'Anime policy', 'edit-tracks', '{"skip_processed":true,"track_recipe":{"version":1,"change_steps":[]}}');
        $this->insert($db, 4, 'No recipe', 'edit-tracks', '{}');
        $this->insert($db, 5, 'Broken', 'edit-tracks', 'not json');
        $this->insert($db, 6, 'Already two', 'edit-tracks', '{"track_recipe":{"version":2,"audio":{"default":{"mode":"none"}}}}');
        $this->insert($db, 7, 'English audio first', 'clean-video-subtitles', '{"track_recipe":{"version":1}}');

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::exactly(3))->method('info');
        $result = (new V115TrackRecipeVersionTwo())->apply($db, $this->ddl($db), $logger);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['Puts forced subtitles first and makes the forced subtitle the default.', '{"track_recipe":{"version":2,"text":{"order":{"mode":"sort","rules":[{"by":"forced","direction":"first"}]},"default":{"mode":"forced"}}}}'], $this->row($db, 2));
        $this->applyV116($db);
        self::assertSame(self::UPGRADED['english audio first'], $this->row($db, 1));
        self::assertSame(0, $db->querySingle('SELECT COUNT(*) FROM task_presets WHERE id = 2'));
        self::assertSame(['', '{"skip_processed":true,"track_recipe":{"version":2}}'], $this->row($db, 3));
        self::assertSame(['', '{"track_recipe":{"version":2}}'], $this->row($db, 4));
        self::assertSame(['', '{"track_recipe":{"version":2}}'], $this->row($db, 5));
        self::assertSame(['', '{"track_recipe":{"version":2,"audio":{"default":{"mode":"none"}}}}'], $this->row($db, 6));
        self::assertSame(['', '{"track_recipe":{"version":1}}'], $this->row($db, 7));
        $db->close();
    }

    public function testASecondRunChangesNothing(): void
    {
        $db = $this->database();
        $this->insert($db, 1, 'English subtitles default', 'edit-tracks', self::SEED_V1);
        $step = new V115TrackRecipeVersionTwo();
        $logger = self::createStub(LoggerInterface::class);
        self::assertTrue($step->apply($db, $this->ddl($db), $logger)->isSuccess());
        $once = $this->row($db, 1);

        self::assertTrue($step->apply($db, $this->ddl($db), $logger)->isSuccess());

        self::assertSame($once, $this->row($db, 1));
        $this->applyV116($db);
        self::assertSame(self::UPGRADED['english subtitles default'], $this->row($db, 1));
        $db->close();
    }

    public function testAFailedStatementRollsBackAndFails(): void
    {
        $db = new SqliteConnection(':memory:');
        self::assertTrue($db->exec('CREATE TABLE task_presets (id INTEGER PRIMARY KEY, preset_name TEXT)'));

        $result = (new V115TrackRecipeVersionTwo())->apply($db, $this->ddl($db), self::createStub(LoggerInterface::class));

        self::assertTrue($result->isFailure());
        self::assertStringStartsWith('Could not migrate Edit Tracks presets: ', $result->getMessage());
        $db->close();
    }

    private function database(): SqliteConnection
    {
        $db = new SqliteConnection(':memory:');
        self::assertTrue($db->exec('CREATE TABLE task_presets (id INTEGER PRIMARY KEY, preset_name TEXT, task_id TEXT, description TEXT, options_json TEXT)'));
        self::assertTrue($db->exec('CREATE TABLE schedule_task_presets (schedule_id INTEGER, preset_id INTEGER)'));

        return $db;
    }

    private function applyV116(SqliteConnection $db): void
    {
        $result = (new V116DefaultTrackNumber())->apply($db, $this->ddl($db), self::createStub(LoggerInterface::class));
        self::assertTrue($result->isSuccess(), $result->getMessage());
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

    /** @return array{string, string} the description and the options */
    private function row(SqliteConnection $db, int $id): array
    {
        $row = $db->querySingle('SELECT description, options_json FROM task_presets WHERE id = ' . $id, true);
        self::assertIsArray($row);

        return [Cast::toString($row['description']), Cast::toString($row['options_json'])];
    }
}
