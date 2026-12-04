<?php

declare(strict_types=1);

/**
 * The line landings wait in, first come first served, with nothing running while they wait.
 *
 * Each landing holds an exclusive `flock` on its own ticket and waits by a blocking `flock` on
 * the live ticket just ahead of it, so the kernel wakes it when that landing ends or dies. No
 * waiter polls and none starts a process. `turn.lock` is held by the landing at work, so a ticket
 * of the front lane that arrives late still waits for it. The details of a ticket are in a second
 * file, because Windows refuses to read a locked one.
 */
final class GateQueue
{
    /** The lane of a landing that puts the target branch right, which goes ahead of the rest. */
    public const string FRONT = '0';
    public const string ORDINARY = '1';

    /**
     * @param resource|null $lock null when another process holds the place
     * @param resource|null $turn
     */
    private function __construct(
        private readonly string $folder,
        public readonly string $id,
        private $lock,
        private $turn = null,
    ) {}

    /**
     * Takes the next place in the line.
     *
     * @param array<string,mixed> $details what `status` shows of it
     */
    public static function join(string $folder, array $details, string $lane = self::ORDINARY): self
    {
        $order = self::open($folder . '/order.lock');
        flock($order, LOCK_EX);
        $last = (int) @file_get_contents($folder . '/last.txt') + 1;
        file_put_contents($folder . '/last.txt', (string) $last);
        $id = sprintf('%s-%07d-%d', $lane, $last, getmypid());
        GateFile::write($folder . '/' . $id . '.json', ['id' => $id, 'pid' => getmypid(), 'queued_at' => time()] + $details);
        $lock = self::open($folder . '/' . $id . '.lock');
        flock($lock, LOCK_EX);
        flock($order, LOCK_UN);
        fclose($order);

        return new self($folder, $id, $lock);
    }

    /**
     * Gives the place in the line that a branch already waits in the details of the branch's new submission.
     *
     * A place matches when it names the same branch and trunk in the same lane. One whose turn has
     * come keeps what it read, so it is not changed: it is marked as taken, or, from a gate that marks
     * nothing, it is first while a landing is at work. Everything happens under `order.lock`, which
     * `take()` holds too, so the place's process reads either the old details or the new ones whole.
     *
     * @param array<string,mixed> $details what `join()` would write, with `branch` and `into`
     * @return string|null the id of the place, or null when no place of the branch waits
     */
    public static function renew(string $folder, array $details, string $lane = self::ORDINARY): ?string
    {
        $order = self::open($folder . '/order.lock');
        flock($order, LOCK_EX);
        try {
            foreach (self::live($folder) as $index => $place) {
                $id = (string) $place['id'];
                // A place from a gate without `--into` lands on the trunk it knew.
                if (($place['branch'] ?? null) !== $details['branch'] || ($place['into'] ?? GateRepository::TARGET) !== $details['into'] || !str_starts_with($id, $lane . '-')) {
                    continue;
                }
                if (isset($place['taken']) || ($index === 0 && self::isHeld($folder . '/turn.lock'))) {
                    return null;
                }
                $path = $folder . '/' . $id . '.json';
                GateFile::write($path, ['renewed_at' => time()] + $details + GateFile::read($path));

                return $id;
            }

            return null;
        } finally {
            flock($order, LOCK_UN);
            fclose($order);
        }
    }

    /**
     * Reads the details of this place once its turn has come, and marks them as taken, so a new
     * submission of the branch no longer changes them.
     *
     * @return array<array-key,mixed>
     */
    public function take(): array
    {
        $order = self::open($this->folder . '/order.lock');
        flock($order, LOCK_EX);
        try {
            $path = $this->folder . '/' . $this->id . '.json';
            $details = GateFile::read($path);
            if ($details !== [] && !isset($details['taken'])) {
                GateFile::write($path, ['taken' => time()] + $details);
            }

            return $details;
        } finally {
            flock($order, LOCK_UN);
            fclose($order);
        }
    }

    /**
     * Takes the turn for a place in the line that the process which started this one holds.
     *
     * That process keeps the place, so no later ticket comes between, and gives up the turn. The
     * turn is then this process's own, and no other starts work while it lives.
     */
    public static function inPlaceOf(string $folder, string $id): self
    {
        $ticket = new self($folder, $id, null);
        $ticket->wait();
        // `stop` ends the process a ticket names.
        $ticket->note('pid', getmypid());
        if (!self::isHeld($folder . '/' . $id . '.lock')) {
            $ticket->leave();
            self::clear($folder, $id);
            throw new GateRefusal('the process that waited in the line has ended.');
        }

        return $ticket;
    }

