<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Schema;

use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;
use SQLite3;
use Tests\Support\AssertsResults;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class CacheSchemaTest extends TestCase
{
    use AssertsResults;

    use CreatesTemporaryDirectories;

    private string $tempDir;
    private string $mainDbPath;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('cacheschema');
        $this->mainDbPath = $this->tempDir . '/main.db';
    }

    public function testEnsureCreatesBothCacheTables(): void
    {
        $main = new SqliteConnection($this->mainDbPath);
        $schema = new CacheSchema(self::createStub(LoggerInterface::class));

        $result = $schema->ensure($main);

        $this->assertTrue($result->isSuccess());
        $this->assertTrue($this->tableExists($main, 'cache_versions'));
        $this->assertTrue($this->tableExists($main, 'cache_folder_counts'));
        $main->close();
    }

    public function testEnsureIsIdempotent(): void
    {
        $main = new SqliteConnection($this->mainDbPath);
        $schema = new CacheSchema(self::createStub(LoggerInterface::class));

        self::assertSucceeded($schema->ensure($main));
        $second = $schema->ensure($main);

        $this->assertTrue($second->isSuccess());
        $main->close();
    }

    //
    // Helpers
    //

    private function tableExists(SqliteConnection $db, string $name): bool
    {
        $result = $db->querySingle(
            "SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = '" . SQLite3::escapeString($name) . "'",
        );
        return (int) $result === 1;
    }
}
