<?php

declare(strict_types=1);

namespace App\Tasks\Execution;

use App\Config\AppDataRoot;
use App\Core\AppVersion;
use App\Core\Diagnostics\ProcessRole;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Tasks\Execution\Models\TaskDefinition;

/**
 * The definitions of the built-in user tasks, as the processes that start runs read them from
 * the tasks' classes, kept in a file under the data root's runtime folder, so a task worker and
 * the background runner read them without loading every task class.
 *
 * A user task's definition comes from the `#[Task]` attribute on its class, and PHP reads an
 * attribute only by loading the class, so building the registry loaded every user task class and
 * took 12.6 MB of PHP memory in every worker, whatever task it ran, and as much all day in the
 * background runner, which asks about a dozen tasks. Both read this file instead, and a worker
 * loads only the class of the run it runs, and of each run it takes from the queue after it.
 *
 * {@see TaskCatalogTable::sync()} writes it in the web server and the background runner, which
 * start every run, when it had to read the classes and the file does not hold the same. The file
 * names the code it was read from: the program folder, the version, every user task file, and
 * every file of the app that was loaded once the definitions had been read, with a hash of the
 * contents of each, see {@see loadedSources()}. A process whose code differs, such as a worker
 * that still runs during an update, finds no match and reads the classes as before.
 *
 * A file per program folder keeps apart the checkouts that share one data root on a
 * developer's computer.
 */
final class TaskDefinitionCache
{
    /**
     * How many times a write tries to replace the file, waiting 10, 20, 40, 80, and 160 ms between
     * tries, about a third of a second in all, which outlasts a worker's read of the file many times.
     */
    private const int WRITE_ATTEMPTS = 6;

    /**
     * @param string $runtimeDir The data root's runtime folder.
     * @param string $programDir The program folder, which names the file.
     * @param string $userTaskDir The folder of the user tasks, whose files the stamp hashes.
     * @param bool $readHere Whether this process reads the file, which a task worker and the background runner do.
     * @param string $sourceDir The folder of the app's own code, whose loaded files the file names.
     */
    public function __construct(
        private readonly string $runtimeDir,
        private readonly string $programDir,
        private readonly string $userTaskDir,
        private readonly bool $readHere,
        private readonly string $sourceDir = __DIR__ . '/../..',
    ) {}

    /**
     * Whether this process is one that looks up a few tasks and need not hold every task class: a
     * task worker or the background runner, as the memory panel names them by their entry point.
     */
    public static function readsInThisProcess(): bool
    {
        $argv = $GLOBALS['argv'] ?? null;
        if (PHP_SAPI !== 'cli' || !is_array($argv)) {
            return false;
        }

        return in_array(ProcessRole::fromScript(basename(Cast::toString($argv[0] ?? ''))), [ProcessRole::TaskWorker, ProcessRole::Background], true);
    }

    /** Whether this process reads its user tasks' definitions from the file. */
    public function readsHere(): bool
    {
        return $this->readHere;
    }

    /**
     * The definitions the file holds, or null when it holds none for this process's code, which
     * a missing, damaged, or older file is. A null sends the registry to the classes, so no case
     * here is an error.
     *
     * @return list<TaskDefinition>|null
     */
    public function read(): ?array
    {
        $payload = $this->currentPayload();
        if ($payload === null) {
            return null;
        }
        // The file is the app's own, in a folder only its account reads and writes, and the
        // tasks folder beside it holds the scripts the worker runs as PHP, so a reader of
        // this file trusts nothing a writer of the data root does not already have. The
        // classes are still limited to the ones a definition holds.
        $definitions = @unserialize($payload, ['allowed_classes' => self::allowedClasses($payload)]);
        if (!is_array($definitions) || !array_is_list($definitions)) {
            return null;
        }
        foreach ($definitions as $definition) {
            if (!$definition instanceof TaskDefinition) {
                return null;
            }
        }

        return $definitions;
    }