    /** Waits until this ticket is first and the landing at work has ended. */
    public function wait(): void
    {
        while (true) {
            while (($ahead = $this->ahead()) !== []) {
                $next = @fopen($this->folder . '/' . end($ahead) . '.lock', 'ce');
                if ($next !== false) {
                    // It returns when the landing ahead ends or is killed, with its lock.
                    flock($next, LOCK_SH);
                    flock($next, LOCK_UN);
                    fclose($next);
                }
            }
            $turn = self::open($this->folder . '/turn.lock');
            flock($turn, LOCK_EX);
            if ($this->ahead() === []) {
                $this->turn = $turn;

                return;
            }
            // A front lane ticket arrived while this one waited for the turn.
            flock($turn, LOCK_UN);
            fclose($turn);
        }
    }

    /**
     * Waits until fewer than this many tickets are before this one, and says how many are while it waits.
     *
     * Whoever is in front of it is at work, so no more than that many are. It looks once a second.
     *
     * @param Closure(int): void $says
     */
    public function waitBehind(int $fewer, Closure $says): void
    {
        while (($ahead = count($this->ahead())) >= $fewer) {
            $says($ahead);
            usleep(1_000_000);
        }
    }

    /** Adds to what `status` shows of this ticket. */
    public function note(string $name, mixed $value): void
    {
        $path = $this->folder . '/' . $this->id . '.json';
        try {
            GateFile::write($path, [$name => $value] + GateFile::read($path));
        } catch (GateRefusal) {
            // Only `status` reads it.
        }
    }

    /** Gives the turn up and keeps the place. */
    public function giveTurn(): void
    {
        if ($this->turn !== null) {
            flock($this->turn, LOCK_UN);
            fclose($this->turn);
            $this->turn = null;
        }
    }

    public function leave(): void
    {
        $this->giveTurn();
        if (is_resource($this->lock)) {
            @unlink($this->folder . '/' . $this->id . '.json');
            flock($this->lock, LOCK_UN);
            fclose($this->lock);
            @unlink($this->folder . '/' . $this->id . '.lock');
        }
    }

    /**
     * The live tickets in the order they are served.
     *
     * @return list<array<array-key,mixed>>
     */
    public static function live(string $folder): array
    {
        $live = [];
        foreach (self::ids($folder) as $id) {
            if (self::isHeld($folder . '/' . $id . '.lock')) {
                $live[] = ['id' => $id] + GateFile::read($folder . '/' . $id . '.json');
            } else {
                self::clear($folder, $id);
            }
        }

        return $live;
    }

    /**
     * What a branch would clash with among the places in the line: a schema version that another
     * place raises too, and the files other than the migrators a merge with another place would
     * conflict in. Two branches that each take the next schema number clash at the second one's
     * turn, where its landing renumbers its steps, so a check and a landing say it when the branch
     * is submitted. It blocks nothing, because a branch ahead may still be rejected.
     *
     * @param list<array<string,mixed>> $places as {@see live()} answers them
     * @return list<string> one line for each clash
     */
    public static function schemaClaims(string $repository, string $branch, string $tip, string $head, array $places): array
    {
        $base = self::schemaVersions($repository, $head);
        $mine = self::schemaVersions($repository, $tip);
        $raised = array_filter($mine, static fn(?int $version, string $kind): bool => $version !== null && $version > ($base[$kind] ?? 0), ARRAY_FILTER_USE_BOTH);
        if ($raised === []) {
            return [];
        }
        $lines = [];
        foreach ($places as $place) {
            $other = (string) ($place['branch'] ?? '');
            $theirs = (string) ($place['tip'] ?? '');
            if ($other === '' || $other === $branch || $theirs === '' || $theirs === $tip) {
                continue;
            }
            $versions = self::schemaVersions($repository, $theirs);
            $clashed = false;
            foreach ($raised as $kind => $version) {
                $taken = $versions[$kind] ?? null;
                if ($taken !== null && $taken > ($base[$kind] ?? 0)) {
                    $lines[] = 'gate: ' . $kind . (($base[$kind] ?? 0) + 1) . ' is also taken by ' . $other . ', which is in the line. If it lands first, this branch\'s landing renumbers its steps after it, and `php tools/gate.php renumber` gives the branch those numbers once it has landed.';
                    $clashed = true;
                }
            }
            if ($clashed) {
                $merged = GateGit::run($repository, ['merge-tree', '--write-tree', '--name-only', '--no-messages', $tip, $theirs]);
                // The renumbering writes the migrators of a clash, so only the other files are said.
                $files = array_values(array_diff(array_slice(array_values(array_filter(array_map(trim(...), explode("\n", $merged['out'])))), 1), array_column(GateRenumber::KINDS, 'migrator')));
                if ($merged['exit'] === 1 && $files !== []) {
                    $lines[] = 'gate: it would conflict with ' . $other . ' in ' . implode(', ', $files) . '.';
                }
            }
        }

        return $lines;
    }

