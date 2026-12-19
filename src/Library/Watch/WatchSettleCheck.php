<?php

declare(strict_types=1);

namespace App\Library\Watch;

use App\Config\SettingsRegistry;
use App\Core\Utils\PathNormalizer;

/**
 * The looks that follow each watch scan, which catch a file the scan read mid-write.
 *
 * A folder sent to a scan records the size and modification time of its event paths, and one
 * look gap later they are read again. A changed file is looked at again, and a folder whose
 * files stop changing after a look that saw a change scans again. That rescan's check takes
 * WATCHER_SETTLE_TAIL_LOOKS more looks at gaps that double, because a write through Samba can
 * pause and resume without an event. The duty passes the values and `now` in, so this holds no
 * timer and never touches a disk, like {@see WatchDebouncer}.
 */
final class WatchSettleCheck
{
    /** @var array<string, list<string>> The paths named by events since each folder last fired. */
    private array $awaiting = [];

    /** @var array<string, true> The folders whose next scan follows settled files, so its check gets a tail. */
    private array $owedTail = [];

    /**
     * The folders being checked. Each holds its due time, whether a look has seen a change, its
     * paths, the values recorded for them, whether it is in a tail, and the tail looks taken. A
     * path with no recorded value was not read yet. The gap to the next look is the look gap
     * doubled once per tail look taken.
     *
     * @var array<string, array{due: float, changed: bool, paths: list<string>, values: array<string, array{size: int, mtime: int}|null>, tail: bool, step: int}>
     */
    private array $checks = [];

    private int $gapSeconds;

    public function __construct(int $quietSeconds = SettingsRegistry::WATCH_DEBOUNCE_SECONDS)
    {
        $this->gapSeconds = self::gapFor($quietSeconds);
    }

    /**
     * Follows the quiet period. The gap never drops below WATCHER_SETTLE_MIN_GAP_SECONDS, which
     * bounds how often a look opens files on a share.
     */
    public function setQuietSeconds(int $seconds): void
    {
        $this->gapSeconds = self::gapFor($seconds);
    }

    /** The seconds between two looks at a folder's files. */
    public function gapSeconds(): int
    {
        return $this->gapSeconds;
    }

    /**
     * Notes a path an event named under a folder. A check on the folder ends, and its paths wait
     * for the folder's next scan along with this one. That scan gets no tail.
     */
    public function noteEvent(string $folder, string $path): void
    {
        $this->endCheck($folder);
        unset($this->owedTail[$folder]);
        $this->awaiting[$folder] = self::latest([...($this->awaiting[$folder] ?? []), $path]);
    }

    /**
     * Moves the paths awaiting each folder's scan to the root that scans in their place. A check
     * on the root ends, as a new event on it would end it. The root's scan gets a tail when any
     * folded folder's scan was owed one.
     *
     * @param list<string> $folders
     */
    public function foldInto(array $folders, string $root): void
    {
        $this->endCheck($root);
        $paths = $this->awaiting[$root] ?? [];
        $owedTail = isset($this->owedTail[$root]);
        foreach ($folders as $folder) {
            if ($folder === $root) {
                continue;
            }
            $paths = [...$paths, ...($this->awaiting[$folder] ?? [])];
            $owedTail = $owedTail || isset($this->owedTail[$folder]);
            unset($this->awaiting[$folder], $this->owedTail[$folder]);
        }
        if ($paths !== []) {
            $this->awaiting[$root] = self::latest($paths);
        }
        if ($owedTail) {
            $this->owedTail[$root] = true;
        }
    }

    /**
     * The paths that wait for a folder's scan.
     *
     * @return list<string>
     */
    public function awaitingPaths(string $folder): array
    {
        return $this->awaiting[$folder] ?? [];
    }

