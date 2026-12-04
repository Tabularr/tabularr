<?php

declare(strict_types=1);

namespace Tests\Integration\Core\Database\Migration;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\MigrationLock;
use App\Core\Database\Migration\MigrationState;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Library\Files\MediaWriteTransaction;
use App\Library\TitleTags\TagGroupRepository;
use App\Library\TitleTags\TagGroupService;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationV81Fixture;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Upgrades a private v106 data root and exercises both ways a tag leaves its group. */
final class TagGroupAppearanceMigrationTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testUpgradePreservesAppearanceWhenUngroupingAndDeletingAGroup(): void
    {
        $root = $this->createTemporaryDirectory('tag-group-upgrade');
        $db = new SqliteConnection($root . '/tabularr.db');
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);
        $main->method('getDatabasePath')->willReturn($root . '/tabularr.db');
        $logger = self::createStub(LoggerInterface::class);
        $ddl = new SchemaDdlOperations($main, $logger);
        MigrationV81Fixture::load($db);
        foreach (SchemaMigrator::migrationSteps() as $step) {
            if ($step->targetVersion() <= 106) {
                $result = $step->apply($db, $ddl, $logger);
                self::assertTrue($result->isSuccess(), $result->getMessage());
            }
        }
        self::assertTrue($db->exec('PRAGMA user_version = 106'));
        self::assertTrue($db->exec('PRAGMA foreign_keys = ON'));
        self::assertTrue($db->exec(<<<'SQL'
INSERT INTO tag_groups (id, name, name_normalized, color, icon, created_at, updated_at)
VALUES (1, 'Shows', 'shows', 'style-teal', 'fa-star', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP);
INSERT INTO tags (id, tag_key, label, label_normalized, group_id, follow_group_color, follow_group_icon, created_at, updated_at)
VALUES (1, 'one', 'One', 'one', 1, 1, 1, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP),
       (2, 'two', 'Two', 'two', 1, 1, 1, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP);
SQL));
        $cache = self::createStub(CacheSchema::class);
        $cache->method('ensure')->willReturn(Result::success());
        $migrator = new SchemaMigrator(
            new \App\Core\Utils\SystemMonotonicClock(),
            $main,
            $logger,
            new RuntimeDatabase($logger, $root),
            $cache,
            new MigrationState($root . '/migration-state.json'),
            new MigrationLock($root . '/migration.lock'),
        );
        $migrator->migrate();
        self::assertSame(SchemaMigrator::SCHEMA_VERSION, $db->querySingle('PRAGMA user_version'));
        $factory = new SqliteRunnerFactory();
        $groups = new TagGroupService(new TagGroupRepository($main, $logger, $factory), new MediaWriteTransaction($main, $logger, $factory));
        self::assertTrue($groups->setGroup([1], null)->isSuccess());
        self::assertTrue($groups->delete(1)->isSuccess());
        foreach ([1, 2] as $id) {
            self::assertSame([
                'color' => 'style-teal', 'icon' => 'fa-star', 'group_id' => null,
                'follow_group_color' => 0, 'follow_group_icon' => 0,
            ], $db->querySingle('SELECT color, icon, group_id, follow_group_color, follow_group_icon FROM tags WHERE id = ' . $id, true));
        }
        $db->close();
    }
}
