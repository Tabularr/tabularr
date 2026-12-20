<?php

declare(strict_types=1);

namespace Tests\Integration\Tasks\Scripts;

use App\Config\AppDataRoot;
use App\Core\Utils\NameMark;
use App\Core\Utils\SettingsPath;
use App\Tasks\Scripts\ScriptTaskLoader;
use App\Tasks\Scripts\ScriptTaskProbe;
use PHPUnit\Framework\TestCase;
use Tests\Support\DataRoot\PinsATemporaryDataRoot;
use Tests\Support\Tasks\StoredRuns;

/**
 * A switched-on script through a real `bin/task-worker.php` on a temporary data root: the run
 * itself, a writing script that installs its output, a change between the switch and the run,
 * a fatal error at load, back-to-back jobs in workers of their own, and the label a removed
 * script leaves for its jobs.
 */
final class ScriptTaskLoadingTest extends TestCase
{
    use PinsATemporaryDataRoot;

    private const string EXAMPLE = __DIR__ . '/../../../../examples/script-tasks/FindSampleFiles.php';
    private const string FATAL = __DIR__ . '/../../../Fixtures/script-tasks/FatalAtLoad.php';
    private const string WRITER = __DIR__ . '/../../../Fixtures/script-tasks/WritesANote.php';
    private const string WORKER = __DIR__ . '/../../../../bin/task-worker.php';
    private const string KEY = '5d117bce';

    private string $library;

    protected function setUp(): void
    {
        $this->pinTemporaryDataRoot();
        mkdir(AppDataRoot::tasksDir(), 0777, true);
        file_put_contents(AppDataRoot::configJsonPath(), '{"global_config":{"script_tasks_enabled":true}}');
        copy(self::EXAMPLE, AppDataRoot::tasksDir() . '/FindSampleFiles.php');
        $this->runChild([ScriptTaskProbe::SCRIPT, ...\App\Tasks\Scripts\ScriptTaskProbeLauncher::UNANSWERED_FILES]);
        self::assertSame(['new', null], $this->row("SELECT state, probe_error FROM script_tasks WHERE file_name = 'FindSampleFiles.php'"));
        $this->library = $this->libraryWithASample();
        $this->sql("UPDATE script_tasks SET state = 'on', approved_sha256 = probe_sha256, approved_definition_json = probe_definition_json, approved_at = datetime('now')");
    }

    protected function tearDown(): void
    {
        $this->unpinTemporaryDataRoot();
    }

    /** A real worker with script tasks off runs nothing and leaves no result, even for an On row. */
    public function testAWorkerRunsNoScriptWhileOff(): void
    {
        $job = $this->queue(self::KEY);
        $this->setGlobal('script_tasks_enabled', false);

        $this->runChild([self::WORKER, (string) $job], expectSuccess: false);

        self::assertNotSame('completed', $this->job($job, 'status')[0]);
    }

    public function testASwitchedOnScriptRunsInARealWorker(): void
    {
        $job = $this->queue(self::KEY);

        $this->runChild([self::WORKER, (string) $job]);

        self::assertSame(['completed', 1, null], $this->job($job, 'status, result_matched, error_message'));
    }

