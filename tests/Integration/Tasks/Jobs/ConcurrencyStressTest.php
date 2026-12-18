<?php

declare(strict_types=1);

namespace Tests\Integration\Tasks\Jobs;

use App\Config\Writing\LibrariesAndConnectionsCopy;
use App\Core\Database\SqliteConnection;
use App\Core\Process\ProcessEnvironment;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Several worker processes on one data root take queued jobs and the files in them, as task
 * workers do, while a worker that died holds a job, its lock, and a file. No two may change one
 * file at once, every job ends once, and the dead worker's hold ends.
 *
 * Half the runs list a registered file by its path and half by its library id, so the two kinds
 * of claim meet. Each process is the app booted by `tests/Support/Tasks/concurrency-stress-child.php`.
 */
final class ConcurrencyStressTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const int WORKERS = 6;
    private const int FILES = 6;
    private const int QUEUED = 30;
    private const int ROUNDS = 4;
    private const int SECONDS = 90;

    private string $root;

    protected function setUp(): void
    {
        $this->root = $this->createTemporaryDirectory('concurrency-stress');
        mkdir($this->root . '/databases');
        mkdir($this->root . '/trash');
        mkdir($this->root . '/media');
        $template = (string) file_get_contents(dirname(__DIR__, 4) . '/src/Config/.config.json.template');
        $config = json_decode(str_starts_with($template, "\xEF\xBB\xBF") ? substr($template, 3) : $template, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($config);
        self::assertIsArray($config['global_config']);
        $config['global_config']['db_dir'] = $this->root . '/databases';
        $config['global_config']['trash_dir'] = $this->root . '/trash';
        $config['global_config']['library_read_only'] = false;
        file_put_contents($this->root . '/config.json', json_encode($config, JSON_THROW_ON_ERROR));
        // The first start of the new database imports the library from the copy.
        file_put_contents($this->root . '/' . LibrariesAndConnectionsCopy::FILE_NAME, json_encode(['format' => LibrariesAndConnectionsCopy::FORMAT, 'connections' => new \stdClass(), 'libraries' => [[
            'id' => 'subtitles',
            'name' => 'Subtitles',
            'paths' => [['path' => $this->root . '/media', 'media_type' => 'movie', 'inotify_enabled' => false, 'media_servers' => []]],
        ]]], JSON_THROW_ON_ERROR));
    }

    public function testWorkersOnOneDataRootNeverChangeOneFileAtOnceAndEndEveryJob(): void
    {
        $this->runChild(['seed', (string) self::FILES, (string) self::QUEUED]);
        $this->runChild(['die']);
        self::assertFileExists($this->root . '/died');
        $died = (int) file_get_contents($this->root . '/died');

        $started = hrtime(true);
        $workers = [];
        for ($i = 0; $i < self::WORKERS; $i++) {
            $workers[] = $this->startChild(['work', (string) self::SECONDS, (string) self::ROUNDS]);
        }
        $waitUntil = time() + 60;
        while (count(glob($this->root . '/ready-*') ?: []) < self::WORKERS && time() < $waitUntil) {
            usleep(20_000);
        }
        touch($this->root . '/go');
        $exits = array_map($this->awaitChild(...), $workers);
        $seconds = (hrtime(true) - $started) / 1e9;

        $violations = is_file($this->root . '/violations.log') ? (string) file_get_contents($this->root . '/violations.log') : '';
        self::assertSame('', $violations, 'what the workers reported');
        foreach ($exits as [$code, $output]) {
            self::assertSame(0, $code, $output);
        }
        self::assertLessThan(self::SECONDS, $seconds);

        $database = new SqliteConnection($this->root . '/databases/tabularr.db', SQLITE3_OPEN_READONLY);
        $byStatus = [];
        $rows = $database->query('SELECT status, COUNT(*) AS n FROM jobs WHERE id <> ' . $died . ' GROUP BY status');
        self::assertNotFalse($rows);
        while (is_array($row = $rows->fetchArray(SQLITE3_ASSOC))) {
            self::assertIsString($row['status']);
            self::assertIsInt($row['n']);
            $byStatus[$row['status']] = $row['n'];
        }
        $rows->finalize();
        $diedStatus = $database->querySingle('SELECT status FROM jobs WHERE id = ' . $died);
        $locks = $database->querySingle('SELECT COUNT(*) FROM job_path_locks');
        $database->close();

        self::assertSame(['completed' => self::QUEUED + self::WORKERS * self::ROUNDS], $byStatus);
        self::assertContains($diedStatus, ['failed', 'canceled'], 'the job of the worker that died ends');
        self::assertSame(0, $locks, 'no job holds a file lock once every job has ended');
    }

    /** @param list<string> $arguments */
    private function runChild(array $arguments): void
    {
        [$code, $output] = $this->awaitChild($this->startChild($arguments));
        self::assertSame(0, $code, $output);
    }

    /**
     * @param list<string> $arguments
     * @return array{resource, array<int, resource>}
     */
    private function startChild(array $arguments): array
    {
        $environment = ProcessEnvironment::forChild(['TABULARR_DATA_DIR' => $this->root, 'TABULARR_DB_PATH' => '']);
        self::assertTrue($environment->isSuccess(), $environment->getMessage());
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__, 3) . '/Support/Tasks/concurrency-stress-child.php', ...$arguments],
            [0 => ['pipe', 'r'], 1 => ['file', $this->root . '/child-' . count(glob($this->root . '/child-*') ?: []) . '.log', 'a'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            $environment->getValue(),
        );
        self::assertIsResource($process);
        fclose($pipes[0]);

        return [$process, $pipes];
    }

    /**
     * @param array{resource, array<int, resource>} $child
     * @return array{int, string}
     */
    private function awaitChild(array $child): array
    {
        [$process, $pipes] = $child;
        $errors = (string) stream_get_contents($pipes[2]);
        fclose($pipes[2]);

        return [proc_close($process), $errors];
    }
}
