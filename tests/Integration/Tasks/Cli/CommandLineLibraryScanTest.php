<?php

declare(strict_types=1);

namespace Tests\Integration\Tasks\Cli;

use App\Core\Database\SqliteConnection;
use App\Core\Process\ProcessEnvironment;
use App\Core\Process\ProcessIdentity;
use App\Core\Process\ProcessPresence;
use App\Core\Utils\Cast;
use PHPUnit\Framework\TestCase;
use Tests\Support\Library\ConfigJsonLibraries;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A library scan run from the command line on a data root the web app never booted. The
 * command line takes the libraries from config.json as the web boot does, and a scan with
 * no library folder says there is nothing to scan rather than that it completed.
 */
final class CommandLineLibraryScanTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testAScanOfEveryLibraryIndexesTheFilesOfItsLibraries(): void
    {
        $dataRoot = $this->createTemporaryDirectory('cli-scan-fresh-root');
        $mediaRoot = $this->createTemporaryDirectory('cli-scan-media');
        mkdir($mediaRoot . '/Arrival (2016)');
        file_put_contents($mediaRoot . '/Arrival (2016)/Arrival (2016).mkv', str_repeat("\0", 4096));
        $this->writeConfig($dataRoot, [[
            'id' => 'movies',
            'name' => 'Movies',
            // A path that names its media servers, as every path does past the first start,
            // so the boot's media server migration does not sync the libraries on its own.
            'paths' => [['path' => $mediaRoot, 'media_type' => 'movie', 'inotify_enabled' => false, 'media_servers' => []]],
        ]]);

        [$exitCode, $output] = $this->runScan($dataRoot);

        $database = $this->open($dataRoot);
        $this->awaitLaunchedJobs($database);
        $libraryPaths = $database->querySingle('SELECT COUNT(*) FROM library_paths');
        $files = $database->querySingle("SELECT COUNT(*) FROM media_files WHERE file_path LIKE '%Arrival (2016).mkv'");
        $database->close();
        self::assertSame(0, $exitCode, $output);
        self::assertSame(1, $libraryPaths, $output);
        self::assertSame(1, $files, $output);
        self::assertStringNotContainsString('Nothing to scan', $output);
    }

    /** The scan that finds a title reads its NFO file, and Get Latest reads it again whatever its time says. */
    public function testAScanReadsTheNfoFilesOfAPathThatReadsThem(): void
    {
        $dataRoot = $this->createTemporaryDirectory('cli-scan-nfo-root');
        $mediaRoot = $this->createTemporaryDirectory('cli-scan-nfo-media');
        foreach (['On', 'Off'] as $path) {
            mkdir($mediaRoot . '/' . $path . '/Arrival (2016)', recursive: true);
            file_put_contents($mediaRoot . '/' . $path . '/Arrival (2016)/Arrival (2016).mkv', str_repeat("\0", 4096) . $path);
            file_put_contents($mediaRoot . '/' . $path . '/Arrival (2016)/Arrival (2016).nfo', '<movie><title>Arrival</title></movie>');
        }
        $this->writeConfig($dataRoot, [[
            'id' => 'movies',
            'name' => 'Movies',
            'paths' => [
                ['path' => $mediaRoot . '/On', 'media_type' => 'movie', 'inotify_enabled' => false, 'media_servers' => [], 'read_nfo' => true],
                ['path' => $mediaRoot . '/Off', 'media_type' => 'movie', 'inotify_enabled' => false, 'media_servers' => []],
            ],
        ]]);

        [$exitCode, $output] = $this->runScan($dataRoot);
        self::assertSame(0, $exitCode, $output);
        self::assertSame([['Arrival', '/On/Arrival (2016)', 1]], $this->nfoTitles($dataRoot, $mediaRoot), $output);

        // The same size and time, which only Get Latest looks past.
        $nfo = $mediaRoot . '/On/Arrival (2016)/Arrival (2016).nfo';
        $mtime = (int) filemtime($nfo);
        file_put_contents($nfo, '<movie><title>Arrivar</title></movie>');
        touch($nfo, $mtime);
        [$exitCode, $output] = $this->runScan($dataRoot, 'get-latest-from-nfo-files');
        self::assertSame(0, $exitCode, $output);
        self::assertStringContainsString('1 NFO file was read', $output);
        self::assertSame([['Arrivar', '/On/Arrival (2016)', 1]], $this->nfoTitles($dataRoot, $mediaRoot), $output);
    }

    /** @return list<array{mixed, string, mixed}> the title each file gives, its title folder below the media root, and whether it won */
    private function nfoTitles(string $dataRoot, string $mediaRoot): array
    {
        $database = $this->open($dataRoot);
        $this->awaitLaunchedJobs($database);
        $result = $database->query('SELECT n.title, t.title_path, n.is_winner FROM nfo_titles n JOIN media_titles t ON t.id = n.media_title_id');
        self::assertNotFalse($result);
        $rows = [];
        while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            $rows[] = [$row[0], substr(Cast::toString($row[1]), strlen($mediaRoot)), $row[2]];
        }
        $result->finalize();
        $database->close();

        return $rows;
    }

    public function testAScanWithNoLibraryFolderSaysThereIsNothingToScan(): void
    {
        $dataRoot = $this->createTemporaryDirectory('cli-scan-no-library');
        $this->writeConfig($dataRoot, []);

        [, $output] = $this->runScan($dataRoot);

        self::assertStringContainsString('Nothing to scan. No library folder is set up for this scan', $output);
        self::assertStringNotContainsString('Completed.', $output);
    }

    /**
     * A first scan launches Update Library Statistics in a detached worker, which holds its log in the
     * data root until it exits. Each worker is asked for by its start mark too, because Windows soon
     * gives the number of one that ended to another process.
     */
    private function awaitLaunchedJobs(SqliteConnection $database): void
    {
        $deadline = microtime(true) + 60;
        do {
            $running = $database->querySingle('SELECT COUNT(*) FROM jobs WHERE finished_at IS NULL');
            $workers = $database->query('SELECT worker_pid, worker_start_mark FROM jobs WHERE worker_pid IS NOT NULL');
            self::assertNotFalse($workers);
            $alive = false;
            while (($row = $workers->fetchArray(SQLITE3_NUM)) !== false) {
                $alive = $alive || (new ProcessIdentity(Cast::toInt($row[0]), Cast::toString($row[1])))->presence() !== ProcessPresence::Gone;
            }
            $workers->finalize();
            if ($running === 0 && !$alive) {
                return;
            }
            usleep(100_000);
        } while (microtime(true) < $deadline);
        self::fail('A job the scan launched was still running after 60 seconds.');
    }

    /** The scan's database, which waits for a worker that holds it for a moment, as the end of its last write does. */
    private function open(string $dataRoot): SqliteConnection
    {
        $database = new SqliteConnection($dataRoot . '/databases/tabularr.db', SQLITE3_OPEN_READONLY);
        $database->busyTimeout(10_000);

        return $database;
    }

    /** @param list<array<string, mixed>> $libraries */
    private function writeConfig(string $dataRoot, array $libraries): void
    {
        mkdir($dataRoot . '/databases');
        $template = (string) file_get_contents(dirname(__DIR__, 4) . '/src/Config/.config.json.template');
        $config = json_decode(
            str_starts_with($template, "\xEF\xBB\xBF") ? substr($template, 3) : $template,
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        self::assertIsArray($config);
        self::assertIsArray($config['global_config']);
        $config['global_config']['db_dir'] = $dataRoot . '/databases';
        $config['libraries'] = $libraries;
        file_put_contents($dataRoot . '/config.json', json_encode($config, JSON_THROW_ON_ERROR));
        // A new database imports its libraries and connections from the copy, not from config.json.
        ConfigJsonLibraries::moveIntoTheCopy($dataRoot . '/config.json');
    }

    /** @return array{int, string} */
    private function runScan(string $dataRoot, string $task = 'library-scan'): array
    {
        $environment = ProcessEnvironment::forChild(['TABULARR_DATA_DIR' => $dataRoot, 'TABULARR_DB_PATH' => '']);
        self::assertTrue($environment->isSuccess(), $environment->getMessage());
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__, 4) . '/bin/run.php', '--run', $task, '--option', 'run_all=true'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            $environment->getValue(),
        );
        self::assertIsResource($process);
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), (string) $stdout . (string) $stderr];
    }
}
