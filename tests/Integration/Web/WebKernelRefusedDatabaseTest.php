<?php

declare(strict_types=1);

namespace Tests\Integration\Web;

use App\Config\AppDataRoot;
use App\Config\Loading\ConfigDocumentLoader;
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
use Tests\Support\MigrationV81Fixture;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A web start on a database below the migration floor or from a newer release, through the
 * real kernel and its logs.
 *
 * The start runs every boot path a FrankenPHP worker runs: the warm bootstrap, the background
 * services, the banner and requests for a page, health, the gate's status and the API. It
 * must read no table of the refused database, so the log holds one warning saying why the app
 * waits and no error, and runtime.db is left as it was. Separate processes keep the session
 * each request starts, and the data root, out of the rest of the run.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class WebKernelRefusedDatabaseTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $root;

    /** @var list<string> */
    private array $stderr = [];

    protected function setUp(): void
    {
        $this->root = $this->createTemporaryDirectory('too-old-start');
        foreach (['log', 'db'] as $directory) {
            mkdir($this->root . '/' . $directory);
        }
        putenv('TABULARR_DB_PATH');
        putenv(AppDataRoot::ENV_VAR . '=' . $this->root);
        AppDataRoot::resetForTests();
        BootError::setStderrSink(function (string $line): void {
            $this->stderr[] = $line;
        });
        $this->writeConfig();
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    }

    protected function tearDown(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
        BootError::setStderrSink(null);
        putenv(AppDataRoot::ENV_VAR);
        AppDataRoot::resetForTests();
    }

    /** @return iterable<string, array{string, string}> */
    public static function refusedDatabases(): iterable
    {
        yield 'a v80 schema' => ['v80', 'too_old'];
        yield 'a database with none of Tabularr\'s tables' => ['foreign', 'too_old'];
        yield 'a schema from a newer release' => ['newer', 'too_new'];
    }

    #[DataProvider('refusedDatabases')]
    public function testTheStartWaitsAtTheGateAndReadsNoTable(string $shape, string $gateState): void
    {
        $databasePath = $this->root . '/db/tabularr.db';
        $seeded = new SqliteConnection($databasePath);
        $this->seed($seeded, $shape);
        $version = (int) $seeded->querySingle('PRAGMA user_version');
        $tables = $this->tableNames($seeded);
        $seeded->close();
        $runtime = new SqliteConnection($this->root . '/db/runtime.db');
        $runtime->exec('CREATE TABLE job_logs (id INTEGER PRIMARY KEY)');
        $runtime->exec('PRAGMA user_version = 17');
        $runtime->close();
        $runtimeBefore = (string) hash_file('sha256', $this->root . '/db/runtime.db');

        $kernel = new WebKernel(new Bootstrap());
        $kernel->warmRuntimeBootstrap();
        $background = $kernel->ensureBackgroundServices();
        $kernel->logStartupBanner($background);
        $page = $kernel->handle(new Request('GET', '/'));
        $health = $kernel->handle(new Request('GET', '/api/health'));
        $status = $kernel->handle(new Request('GET', '/migration-status'));
        $api = $kernel->handle(new Request('POST', '/ui/tasks/launch', [], ['Accept' => 'application/json']));

        $log = $this->appLog();
        self::assertSame([], $this->linesAt('ERROR', $log), 'Nothing reads a table of the old database.');
        $warnings = $this->linesAt('WARNING', $log);
        self::assertCount(1, $warnings, implode("\n", $warnings));
        self::assertStringContainsString(
            $gateState === 'too_old'
                ? sprintf('The database is at schema v%d, and the oldest schema this release updates is v%d.', $version, SchemaMigrator::MIN_SUPPORTED_VERSION)
                : sprintf('The database is at schema v%d, and this release reads schemas up to v%d, so a newer release of Tabularr created it.', $version, SchemaMigrator::SCHEMA_VERSION),
            $warnings[0],
        );
        self::assertStringContainsString($databasePath, str_replace('\\', '/', $warnings[0]));

        self::assertStringContainsString('Background runner not started', $background);
        self::assertStringContainsString(
            'Background runner not started, because the migration gate refused',
            implode('', $this->stderr),
            'The banner carries the reason to stderr, which is the journal under systemd.',
        );
        self::assertSame(503, $page->getStatusCode());
        self::assertStringContainsString(
            $gateState === 'too_old' ? 'This database is too old for this version' : 'This database comes from a newer release',
            $page->getBody(),
        );
        self::assertStringNotContainsString('fail', strtolower(strip_tags((string) preg_replace('#<script.*?</script>#s', '', $page->getBody()))), 'No step ran, so none failed.');

        self::assertSame(503, $health->getStatusCode(), 'A database this release cannot open waits for a person.');
        $healthBody = json_decode($health->getBody(), true);
        self::assertIsArray($healthBody);
        self::assertSame(
            [false, 'tabularr', $gateState],
            [$healthBody['ok'] ?? null, $healthBody['service'] ?? null, $healthBody['status'] ?? null],
            'The body names Tabularr, which the desktop window and the Windows launcher open on.',
        );

        $state = json_decode($status->getBody(), true);
        self::assertIsArray($state);
        self::assertSame(
            [$gateState, $version, $gateState === 'too_old' ? SchemaMigrator::MIN_SUPPORTED_VERSION : 0, 0],
            [$state['status'] ?? null, $state['currentVersion'] ?? null, $state['oldestVersion'] ?? null, $state['stepsTotal'] ?? null],
        );

        self::assertSame(503, $api->getStatusCode());
        $apiBody = json_decode($api->getBody(), true);
        self::assertIsArray($apiBody);
        self::assertSame('migration_' . $gateState, $apiBody['code'] ?? null);

        $after = new SqliteConnection($databasePath, SQLITE3_OPEN_READONLY);
        self::assertSame($version, (int) $after->querySingle('PRAGMA user_version'), 'The database is never stamped.');
        self::assertSame($tables, $this->tableNames($after), 'The database gains and loses no table.');
        $after->close();
        self::assertSame($runtimeBefore, hash_file('sha256', $this->root . '/db/runtime.db'), 'runtime.db is not attached or migrated.');
    }

    /**
     * A client outside the network gets the network refusal while the gate holds, not the
     * gate page or its status, and the refusal reads no table either.
     */
    public function testARemoteClientIsRefusedBeforeTheGate(): void
    {
        $seeded = new SqliteConnection($this->root . '/db/tabularr.db');
        $this->seed($seeded, 'v80');
        $seeded->close();
        $_SERVER['REMOTE_ADDR'] = '203.0.113.9';

        $kernel = new WebKernel(new Bootstrap());
        $kernel->warmRuntimeBootstrap();
        $page = $kernel->handle(new Request('GET', '/'));
        $status = $kernel->handle(new Request('GET', '/migration-status', [], ['Accept' => 'application/json']));
        $health = $kernel->handle(new Request('GET', '/api/health'));

        self::assertSame([403, 403, 403], [$page->getStatusCode(), $status->getStatusCode(), $health->getStatusCode()]);
        self::assertStringContainsString('Local Network Only', $page->getBody());
        self::assertStringNotContainsString('database', strtolower($page->getBody()), 'The refusal says nothing about Tabularr.');
        $healthBody = json_decode($health->getBody(), true);
        self::assertIsArray($healthBody);
        self::assertSame('remote_access_refused', $healthBody['code'] ?? null);
        self::assertSame([], $this->linesAt('ERROR', $this->appLog()), 'Nothing reads a table of the old database.');
    }

    /**
     * A v80 shape is a v81 schema stamped v80. Its app_settings has no deleted_at, the column
     * whose absence filled a 3859 install's log with AppSettingsRepository errors. The foreign
     * shape holds no table the app knows, so any read of any table would log an error. The newer
     * shape is the same v81 schema stamped above this release, so a read of a column the code
     * expects logs an error there too.
     */
    private function seed(SqliteConnection $db, string $shape): void
    {
        if ($shape === 'newer') {
            MigrationV81Fixture::load($db);
            self::assertTrue($db->exec('PRAGMA user_version = ' . (SchemaMigrator::SCHEMA_VERSION + 1)));

            return;
        }
        if ($shape === 'v80') {
            MigrationV81Fixture::load($db);
            self::assertTrue($db->exec("INSERT INTO app_settings (setting_key, setting_value) VALUES ('general.timezone', 'UTC')"));
            self::assertTrue($db->exec('PRAGMA user_version = ' . (SchemaMigrator::MIN_SUPPORTED_VERSION - 1)));

            return;
        }

        self::assertTrue($db->exec('CREATE TABLE media_episodes (id INTEGER PRIMARY KEY)'));
        self::assertTrue($db->exec('PRAGMA user_version = 80'));
    }

    private function writeConfig(): void
    {
        $template = (new ConfigDocumentLoader())->load(dirname(__DIR__, 3) . '/src/Config/.config.json.template');
        if ($template->isFailure()) {
            self::fail('The bundled config template is unreadable: ' . $template->getMessage());
        }

        $config = $template->getValue();
        $global = is_array($config['global_config'] ?? null) ? $config['global_config'] : [];
        $global['log_dir'] = $this->root . '/log';
        $global['db_dir'] = $this->root . '/db';
        $config['global_config'] = $global;
        $config['libraries'] = [];
        $config['connections'] = [];

        file_put_contents($this->root . '/config.json', (string) json_encode($config, JSON_PRETTY_PRINT));
    }

    /** Every line of every log file the start wrote. */
    private function appLog(): string
    {
        $text = '';
        foreach (glob($this->root . '/log/*.log') ?: [] as $file) {
            $text .= (string) file_get_contents($file);
        }

        return $text;
    }

    /**
     * The lines written at `$level`, one per record, from the shared app.log.
     *
     * @return list<string>
     */
    private function linesAt(string $level, string $log): array
    {
        $appLog = (string) @file_get_contents($this->root . '/log/app.log');
        self::assertNotSame('', $appLog . $log, 'The start wrote a log.');

        return array_values(array_filter(
            preg_split('/\R/', $appLog) ?: [],
            static fn(string $line): bool => str_starts_with($line, '[' . $level . ']'),
        ));
    }

    /** @return list<string> */
    private function tableNames(SqliteConnection $db): array
    {
        $rows = $db->query("SELECT name FROM sqlite_master WHERE type = 'table' ORDER BY name");
        self::assertNotFalse($rows);
        $names = [];
        while (($row = $rows->fetchArray(SQLITE3_ASSOC)) !== false) {
            $names[] = is_string($row['name'] ?? null) ? $row['name'] : '';
        }
        $rows->finalize();

        return $names;
    }
}
