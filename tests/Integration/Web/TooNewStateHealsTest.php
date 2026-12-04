<?php

declare(strict_types=1);

namespace Tests\Integration\Web;

use App\Config\AppDataRoot;
use App\Config\Loading\ConfigDocumentLoader;
use App\Core\Background\BackgroundSupervisor;
use App\Core\Database\Migration\MigrationState;
use App\Core\Database\Migration\MigrationStatus;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\BootError;
use App\Kernel\Bootstrap;
use App\Web\Http\Request;
use App\Web\WebKernel;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A `too_new` migration state that does not match the database, through the real kernel.
 *
 * The state file says the database comes from a newer version, and every request then answers
 * 503 until something clears it. A state written wrongly, by hand or by a process that read the
 * database through a connection to a file that had already been replaced, must not hold an app
 * whose database this version reads, so the next request finds the state wrong and clears it.
 * A state that is right stays. Separate processes keep the data root out of the rest of the run.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class TooNewStateHealsTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $root;

    protected function setUp(): void
    {
        $this->root = $this->createTemporaryDirectory('too-new-heals');
        foreach (['log', 'db'] as $directory) {
            mkdir($this->root . '/' . $directory);
        }
        putenv('TABULARR_DB_PATH');
        putenv(BackgroundSupervisor::DISABLED_ENV . '=1');
        putenv(AppDataRoot::ENV_VAR . '=' . $this->root);
        AppDataRoot::resetForTests();
        BootError::setStderrSink(static function (string $line): void {});
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $this->writeConfig();
    }

    protected function tearDown(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
        BootError::setStderrSink(null);
        putenv(BackgroundSupervisor::DISABLED_ENV);
        putenv(AppDataRoot::ENV_VAR);
        AppDataRoot::resetForTests();
    }

    /** A worker that started on its own database serves again at the next request. */
    public function testAStateWrittenWronglyUnderARunningWorkerIsClearedAtTheNextRequest(): void
    {
        $kernel = $this->startedKernel();
        $this->writeTooNewState();

        $health = $kernel->handle(new Request('GET', '/api/health'));
        $page = $kernel->handle(new Request('GET', '/settings/backups'));

        self::assertSame(200, $health->getStatusCode(), $health->getBody());
        self::assertNotSame(503, $page->getStatusCode(), 'The page is served, not held at the gate.');
        self::assertNotSame(MigrationStatus::TooNew, $this->state()->read()->status);
        self::assertStringContainsString(
            sprintf('reads it at schema v%d', SchemaMigrator::SCHEMA_VERSION),
            $this->appLog(),
            'The log says why the state was cleared.',
        );
    }

    /** A worker whose start the state held answers too, because its start runs again. */
    public function testAStateWrittenWronglyBeforeTheStartIsClearedByTheStart(): void
    {
        $this->startedKernel();
        $this->writeTooNewState();

        $kernel = new WebKernel(new Bootstrap());
        $kernel->warmRuntimeBootstrap();
        $health = $kernel->handle(new Request('GET', '/api/health'));

        self::assertSame(200, $health->getStatusCode(), $health->getBody());
        self::assertNotSame(MigrationStatus::TooNew, $this->state()->read()->status);
    }

    /**
     * A process whose own start stopped at a newer schema, and so never ran the settings
     * hydrator, starts again in full once the database reads at this version's schema, through
     * a connection opened again rather than the one that read the newer schema.
     */
    public function testAStartThatStoppedAtANewerSchemaRunsAgainOnceTheDatabaseReads(): void
    {
        $this->startedKernel();
        $this->stampSchema(SchemaMigrator::SCHEMA_VERSION + 1);
        $bootstrap = new Bootstrap();
        $bootstrap->initialize(['silent' => true, 'formatting' => false]);
        self::assertTrue($bootstrap->databaseRefused(), 'The start stops at the newer schema.');
        self::assertSame(MigrationStatus::TooNew, $this->state()->read()->status);

        $this->stampSchema(SchemaMigrator::SCHEMA_VERSION);
        $bootstrap->initialize(['silent' => true, 'formatting' => false]);

        self::assertFalse($bootstrap->databaseRefused(), 'The start ran again and reached the end.');
        self::assertNotSame(MigrationStatus::TooNew, $this->state()->read()->status);
    }

    /** A database a newer version wrote keeps its state, request after request. */
    public function testAStateThatMatchesTheDatabaseStays(): void
    {
        $kernel = $this->startedKernel();
        $this->stampSchema(SchemaMigrator::SCHEMA_VERSION + 1);
        $this->writeTooNewState();

        $first = $kernel->handle(new Request('GET', '/api/health'));
        $second = $kernel->handle(new Request('GET', '/api/health'));

        self::assertSame([503, 503], [$first->getStatusCode(), $second->getStatusCode()]);
        self::assertSame(MigrationStatus::TooNew, $this->state()->read()->status);
    }

    private function startedKernel(): WebKernel
    {
        $kernel = new WebKernel(new Bootstrap());
        $kernel->warmRuntimeBootstrap();
        $health = $kernel->handle(new Request('GET', '/api/health'));
        self::assertSame(200, $health->getStatusCode(), 'The fresh install starts: ' . $health->getBody());
        self::assertFileExists($this->root . '/db/tabularr.db');

        return $kernel;
    }

    /** The state file as a process that read v(SCHEMA_VERSION + 1) through a stale connection writes it. */
    private function writeTooNewState(): void
    {
        $written = $this->state()->markTooNew(SchemaMigrator::SCHEMA_VERSION + 1, SchemaMigrator::SCHEMA_VERSION);
        self::assertTrue($written->isSuccess(), $written->getMessage());
    }

    private function stampSchema(int $version): void
    {
        $db = new SqliteConnection($this->root . '/db/tabularr.db');
        self::assertTrue($db->exec('PRAGMA user_version = ' . $version));
        $db->close();
    }

    private function state(): MigrationState
    {
        return new MigrationState(AppDataRoot::runtimeDir() . '/' . MigrationState::FILE_NAME);
    }

    private function appLog(): string
    {
        $text = '';
        foreach (glob($this->root . '/log/*.log') ?: [] as $file) {
            $text .= (string) file_get_contents($file);
        }

        return $text;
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
