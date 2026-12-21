<?php

declare(strict_types=1);

namespace App\Tasks\Scripts;

use App\Config\AppDataRoot;
use App\Core\DataFolder\HandFilledFolder;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Tasks\Execution\TaskCatalogTable;

/**
 * Probes every script task file whose fingerprint has no recorded answer, or every file when
 * asked to check again, one child after another, and records each answer.
 *
 * A lock file in the runtime directory keeps two runs from overlapping. A run that finds it held
 * leaves its request in a request file and exits, and the run that holds the lock checks again
 * for it before it lets go, so no request is lost. Only a `.php` file is a script, so other files
 * in the folder are left alone. A row whose file is gone becomes Missing, and a file that returns
 * with the fingerprint it had takes back the state it had. Every write goes through
 * {@see ScriptTaskSwitch}, so a script that stops being On fails its queued jobs. A run that
 * recorded anything rewrites `runtime.tasks`, so the task history names each script by its
 * declared label, and tells an open Settings → Script Tasks page. Checking an unchanged file
 * again matters after an upgrade, when a new built-in task may hold its key. A file the probe
 * could not check keeps its row and its state, and the run fails once the other files are done.
 * While {@see ScriptTaskMasterSwitch} is off it reads nothing and checks nothing.
 */
class ScriptTaskProbeRun
{
    /** The lock file's name in the runtime directory. */
    public const string LOCK_FILE = AppDataRoot::SCRIPT_TASK_PROBE_LOCK;

    /** The request file's name in the runtime directory, a line per run that met the lock held. */
    public const string REQUEST_FILE = AppDataRoot::SCRIPT_TASK_PROBE_REQUEST;

    /** The line a request to check every file writes, answered or not. */
    private const string EVERY_FILE = 'every';

    /** The line a request to check the files without an answer writes. */
    private const string UNANSWERED_FILES = 'unanswered';

    public function __construct(
        private readonly HandFilledFolder $folder,
        private readonly string $runtimeDir,
        private readonly ScriptTaskProbe $probe,
        private readonly ScriptTaskRepository $repository,
        private readonly ScriptTaskSwitch $switch,
        private readonly LoggerInterface $logger,
        private readonly TaskCatalogTable $taskCatalogTable,
        private readonly ResultHandler $resultHandler,
        private readonly ScriptTaskChangeNotifier $notifier,
        private readonly ScriptTaskMasterSwitch $masterSwitch,
    ) {}

    /** Whether a run holds the lock in $runtimeDir now, for a caller that words what it started. */
    public static function isRunning(string $runtimeDir): bool
    {
        $lock = @fopen($runtimeDir . '/' . self::LOCK_FILE, 'c');
        if ($lock === false) {
            return false;
        }
        $free = flock($lock, LOCK_EX | LOCK_NB);
        if ($free) {
            flock($lock, LOCK_UN);
        }
        fclose($lock);

        return !$free;
    }

