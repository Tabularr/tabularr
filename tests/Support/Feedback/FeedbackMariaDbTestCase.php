<?php

declare(strict_types=1);

namespace Tests\Support\Feedback;

use FeedbackSite\Host\FeedbackConfig;
use FeedbackSite\Store\Database;
use FeedbackSite\Store\MariaDbMessageStore;
use FeedbackSite\Store\MessageStore;
use PDO;
use Tests\Support\Presets\MariaDbTestCase;
use Tests\Unit\Feedback\FeedbackSiteTestCase;

/**
 * A test of the feedback website over MariaDB 11.8.9, which nothing stands in for.
 *
 * `FEEDBACK_SITE_TEST_DATABASE` holds the database as JSON, with the site's own user and one that may
 * change tables, and its tables are dropped and made again for each test. Without it the test is
 * skipped. A `port` beside the host reaches a server on a port other than 3306, such as one at the end of an SSH
 * tunnel. feedback/README.md "The database's tests" says how to run them.
 *
 * @phpstan-type DatabaseArray array{host: string, port?: int, name: string, user: string, password: string, admin_user: string, admin_password: string}
 */
abstract class FeedbackMariaDbTestCase extends FeedbackSiteTestCase
{
    public const string VARIABLE = 'FEEDBACK_SITE_TEST_DATABASE';

    /** The connection that may change tables, which the website never has. */
    protected PDO $admin;

    /** A tree's folder, which holds `private/config.json`. */
    protected string $root = '';

    protected FeedbackConfig $config;

    /** @var DatabaseArray */
    protected array $named;

    protected function setUp(): void
    {
        parent::setUp();
        $data = json_decode((string) getenv(self::VARIABLE), true);
        if (!is_array($data)) {
            self::markTestSkipped('No MariaDB is named, so the feedback website is not tested over one.');
        }
        /** @var DatabaseArray $data */
        $this->named = $data;
        $this->admin = new PDO("mysql:host={$data['host']};port=" . ($data['port'] ?? 3306) . ";dbname={$data['name']};charset=utf8mb4", $data['admin_user'], $data['admin_password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        foreach ($this->column('SHOW TABLES') as $table) {
            $this->admin->exec("DROP TABLE `{$table}`");
        }
        $this->admin->exec("SET time_zone = '+00:00'");
        foreach (glob(self::ROOT . '/feedback/database/*.sql') ?: [] as $file) {
            foreach (MariaDbTestCase::statements((string) file_get_contents($file)) as $statement) {
                $this->admin->exec($statement);
            }
        }
        $this->root = $this->state . '-tree';
        mkdir($this->root . '/private', 0o700, true);
        $this->config = $this->configure();
    }

    protected function tearDown(): void
    {
        if (is_dir($this->root)) {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($files as $file) {
                if ($file instanceof \SplFileInfo) {
                    $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
                }
            }
            rmdir($this->root);
        }
        parent::tearDown();
    }

    /**
     * PHP with `pdo_mysql`, for a process of its own. A test run may have loaded it by `-d`.
     *
     * @return list<string>
     */
    protected static function php(): array
    {
        $has = trim((string) shell_exec(escapeshellarg(PHP_BINARY) . ' -r "echo extension_loaded(\'pdo_mysql\') ? 1 : 0;"')) === '1';

        return $has ? [PHP_BINARY] : [PHP_BINARY, '-d', 'extension=pdo_mysql'];
    }

    protected function store(): MessageStore
    {
        return new MariaDbMessageStore(new Database($this->config));
    }

    /**
     * Writes the tree's config, with the site's own user unless told otherwise.
     *
     * @param array<string, string> $database What differs in the database's section.
     */
    protected function configure(array $database = []): FeedbackConfig
    {
        $named = $database + ['host' => $this->named['host'], 'port' => $this->named['port'] ?? 3306, 'name' => $this->named['name'], 'user' => $this->named['user'], 'password' => $this->named['password']];
        file_put_contents($this->root . '/' . FeedbackConfig::FILE, json_encode(['url' => 'https://feedback.tabularr.com', 'database' => $named], JSON_THROW_ON_ERROR));
        $config = FeedbackConfig::load($this->root);
        self::assertInstanceOf(FeedbackConfig::class, $config);

        return $this->config = $config;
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

    /** How many messages the table holds. */
    protected function messageCount(): int
    {
        return (int) ($this->column('SELECT COUNT(*) FROM messages')[0] ?? 0);
    }

    /** Everything every table holds, as one text. */
    protected function everything(): string
    {
        $text = '';
        foreach ($this->column('SHOW TABLES') as $table) {
            $rows  = $this->admin->query("SELECT * FROM `{$table}`");
            $text .= json_encode($rows === false ? [] : $rows->fetchAll(PDO::FETCH_ASSOC), JSON_THROW_ON_ERROR);
        }

        return $text;
    }

    /** Adds messages straight to the table, each with its own form, at one time. */
    protected function add(int $count, string $at = '2026-11-30 00:00:00', int $first = 1): void
    {
        $this->admin->exec('SET SESSION max_recursive_iterations = ' . ($count + 10));
        $statement = $this->admin->prepare(
            'INSERT INTO messages (form, kind, message, reply, app, received_at) '
            . 'WITH RECURSIVE n (i) AS (SELECT CAST(? AS UNSIGNED) UNION ALL SELECT i + 1 FROM n WHERE i < ?) '
            . "SELECT LPAD(HEX(i), 24, '0'), 'idea', CONCAT('Message ', i), '', '', ? FROM n",
        );
        $statement->execute([$first, $first + $count - 1, $at]);
    }
}