    /**
     * Writes the definitions for this process's code, unless the file already holds them.
     *
     * @param list<TaskDefinition> $definitions
     * @return Result<null>
     */
    public function write(array $definitions): Result
    {
        $payload = serialize($definitions);
        $path = $this->path();
        if ($this->currentPayload() === $payload) {
            return Result::success('The task definitions file is current.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        if (!is_dir($this->runtimeDir) && !@mkdir($this->runtimeDir, 0775, true) && !is_dir($this->runtimeDir)) {
            return Result::fileSystemFailure('Tabularr could not create the folder ' . LogText::path($this->runtimeDir) . ' for the task definitions file, so each task worker and the background runner read every task class.', LogLevel::Warning)
                ->withCategory(LogCategory::forClass(self::class));
        }
        $sources = $this->loadedSources();
        $contents = $this->stamp($sources) . "\n" . implode('|', $sources) . "\n" . $payload;
        // Written beside its name and renamed over it, so a worker never reads half a file. On
        // Windows a file that another process has open cannot be replaced, and the web server's
        // threads and the background runner write this file when they boot while the workers they
        // start read it, so a rename that fails is tried again after a short wait, which outlasts
        // a worker's read of the file, and a file that another of them filled with the same
        // definitions meanwhile counts as written.
        for ($attempt = 1; ; $attempt++) {
            $temporary = $path . '.' . bin2hex(random_bytes(4)) . '.tmp';
            if (@file_put_contents($temporary, $contents, LOCK_EX) !== false && @rename($temporary, $path)) {
                return Result::success('Wrote the task definitions file.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
            }
            @unlink($temporary);
            if ($this->currentPayload() === $payload) {
                return Result::success('Another process wrote the same task definitions file.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
            }
            if ($attempt === self::WRITE_ATTEMPTS) {
                return Result::fileSystemFailure('Tabularr could not write the task definitions file ' . LogText::path($path) . ', so each task worker and the background runner read every task class.', LogLevel::Warning)
                    ->withCategory(LogCategory::forClass(self::class));
            }
            usleep(10000 * 2 ** ($attempt - 1));
        }
    }

    /** The file of this program folder. */
    private function path(): string
    {
        return rtrim($this->runtimeDir, '/\\') . '/' . AppDataRoot::name(AppDataRoot::TASK_DEFINITIONS_CACHE, substr(hash('xxh128', $this->programDir), 0, 12));
    }

    /**
     * The definitions the file holds, still serialized, when it was written for the code this
     * process runs, and null otherwise.
     */
    private function currentPayload(): ?string
    {
        $contents = @file_get_contents($this->path());
        $parts = is_string($contents) ? explode("\n", $contents, 3) : [];

        return count($parts) === 3 && $parts[0] === $this->stamp(explode('|', $parts[1])) ? $parts[2] : null;
    }

    /**
     * Every file of the app this process has loaded, named from {@see $sourceDir}, in a stable order.
     *
     * Read once the definitions have been read from the classes, it holds each file a definition
     * was made from, such as the options class a schema takes its choices from or the connection
     * types, because PHP can run no code it has not loaded. It holds the files the process had
     * loaded for other work too, which only makes a change to one of them read the classes once
     * more. So nobody keeps a list of what a definition reads. Hashing 1,300 files took 4 ms on a
     * Debian 13 guest with 2 cores and 58 ms on a Windows computer.
     *
     * @return list<string>
     */
    private function loadedSources(): array
    {
        $root = str_replace('\\', '/', (string) realpath($this->sourceDir)) . '/';
        $sources = [];
        foreach (get_included_files() as $file) {
            $file = str_replace('\\', '/', $file);
            if (str_starts_with($file, $root)) {
                $sources[] = substr($file, strlen($root));
            }
        }
        sort($sources);

        return $sources;
    }

    /**
     * The code definitions are made from: the program folder, the version, and a hash of the
     * contents of every user task file and of `$sources`, in a stable order. Hashing the contents
     * rather than the times keeps two builds of one version apart when a package stamps every
     * file with one time, and the user task files are listed anew each time, so a task that was
     * added counts.
     *
     * @param list<string> $sources Files named from {@see $sourceDir}.
     */
    private function stamp(array $sources): string
    {
        $files = [...(glob($this->userTaskDir . '/*.php') ?: []), ...(glob($this->userTaskDir . '/*/*.php') ?: [])];
        sort($files);
        $context = hash_init('xxh128');
        hash_update($context, $this->programDir . "\n" . AppVersion::full() . "\n");
        foreach ([...$files, ...array_map(fn(string $source): string => $this->sourceDir . '/' . $source, $sources)] as $file) {
            hash_update($context, basename($file) . ':' . (@hash_file('xxh128', $file) ?: '') . "\n");
        }

        return 'tabularr-task-definitions ' . hash_final($context);
    }

    /**
     * The classes the payload names, when every one is the app's own, and none otherwise, so a
     * foreign class in the file makes the read fail rather than wake an object.
     *
     * @return list<string>
     */
    private static function allowedClasses(string $payload): array
    {
        preg_match_all('/(?:O|E):\d+:"([^"]+?)(?:":|:)/', $payload, $matches);
        $classes = array_values(array_unique($matches[1]));
        foreach ($classes as $class) {
            if (!str_starts_with($class, 'App\\')) {
                return [];
            }
        }

        return $classes;
    }
}
