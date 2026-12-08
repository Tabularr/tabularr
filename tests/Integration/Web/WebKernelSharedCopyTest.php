<?php

declare(strict_types=1);

namespace Tests\Integration\Web;

use App\Config\AppDataRoot;
use App\Config\Loading\ConfigDocumentLoader;
use App\Core\Database\Migration\RuntimeSchemaMigrator;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\Migration\SharedCopyGuard;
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
 * A worktree's preview on the main checkout's data root, through the real kernel, with a copy it
 * may not change: one older than its code while its steps changed after the preview compared them
 * with develop, as a merge while the preview runs leaves them, and one newer than its code.
 *
 * The start runs every boot path a worker runs and then requests a page, the health check, and
 * the API. It starts no migration runner and writes no migration state, no backup, and no
 * migration claim into the root, and the copy and its runtime.db stay byte for byte as they were.
 * Separate processes keep the variable, the session, and the data root out of the rest of the run.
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
        putenv(SharedCopyGuard::ENV_VAR);
        putenv(AppDataRoot::ENV_VAR);
        AppDataRoot::resetForTests();
    }

    /** @return iterable<string, array{int, string}> */
    public static function heldCopies(): iterable
    {
        yield 'an older copy after the steps changed' => [SchemaMigrator::SCHEMA_VERSION - 1, 'changed after its preview started'];
        yield 'a copy newer than the code' => [SchemaMigrator::SCHEMA_VERSION + 1, 'which is newer than this worktree'];
    }

    #[DataProvider('heldCopies')]
    public function testThePreviewSaysWhyAndChangesNothingInTheRoot(int $version, string $reason): void
    {
        putenv(SharedCopyGuard::ENV_VAR . '=steps-compared-before-a-merge');
        $databasePath = $this->root . '/db/tabularr.db';
        $seeded = new SqliteConnection($databasePath);
        MigrationV81Fixture::load($seeded);
        self::assertTrue($seeded->exec('PRAGMA user_version = ' . $version));
        $seeded->close();
        $runtime = new SqliteConnection($this->root . '/db/runtime.db');
        $runtime->exec('CREATE TABLE job_logs (id INTEGER PRIMARY KEY)');
        $runtime->exec('PRAGMA user_version = ' . RuntimeSchemaMigrator::SCHEMA_VERSION);
        $runtime->close();
        $before = $this->fingerprints($this->root . '/db');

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

        self::assertSame($before, $this->fingerprints($this->root . '/db'), 'The copy and its runtime.db are untouched, and nothing was added beside them.');
        foreach (['runtime/migration-state.json', 'runtime/migration-runner.started', 'runtime/migrate.log'] as $written) {
            self::assertFileDoesNotExist($this->root . '/' . $written, 'No migration was announced or started.');
        }
        self::assertSame([], $this->fingerprints($this->root . '/backups'), 'No backup was made, and retention removed none.');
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
}
