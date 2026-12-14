<?php

declare(strict_types=1);

namespace Tests\Integration\Library\Identity;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use App\Library\Identity\MediaIdentityPurgeRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationStates;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The purge's lists of the rows a title, volume, or entry takes with it match the schema.
 *
 * A listed table the schema lacks fails every purge, and a table left off keeps rows that
 * block the purge or answer a later title's questions.
 */
final class MediaIdentityPurgeListsTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /**
     * The rows that point at a purged parent and stay off the lists, each with its reason.
     *
     * @var array<string, string>
     */
    private const array LEFT_OFF = [
        'media_volumes.media_title_id'      => 'The identity chain. A title that still has one is not purged.',
        'media_entries.media_title_id'      => 'The identity chain. A title that still has one is not purged.',
        'media_entries.media_volume_id'     => 'The identity chain. A volume that still has one is not purged.',
        'media_items.media_title_id'        => 'The identity chain. A title that still has one is not purged.',
        'media_entry_items.media_title_id'  => 'The identity chain, which goes with its item.',
        'media_entry_items.media_entry_id'  => 'The identity chain. An entry that still has one is not purged.',
        'plexmatch_files.media_title_id'    => 'The file stays in its folder, so the purge unlinks the row instead.',
        'cache_episode_order_groups.media_title_id' => 'A cache, whose trigger deletes the row with its title.',
    ];

    private ?MainDatabase $library = null;

    protected function tearDown(): void
    {
        $this->library?->close();
        $this->library = null;
    }

    public function testEveryRowThatPointsAtAPurgedParentIsListedOrGoesWithIt(): void
    {
        self::assertSame([], $this->problems($this->freshSchema()));
    }

    public function testAListedTableTheSchemaLacksAndAnUnlistedOneAreBothFound(): void
    {
        $db = $this->freshSchema();
        self::assertTrue($db->exec('ALTER TABLE media_title_owed_merges RENAME TO owed_title_merges'));
        self::assertTrue($db->exec('CREATE TABLE media_title_reminders (media_title_id INTEGER NOT NULL REFERENCES media_titles(id))'));

        $problems = $this->problems($db);

        self::assertContains('listed, and the schema has no media_title_owed_merges.media_title_id', $problems);
        self::assertContains('not listed: owed_title_merges.media_title_id', $problems);
        self::assertContains('not listed: media_title_reminders.media_title_id', $problems);
    }

    /** @return list<string> */
    private function problems(SqliteConnection $db): array
    {
        $lists = [
            'media_title_id'  => MediaIdentityPurgeRepository::TITLE_ROWS,
            'media_volume_id' => MediaIdentityPurgeRepository::VOLUME_ROWS,
            'media_entry_id'  => MediaIdentityPurgeRepository::ENTRY_ROWS,
        ];
        $columns = [];
        $runtimeColumns = [];
        // The history of tag changes lives in runtime.db, which the purge clears too, so a listed
        // runtime table is looked for in the runtime schema when the database attaches it. The
        // runtime tables the lists leave off are a matter of runtime.db's own cleanup.
        $schemas = ['main' => ''];
        $attached = $db->query('SELECT name FROM pragma_database_list');
        self::assertNotFalse($attached);
        while ($row = $attached->fetchArray(SQLITE3_ASSOC)) {
            if (RowCast::string($row['name'] ?? null) === 'runtime') {
                $schemas['runtime'] = 'runtime.';
            }
        }
        $attached->finalize();
        foreach ($schemas as $schema => $prefix) {
            $tables = $db->query("SELECT name FROM {$schema}.sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' AND name NOT LIKE 'fts5_%' ORDER BY name");
            self::assertNotFalse($tables);
            while ($row = $tables->fetchArray(SQLITE3_ASSOC)) {
                $table = RowCast::string($row['name'] ?? null);
                $onDelete = [];
                $keys = $db->query("SELECT \"from\", on_delete FROM pragma_foreign_key_list('" . $table . "', '" . $schema . "')");
                self::assertNotFalse($keys);
                while ($key = $keys->fetchArray(SQLITE3_ASSOC)) {
                    $onDelete[RowCast::string($key['from'] ?? null)] = RowCast::string($key['on_delete'] ?? null);
                }
                $keys->finalize();
                $info = $db->query("SELECT name FROM pragma_table_info('" . $table . "', '" . $schema . "')");
                self::assertNotFalse($info);
                while ($column = $info->fetchArray(SQLITE3_ASSOC)) {
                    $name = $prefix . $table . '.' . RowCast::string($column['name'] ?? null);
                    if ($prefix === '') {
                        $columns[$name] = $onDelete[RowCast::string($column['name'] ?? null)] ?? '';
                    } else {
                        $runtimeColumns[$name] = true;
                    }
                }
                $info->finalize();
            }
            $tables->finalize();
        }

        $problems = [];
        foreach ($lists as $column => $listed) {
            foreach ($listed as $table) {
                if (!isset($columns[$table . '.' . $column]) && !isset($runtimeColumns[$table . '.' . $column])) {
                    $problems[] = 'listed, and the schema has no ' . $table . '.' . $column;
                }
            }
            foreach ($columns as $name => $onDelete) {
                $own = substr($name, (int) strrpos($name, '.') + 1);
                $table = substr($name, 0, (int) strrpos($name, '.'));
                $goesWithIt = in_array($onDelete, ['CASCADE', 'SET NULL'], true);
                if ($own === $column && !in_array($table, $listed, true) && !$goesWithIt && !isset(self::LEFT_OFF[$name])) {
                    $problems[] = 'not listed: ' . $name;
                }
            }
        }

        return $problems;
    }

    private function freshSchema(): SqliteConnection
    {
        $dir = $this->createTemporaryDirectory('purge-lists');
        $logger = self::createStub(LoggerInterface::class);
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($dir);

        $this->library = new MainDatabase(new SystemMonotonicClock(), $config, $logger);
        (new SchemaMigrator(
            new SystemMonotonicClock(),
            $this->library,
            $logger,
            new RuntimeDatabase($logger, $dir),
            new CacheSchema($logger),
            MigrationStates::temporary(),
            MigrationStates::temporaryLock(),
        ))->migrate();

        return $this->library->getDb();
    }
}
