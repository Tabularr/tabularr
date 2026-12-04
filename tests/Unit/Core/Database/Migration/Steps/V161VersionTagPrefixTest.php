<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V161VersionTagPrefix;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationDatabaseSnapshot;
use Tests\Support\MigrationFailureConnection;

/**
 * V161 stores the version-tag prefix `MB` on a database that read the old default, and leaves
 * a prefix the user chose alone.
 *
 * Applying twice changes nothing, and a failing statement leaves the v160 database as it was.
 * A fresh database never runs the step, which `VersionTagPrefixFreshDatabaseTest` covers.
 */
final class V161VersionTagPrefixTest extends TestCase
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
            INSERT INTO app_settings (setting_key, setting_value) VALUES ('tasks.version_tag.enabled', '1');
            SQL);
    }

    public function testItTargetsOneHundredSixtyOne(): void
    {
        self::assertSame(161, (new V161VersionTagPrefix())->targetVersion());
    }

    public function testNoRowStoresTheOldDefault(): void
    {
        $this->apply();
        $this->apply();

        self::assertSame([['tasks.version_tag.enabled', '1', null], ['tasks.version_tag.prefix', 'MB', null]], $this->rows());
    }

    /** A database walked up from the floor has no unique index on the key until ensure() runs. */
    public function testATableWithoutTheUniqueIndexGetsOneRow(): void
    {
        $this->db->exec('DROP INDEX idx_app_settings_key');

        $this->apply();
        $this->apply();

        self::assertSame([['tasks.version_tag.enabled', '1', null], ['tasks.version_tag.prefix', 'MB', null]], $this->rows());
    }

    public function testAStoredOldDefaultStaysAsItIs(): void
    {
        $this->insert('MB');

        $this->apply();

        self::assertSame([['tasks.version_tag.enabled', '1', null], ['tasks.version_tag.prefix', 'MB', null]], $this->rows());
    }

    public function testACustomPrefixIsLeftAlone(): void
    {
        $this->insert('CM');

        $this->apply();

        self::assertSame([['tasks.version_tag.enabled', '1', null], ['tasks.version_tag.prefix', 'CM', null]], $this->rows());
    }

    public function testADeletedRowComesBackAsTheOldDefault(): void
    {
        $this->insert('CM');
        $this->db->exec("UPDATE app_settings SET deleted_at = CURRENT_TIMESTAMP WHERE setting_key = 'tasks.version_tag.prefix'");

        $this->apply();

        self::assertSame([['tasks.version_tag.enabled', '1', null], ['tasks.version_tag.prefix', 'MB', null]], $this->rows());
    }

    /** v160 read each of these as the default, so the files it tagged carry `MB`. */
    #[DataProvider('invalidPrefixes')]
    public function testAnInvalidStoredPrefixBecomesTheOldDefault(string $stored): void
    {
        $this->insert($stored);

        $this->apply();

        self::assertSame([['tasks.version_tag.enabled', '1', null], ['tasks.version_tag.prefix', 'MB', null]], $this->rows());
    }

    /** @return iterable<string, array{string}> */
    public static function invalidPrefixes(): iterable
    {
        yield 'empty' => [''];
        yield 'blank' => ['   '];
        yield 'digits' => ['M1'];
        yield 'too long' => ['ABCDEFGHI'];
    }

    public function testAPaddedValidPrefixIsLeftAsStored(): void
    {
        $this->insert(' cm ');

        $this->apply();

        self::assertSame([['tasks.version_tag.enabled', '1', null], ['tasks.version_tag.prefix', ' cm ', null]], $this->rows());
    }

    public function testFailurePreservesThePreviousDatabase(): void
    {
        $this->db->failNext('prepare', 'INSERT INTO app_settings');
        $before = MigrationDatabaseSnapshot::read($this->db);

        $result = $this->run161();

        self::assertTrue($result->isFailure(), $result->getMessage());
        self::assertSame($before, MigrationDatabaseSnapshot::read($this->db));
    }

    private function insert(string $value): void
    {
        $statement = $this->db->prepare("INSERT INTO app_settings (setting_key, setting_value) VALUES ('tasks.version_tag.prefix', :value)");
        self::assertNotFalse($statement);
        $statement->bindValue(':value', $value, SQLITE3_TEXT);
        $statement->execute();
        $statement->close();
    }

    private function apply(): void
    {
        $result = $this->run161();
        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /** @return Result<null> */
    private function run161(): Result
    {
        $logger = self::createStub(LoggerInterface::class);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);

        return (new V161VersionTagPrefix())->apply($this->db, new SchemaDdlOperations($main, $logger), $logger);
    }

    /** @return list<array{string, string, string|null}> */
    private function rows(): array
    {
        $result = $this->db->query('SELECT setting_key, setting_value, deleted_at FROM app_settings ORDER BY setting_key');
        self::assertNotFalse($result);
        $rows = [];
        while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            $rows[] = [Cast::toString($row[0]), Cast::toString($row[1]), $row[2] === null ? null : Cast::toString($row[2])];
        }

        return $rows;
    }
}