    /**
     * Whether an event under a folder named a path below `$path`, which makes `$path` a folder.
     * A line from a share carries no kind, and this tells the duty a folder it can drop from a
     * line that names a file, without asking the disk.
     */
    public function holdsAPathUnder(string $folder, string $path): bool
    {
        $prefix = rtrim(PathNormalizer::normalize($path), '/') . '/';
        foreach ([...($this->awaiting[$folder] ?? []), ...($this->checks[$folder]['paths'] ?? [])] as $known) {
            if (str_starts_with(PathNormalizer::normalize($known), $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Drops the paths awaiting these folders, whose scan went nowhere.
     *
     * @param list<string> $folders
     */
    public function forget(array $folders): void
    {
        foreach ($folders as $folder) {
            unset($this->awaiting[$folder], $this->owedTail[$folder]);
        }
    }

    /**
     * Starts a check on a folder whose scan was queued, from the values read for the paths that
     * awaited it. A path missing from `$values` was not read, and its first look counts as a change.
     * The check is in a tail when the scan follows settled files.
     *
     * @param array<string, array{size: int, mtime: int}|null> $values
     */
    public function begin(string $folder, array $values, float $now): void
    {
        $paths = $this->awaiting[$folder] ?? [];
        $tail = isset($this->owedTail[$folder]);
        unset($this->awaiting[$folder], $this->owedTail[$folder]);
        if ($paths === []) {
            return;
        }
        $this->checks[$folder] = [
            'due'     => $now + $this->gapSeconds,
            'changed' => false,
            'paths'   => $paths,
            'values'  => array_intersect_key($values, array_flip($paths)),
            'tail'    => $tail,
            'step'    => 0,
        ];
    }

    /**
     * The folders whose look is due.
     *
     * @return list<string>
     */
    public function dueLooks(float $now): array
    {
        $due = [];
        foreach ($this->checks as $folder => $check) {
            if ($check['due'] <= $now) {
                $due[] = (string) $folder;
            }
        }

        return $due;
    }

    /**
     * The paths a folder's check looks at, and none when it has no check.
     *
     * @return list<string>
     */
    public function pathsOf(string $folder): array
    {
        return $this->checks[$folder]['paths'] ?? [];
    }

    /**
     * Puts a folder's look off by its current gap and keeps the values recorded before it and its
     * place in a tail. A look that stopped on a silent share takes this, so it neither ends the
     * check nor fires a scan.
     */
    public function postpone(string $folder, float $now): void
    {
        if (isset($this->checks[$folder])) {
            $this->checks[$folder]['due'] = $now + ($this->gapSeconds << $this->checks[$folder]['step']);
        }
    }

    /**
     * Compares a complete look at a folder's files with the values recorded for them. A path
     * missing from `$values` reads as absent.
     *
     * @param array<string, array{size: int, mtime: int}|null> $values
     */
    public function look(string $folder, array $values, float $now): WatchSettleOutcome
    {
        $check = $this->checks[$folder] ?? null;
        if ($check === null) {
            return WatchSettleOutcome::Unchanged;
        }

        $changed = false;
        foreach ($check['paths'] as $path) {
            $value = $values[$path] ?? null;
            if (!array_key_exists($path, $check['values']) || $check['values'][$path] !== $value) {
                $changed = true;
            }
            $check['values'][$path] = $value;
        }
        if ($changed) {
            // A change leaves the tail, and the settle that follows owes its rescan a new one.
            $check['changed'] = true;
            $check['tail'] = false;
            $check['step'] = 0;
            $check['due'] = $now + $this->gapSeconds;
            $this->checks[$folder] = $check;

            return WatchSettleOutcome::Changing;
        }

        if ($check['tail'] && $check['step'] < SettingsRegistry::WATCHER_SETTLE_TAIL_LOOKS) {
            $check['step']++;
            $check['due'] = $now + ($this->gapSeconds << $check['step']);
            $this->checks[$folder] = $check;

            return WatchSettleOutcome::UnchangedInTail;
        }

        unset($this->checks[$folder]);
        if (!$check['changed']) {
            return $check['tail'] ? WatchSettleOutcome::UnchangedThroughTail : WatchSettleOutcome::Unchanged;
        }
        // The rescan records these paths again, so its own look follows it with a tail.
        $this->awaiting[$folder] = self::latest([...$check['paths'], ...($this->awaiting[$folder] ?? [])]);
        $this->owedTail[$folder] = true;

        return WatchSettleOutcome::Settled;
    }

    /** Ends a folder's check and returns its paths to the ones awaiting the folder's scan. */
    private function endCheck(string $folder): void
    {
        if (!isset($this->checks[$folder])) {
            return;
        }
        $this->awaiting[$folder] = self::latest([...$this->checks[$folder]['paths'], ...($this->awaiting[$folder] ?? [])]);
        unset($this->checks[$folder]);
    }

    /**
     * The paths without repeats, each at its latest position, cut to the newest
     * WATCHER_SETTLE_PATHS_PER_FOLDER.
     *
     * @param list<string> $paths
     * @return list<string>
     */
    private static function latest(array $paths): array
    {
        $order = [];
        foreach ($paths as $path) {
            unset($order[$path]);
            $order[$path] = true;
        }

        return array_slice(
            array_map(strval(...), array_keys($order)),
            -SettingsRegistry::WATCHER_SETTLE_PATHS_PER_FOLDER,
        );
    }

    private static function gapFor(int $quietSeconds): int
    {
        return max($quietSeconds, SettingsRegistry::WATCHER_SETTLE_MIN_GAP_SECONDS);
    }
}
