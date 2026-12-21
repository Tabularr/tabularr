<?php

declare(strict_types=1);

namespace App\Tasks\Execution;

use App\Config\AppDataRoot;
use App\Config\SettingsRegistry;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use Closure;

/**
 * Which of the tasks that run beside every other task wait for memory and since when, and which of
 * them was given a start, in one small file that every process of this Tabularr reads.
 *
 * The background runner asks for a start and a task worker asks whether its run goes on, and they
 * are two processes, so the one that works learns here that another waits. A task that waits makes
 * no row in the history, so nothing else would say so. {@see BackgroundTaskRoom} alone decides
 * with it.
 *
 * A wait stands only while the task goes on asking, because the work it waited to do can be gone
 * since, as when a person deletes the subtitle that was to be read. A task that asks again within
 * {@see SettingsRegistry::BACKGROUND_TASK_WAIT_KEPT_SECONDS} keeps the time it began to wait, so a
 * restart of the background runner costs no task its place. The times are wall-clock seconds,
 * because the file outlives the process that wrote it, and a time that lies ahead, which a clock
 * that was set back leaves, reads as now.
 *
 * A file that cannot be read or written leaves every task without a wait, and then they start by
 * the memory alone.
 */
class BackgroundTaskTurns
{
    /** The file's name under the data root's runtime directory. */
    public const string FILE_NAME = AppDataRoot::BACKGROUND_TASK_TURNS;

    /**
     * @param string $path Where the file lives, under the data root's runtime directory.
     * @param (Closure(): int)|null $now The wall clock in seconds, `time()` when null.
     */
    public function __construct(
        private readonly string $path,
        private readonly ?Closure $now = null,
    ) {}

    /**
     * The tasks that wait now, the one that waited longest first: how many seconds each has waited,
     * and whether a person waits for what it reads.
     *
     * @return array<string, array{waited: int, forAPerson: bool}> by task key
     */
    public function waiting(): array
    {
        $now = $this->now();
        $waiting = [];
        foreach ($this->read()['waiting'] as $taskKey => $wait) {
            if ($now - $wait['seen'] <= SettingsRegistry::BACKGROUND_TASK_WAIT_FRESH_SECONDS) {
                $waiting[$taskKey] = ['waited' => $now - $wait['since'], 'forAPerson' => $wait['forAPerson']];
            }
        }
        uasort($waiting, static fn(array $a, array $b): int => $b['waited'] <=> $a['waited']);

        return $waiting;
    }

    /**
     * Notes that a task waits, because it asked to start or its run just ended for another one, and
     * returns how many seconds it has waited. It holds no start any more.
     */
    public function wait(string $taskKey, bool $forAPerson): int
    {
        $now = $this->now();
        $since = $now;
        $this->change(static function (array $turns) use ($taskKey, $forAPerson, $now, &$since): array {
            $before = $turns['waiting'][$taskKey] ?? null;
            if ($before !== null && $now - $before['seen'] <= SettingsRegistry::BACKGROUND_TASK_WAIT_KEPT_SECONDS) {
                $since = $before['since'];
            }
            $turns['waiting'][$taskKey] = ['since' => $since, 'seen' => $now, 'forAPerson' => $forAPerson];
            unset($turns['starts'][$taskKey]);

            return $turns;
        });

        return $now - $since;
    }

    /**
     * Notes that a task may start, so it waits no longer. Where no task waits and the start is an
     * ordinary one, nothing is written, so a server with room for every task never has the file.
     *
     * @param bool $aTurn Whether it starts although the memory is planned for the runs at work,
     *        because it waited as long as it may or a person waits for it.
     */
    public function start(string $taskKey, bool $aTurn, bool $forAPerson): void
    {
        $turns = $this->read();
        if (!$aTurn && !$forAPerson && $turns['waiting'] === [] && !isset($turns['starts'][$taskKey])) {
            return;
        }
        $now = $this->now();
        $this->change(static function (array $turns) use ($taskKey, $aTurn, $forAPerson, $now): array {
            unset($turns['waiting'][$taskKey]);
            $turns['starts'][$taskKey] = ['at' => $now, 'aTurn' => $aTurn, 'forAPerson' => $forAPerson];

            return $turns;
        });
    }

