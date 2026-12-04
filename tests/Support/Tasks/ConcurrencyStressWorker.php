<?php

declare(strict_types=1);

namespace Tests\Support\Tasks;

use App\Core\Database\SqliteConnection;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\Tasks\Execution\Models\TaskResultSnapshot;
use App\Tasks\Execution\QueuedJobGate;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Jobs\TaskQueueRepository;

/**
 * One process of {@see \Tests\Integration\Tasks\Jobs\ConcurrencyStressTest}, working as a task
 * worker does against the other processes on one data root.
 *
 * A worker marks the file it changes with a folder only one process can make, so two processes
 * at work on one file leave a line in `violations.log`. A third of the files move another file
 * along, which is marked too. Any failure goes there too.
 */
final readonly class ConcurrencyStressWorker
{
    /**
     * @param list<string>                      $taskKeys  Tasks that change files. The first runs the worker's own jobs.
     * @param array<string, TaskResultSnapshot> $snapshots Each task's result snapshot, by key.
     */
    public function __construct(
        private string $root,
        private SqliteConnection $db,
        private TaskQueueRepository $queue,
        private TaskJobLifecycleRepository $lifecycle,
        private QueuedJobGate $gate,
        private array $taskKeys,
        private array $snapshots,
    ) {}

    /**
     * Registers half of `$count` files in the library and queues `$jobs` jobs on them.
     *
     * @return Result<int> The exit code.
     */
    public function seed(int $count, int $jobs): Result
    {
        @mkdir($this->root . '/marks');
        $library = $this->db->querySingle('SELECT library_id FROM library_paths ORDER BY id LIMIT 1');
        for ($i = 0; $i < $count; $i++) {
            $path = PathNormalizer::normalize($this->root . '/media/f' . $i . '.en.srt');
            file_put_contents($path, "1\n00:00:01,000 --> 00:00:02,000\nHello\n");
            if ($i % 2 === 0) {
                $insert = $this->db->prepare('INSERT INTO media_files (library_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
                    VALUES (:library, :path, :name, :ext, 40, 0, CURRENT_TIMESTAMP)');
                if ($insert === false) {
                    return Result::databaseFailure('The file insert did not prepare: ' . $this->db->lastErrorMsg());
                }
                $insert->bindValue(':library', is_int($library) ? $library : null, is_int($library) ? SQLITE3_INTEGER : SQLITE3_NULL);
                $insert->bindValue(':path', $path, SQLITE3_TEXT);
                $insert->bindValue(':name', basename($path), SQLITE3_TEXT);
                $insert->bindValue(':ext', 'srt', SQLITE3_TEXT);
                $insert->execute();
            }
        }
        $all = $this->files();
        mt_srand(1125);
        for ($j = 0; $j < $jobs; $j++) {
            $targets = [];
            foreach ((array) array_rand($all, mt_rand(1, 3)) as $pick) {
                $targets[] = $all[(int) $pick];
            }
            $created = $this->createJob($this->taskKeys[$j % count($this->taskKeys)], $targets);
            if ($created === 0) {
                return Result::successWithInt(1, 'A job was not created.');
            }
        }

        return Result::successWithInt(0, 'Seeded.');
    }

    /** Takes a job, its lock, and a file, and returns without letting any go, as a worker that dies does. */
    public function holdAndDie(): int
    {
        $first = $this->files()[0];
        $jobId = $this->createJob($this->taskKeys[0], [$first]);
        $locked = $this->queue->claimQueuedJobWithPathLocks($jobId, (int) getmypid(), [$first]);
        $this->checked($this->lifecycle->markRunning($jobId), 'the dying job was not marked running');
        $this->checked($this->lifecycle->seedJobFiles($jobId, [['mediaFileId' => 0, 'path' => $first]]), 'the dying job listed nothing');
        $claimed = $this->queue->tryClaimFileForProcessing($jobId, 0, $first);
        if (!$locked->isSuccess() || $locked->getValue() !== true || !$claimed->isSuccess() || $claimed->getValue() !== true) {
            $this->report('the process that dies held nothing');
        }
        file_put_contents($this->root . '/died', (string) $jobId);

        return 0;
    }

    /** Waits for the others, runs `$rounds` jobs of its own, then takes queued jobs until none is left. */
    public function work(int $seconds, int $rounds): int
    {
        $deadline = time() + $seconds;
        $pid = (int) getmypid();
        mt_srand($pid);
        touch($this->root . '/ready-' . $pid);
        while (!is_file($this->root . '/go') && time() <= $deadline) {
            usleep(10_000);
        }

        for ($round = 0; $round < $rounds; $round++) {
            $ownId = $this->createJob($this->taskKeys[0], $this->files());
            $this->db->exec("UPDATE jobs SET status = 'running', started_at = CURRENT_TIMESTAMP, worker_pid = " . $pid . ' WHERE id = ' . $ownId);
            $this->workOn($ownId, $this->files(), $deadline);
            $this->checked($this->lifecycle->markFinished($ownId, 'completed'), 'job ' . $ownId . ' not finished');
        }

        while (time() <= $deadline) {
            $job = $this->gate->claimNextEligible($this->taskKeys, $pid);
            if (!$job instanceof TaskJob) {
                $left = $this->db->querySingle("SELECT COUNT(*) FROM jobs WHERE status IN ('queued', 'starting') OR (status = 'running' AND worker_pid <> " . $pid . ')');
                if ($left === 0) {
                    return 0;
                }
                // A job a lost worker left running ends here, as the scheduling duty's tick ends it.
                $this->checked($this->lifecycle->reconcileOrphanedActiveJobs(true), 'the reconcile failed');
                usleep(mt_rand(5_000, 20_000));
                continue;
            }
            $running = $this->lifecycle->markRunning($job->id);
            if (!$running->isSuccess() || $running->getValue() !== 1) {
                $this->report('job ' . $job->id . ' claimed and not marked running');
                continue;
            }
            $this->workOn($job->id, array_map(PathNormalizer::normalize(...), $job->targetPaths), $deadline);
            $finished = $this->lifecycle->markFinished($job->id, 'completed');
            if ($finished->isFailure()) {
                $this->report('job ' . $job->id . ' not finished: ' . $finished->getMessage());
            }
        }
        $this->report('work did not end before the deadline');

        return 3;
    }

    /**
     * Claims, marks, and lets go of each file of a running job, in an order of its own.
     *
     * @param list<string> $targets
     */
    private function workOn(int $jobId, array $targets, int $deadline): void
    {
        $known = $this->ids();
        $listed = [];
        foreach ($targets as $path) {
            // Half the runs list a registered file by its path, as a run that found it before a scan does.
            $listed[] = ['mediaFileId' => mt_rand(0, 1) === 1 ? ($known[$path] ?? 0) : 0, 'path' => $path];
        }
        $seeded = $this->lifecycle->seedJobFiles($jobId, $listed);
        if ($seeded->isFailure()) {
            $this->report('seed of job ' . $jobId . ' failed: ' . $seeded->getMessage());
        }
        shuffle($listed);
        $all = $this->files();
        foreach ($listed as $file) {
            // A third of the files move another file along, as a video takes its subtitles.
            $along = [];
            if (mt_rand(0, 2) === 0) {
                $other = $all[mt_rand(0, count($all) - 1)];
                if ($other !== $file['path']) {
                    $along[] = $other;
                }
            }
            if (!$this->claim($jobId, $file['mediaFileId'], $file['path'], $along, $deadline)) {
                return;
            }
            $marks = [];
            foreach ([$file['path'], ...$along] as $path) {
                $mark = $this->root . '/marks/' . md5(strtolower($path));
                if (!@mkdir($mark)) {
                    $this->report('two at work on ' . $path . ($path === $file['path'] ? '' : ', which moves along'));
                } else {
                    $marks[] = $mark;
                }
            }
            usleep(mt_rand(1_000, 6_000));
            array_map(rmdir(...), $marks);
            $released = $this->queue->releaseFileClaim($jobId, $file['mediaFileId'], $file['path'], $along);
            if ($released->isFailure()) {
                $this->report('release failed: ' . $released->getMessage());
            }
        }
    }

    /** @param list<string> $along */
    private function claim(int $jobId, int $mediaFileId, string $path, array $along, int $deadline): bool
    {
        while (true) {
            $claim = $this->queue->tryClaimFileForProcessing($jobId, $mediaFileId, $path, $along);
            if ($claim->isFailure()) {
                $this->report('claim failed: ' . $claim->getMessage());
                return false;
            }
            if ($claim->getValue() === true) {
                return true;
            }
            if (time() > $deadline) {
                $this->report('no claim on ' . $path . ' before the deadline');
                return false;
            }
            usleep(mt_rand(2_000, 8_000));
        }
    }

    /** @param list<string> $targets */
    private function createJob(string $taskKey, array $targets): int
    {
        $created = $this->lifecycle->createJob([
            'task_key' => $taskKey,
            'target_paths' => $targets,
            'trigger_source' => 'manual',
            'result_snapshot' => $this->snapshots[$taskKey] ?? null,
        ]);
        if ($created->isFailure()) {
            $this->report('job not created: ' . $created->getMessage());
            return 0;
        }

        return $created->getValue();
    }

    /** @return list<string> */
    private function files(): array
    {
        $found = glob($this->root . '/media/*.srt') ?: [];
        sort($found);

        return array_map(PathNormalizer::normalize(...), $found);
    }

    /** @return array<string, int> The library id of each registered file, by path. */
    private function ids(): array
    {
        $byPath = [];
        $rows = $this->db->query('SELECT id, file_path FROM media_files');
        if ($rows === false) {
            return [];
        }
        while (is_array($row = $rows->fetchArray(SQLITE3_ASSOC))) {
            if (is_string($row['file_path'] ?? null) && is_int($row['id'] ?? null)) {
                $byPath[$row['file_path']] = $row['id'];
            }
        }
        $rows->finalize();

        return $byPath;
    }

    /** @param Result<mixed> $result */
    private function checked(Result $result, string $line): void
    {
        if ($result->isFailure()) {
            $this->report($line . ': ' . $result->getMessage());
        }
    }

    private function report(string $line): void
    {
        file_put_contents($this->root . '/violations.log', getmypid() . ' ' . $line . "\n", FILE_APPEND | LOCK_EX);
    }
}
