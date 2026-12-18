<?php

declare(strict_types=1);

namespace Tests\Integration\Web;

use App\Config\AppDataRoot;
use App\Config\Loading\ConfigDocumentLoader;
use App\Core\Background\BackgroundSupervisor;
use App\Core\Database\Migration\RuntimeSchemaMigrator;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\BootError;
use App\Kernel\Bootstrap;
use App\Web\Http\Request;
use App\Web\WebKernel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Tests\Support\Library\ConfigJsonLibraries;
use Tests\Support\MigrationV81Fixture;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A worktree's code on a data root whose marker names another checkout, the main checkout's root,
 * through the real kernel, with a database it may not change: a copy newer than its code, and
 * another database at another schema that `TABULARR_DB_PATH` names.
 *
 * The start runs every boot path a worker runs and then requests a page, the health check, and
 * the API. It starts no migration runner and writes no migration state, no backup, and no
 * migration claim into the root, and the database and its runtime.db stay byte for byte as they
 * were. A started worker is held too once the main checkout brings the copy past its code.
 * Separate processes keep the variables, the session, and the data root out of the rest of the run.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class WebKernelSharedCopyTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $root;

    protected function setUp(): void
    {
        $this->root = $this->createTemporaryDirectory('shared-copy-start');
        foreach (['log', 'db'] as $directory) {
            mkdir($this->root . '/' . $directory);
        }
        putenv('TABULARR_DB_PATH');
        putenv(AppDataRoot::ENV_VAR . '=' . $this->root);
        putenv(BackgroundSupervisor::DISABLED_ENV . '=1');
        AppDataRoot::resetForTests();
        BootError::setStderrSink(static function (string $line): void {});
        $this->writeConfig();
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    }

    protected function tearDown(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
        BootError::setStderrSink(null);
        putenv('TABULARR_DB_PATH');
        putenv(BackgroundSupervisor::DISABLED_ENV);
        putenv(AppDataRoot::ENV_VAR);
        AppDataRoot::resetForTests();
    }

    /** @return iterable<string, array{int, string, string}> */
    public static function heldCopies(): iterable
    {
        yield 'a copy newer than the code' => [SchemaMigrator::SCHEMA_VERSION + 1, 'db', 'which is newer than this worktree'];
        yield 'another database at another schema' => [SchemaMigrator::SCHEMA_VERSION - 1, 'other', 'TABULARR_DB_PATH names'];
    }

    #[DataProvider('heldCopies')]
    public function testThePreviewSaysWhyAndChangesNothingInTheRoot(int $version, string $folder, string $reason): void
    {
        $this->markRoot($this->createTemporaryDirectory('main-checkout'));
        if ($folder !== 'db') {
            mkdir($this->root . '/' . $folder);
            putenv('TABULARR_DB_PATH=' . $this->root . '/' . $folder . '/tabularr.db');
        }
        $databasePath = $this->root . '/' . $folder . '/tabularr.db';
        $seeded = new SqliteConnection($databasePath);
        MigrationV81Fixture::load($seeded);
        self::assertTrue($seeded->exec('PRAGMA user_version = ' . $version));
        $seeded->close();
        $runtime = new SqliteConnection($this->root . '/' . $folder . '/runtime.db');
        $runtime->exec('CREATE TABLE job_logs (id INTEGER PRIMARY KEY)');
        $runtime->exec('PRAGMA user_version = ' . RuntimeSchemaMigrator::SCHEMA_VERSION);
        $runtime->close();
        $before = $this->fingerprints($this->root . '/' . $folder);

        $kernel = new WebKernel(new Bootstrap());
        $kernel->warmRuntimeBootstrap();
        $background = $kernel->ensureBackgroundServices();
        $kernel->logStartupBanner($background);
        $page = $kernel->handle(new Request('GET', '/'));
        $again = $kernel->handle(new Request('GET', '/settings'));
        $health = $kernel->handle(new Request('GET', '/api/health'));
        $api = $kernel->handle(new Request('POST', '/ui/tasks/launch', [], ['Accept' => 'application/json']));

        self::assertSame([503, 503], [$page->getStatusCode(), $again->getStatusCode()]);
        self::assertStringContainsString('This preview leaves the shared database copy alone', $page->getBody());
        self::assertStringContainsString($reason, $page->getBody());
        self::assertStringContainsString('--data-root=&lt;folder&gt;', $page->getBody());
        self::assertStringContainsString('held away from the shared database copy', $background);

        self::assertSame(503, $health->getStatusCode());
        $healthBody = json_decode($health->getBody(), true);
        self::assertIsArray($healthBody);
        self::assertSame('shared_copy_held', $healthBody['status'] ?? null);
        $apiBody = json_decode($api->getBody(), true);
        self::assertIsArray($apiBody);
        self::assertSame([503, 'shared_database_copy_held'], [$api->getStatusCode(), $apiBody['code'] ?? null]);

        self::assertSame($before, $this->fingerprints($this->root . '/' . $folder), 'The database and its runtime.db are untouched, and nothing was added beside them.');
        foreach (['runtime/migration-state.json', 'runtime/migration-runner.started', 'runtime/migrate.log'] as $written) {
            self::assertFileDoesNotExist($this->root . '/' . $written, 'No migration was announced or started.');
        }
        self::assertSame([], $this->fingerprints($this->root . '/backups'), 'No backup was made, and retention removed none.');
    }

    /**
     * A worker that started on the copy at its own schema is held at the next request once the
     * main checkout brings the copy past its code, as a `php -S` preview is at its next start.
     */
    public function testAStartedWorkerIsHeldOnceTheCopyMovesPastItsCode(): void
    {
        $built = new WebKernel(new Bootstrap());
        $built->warmRuntimeBootstrap();
        self::assertSame(SchemaMigrator::SCHEMA_VERSION, $this->schemaVersion(), 'A fresh copy was built at the code\'s schema.');
        $this->markRoot($this->createTemporaryDirectory('main-checkout'));

        $kernel = new WebKernel(new Bootstrap());
        $kernel->warmRuntimeBootstrap();
        $served = $kernel->handle(new Request('GET', '/settings', [], ['Host' => 'localhost:7676']));
        self::assertNotSame(503, $served->getStatusCode(), 'The copy at the code\'s schema is served.');

        $main = new SqliteConnection($this->root . '/db/tabularr.db');
        self::assertTrue($main->exec('PRAGMA user_version = ' . (SchemaMigrator::SCHEMA_VERSION + 1)));
        $main->close();
        $held = $kernel->handle(new Request('GET', '/settings', [], ['Host' => 'localhost:7676']));
        $health = $kernel->handle(new Request('GET', '/api/health', [], ['Host' => 'localhost:7676']));

        self::assertSame(503, $held->getStatusCode());
        self::assertStringContainsString('This preview leaves the shared database copy alone', $held->getBody());
        self::assertStringContainsString('which is newer than this worktree', $held->getBody());
        $healthBody = json_decode($health->getBody(), true);
        self::assertIsArray($healthBody);
        self::assertSame([503, 'shared_copy_held'], [$health->getStatusCode(), $healthBody['status'] ?? null]);
    }

    /**
     * SHARED-COPY-GUARD-EVERY-ENTRY 2: a started worker on a data root whose marker names its own
     * checkout, the main checkout's, brings an older copy a person swaps in up to its schema at the
     * next request, the way its own start would, rather than serve the copy at a schema older than
     * its code until it restarts. A root without the marker, which is every install's, gets no such
     * check, so a started worker there keeps the copy as it is.
     */
    #[DataProvider('markedRoots')]
    public function testAStartedWorkerBringsAnOlderCopySwappedInUpOnlyOnAMarkedRoot(bool $marked, int $after): void
    {
        $built = new Bootstrap();
        $built->initialize();
        self::assertSame(SchemaMigrator::SCHEMA_VERSION, $this->schemaVersion(), 'A fresh copy was built at the code\'s schema.');
        if ($marked) {
            $this->markRoot(AppDataRoot::programRoot());
        }
        $worker = new Bootstrap();
        $worker->initialize();

        $main = new SqliteConnection($this->root . '/db/tabularr.db');
        self::assertTrue($main->exec('PRAGMA user_version = ' . (SchemaMigrator::SCHEMA_VERSION - 1)));
        $main->close();
        $worker->initialize();

        self::assertSame($after, $this->schemaVersion());
        self::assertNull($worker->sharedCopyRefusal(), 'The checkout the marker names is never held.');
    }

    /**
     * 726-REVIEW-STAGED-SECOND-ROUND 2: a data root with no marker of its own whose config.json
     * names the shared copy's folder in `db_dir` is held by the marker in that folder, as the
     * main checkout's root is, and leaves the copy as it was.
     */
    public function testARootThatNamesTheSharedCopysFolderIsHeldByTheFoldersMarker(): void
    {
        $sharedFolder = $this->createTemporaryDirectory('shared-databases');
        $this->writeConfig($sharedFolder);
        $this->seed($sharedFolder, SchemaMigrator::SCHEMA_VERSION + 1);
        $this->markFolder($sharedFolder, $this->createTemporaryDirectory('main-checkout'));
        $before = $this->fingerprints($sharedFolder);

        $kernel = new WebKernel(new Bootstrap());
        $kernel->warmRuntimeBootstrap();
        $page = $kernel->handle(new Request('GET', '/'));

        self::assertFileDoesNotExist($this->root . '/shared-copy.json', 'The data root carries no marker of its own.');
        self::assertSame(503, $page->getStatusCode());
        self::assertStringContainsString('This preview leaves the shared database copy alone', $page->getBody());
        self::assertStringContainsString('which is newer than this worktree', $page->getBody());
        self::assertSame($before, $this->fingerprints($sharedFolder), 'The copy and its runtime.db are untouched.');
    }

    /**
     * 726-REVIEW-STAGED-SECOND-ROUND 2, option D: a held start that may open the copy, at its own
     * schema, never imports its own data root's libraries and connections into it, so the copy
     * keeps the connections, libraries, and settings rows the main checkout's root gave it,
     * whatever another root that names its folder lists.
     */
    public function testAHeldStartLeavesTheCopysConnectionsAndSettingsAsTheyWere(): void
    {
        $sharedFolder = $this->createTemporaryDirectory('shared-databases');
        $this->writeConfig($sharedFolder, ['main_sonarr' => ['id' => 'main_sonarr', 'name' => 'Main Sonarr', 'type' => 'sonarr', 'address' => '127.0.0.1:1', 'api_key' => 'main-key']]);
        (new WebKernel(new Bootstrap()))->warmRuntimeBootstrap();
        self::assertSame(['main_sonarr'], array_column($this->rows($sharedFolder, 'connections'), 'config_key'), 'The main root\'s start imported its connection into the copy.');
        $this->markFolder($sharedFolder, $this->createTemporaryDirectory('main-checkout'));

        $this->root = $this->createTemporaryDirectory('private-root');
        mkdir($this->root . '/log');
        putenv(AppDataRoot::ENV_VAR . '=' . $this->root);
        AppDataRoot::resetForTests();
        $this->writeConfig($sharedFolder, ['dummy_sonarr' => ['id' => 'dummy_sonarr', 'name' => 'Dummy Sonarr', 'type' => 'sonarr', 'address' => '127.0.0.1:2', 'api_key' => 'dummy-key']]);
        $before = array_map(fn(string $table): array => $this->rows($sharedFolder, $table), ['connections', 'libraries', 'app_settings']);

        $kernel = new WebKernel(new Bootstrap());
        $kernel->warmRuntimeBootstrap();
        $served = $kernel->handle(new Request('GET', '/settings', [], ['Host' => 'localhost:7676']));

        self::assertNotSame(503, $served->getStatusCode(), 'The copy at the code\'s schema is served.');
        self::assertSame($before, array_map(fn(string $table): array => $this->rows($sharedFolder, $table), ['connections', 'libraries', 'app_settings']));
    }

    /** @return iterable<string, array{bool, int}> */
    public static function markedRoots(): iterable
    {
        yield 'the main checkout on its marked root' => [true, SchemaMigrator::SCHEMA_VERSION];
        yield 'a root without the marker' => [false, SchemaMigrator::SCHEMA_VERSION - 1];
    }

    private function schemaVersion(): int
    {
        $database = new SqliteConnection($this->root . '/db/tabularr.db', SQLITE3_OPEN_READONLY);
        $version = (int) $database->querySingle('PRAGMA user_version');
        $database->close();

        return $version;
    }

    /**
     * Each file in the folder, by name, with a hash of its bytes.
     *
     * @return array<string, string>
     */
    private function fingerprints(string $folder): array
    {
        $hashes = [];
        foreach (scandir($folder) ?: [] as $name) {
            if (is_file($folder . '/' . $name)) {
                $hashes[$name] = (string) hash_file('sha256', $folder . '/' . $name);
            }
        }

        return $hashes;
    }

    /**
     * Writes the data root's config.json, whose `db_dir` is `$databaseFolder` or the root's own
     * `db`, with `$connections`.
     *
     * @param array<string, array<string, string>> $connections
     */
    private function writeConfig(?string $databaseFolder = null, array $connections = []): void
    {
        $template = (new ConfigDocumentLoader())->load(dirname(__DIR__, 3) . '/src/Config/.config.json.template');
        if ($template->isFailure()) {
            self::fail('The bundled config template is unreadable: ' . $template->getMessage());
        }

        $config = $template->getValue();
        $global = is_array($config['global_config'] ?? null) ? $config['global_config'] : [];
        $global['log_dir'] = $this->root . '/log';
        $global['db_dir'] = $databaseFolder ?? $this->root . '/db';
        $config['global_config'] = $global;
        $config['libraries'] = [];
        $config['connections'] = $connections;

        file_put_contents($this->root . '/config.json', (string) json_encode($config, JSON_PRETTY_PRINT));
        // A new database imports its libraries and connections from the copy, not from config.json.
        ConfigJsonLibraries::moveIntoTheCopy($this->root . '/config.json');
    }

    /** Seeds a copy at `$version` and a runtime.db at the code's runtime schema in `$folder`. */
    private function seed(string $folder, int $version): void
    {
        $seeded = new SqliteConnection($folder . '/tabularr.db');
        MigrationV81Fixture::load($seeded);
        self::assertTrue($seeded->exec('PRAGMA user_version = ' . $version));
        $seeded->close();
        $runtime = new SqliteConnection($folder . '/runtime.db');
        $runtime->exec('CREATE TABLE job_logs (id INTEGER PRIMARY KEY)');
        $runtime->exec('PRAGMA user_version = ' . RuntimeSchemaMigrator::SCHEMA_VERSION);
        $runtime->close();
    }

    /**
     * Every row of `$table` in the copy in `$folder`, read without changing it.
     *
     * @return list<array<string, mixed>>
     */
    private function rows(string $folder, string $table): array
    {
        $database = new SqliteConnection($folder . '/tabularr.db', SQLITE3_OPEN_READONLY);
        $result = $database->query('SELECT * FROM ' . $table . ' ORDER BY rowid');
        $rows = [];
        while ($result !== false && is_array($row = $result->fetchArray(SQLITE3_ASSOC))) {
            $rows[] = $row;
        }
        $database->close();

        return $rows;
    }

    /**
     * Writes the marker `tools/preview-server.php` writes into the folder of the main checkout's
     * database copy, naming `$checkout`.
     */
    private function markFolder(string $folder, string $checkout): void
    {
        file_put_contents($folder . '/shared-copy.json', (string) json_encode(['reference_checkout' => str_replace('\\', '/', $checkout)]));
    }

    /**
     * Writes the marker the main checkout's data root carries, naming `$checkout`, in the form
     * `tools/preview-server.php` writes it.
     */
    private function markRoot(string $checkout): void
    {
        file_put_contents($this->root . '/shared-copy.json', (string) json_encode(['reference_checkout' => str_replace('\\', '/', $checkout)]));
    }
}