    /**
     * The last start each task was given and still holds: how many seconds ago, whether it is a
     * turn, and whether a person waits for what the run reads.
     *
     * @return array<string, array{ago: int, aTurn: bool, forAPerson: bool}> by task key
     */
    public function starts(): array
    {
        $now = $this->now();

        return array_map(
            static fn(array $start): array => ['ago' => $now - $start['at'], 'aTurn' => $start['aTurn'], 'forAPerson' => $start['forAPerson']],
            $this->read()['starts'],
        );
    }

    private function now(): int
    {
        return $this->now !== null ? ($this->now)() : time();
    }

    /**
     * @return array{waiting: array<string, array{since: int, seen: int, forAPerson: bool}>, starts: array<string, array{at: int, aTurn: bool, forAPerson: bool}>}
     */
    private function read(): array
    {
        $handle = @fopen($this->path, 'rb');
        if ($handle === false) {
            return ['waiting' => [], 'starts' => []];
        }
        try {
            return @flock($handle, LOCK_SH) ? $this->parsed((string) stream_get_contents($handle)) : ['waiting' => [], 'starts' => []];
        } finally {
            @flock($handle, LOCK_UN);
            @fclose($handle);
        }
    }

    /**
     * Reads the file, changes it, and writes it back under one lock, so two processes that write
     * at the same moment lose neither's change.
     *
     * @param Closure(array{waiting: array<string, array{since: int, seen: int, forAPerson: bool}>, starts: array<string, array{at: int, aTurn: bool, forAPerson: bool}>}): array{waiting: array<string, array{since: int, seen: int, forAPerson: bool}>, starts: array<string, array{at: int, aTurn: bool, forAPerson: bool}>} $change
     */
    private function change(Closure $change): void
    {
        $directory = dirname($this->path);
        if (!is_dir($directory) && !@mkdir($directory, 0775, true) && !is_dir($directory)) {
            return;
        }
        $handle = @fopen($this->path, 'c+b');
        if ($handle === false) {
            return;
        }
        try {
            if (!@flock($handle, LOCK_EX)) {
                return;
            }
            $json = Json::encodeValue($change($this->parsed((string) stream_get_contents($handle))));
            if ($json === null) {
                return;
            }
            @rewind($handle);
            @ftruncate($handle, 0);
            @fwrite($handle, $json);
            @fflush($handle);
        } finally {
            @flock($handle, LOCK_UN);
            @fclose($handle);
        }
    }

    /**
     * @return array{waiting: array<string, array{since: int, seen: int, forAPerson: bool}>, starts: array<string, array{at: int, aTurn: bool, forAPerson: bool}>}
     */
    private function parsed(string $json): array
    {
        $now = $this->now();
        $stored = Json::decodeStoredArrayOrEmpty($json);
        $waiting = [];
        foreach (is_array($stored['waiting'] ?? null) ? $stored['waiting'] : [] as $taskKey => $wait) {
            if (is_array($wait) && $now - min($now, Cast::toInt($wait['seen'] ?? 0)) <= SettingsRegistry::BACKGROUND_TASK_WAIT_KEPT_SECONDS) {
                $waiting[(string) $taskKey] = [
                    'since' => min($now, Cast::toInt($wait['since'] ?? $now)),
                    'seen' => min($now, Cast::toInt($wait['seen'] ?? 0)),
                    'forAPerson' => Cast::toBool($wait['forAPerson'] ?? false),
                ];
            }
        }
        $starts = [];
        foreach (is_array($stored['starts'] ?? null) ? $stored['starts'] : [] as $taskKey => $start) {
            if (is_array($start)) {
                $starts[(string) $taskKey] = [
                    'at' => min($now, Cast::toInt($start['at'] ?? 0)),
                    'aTurn' => Cast::toBool($start['aTurn'] ?? false),
                    'forAPerson' => Cast::toBool($start['forAPerson'] ?? false),
                ];
            }
        }

        return ['waiting' => $waiting, 'starts' => $starts];
    }
}