    /**
     * @param bool $again Probes every file, including one whose fingerprint has an answer.
     * @return Result<int> How many files were probed.
     */
    public function run(bool $again = false): Result
    {
        if (!$this->masterSwitch->isOn()) {
            return Result::noOp(ScriptTaskMasterSwitch::OFF_REQUEST, LogLevel::Info)->withCategory(LogCategory::forClass(self::class));
        }

        $lockPath = $this->runtimeDir . '/' . self::LOCK_FILE;
        $lock = @fopen($lockPath, 'c');
        if ($lock === false) {
            return Result::fileSystemFailure('Could not open the lock file ' . LogText::path($lockPath) . '.')->withCategory(LogCategory::forClass(self::class));
        }
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            $this->request($again);
            // The holder may have let go between the two attempts, after its last look at the
            // request file, so this run takes the lock and answers its own request.
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                fclose($lock);
                return Result::noOp('Another check of the script tasks is running, and it checks again before it ends.', LogLevel::Info)
                    ->withCategory(LogCategory::forClass(self::class));
            }
        }

        $probed = 0;
        while (true) {
            $again = $again || ($this->takeRequest() ?? false);
            $result = $this->probeFiles($again);
            if ($result->isFailure()) {
                flock($lock, LOCK_UN);
                fclose($lock);
                return $result;
            }
            $probed += $result->getValue();

            $request = $this->takeRequest();
            if ($request === null) {
                flock($lock, LOCK_UN);
                // A run that met the lock between the look above and the release left its
                // request after this run's last look, so this run takes the lock again for it.
                if (!$this->hasRequest() || !flock($lock, LOCK_EX | LOCK_NB)) {
                    break;
                }
                $request = $this->takeRequest() ?? false;
            }
            $again = $request;
        }
        fclose($lock);

        return Result::successWithInt($probed, 'Checked ' . $probed . ' script task files in ' . LogText::path($this->folder->path()) . '.', LogLevel::Info)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /** Leaves a request for the run that holds the lock. */
    private function request(bool $again): void
    {
        $file = @fopen($this->requestPath(), 'a');
        if ($file === false) {
            $this->logger->warning('Could not leave a request for the running check in ' . LogText::path($this->requestPath()) . '.', LogCategory::forClass(self::class));
            return;
        }
        flock($file, LOCK_EX);
        if (@fwrite($file, ($again ? self::EVERY_FILE : self::UNANSWERED_FILES) . "\n") === false) {
            $this->logger->warning('Could not leave a request for the running check in ' . LogText::path($this->requestPath()) . '.', LogCategory::forClass(self::class));
        }
        @fflush($file);
        flock($file, LOCK_UN);
        fclose($file);
    }

    /**
     * Reads and clears the requests left since the last look: true when one asked to check every
     * file, false when each asked for the unanswered ones, and null when none is waiting.
     */
    private function takeRequest(): ?bool
    {
        $file = @fopen($this->requestPath(), 'c+');
        if ($file === false) {
            return null;
        }
        flock($file, LOCK_EX);
        $lines = (string) @stream_get_contents($file);
        @ftruncate($file, 0);
        flock($file, LOCK_UN);
        fclose($file);
        if (trim($lines) === '') {
            return null;
        }

        return str_contains($lines, self::EVERY_FILE);
    }

    private function hasRequest(): bool
    {
        clearstatcache(true, $this->requestPath());

        return (@filesize($this->requestPath()) ?: 0) > 0;
    }

    private function requestPath(): string
    {
        return $this->runtimeDir . '/' . self::REQUEST_FILE;
    }

    /** @return Result<int> */
    private function probeFiles(bool $again): Result
    {
        $names = array_values(array_filter($this->folder->names(), static fn(string $name): bool => preg_match('/\.php$/iD', $name) === 1));
        $rows = $this->repository->all();
        if ($rows->isFailure()) {
            return $rows;
        }
        $byName = [];
        foreach ($rows->getValue() as $row) {
            $byName[$row->fileName] = $row;
        }

        $probed = 0;
        $moved = 0;
        $unchecked = [];
        foreach ($names as $name) {
            $fingerprint = $this->folder->fingerprint($name);
            $sha256 = $fingerprint->isSuccess() ? $fingerprint->getValue() : null;
            $row = $byName[$name] ?? null;
            if (!$again && $sha256 !== null && $row?->state === ScriptTaskState::Missing && $row->probeSha256 === $sha256) {
                $returned = $this->switch->markReturned($name, $sha256);
                if ($returned->isFailure()) {
                    return $returned;
                }
                $moved += $returned->isSuccess() ? 1 : 0;
                continue;
            }
            if (!$again && $row !== null && $row->answers($sha256)) {
                continue;
            }
            $answer = $this->probe->probe($this->folder, $name);
            if ($answer->isFailure()) {
                $unchecked[] = $answer->getMessage();
                continue;
            }
            $recorded = $this->switch->recordProbe($answer->getValue());
            if ($recorded->isFailure()) {
                return $recorded;
            }
            $probed++;
        }

        $missing = $this->switch->markMissing($names);
        if ($missing->isFailure()) {
            return $missing;
        }
        $this->logger->debug($missing->getValue() . ' script task files left the folder.', LogCategory::forClass(self::class));
        $this->switch->failClashes()->log($this->resultHandler, __METHOD__);
        if ($probed > 0 || $moved > 0 || $missing->getValue() > 0) {
            $this->taskCatalogTable->sync()->log($this->resultHandler, __METHOD__);
            $this->notifier->changed();
        }
        if ($unchecked !== []) {
            return Result::commandFailure(implode("\n", $unchecked))->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithInt($probed, 'Checked ' . $probed . ' script task files in ' . LogText::path($this->folder->path()) . '.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
