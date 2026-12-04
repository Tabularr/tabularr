<?php

declare(strict_types=1);

namespace Tests\Integration\Kernel;

use App\Config\AppDataRoot;
use App\Config\Loading\ConfigDocumentLoader;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteFileSwap;
use App\Kernel\Bootstrap;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A start swaps a restore parked for it in before its startup check opens the database file.
 *
 * The check opens the outgoing file read-only, so on Windows a worker thread swapping meanwhile
 * was refused at its `-wal`, and a swap during another thread's open lost committed pages. A
 * check that runs first also judges a database the restore is about to replace, so a damaged one
 * stopped the start and the parked restore never landed.
 */
final class BootstrapParkedRestoreTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $dbPath;

    private string $configPath;

    protected function setUp(): void
    {
        $root = $this->createTemporaryDirectory('parked-restore');
        foreach (['log', 'db', 'trash', 'temp', 'data'] as $sub) {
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
        $document['libraries'] = [];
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
        gc_collect_cycles();
        putenv('TABULARR_DB_PATH');
        putenv(AppDataRoot::ENV_VAR);
        AppDataRoot::resetForTests();
    }

    public function testAParkedRestoreLandsBeforeTheStartupCheckJudgesTheOutgoingFile(): void
    {
        file_put_contents($this->dbPath, str_repeat('This file is not a database. ', 40));
        $restored = new SqliteConnection(SqliteFileSwap::pendingPath($this->dbPath));
        $restored->exec('CREATE TABLE restored_marker (value TEXT)');
        $restored->close();

        $bootstrap = new Bootstrap();
        $bootstrap->initialize([], $this->configPath);

        self::assertNull($bootstrap->databaseUnavailable(), 'the start judged the restored database, not the one it replaced');
        self::assertFileDoesNotExist(SqliteFileSwap::pendingPath($this->dbPath));
        $live = new SqliteConnection($this->dbPath, SQLITE3_OPEN_READONLY);
        self::assertSame(1, $live->querySingle("SELECT COUNT(*) FROM sqlite_master WHERE name = 'restored_marker'"));
        $live->close();
        unset($bootstrap);
    }
}
