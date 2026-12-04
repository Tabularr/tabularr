<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V246SetupStepsOfEarlierInstalls;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Web\Setup\SetupSavedSteps;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationDatabaseSnapshot;
use Tests\Support\MigrationFailureConnection;

/**
 * V246 counts every setup step as saved on an installation set up before Setup kept its saved
 * steps, so its rail shows what is set rather than Not Set Up everywhere. An installation with
 * no library was never set up and keeps no saved step.
 *
 * A saved list of any state is left as it is, applying twice changes nothing, and a failing
 * statement leaves the v245 database as it was.
 */
final class V246SetupStepsOfEarlierInstallsTest extends TestCase
{
    private MigrationFailureConnection $db;

    protected function setUp(): void
    {
        $this->db = new MigrationFailureConnection(':memory:');
        $this->db->exec(<<<'SQL'
            CREATE TABLE app_settings (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                setting_key TEXT NOT NULL,
                setting_value TEXT NOT NULL,
                deleted_at TEXT,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            );
            CREATE UNIQUE INDEX idx_app_settings_key ON app_settings(setting_key);
            INSERT INTO app_settings (setting_key, setting_value) VALUES ('general.theme', 'dark');
            CREATE TABLE libraries (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL,
                kind TEXT NOT NULL DEFAULT 'library',
                deleted_at TEXT
            );
            INSERT INTO libraries (name) VALUES ('Movies');
            SQL);
    }

    public function testItTargetsTwoHundredFortySix(): void
    {
        self::assertSame(246, (new V246SetupStepsOfEarlierInstalls())->targetVersion());
    }

    public function testAnInstallWithNoSavedStepsHasEveryStepSaved(): void
    {
        $this->apply();
        $this->apply();

        $saved = '["welcome","connections","libraries","security","safety","automation","first-scan"]';
        self::assertSame([['general.theme', 'dark'], [SetupSavedSteps::SETTING, $saved]], $this->rows());
    }

    /**
     * An installation with no library was never set up, so it shows no step set, as a new
     * installation does. A work folder or a removed library is not a library.
     *
     * @return iterable<string, array{string}>
     */
    public static function installsNeverSetUp(): iterable
    {
        yield 'no library' => ['DELETE FROM libraries'];
        yield 'only a work folder' => ["UPDATE libraries SET kind = 'work_folder'"];
        yield 'only a removed library' => ['UPDATE libraries SET deleted_at = CURRENT_TIMESTAMP'];
    }

    #[DataProvider('installsNeverSetUp')]
    public function testAnInstallNeverSetUpHasNoStepSaved(string $change): void
    {
        self::assertTrue($this->db->exec($change));

        $this->apply();

        self::assertSame([['general.theme', 'dark']], $this->rows());
    }

    public function testStepsSavedInSetupStayAsTheyAre(): void
    {
        $this->insert(SetupSavedSteps::SETTING, '["welcome"]');

        $this->apply();

        self::assertSame([['general.theme', 'dark'], [SetupSavedSteps::SETTING, '["welcome"]']], $this->rows());
    }

    public function testADeletedListStaysDeleted(): void
    {
        $this->insert(SetupSavedSteps::SETTING, '[]');
        $this->db->exec("UPDATE app_settings SET deleted_at = CURRENT_TIMESTAMP WHERE setting_key = 'setup.saved_steps'");

        $this->apply();

        self::assertSame([['general.theme', 'dark'], [SetupSavedSteps::SETTING, '[]']], $this->rows());
    }

    public function testFailurePreservesThePreviousDatabase(): void
    {
        $this->db->failNext('prepare', 'INSERT INTO app_settings');
        $before = MigrationDatabaseSnapshot::read($this->db);

        $result = $this->run246();

        self::assertTrue($result->isFailure(), $result->getMessage());
        self::assertSame($before, MigrationDatabaseSnapshot::read($this->db));
    }

    private function insert(string $key, string $value): void
    {
        $statement = $this->db->prepare('INSERT INTO app_settings (setting_key, setting_value) VALUES (:key, :value)');
        self::assertNotFalse($statement);
        $statement->bindValue(':key', $key, SQLITE3_TEXT);
        $statement->bindValue(':value', $value, SQLITE3_TEXT);
        $statement->execute();
        $statement->close();
    }

    private function apply(): void
    {
        $result = $this->run246();
        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /** @return Result<null> */
    private function run246(): Result
    {
        $logger = self::createStub(LoggerInterface::class);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);

        return (new V246SetupStepsOfEarlierInstalls())->apply($this->db, new SchemaDdlOperations($main, $logger), $logger);
    }

    /** @return list<array{string, string}> */
    private function rows(): array
    {
        $result = $this->db->query('SELECT setting_key, setting_value FROM app_settings ORDER BY setting_key');
        self::assertNotFalse($result);
        $rows = [];
        while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            $rows[] = [Cast::toString($row[0]), Cast::toString($row[1])];
        }

        return $rows;
    }
}
