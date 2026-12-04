<?php

declare(strict_types=1);

namespace Tests\Integration\Web;

use App\Config\AppDataRoot;
use App\Config\Loading\ConfigDocumentLoader;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\BootError;
use App\Kernel\Bootstrap;
use App\Web\WebKernel;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A web worker's start reaches Events at the start, through the real kernel's warm bootstrap.
 *
 * A worker records "Tabularr started" as it boots and once flushed it only after its
 * first request. A worker that waited an hour for one wrote the row an hour late, past the
 * repeat window, so one start showed twice. Two workers booting together count one
 * row. Separate processes keep each kernel's data root out of the rest of the run.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class WebKernelStartEventTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $root;

    protected function setUp(): void
    {
        $this->root = $this->createTemporaryDirectory('start-event');
        foreach (['log', 'db'] as $directory) {
            mkdir($this->root . '/' . $directory);
        }
        putenv('TABULARR_DB_PATH');
        putenv(AppDataRoot::ENV_VAR . '=' . $this->root);
        AppDataRoot::resetForTests();
        BootError::setStderrSink(static function (string $line): void {});
        $this->writeConfig();
    }

    protected function tearDown(): void
    {
        BootError::setStderrSink(null);
        putenv(AppDataRoot::ENV_VAR);
        AppDataRoot::resetForTests();
    }

    public function testTheStartIsOnEventsBeforeAnyRequest(): void
    {
        (new WebKernel(new Bootstrap()))->warmRuntimeBootstrap();

        self::assertSame([['app.started', 1]], $this->startRows());
    }

    public function testTwoWorkersBootingTogetherCountOneRow(): void
    {
        (new WebKernel(new Bootstrap()))->warmRuntimeBootstrap();
        (new WebKernel(new Bootstrap()))->warmRuntimeBootstrap();

        self::assertSame([['app.started', 2]], $this->startRows());
    }

    /** @return list<array{string, int}> The kind and repeat count of each start row. */
    private function startRows(): array
    {
        $runtime = new SqliteConnection($this->root . '/db/runtime.db', SQLITE3_OPEN_READONLY);
        $result = $runtime->query("SELECT kind, repeat_count FROM events WHERE kind = 'app.started' ORDER BY id");
        self::assertNotFalse($result);
        $rows = [];
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $rows[] = [is_string($row['kind'] ?? null) ? $row['kind'] : '', is_int($row['repeat_count'] ?? null) ? $row['repeat_count'] : -1];
        }
        $result->finalize();
        $runtime->close();

        return $rows;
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
