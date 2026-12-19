<?php

declare(strict_types=1);

namespace Tests\Support\Contracts;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Http\HttpClient;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SystemMonotonicClock;
use App\MediaManager\MediaManagerOwedReads;
use App\MediaManager\MediaManagerReadPaces;
use App\MediaManager\Repositories\MediaManagerOwedReadRepository;
use App\MediaManager\Repositories\MediaManagerReadPaceRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationStates;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Replays recorded sync responses against one migrated temporary database. */
abstract class RecordedSyncDatabaseTest extends TestCase
{
    use CreatesTemporaryDirectories;

    protected MainDatabase $main;
    protected SqliteConnection $db;
    protected LoggerInterface $logger;

    /** @var list<string> */
    protected array $requests = [];

    /** Shares one connection so transactions never contend with another fixture connection. */
    protected function setUp(): void
    {
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->createTemporaryDirectory('recorded-sync'));
        $this->logger = self::createStub(LoggerInterface::class);
        $this->main = new MainDatabase(new \App\Core\Utils\SystemMonotonicClock(), $config, $this->logger);
        $this->db = $this->main->getDb();
        $runtime = self::createStub(RuntimeDatabase::class);
        $runtime->method('ensureAttached')->willReturn(Result::success());
        $cache = self::createStub(CacheSchema::class);
        $cache->method('ensure')->willReturn(Result::success());
        (new SchemaMigrator(new \App\Core\Utils\SystemMonotonicClock(), $this->main, $this->logger, $runtime, $cache, MigrationStates::temporary(), MigrationStates::temporaryLock()))->migrate();
    }

    /** Loads a recording without changing its committed envelope. */
    protected static function fixture(string $product, string $case): ContractFixture
    {
        $fixture = ContractFixtureLibrary::load($product, $case);
        if (is_string($fixture)) {
            self::fail($fixture);
        }

        return $fixture;
    }

    /**
     * Reads object rows from a recorded list or a list inside its response envelope.
     * @return list<array<array-key, mixed>>
     */
    protected static function recordedRows(string $product, string $case, ?string $listKey = null): array
    {
        $body = self::fixture($product, $case)->bodyArray();
        $rows = $listKey === null ? $body : ($body[$listKey] ?? null);
        if (!is_array($rows)) {
            self::fail('The recorded response has no item list.');
        }
        $out = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                self::fail('The recorded item is not an object.');
            }
            $out[] = $row;
        }

        return $out;
    }

    /** Seeds a tracked title and its file using bound fixture values. */
    protected function seedTrackedFile(int $id, string $path, string $title, string $kind = 'movie'): void
    {
        $this->execute('INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (:id, :title, :path, :kind, \'2000-01-01 00:00:00\', \'2000-01-01 00:00:00\')', [':id' => $id, ':title' => $title, ':path' => dirname($path), ':kind' => $kind]);
        $this->execute('INSERT INTO media_items (id, media_title_id, created_at, updated_at) VALUES (:id, :id, \'2000-01-01 00:00:00\', \'2000-01-01 00:00:00\')', [':id' => $id]);
        $this->execute('INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES (:id, :id, :path, :name, \'mkv\', 1, 1, \'2000-01-01 00:00:00\')', [':id' => $id, ':path' => $path, ':name' => basename($path)]);
    }

    /**
     * Executes setup SQL with bound values.
     * @param array<string, int|string> $values
     */
    protected function execute(string $sql, array $values = []): void
    {
        $stmt = $this->db->prepare($sql);
        if ($stmt === false) {
            $this->logger->error($this->db->lastErrorMsg());
            self::fail($this->db->lastErrorMsg());
        }
        foreach ($values as $key => $value) {
            $stmt->bindValue($key, $value, is_int($value) ? SQLITE3_INTEGER : SQLITE3_TEXT);
        }
        $result = $stmt->execute();
        if ($result === false) {
            self::fail($this->db->lastErrorMsg());
        }
        $result->finalize();
        $stmt->close();
    }

    /** The media manager owed reads on an in-memory runtime database attached to the fixture's. */
    protected function owedReads(SqliteRunnerFactory $factory): MediaManagerOwedReads
    {
        if ($this->db->querySingle('SELECT count(*) FROM pragma_database_list WHERE name = \'runtime\'') === 0) {
            $this->db->exec('ATTACH DATABASE \':memory:\' AS runtime');
        }
        foreach (RuntimeSchema::mediaManagerReadPaceStatements() as $statement) {
            $this->db->exec($statement);
        }
        \Tests\Support\RuntimeOwedWorkViews::create($this->db);
        $paces = new MediaManagerReadPaces(new MediaManagerReadPaceRepository($this->main, $this->logger, $factory), new SystemMonotonicClock(), new ResultHandler($this->logger), $this->logger);

        return new MediaManagerOwedReads(new MediaManagerOwedReadRepository($this->main, $this->logger, $factory, new \App\Library\Owed\OwedWorkLedger($this->main, $this->logger, $factory)), new ResultHandler($this->logger), $this->logger, $paces);
    }

    /**
     * Owes a read of each title folder, as the scan's walk does before it writes.
     *
     * @param list<string> $titlePaths
     */
    protected function oweReads(array $titlePaths): void
    {
        foreach ($titlePaths as $titlePath) {
            $this->execute('INSERT INTO owed_media_manager_reads (title_path, owed_at) VALUES (:path, \'2000-01-01 00:00:00\')', [':path' => $titlePath]);
        }
    }

    /** The owed read rows as title path, reads and next read time, in path order. */
    protected function owedReadRows(): string
    {
        return Cast::toString($this->db->querySingle('SELECT group_concat(title_path || \'|\' || reads || \'|\' || COALESCE(next_read_at, \'due\'), \', \') FROM (SELECT * FROM owed_media_manager_reads ORDER BY title_path)'));
    }

    /** Counts statements that change rows, including updates that preserve their values. */
    protected function writes(): int
    {
        return (int) $this->db->querySingle('SELECT total_changes()');
    }

    /**
     * Fakes HTTP at the transport seam while the real clients decode recorded bodies.
     * @param callable(string): array{int, string} $answer
     */
    protected function http(callable $answer): HttpClient
    {
        $response = function (string $url) use ($answer): array {
            $this->requests[] = $url;
            [$status, $body] = $answer($url);

            return ['ok' => $status >= 200 && $status < 300, 'status' => $status, 'body' => $body, 'error' => null, 'errno' => CURLE_OK, 'content_type' => 'application/json', 'headers' => []];
        };
        $http = self::createStub(HttpClient::class);
        $http->method('get')->willReturnCallback($response);
        $http->method('getConcurrent')->willReturnCallback(static fn(array $urls): array => array_map(static fn(mixed $url): array => $response(Cast::toString($url)), $urls));
        $http->method('request')->willReturnCallback(static fn(string $method, string $url): array => $response($url));
        $http->method('getToStream')->willReturnCallback(static function (string $url, $sink) use ($response): array {
            if (!is_resource($sink)) {
                self::fail('The streaming client supplies a writable resource.');
            }
            $result = $response($url);
            if ($result['ok']) {
                fwrite($sink, $result['body']);
            }
            $result['body'] = '';

            return $result;
        });

        return $http;
    }
}