    /**
     * The schema versions a commit declares, of the main database as V and of runtime.db as R, or
     * null for a file the commit does not have.
     *
     * @return array{V: int|null, R: int|null}
     */
    private static function schemaVersions(string $repository, string $commit): array
    {
        $versions = ['V' => null, 'R' => null];
        foreach (['V' => 'SchemaMigrator.php', 'R' => 'RuntimeSchemaMigrator.php'] as $kind => $file) {
            $shown = GateGit::run($repository, ['show', $commit . ':src/Core/Database/Migration/' . $file]);
            if ($shown['exit'] === 0 && preg_match('/\bSCHEMA_VERSION\s*=\s*(\d+)\s*;/', $shown['out'], $match) === 1) {
                $versions[$kind] = (int) $match[1];
            }
        }

        return $versions;
    }

    /**
     * Does something while no landing is at work, and nothing when one is.
     *
     * @param Closure(): void $do
     */
    public static function betweenLandings(string $folder, Closure $do): void
    {
        $turn = self::open($folder . '/turn.lock');
        // Who asks whether a landing is at work has the lock for an instant, so it looks again.
        $free = flock($turn, LOCK_EX | LOCK_NB);
        for ($try = 1; $try < 10 && !$free; $try++) {
            usleep(20_000);
            $free = flock($turn, LOCK_EX | LOCK_NB);
        }
        if ($free) {
            $do();
        }
        fclose($turn);
    }

    /** Says whether a live process holds a lock file. */
    public static function isHeld(string $path): bool
    {
        // Windows can refuse a file for an instant that another program looks at.
        for ($try = 0, $lock = false; $lock === false && is_file($path) && $try < 10; $try++) {
            $lock = @fopen($path, 'ce');
            if ($lock === false) {
                usleep(10_000);
                clearstatcache(true, $path);
            }
        }
        if ($lock === false) {
            return false;
        }
        // Shared, so two that look at once do not see each other.
        $free = flock($lock, LOCK_SH | LOCK_NB);
        if ($free) {
            flock($lock, LOCK_UN);
        }
        fclose($lock);

        return !$free;
    }

    /** @return list<string> the live tickets served before this one */
    private function ahead(): array
    {
        $ahead = [];
        foreach (self::ids($this->folder) as $id) {
            if (strcmp($id, $this->id) < 0) {
                if (self::isHeld($this->folder . '/' . $id . '.lock')) {
                    $ahead[] = $id;
                } else {
                    self::clear($this->folder, $id);
                }
            }
        }

        return $ahead;
    }

    /** @return list<string> */
    private static function ids(string $folder): array
    {
        $ids = [];
        foreach (is_dir($folder) ? (scandir($folder) ?: []) : [] as $name) {
            if (preg_match('/^(\d-\d{7,}-\d+)\.(?:lock|json)$/', $name, $match) === 1) {
                $ids[$match[1]] = true;
            }
        }
        $ids = array_map(strval(...), array_keys($ids));
        sort($ids, SORT_STRING);

        return $ids;
    }

    /** Removes a ticket no process holds, unless it was written a moment ago and is not locked yet. */
    private static function clear(string $folder, string $id): void
    {
        $details = GateFile::read($folder . '/' . $id . '.json');
        $written = $details['queued_at'] ?? 0;
        if (is_int($written) && $written > time() - 5) {
            return;
        }
        @unlink($folder . '/' . $id . '.lock');
        @unlink($folder . '/' . $id . '.json');
    }

    /** @return resource */
    private static function open(string $path)
    {
        if (!is_dir(dirname($path))) {
            @mkdir(dirname($path), 0777, true);
        }
        // Close-on-exec, so a program this landing starts never holds the lock after it.
        $lock = @fopen($path, 'ce');
        if ($lock === false) {
            throw new GateRefusal('could not open ' . $path . '.');
        }

        return $lock;
    }
}
