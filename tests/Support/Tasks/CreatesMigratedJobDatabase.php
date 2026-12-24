<?php

declare(strict_types=1);

namespace Tests\Support\Tasks;

use App\Config\AppDataRoot;
use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Models\Result;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\MigrationStates;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Builds disposable main and runtime databases with the application migrations. */
trait CreatesMigratedJobDatabase
{
    use CreatesTemporaryDirectories;

    private MainDatabase $library;
    private SqliteConnection $db;
    private SpyLogger $logger;
    private string $directory;
    private string|false $previousDataDir;

    /**
     * Opens a migrated database without borrowing paths from the running app.
     *
     * @param string $kind what else the database holds, which names its kept files
     * @param (callable(): void)|null $seed writes that through `$this->db`, for the first test of a process alone
     */
    private function createJobDatabase(string $kind = 'app', ?callable $seed = null): void
    {
        $this->directory = $this->createTemporaryDirectory('job-coverage');
        $this->previousDataDir = getenv(AppDataRoot::ENV_VAR);
        putenv(AppDataRoot::ENV_VAR . '=' . $this->directory);
        AppDataRoot::resetForTests();
        MigratedDatabaseFiles::putInto($this->directory, $kind);
        $configPath = $this->directory . '/config.json';
        file_put_contents($configPath, '{"schema_version":4,"global_config":{"library_cache_size_mb":0},"libraries":[],"connections":{}}' . "\n");
        $this->logger = new SpyLogger();
        $previousDbPath = getenv('TABULARR_DB_PATH');
        try {
            putenv('TABULARR_DB_PATH=' . $this->directory . '/tabularr.db');
            $this->library = new MainDatabase(new \App\Core\Utils\SystemMonotonicClock(), new Config([], $configPath), $this->logger);
        } finally {
            putenv($previousDbPath === false ? 'TABULARR_DB_PATH' : 'TABULARR_DB_PATH=' . $previousDbPath);
        }
        (new SchemaMigrator(
            new \App\Core\Utils\SystemMonotonicClock(),
            $this->library,
            $this->logger,
            new RuntimeDatabase($this->logger, $this->directory),
            new CacheSchema($this->logger),
            MigrationStates::temporary(),
            MigrationStates::temporaryLock(),
        ))->migrate();
        $this->db = $this->library->getDb();
        if ($seed !== null && !MigratedDatabaseFiles::holds($kind)) {
            $seed();
        }
        MigratedDatabaseFiles::keep($this->directory, $this->db, $kind);
        $this->db->enableExceptions(true);
        $this->db->exec("INSERT INTO jobs (id, task_key, status) VALUES (1, 'scan', 'running'), (2, 'other', 'queued')");
    }

    /** Releases database handles and restores the process data directory. */
    private function closeJobDatabase(): void
    {
        if (isset($this->db)) {
            $this->db->setAuthorizer(null);
            $this->library->close();
        }
        if (isset($this->previousDataDir)) {
            putenv($this->previousDataDir === false ? AppDataRoot::ENV_VAR : AppDataRoot::ENV_VAR . '=' . $this->previousDataDir);
            AppDataRoot::resetForTests();
        }
    }

    /**
     * @param Result<mixed> $result
     * @return array{string, mixed} The outcome unwraps only successful results.
     */
    private function outcome(Result $result): array
    {
        return [$result->getStatus()->value, $result->isSuccess() ? $result->getValue() : $result->getSubtype()?->value];
    }
}
