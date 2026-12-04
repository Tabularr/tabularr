<?php

declare(strict_types=1);

namespace Tests\Support\Presets;

use PDO;
use PHPUnit\Framework\TestCase;
use PresetSite\Catalog\Catalog;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A test of the preset website over MariaDB 11.8.9, which nothing stands in for.
 *
 * `PRESET_SITE_TEST_DATABASE` holds the database as JSON, with the site's own user and the one that
 * may change tables, and its tables are dropped and made again for each test. Without it the test is
 * skipped. presets/README.md "The database's tests" says how to run them.
 *
 * @phpstan-type DatabaseArray array{host: string, name: string, user: string, password: string, admin_user: string, admin_password: string}
 */
abstract class MariaDbTestCase extends TestCase
{
    use CreatesTemporaryDirectories;

    public const string VARIABLE = 'PRESET_SITE_TEST_DATABASE';

    protected const string ROOT = __DIR__ . '/../../..';

    protected PresetHost $host;

    /** The connection that may change tables, which the site never has. */
    protected PDO $admin;

    protected string $tree;

    protected function setUp(): void
    {
        $data = json_decode((string) getenv(self::VARIABLE), true);
        if (!is_array($data)) {
            self::markTestSkipped('No MariaDB is named, so the preset website is not tested over one.');
        }
        /** @var DatabaseArray $data */
        $this->admin = new PDO("mysql:host={$data['host']};dbname={$data['name']};charset=utf8mb4", $data['admin_user'], $data['admin_password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->admin->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($this->column('SHOW TABLES') as $table) {
            $this->admin->exec("DROP TABLE `{$table}`");
        }
        $this->admin->exec("SET FOREIGN_KEY_CHECKS = 1, time_zone = '+00:00'");
        foreach (glob(self::ROOT . '/presets/database/*.sql') ?: [] as $file) {
            foreach (self::statements((string) file_get_contents($file)) as $statement) {
                $this->admin->exec($statement);
            }
        }
        $this->tree = $this->createTemporaryDirectory('presets-host');
        mkdir($this->tree . '/private');
        $this->host = new PresetHost($this->tree, ['host' => $data['host'], 'name' => $data['name'], 'user' => $data['user'], 'password' => $data['password']]);
    }

    /**
     * The first column of a query's answer.
     *
     * @return list<string>
     */
    protected function column(string $sql): array
    {
        $statement = $this->admin->query($sql);
        $values    = [];
        foreach ($statement === false ? [] : $statement->fetchAll(PDO::FETCH_NUM) as $row) {
            $value    = is_array($row) ? $row[0] ?? '' : '';
            $values[] = is_scalar($value) ? (string) $value : '';
        }

        return $values;
    }

    /**
     * The statement of `009-the-lists-counts.sql` that writes what an approval keeps of every approved version for the
     * list for the app, which a test that writes a version into the table itself must run, as the approval would.
     */
    protected static function countingTheApproved(): string
    {
        foreach (self::statements((string) file_get_contents(self::ROOT . '/presets/database/009-the-lists-counts.sql')) as $statement) {
            if (str_starts_with($statement, 'UPDATE versions')) {
                return $statement;
            }
        }

        return self::fail('The file of version 9 no longer counts the approved versions.');
    }

    /** How many rows a table holds. */
    protected function rowsIn(string $table): int
    {
        return (int) ($this->column("SELECT COUNT(*) FROM `{$table}`")[0] ?? 0);
    }

    /** Everything every table holds, as one text, without the count of the pages that were asked for. */
    protected function everything(): string
    {
        $text = '';
        foreach ($this->column('SHOW TABLES') as $table) {
            $rows  = $this->admin->query("SELECT * FROM `{$table}`" . ($table === 'limits' ? " WHERE what <> 'page'" : ''));
            $text .= json_encode($rows === false ? [] : $rows->fetchAll(PDO::FETCH_ASSOC), JSON_THROW_ON_ERROR);
        }

        return $text;
    }

    /** Writes what the jobs of the host read: the config and the catalog. */
    protected function writeHost(): void
    {
        file_put_contents($this->tree . '/private/config.json', json_encode(['url' => PresetHost::URL, 'open' => true, 'operator_github_id' => 1001, 'database' => (array) json_decode((string) getenv(self::VARIABLE), true), 'github' => ['client_id' => 'x', 'client_secret' => str_repeat('x', 16), 'webhook_secret' => str_repeat('x', 16)]], JSON_THROW_ON_ERROR));
        if (!is_dir($this->tree . '/data')) {
            mkdir($this->tree . '/data');
        }
        file_put_contents($this->tree . '/' . Catalog::DATA_FILE, '<?php return ' . var_export($this->host->catalogData(), true) . ';');
    }

    /**
     * The statements of a file of SQL, without its comments.
     *
     * @return list<string>
     */
    public static function statements(string $sql): array
    {
        $sql = (string) preg_replace('/^--.*$/m', '', $sql);

        return array_values(array_filter(array_map(trim(...), explode(';', $sql)), static fn(string $statement): bool => $statement !== ''));
    }
}