    /**
     * A writing script reaches the library through the public set alone: a temp path from
     * OutputTempPathProvider, FileInstaller::installBeside() and the OutputFile it reports.
     */
    public function testAWritingScriptInstallsItsOutputThroughFileInstaller(): void
    {
        copy(self::WRITER, AppDataRoot::tasksDir() . '/WritesANote.php');
        $this->runChild([ScriptTaskProbe::SCRIPT, ...\App\Tasks\Scripts\ScriptTaskProbeLauncher::UNANSWERED_FILES]);
        self::assertSame(['new', null], $this->row("SELECT state, probe_error FROM script_tasks WHERE file_name = 'WritesANote.php'"));
        $this->sql("UPDATE script_tasks SET state = 'on', approved_sha256 = probe_sha256, approved_definition_json = probe_definition_json, approved_at = datetime('now') WHERE file_name = 'WritesANote.php'");
        $this->setGlobal('library_read_only', false);
        $job = $this->queue('7a3c5e01');

        $this->runChild([self::WORKER, (string) $job]);

        self::assertSame(['completed', null], $this->job($job, 'status, error_message'));
        foreach (['Film.2020.sample', 'Film.2020'] as $stem) {
            self::assertSame('A note about ' . $stem . ".mkv
", file_get_contents($this->library . '/Film (2020)/' . $stem . '.note.txt'));
        }
    }

    /** The edit fails the job before the file loads, and every later launch is refused by name. */
    public function testAFileChangedAfterTheSwitchFailsItsJobAndIsSwitchedOff(): void
    {
        file_put_contents(AppDataRoot::tasksDir() . '/FindSampleFiles.php', "\n// edited\n", FILE_APPEND);
        $changed = $this->queue(self::KEY);

        $this->runChild([self::WORKER, (string) $changed], expectSuccess: false);
        $refused = $this->queue(self::KEY);
        $this->runChild([self::WORKER, (string) $refused], expectSuccess: false);

        self::assertSame(['failed', ScriptTaskLoader::CHANGED_ON_DISK], $this->job($changed, 'status, error_message'));
        self::assertSame(['changed'], $this->row("SELECT state FROM script_tasks WHERE file_name = 'FindSampleFiles.php'"));
        self::assertSame(['failed', 'Find Sample Files is a script task that is switched off. Switch it on in ' . NameMark::of(SettingsPath::ScriptTasks->value) . '.'], $this->job($refused, 'status, error_message'));
    }

    /** A fatal error while the file loads ends its worker, and the shutdown guard names it on the job. */
    public function testAFatalErrorAtLoadFailsItsJobWithPhpsMessage(): void
    {
        copy(self::FATAL, AppDataRoot::tasksDir() . '/FatalAtLoad.php');
        $sha256 = (string) hash_file('sha256', self::FATAL);
        $definition = $this->row("SELECT approved_definition_json FROM script_tasks WHERE file_name = 'FindSampleFiles.php'")[0];
        self::assertIsString($definition);
        $forged = json_decode($definition, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($forged);
        self::assertIsArray($forged['task']);
        $forged['class'] = 'Tabularr\\ScriptTasks\\FatalAtLoad';
        $forged['task']['key'] = '9e0c41aa';
        $forged['task']['label'] = 'Fatal Fixture';
        $json = json_encode($forged, JSON_THROW_ON_ERROR);
        $this->sql(
            "INSERT INTO script_tasks (file_name, task_key, state, approved_sha256, approved_definition_json, approved_at, probe_sha256, probe_definition_json, probed_at, state_changed_at, created_at)"
            . " VALUES ('FatalAtLoad.php', '9e0c41aa', 'on', '" . $sha256 . "', '" . \SQLite3::escapeString($json) . "', datetime('now'), '" . $sha256 . "', '" . \SQLite3::escapeString($json) . "', datetime('now'), datetime('now'), datetime('now'))",
        );
        $job = $this->queue('9e0c41aa');

        $this->runChild([self::WORKER, (string) $job], expectSuccess: false);

        [$status, $error] = $this->job($job, 'status, error_message');
        self::assertSame('failed', $status);
        self::assertIsString($error);
        self::assertStringContainsString('Worker fatal shutdown: Declaration of Tabularr\ScriptTasks\FatalAtLoad::processItem', $error);
    }

    /**
     * A script that calls exit() ends its worker with no PHP error, so the job does not blame the last
     * warning PHP kept, such as one of a read the script or Tabularr had silenced.
     */
    public function testAScriptThatExitsIsNotBlamedOnASilencedWarning(): void
    {
        $file = AppDataRoot::tasksDir() . '/FindSampleFiles.php';
        $source = preg_replace('/(function processItem\([^{]*\{)/', "$1\n        @file_get_contents(__DIR__ . '/not-there.txt');\n        exit(3);\n", (string) file_get_contents($file), 1, $replaced);
        self::assertSame(1, $replaced);
        file_put_contents($file, $source);
        $this->runChild([ScriptTaskProbe::SCRIPT, ...\App\Tasks\Scripts\ScriptTaskProbeLauncher::UNANSWERED_FILES]);
        $this->sql("UPDATE script_tasks SET state = 'on', approved_sha256 = probe_sha256, approved_definition_json = probe_definition_json");
        $job = $this->queue(self::KEY);

        $this->runChild([self::WORKER, (string) $job], expectSuccess: false);

        [$status, $error] = $this->job($job, 'status, error_message');
        self::assertSame('failed', $status);
        self::assertIsString($error);
        self::assertStringStartsWith('Worker exited unexpectedly.', $error);
    }

    /** The worker that ran a script job starts the next queued one in a fresh process rather than chaining. */
    public function testBackToBackScriptJobsRunInWorkersOfTheirOwn(): void
    {
        $first = $this->queue(self::KEY);
        $second = $this->queue(self::KEY, 'queued');

        $this->runChild([self::WORKER, (string) $first]);
        $deadline = microtime(true) + 60;
        while (!in_array($this->job($second, 'status')[0], ['completed', 'failed'], true) && microtime(true) < $deadline) {
            usleep(250_000);
        }

        [$firstStatus, $firstPid] = $this->job($first, 'status, worker_pid');
        [$secondStatus, $secondPid] = $this->job($second, 'status, worker_pid');
        self::assertSame(['completed', 'completed'], [$firstStatus, $secondStatus]);
        self::assertIsInt($firstPid);
        self::assertIsInt($secondPid);
        self::assertNotSame($firstPid, $secondPid);
    }

    /** A script that left the folder keeps its label in `runtime.tasks`, so its old jobs still name it. */
    public function testARemovedScriptKeepsTheLabelOfItsJobs(): void
    {
        unlink(AppDataRoot::tasksDir() . '/FindSampleFiles.php');

        $this->runChild([ScriptTaskProbe::SCRIPT, ...\App\Tasks\Scripts\ScriptTaskProbeLauncher::UNANSWERED_FILES]);

        self::assertSame(['missing'], $this->row("SELECT state FROM script_tasks WHERE file_name = 'FindSampleFiles.php'"));
        self::assertSame(['find-sample-files', 'Find Sample Files'], $this->row("SELECT handle, label FROM runtime.tasks WHERE task_key = '" . self::KEY . "'"));
    }

    /** A movie library with one sample and one feature, both old enough that no writer holds them. */
    private function libraryWithASample(): string
    {
        $library = AppDataRoot::resolve() . '/library';
        mkdir($library . '/Film (2020)', 0777, true);
        foreach (['Film.2020.sample.mkv' => 2048, 'Film.2020.mkv' => 4096] as $name => $size) {
            $path = $library . '/Film (2020)/' . $name;
            file_put_contents($path, str_repeat("\0", $size));
            touch($path, time() - 2 * 86400);
        }
        $configPath = AppDataRoot::resolve() . '/config.json';
        $config = json_decode((string) file_get_contents($configPath), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($config);
        $config['libraries'] = [['id' => 'movies', 'name' => 'Movies', 'paths' => [['path' => str_replace('\\', '/', $library), 'media_type' => 'movie', 'inotify_enabled' => false]]]];
        file_put_contents($configPath, json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        return str_replace('\\', '/', $library);
    }

    private function setGlobal(string $key, mixed $value): void
    {
        $configPath = AppDataRoot::resolve() . '/config.json';
        $config = json_decode((string) file_get_contents($configPath), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($config);
        self::assertIsArray($config['global_config'] ?? null);
        $config['global_config'][$key] = $value;
        file_put_contents($configPath, json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    private function queue(string $taskKey, string $status = 'starting'): int
    {
        $this->sql("INSERT INTO jobs (task_key, status) VALUES ('" . $taskKey . "', '" . $status . "')");
        $id = $this->row('SELECT MAX(id) FROM jobs')[0];
        self::assertIsInt($id);
        $db = $this->open();
        StoredRuns::giveTargets($db, $id, json_encode([$this->library], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $db->close();

        return $id;
    }

    /** @return list<mixed> */
    private function job(int $id, string $columns): array
    {
        return $this->row('SELECT ' . $columns . ' FROM jobs WHERE id = ' . $id);
    }

    private function sql(string $sql): void
    {
        $db = $this->open();
        self::assertTrue($db->exec($sql), $sql);
        $db->close();
    }

    /** @return list<mixed> */
    private function row(string $sql): array
    {
        $db = $this->open();
        $row = $db->querySingle($sql, true);
        $db->close();
        self::assertIsArray($row, $sql);

        return array_values($row);
    }

    private function open(): \SQLite3
    {
        $databases = AppDataRoot::resolve() . '/databases';
        $db = new \SQLite3($databases . '/tabularr.db');
        $db->busyTimeout(10_000);
        $db->exec("ATTACH DATABASE '" . \SQLite3::escapeString($databases . '/runtime.db') . "' AS runtime");

        return $db;
    }

    /**
     * Runs a PHP child on the pinned data root. A worker whose job failed exits 1.
     *
     * @param list<string> $arguments
     */
    private function runChild(array $arguments, bool $expectSuccess = true): void
    {
        $process = proc_open([PHP_BINARY, ...$arguments], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);
        if ($expectSuccess) {
            self::assertSame(0, $exit, $output);
        }
    }
}
