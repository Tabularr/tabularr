<?php

declare(strict_types=1);

namespace Tests\Integration\Kernel;

use App\Config\AppDataRoot;
use App\Config\Loading\ConfigDocumentLoader;
use App\Core\Database\DatabaseFileInspector;
use App\Core\Database\DatabaseFileState;
use App\Core\Database\DatabaseOpenedRecord;
use App\Core\Database\MainDatabase;
use App\Core\Database\NewDatabaseConsent;
use App\Core\Events\EventFlusher;
use App\Kernel\Bootstrap;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Database\DatabaseFileFixtures;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Who builds the main database when it is missing, driven through the real container.
 *
 * A start that stops at a lost database logs an error, which becomes an event, and landing an
 * event opens the database. Nothing in a stopped container may create the file that way.
 */
final class BootstrapMissingDatabaseTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $dbPath;
    private string $configPath;
    private ?Bootstrap $bootstrap = null;

    protected function setUp(): void
    {
        $root = $this->createTemporaryDirectory('missing-database');
        foreach (['log', 'db', 'trash', 'temp', 'data', 'media'] as $sub) {
            mkdir($root . '/' . $sub, 0777, true);
        }
        $template = (new ConfigDocumentLoader())->load(__DIR__ . '/../../../src/Config/.config.json.template');
        self::assertTrue($template->isSuccess(), $template->getMessage());
        $document = $template->getValue();
        /** @var array<string, mixed> $global */
        $global = is_array($document['global_config'] ?? null) ? $document['global_config'] : [];
        $global['log_dir'] = $root . '/log';
        $global['db_dir'] = $root . '/db';
        $global['trash_dir'] = $root . '/trash';
        $global['temp_dir'] = $root . '/temp';
        $global['transcode_dir'] = $root . '/temp';
        $document['global_config'] = $global;
        $document['libraries'] = [['id' => 'movies', 'name' => 'Movies', 'media_type' => 'movie', 'paths' => [['path' => $root . '/media']]]];
        $document['connections'] = [];
        $this->configPath = $root . '/config.json';
        file_put_contents($this->configPath, json_encode($document, JSON_PRETTY_PRINT));

        $this->dbPath = $root . '/db/tabularr.db';
        putenv('TABULARR_DB_PATH=' . $this->dbPath);
        putenv(AppDataRoot::ENV_VAR . '=' . $root . '/data');
        AppDataRoot::resetForTests();
    }

    protected function tearDown(): void
    {
        $this->bootstrap = null;
        gc_collect_cycles();
        putenv('TABULARR_DB_PATH');
        putenv(AppDataRoot::ENV_VAR);
        AppDataRoot::resetForTests();
    }

    /** @return iterable<string, array{\Closure(string): mixed, DatabaseFileState}> */
    public static function lostDatabases(): iterable
    {
        yield 'missing' => [static function (string $path): void {}, DatabaseFileState::Missing];
        yield 'no bytes' => [static fn(string $path) => file_put_contents($path, ''), DatabaseFileState::Empty];
        yield 'left by an older version with no tables' => [static fn(string $path) => DatabaseFileFixtures::headerOnly($path), DatabaseFileState::Empty];
    }

    /** @param \Closure(string): mixed $lose */
    #[DataProvider('lostDatabases')]
    public function testAStoppedStartLeavesTheLostDatabaseAsItIs(\Closure $lose, DatabaseFileState $expected): void
    {
        DatabaseOpenedRecord::in(AppDataRoot::runtimeDir())->record($this->dbPath);
        $lose($this->dbPath);
        $before = $this->bytes();

        $container = $this->boot()->getContainer();

        self::assertNotNull($this->bootstrap?->databaseUnavailable());
        foreach ([MainDatabase::class, EventFlusher::class] as $service) {
            $refusal = '';
            try {
                $container->get($service);
            } catch (\Throwable $throwable) {
                $refusal = $throwable->getMessage();
                (new SpyLogger())->error($refusal);
            }
            self::assertStringContainsString('Tabularr stopped before opening its database', $refusal, $service);
        }
        self::assertSame($before, $this->bytes());

        // The next start stops as well, because nothing was put there in between.
        $again = $this->boot()->databaseUnavailable();
        self::assertNotNull($again);
        self::assertSame($expected, $again->inspection->state);
        self::assertTrue($again->offersChoices);
    }

    public function testAFirstStartBuildsItsDatabase(): void
    {
        self::assertNull($this->boot()->databaseUnavailable());

        self::assertSame(DatabaseFileState::Usable, $this->state());
        self::assertFileExists(dirname($this->dbPath) . '/runtime.db');
    }

    public function testAChoiceToStartANewDatabaseBuildsOneAndIsUsedUp(): void
    {
        DatabaseOpenedRecord::in(AppDataRoot::runtimeDir())->record($this->dbPath);
        $consent = NewDatabaseConsent::in(AppDataRoot::runtimeDir());
        self::assertTrue($consent->grant());

        self::assertNull($this->boot()->databaseUnavailable());

        self::assertSame(DatabaseFileState::Usable, $this->state());
        self::assertFalse($consent->granted(), 'A database lost after this one was built stops a start again.');
    }

    /** A full disk is the usual cause. A read-only file refuses the same writes. */
    public function testABuildThatFailsIsNotRecordedAndIsTriedAgain(): void
    {
        $consent = NewDatabaseConsent::in(AppDataRoot::runtimeDir());
        self::assertTrue($consent->grant());
        $opened = DatabaseOpenedRecord::in(AppDataRoot::runtimeDir());
        DatabaseFileFixtures::headerOnly($this->dbPath);
        chmod($this->dbPath, 0444);
        if (is_writable($this->dbPath)) {
            chmod($this->dbPath, 0644);
            self::markTestSkipped('This account writes read-only files.');
        }

        try {
            $this->boot();
        } catch (\Throwable $throwable) {
            // A boot may end at a later query on the tables that were not built.
            (new SpyLogger())->error($throwable->getMessage());
        }
        $this->bootstrap = null;
        gc_collect_cycles();
        chmod($this->dbPath, 0644);

        self::assertSame(DatabaseFileState::Empty, $this->state());
        self::assertFalse($opened->exists(), 'A database that was not built was never opened.');
        self::assertTrue($consent->granted(), 'The choice waits for the build that works.');

        self::assertNull($this->boot()->databaseUnavailable());
        self::assertSame(DatabaseFileState::Usable, $this->state());
        self::assertTrue($opened->exists());
        self::assertFalse($consent->granted());
    }

    public function testAMissingRuntimeDatabaseIsMadeAndDoesNotHideTheMissingMainOne(): void
    {
        DatabaseOpenedRecord::in(AppDataRoot::runtimeDir())->record($this->dbPath);

        self::assertNotNull($this->boot()->databaseUnavailable());
        self::assertFileDoesNotExist(dirname($this->dbPath) . '/runtime.db', 'A stopped start builds neither file.');

        self::assertTrue(NewDatabaseConsent::in(AppDataRoot::runtimeDir())->grant());
        $this->boot();
        $this->bootstrap = null;
        gc_collect_cycles();
        $this->removeDatabase($this->runtimePath());

        self::assertNull($this->boot()->databaseUnavailable());
        self::assertFileExists($this->runtimePath());

        $this->bootstrap = null;
        gc_collect_cycles();
        $this->removeDatabase($this->dbPath);

        $unavailable = $this->boot()->databaseUnavailable();
        self::assertNotNull($unavailable, 'A sound runtime.db does not stand in for the main database.');
        self::assertSame(DatabaseFileState::Missing, $unavailable->inspection->state);
    }

    private function boot(): Bootstrap
    {
        $this->bootstrap = new Bootstrap();
        $this->bootstrap->initialize(['silent' => true], $this->configPath);

        return $this->bootstrap;
    }

    private function runtimePath(): string
    {
        return dirname($this->dbPath) . '/runtime.db';
    }

    private function removeDatabase(string $path): void
    {
        foreach (['', '-wal', '-shm'] as $suffix) {
            if (is_file($path . $suffix)) {
                self::assertTrue(unlink($path . $suffix), $path . $suffix);
            }
        }
    }

    private function state(): DatabaseFileState
    {
        return (new DatabaseFileInspector(new SpyLogger()))->inspect($this->dbPath)->state;
    }

    private function bytes(): ?string
    {
        clearstatcache();

        return is_file($this->dbPath) ? (string) file_get_contents($this->dbPath) : null;
    }
}
