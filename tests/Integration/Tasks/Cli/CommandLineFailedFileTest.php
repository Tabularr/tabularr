<?php

declare(strict_types=1);

namespace Tests\Integration\Tasks\Cli;

use App\Core\Database\SqliteConnection;
use App\Core\Process\ProcessEnvironment;
use PHPUnit\Framework\TestCase;
use Tests\Support\Library\ConfigJsonLibraries;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * What `bin/run.php` says and exits with when a file of its run could not be done. The run is a
 * process of its own, because its bootstrap ends the process on any warning a task lets through.
 */
final class CommandLineFailedFileTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** An escape code is a text error that the task's defaults repair, so every file the run can write is written. */
    private const string SUBTITLE = "1\n00:00:01,000 --> 00:00:01,500\nTom &amp; Jerry\n\n2\n00:00:01,500 --> 00:00:03,000\nHello there\n";

    private string $dataRoot;
    private string $media;

    protected function setUp(): void
    {
        $this->dataRoot = $this->createTemporaryDirectory('cli-failed-file-root');
        $this->media = $this->createTemporaryDirectory('cli-failed-file-media');
        mkdir($this->dataRoot . '/databases');
        mkdir($this->dataRoot . '/trash');
        $template = (string) file_get_contents(dirname(__DIR__, 4) . '/src/Config/.config.json.template');
        $config = json_decode(
            str_starts_with($template, "\xEF\xBB\xBF") ? substr($template, 3) : $template,
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        self::assertIsArray($config);
        self::assertIsArray($config['global_config']);
        $config['global_config']['db_dir'] = $this->dataRoot . '/databases';
        $config['global_config']['trash_dir'] = $this->dataRoot . '/trash';
        $config['global_config']['library_read_only'] = false;
        $config['libraries'] = [[
            'id' => 'movies',
            'name' => 'Movies',
            'paths' => [['path' => $this->media, 'media_type' => 'movie', 'inotify_enabled' => false, 'media_servers' => []]],
        ]];
        file_put_contents($this->dataRoot . '/config.json', json_encode($config, JSON_THROW_ON_ERROR));
        // A new database imports its libraries and connections from the copy, not from config.json.
        ConfigJsonLibraries::moveIntoTheCopy($this->dataRoot . '/config.json');
    }

    protected function tearDown(): void
    {
        foreach (glob($this->media . '/*') ?: [] as $path) {
            chmod($path, 0644);
        }
    }

    /** The file it cannot write fails, the files around it are fixed, and the exit code says so. */
    public function testAFileThatCannotBeWrittenFailsAndTheRunGoesOn(): void
    {
        foreach (['a', 'b', 'c'] as $name) {
            $this->subtitle($name);
        }
        chmod($this->media . '/b.en.srt', 0444);
        if (@fopen($this->media . '/b.en.srt', 'r+b') !== false) {
            self::markTestSkipped('This account writes a read-only file.');
        }

        [$exitCode, $output] = $this->runFix(['--dir', $this->media]);

        self::assertSame(1, $exitCode, $output);
        self::assertSame(self::SUBTITLE, file_get_contents($this->media . '/b.en.srt'));
        self::assertNotSame(self::SUBTITLE, file_get_contents($this->media . '/a.en.srt'), $output);
        self::assertNotSame(self::SUBTITLE, file_get_contents($this->media . '/c.en.srt'), $output);
        self::assertStringContainsString('Could not write the fixed subtitle', $output);
        self::assertSame(['completed_with_errors', 3, 1, 2], $this->job());
        self::assertSame([], glob($this->dataRoot . '/trash/*b.en*') ?: [], 'nothing of the file it left alone is in the trash');
    }

    public function testARunWhoseFilesAllWorkedExitsZero(): void
    {
        $this->subtitle('a');

        [$exitCode, $output] = $this->runFix(['--file', $this->media . '/a.en.srt']);

        self::assertSame(0, $exitCode, $output);
        self::assertSame(['completed', 1, 0, 1], $this->job());
    }

    /** A named file that is not there is named, and the file beside it is still fixed. */
    public function testANamedFileThatIsNotThereIsNamedAndFailsTheRun(): void
    {
        $this->subtitle('a');

        [$exitCode, $output] = $this->runFix(['--file', $this->media . '/gone.en.srt', '--file', $this->media . '/a.en.srt']);

        self::assertSame(1, $exitCode, $output);
        self::assertMatchesRegularExpression('#Named file not found: \S*gone\.en\.srt\. It is missing#', $output);
        self::assertNotSame(self::SUBTITLE, file_get_contents($this->media . '/a.en.srt'), $output);
        self::assertSame(['completed_with_errors', 2, 1, 1], $this->job());
    }

    private function subtitle(string $name): void
    {
        $path = $this->media . '/' . $name . '.en.srt';
        file_put_contents($path, self::SUBTITLE);
        // Old enough that the task does not take it for a file still being written.
        touch($path, time() - 86_400);
    }

    /** @return list<mixed> The last job's status, and its total, failed, and changed counts. */
    private function job(): array
    {
        $database = new SqliteConnection($this->dataRoot . '/databases/tabularr.db', SQLITE3_OPEN_READONLY);
        $row = $database->querySingle('SELECT status, result_total, result_failed, result_changed FROM jobs ORDER BY id DESC LIMIT 1', true);
        $database->close();
        self::assertIsArray($row);

        return array_values($row);
    }

    /**
     * @param list<string> $targets
     * @return array{int, string}
     */
    private function runFix(array $targets): array
    {
        $environment = ProcessEnvironment::forChild(['TABULARR_DATA_DIR' => $this->dataRoot, 'TABULARR_DB_PATH' => '']);
        self::assertTrue($environment->isSuccess(), $environment->getMessage());
        $process = proc_open(
            [
                PHP_BINARY, dirname(__DIR__, 4) . '/bin/run.php', '--run', 'fix-subtitle-files', ...$targets,
                '--option', 'clean_first=false', '--option', 'merge_repeating_lines=true', '--option', 'ask_connections_to_rescan=false',
            ],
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
