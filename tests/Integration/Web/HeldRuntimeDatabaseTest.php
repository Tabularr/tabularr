<?php

declare(strict_types=1);

namespace Tests\Integration\Web;

use App\Config\AppDataRoot;
use App\Config\Loading\ConfigDocumentLoader;
use App\Config\SettingsRegistry;
use App\Core\Background\BackgroundSupervisor;
use App\Core\Database\RuntimeDatabase;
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
 * Holds the Folder, Flat, and Posters views of the Media Table, each with a filter of its own, to
 * the time they take while another process holds runtime.db, against the time they take with it
 * free. Their caches keep their bookkeeping in runtime.db, and each such write waited the whole
 * busy timeout of {@see SettingsRegistry::SQLITE_BUSY_TIMEOUT_MS} while runtime.db was held, which
 * held a Folder view of the database copy for about two minutes, and a Flat view's worker for 30
 * seconds more after its answer. A page now leaves such a write out once it has waited
 * {@see SettingsRegistry::RUNTIME_CACHE_WRITE_WAIT_MS}, and answers the same rows from its own
 * query.
 *
 * Each view is read with a filter no request read before, so every cache it fills is new, and the
 * work its answer leaves for after it is sent, such as the build of a Flat view's kept order, is
 * timed with it.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class HeldRuntimeDatabaseTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** The views a person reads, by the value of the request's `view`. */
    private const array VIEWS = ['folder', 'flat', 'posters'];

    /**
     * How much longer than with runtime.db free a view may take while it is held: a few writes
     * left out after their short wait, and the load of the machine. A write that waits out the busy
     * timeout takes 30 seconds, far past it.
     */
    private const float ALLOWED_EXTRA_SECONDS = 8 * SettingsRegistry::RUNTIME_CACHE_WRITE_WAIT_MS / 1000 + 2.0;

    private string $root;

    protected function setUp(): void
    {
        $this->root = $this->createTemporaryDirectory('held-runtime');
        foreach (['log', 'db', 'media/Shows'] as $directory) {
            mkdir($this->root . '/' . $directory, 0777, true);
        }
        putenv('TABULARR_DB_PATH');
        putenv(AppDataRoot::ENV_VAR . '=' . $this->root);
        putenv(BackgroundSupervisor::DISABLED_ENV . '=1');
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

    public function testEachViewAnswersTheSameRowsAsFastWhileAnotherProcessHoldsRuntimeDatabase(): void
    {
        $app = new Bootstrap();
        $kernel = new WebKernel($app);
        $kernel->warmRuntimeBootstrap();
        $this->seed();
        // The first request of the worker reads what every later one keeps, so neither timing pays it.
        $this->serve($kernel, 'flat', 0);

        $problems = [];
        $measured = [];
        $size = 1;
        foreach (self::VIEWS as $view) {
            $free = $this->serve($kernel, $view, $size++);
            $holder = new SqliteConnection($this->root . '/db/' . RuntimeDatabase::DB_FILE_NAME, SQLITE3_OPEN_READWRITE);
            self::assertTrue($holder->exec('BEGIN EXCLUSIVE'), 'The test could not hold runtime.db.');
            try {
                $held = $this->serve($kernel, $view, $size++);
            } finally {
                $holder->exec('ROLLBACK');
                $holder->close();
            }
            $measured[$view] = sprintf('free %.2f s, held %.2f s', $free['seconds'], $held['seconds']);
            if ($held['seconds'] > $free['seconds'] + self::ALLOWED_EXTRA_SECONDS) {
                $problems[] = sprintf('The %s view took %.2f s while runtime.db was held, against %.2f s with it free.', $view, $held['seconds'], $free['seconds']);
            }
            foreach (['with runtime.db free' => $free, 'while runtime.db was held' => $held] as $when => $served) {
                if ($served['status'] !== 200) {
                    $problems[] = sprintf('The %s view answered %d %s: %s', $view, $served['status'], $when, substr($served['body'], 0, 200));
                }
            }
            if ($held['body'] !== $free['body']) {
                $problems[] = sprintf('The %s view answered other rows while runtime.db was held.', $view);
            }
        }

        self::assertSame([], $problems, implode("\n", $problems) . "\nMeasured: " . (string) json_encode($measured));
    }

    /**
     * Serves one block of `$view` whose filter keeps the files larger than `$size` bytes, which
     * are all of them, runs the work its answer leaves for after it is sent, and gives the time both
     * took and the block's rows without the parts that name the filter.
     *
     * @return array{seconds: float, status: int, body: string}
     */
    private function serve(WebKernel $kernel, string $view, int $size): array
    {
        $filters = (string) json_encode([['source' => 'file', 'field' => 'file_size', 'operator' => 'gt', 'values' => [(string) $size], 'enabled' => true, 'connector' => 'and', 'id' => 'l0']]);
        $query = ['view' => $view, 'page' => '1', 'sort' => 'filename', 'dir' => 'asc', 'temp_filters' => $filters];
        $startedAt = hrtime(true);
        $response = $kernel->handle(new Request('GET', '/ui/media/rows', $query, ['Accept' => 'application/json', 'X-Requested-With' => 'XMLHttpRequest']));
        foreach ($response->afterSendWork() as $work) {
            $work();
        }
        $seconds = (hrtime(true) - $startedAt) / 1e9;

        return ['seconds' => $seconds, 'status' => $response->getStatusCode(), 'body' => (string) preg_replace('/\d{10,}|%22values%22[^&"]*|\\\\?"values\\\\?":\[[^\]]*\]/', '', $response->getBody())];
    }

    /** Three series of a few files each, in season folders, in the one library the configuration names. */
    private function seed(): void
    {
        $db = new SqliteConnection($this->root . '/db/tabularr.db');
        $libraryId = (int) $db->querySingle('SELECT id FROM libraries ORDER BY id LIMIT 1');
        self::assertGreaterThan(0, $libraryId, 'The start made no library row.');
        $db->exec('BEGIN');
        $fileId = 0;
        foreach (['Show One', 'Show Two', 'Show Three'] as $titleId => $title) {
            $folder = $this->root . '/media/Shows/' . $title;
            $this->insert($db, 'INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (:id, :title, :path, :kind, :at, :at)', [':id' => $titleId + 1, ':title' => $title, ':path' => $folder, ':kind' => 'series', ':at' => '2026-12-01 00:00:00']);
            $this->insert($db, 'INSERT INTO media_items (id, media_title_id, created_at, updated_at) VALUES (:id, :id, :at, :at)', [':id' => $titleId + 1, ':at' => '2026-12-01 00:00:00']);
            foreach (['Season 01/e1.mkv', 'Season 01/e2.mkv', 'Season 02/e1.mkv'] as $file) {
                $fileId++;
                $this->insert($db, 'INSERT INTO media_files (id, library_id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES (:id, :library, :item, :path, :name, :ext, 1048576, 1, :at)', [
                    ':id' => $fileId, ':library' => $libraryId, ':item' => $titleId + 1, ':path' => $folder . '/' . $file,
                    ':name' => basename($file), ':ext' => 'mkv', ':at' => '2026-12-01 00:00:00',
                ]);
            }
        }
        $db->exec('COMMIT');
        $db->close();
    }

    /** @param array<string, int|string> $values */
    private function insert(SqliteConnection $db, string $sql, array $values): void
    {
        $statement = $db->prepare($sql);
        self::assertNotFalse($statement, $db->lastErrorMsg());
        foreach ($values as $name => $value) {
            $statement->bindValue($name, $value, is_int($value) ? SQLITE3_INTEGER : SQLITE3_TEXT);
        }
        self::assertNotFalse($statement->execute(), $db->lastErrorMsg());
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
        $config['libraries'] = [['id' => 'shows', 'name' => 'Shows', 'paths' => [['path' => $this->root . '/media/Shows', 'media_type' => 'series']]]];

        file_put_contents($this->root . '/config.json', (string) json_encode($config, JSON_PRETTY_PRINT));
    }
}
