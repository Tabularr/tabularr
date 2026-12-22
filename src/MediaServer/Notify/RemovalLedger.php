<?php

declare(strict_types=1);

namespace App\MediaServer\Notify;

/**
 * What one run removed or moved and still owes a media server, Sonarr, or Radarr, in a file that
 * outlives the run's process.
 *
 * The process holds the file's lock for as long as it runs, and the operating system gives the
 * lock up when the process ends. A ledger whose lock is free was therefore left by a run that was
 * stopped, and {@see OwedScanDuty} sends what it still says. {@see RemovalLedgers} makes and finds
 * them.
 *
 * A path is owed from {@see removed()}, written before the file moves, until {@see told()} or
 * {@see putBack()}. A move is owed from {@see moving()}, written before its first file moves, as the
 * title folder the file leaves and the one it goes to, until {@see movesTold()} names either folder.
 * {@see planned()} writes the moves of a batch of files before the first of them moves, each with the
 * files that go with it, so a move none of whose files left its old path is owed nothing.
 * A title folder whose files the run changed in place is owed from {@see changedInPlace()}, written once the
 * first of its files changed, until {@see movesTold()} names it, so a run stopped before it finished the title
 * still has the title asked about.
 * A request is written down as sent once it left. What a run was stopped in the middle of is
 * therefore asked for again, because a library scan asked for twice changes nothing and one never
 * asked for leaves what was removed or moved listed where it was.
 */
final class RemovalLedger
{
    private const string REMOVED = 'R';
    private const string PUT_BACK = 'B';
    private const string TOLD = 'T';
    private const string HELD = 'H';
    private const string SENT = 'S';
    private const string MOVING = 'M';
    private const string MOVES_TOLD = 'N';
    private const string MANAGERS_TOLD = 'K';
    private const string RECORDS_KEPT = 'F';
    private const string PLANNED = 'P';
    private const string PLANNED_FILE = 'W';
    private const string CHANGED = 'C';
    private const string YES = '1';

    /** @param resource $handle open for reading and writing, and locked by this process */
    public function __construct(private $handle, private readonly string $path) {}

    /** A file is about to go. */
    public function removed(string $path): void
    {
        $this->append(self::REMOVED, [$path]);
    }

    /** A file is at its place, because it came back or never went. */
    public function putBack(string $path): void
    {
        $this->append(self::PUT_BACK, [$path]);
    }

    /**
     * Every server was asked about the files.
     *
     * @param list<string> $paths
     */
    public function told(array $paths): void
    {
        $this->append(self::TOLD, $paths);
    }

    /**
     * Files are about to go from the title folder `$from` to the title folder `$to`. `$arrived` says
     * the run brings `$to` everything it holds, as a title folder made for the move or one a title
     * comes back to whole, and `$asksMediaManagers` that the run moves the files itself, so the
     * finished run would have asked Sonarr or Radarr to rescan `$to`. `$wholeFolder` says the title folder
     * `$from` itself becomes `$to`, as a rename of a title folder makes it, whose modified time the
     * finished run sets for Plex, see {@see MediaServerNotifier::afterMoveOrRename()}.
     */
    public function moving(string $from, string $to, bool $arrived, bool $asksMediaManagers, bool $wholeFolder = false): void
    {
        $this->append(self::MOVING, [$from, $to, $arrived ? self::YES : '0', $asksMediaManagers ? self::YES : '0', ...$wholeFolder ? [self::YES] : []]);
    }

    /**
     * The files of a batch are about to go between these title folders, written down together before
     * the first of them moves, and on the disk when this returns. Each move lists its files, by the path
     * each one has and the one it gets, so a run stopped before any of them left owes nothing for it.
     *
     * @param list<array{from: string, to: string, arrived: bool, asksMediaManagers: bool, files: list<array{string, string}>}> $moves
     */
    public function planned(array $moves): void
    {
        $lines = '';
        foreach ($moves as $move) {
            $lines .= self::line(self::PLANNED, [$move['from'], $move['to'], $move['arrived'] ? self::YES : '0', $move['asksMediaManagers'] ? self::YES : '0']);
            foreach ($move['files'] as [$oldPath, $newPath]) {
                $lines .= self::line(self::PLANNED_FILE, [$oldPath, $newPath]);
            }
        }
        $this->write($lines);
        @fsync($this->handle);
    }

    /**
     * The run changed files of this title folder in place, as a conversion or a subtitle fix does, and asks
     * about the title once it is done with all its files. `$asksMediaManagers` says the finished run would ask
     * Sonarr or Radarr to rescan it.
     */
    public function changedInPlace(string $titleFolder, bool $asksMediaManagers): void
    {
        $this->append(self::CHANGED, [$titleFolder, $asksMediaManagers ? self::YES : '0']);
    }

    /**
     * The run asked about these title folders, so the moves out of or into each of them are told.
     *
     * @param list<string> $titleFolders
     */
    public function movesTold(array $titleFolders): void
    {
        if ($titleFolders !== []) {
            $this->append(self::MOVES_TOLD, $titleFolders);
        }
    }

    /**
     * The run told Sonarr and Radarr of the moves out of or into these title folders, so they are
     * owed to the media servers alone.
     *
     * @param list<string> $titleFolders
     */
    public function mediaManagersTold(array $titleFolders): void
    {
        if ($titleFolders !== []) {
            $this->append(self::MANAGERS_TOLD, $titleFolders);
        }
    }

    /**
     * The run wrote down what Sonarr or Radarr records for files of this title folder, so Finish
     * Stopped Renames asks them to rescan it before it gives the records back.
     */
    public function recordsKept(string $titleFolder): void
    {
        $this->append(self::RECORDS_KEPT, [$titleFolder]);
    }

    /** A request waits for the end of the run. */
    public function held(string $connectionId, string $key): void
    {
        $this->append(self::HELD, [$connectionId, $key]);
    }

    /** A request left. */
    public function sent(string $connectionId, string $key): void
    {
        $this->append(self::SENT, [$connectionId, $key]);
    }

    public function contents(): RemovalLedgerContents
    {
        $untold = [];
        $told = [];
        $held = [];
        $sent = [];
        $rescannedElsewhere = [];
        /** @var array<string, array{from: string, to: string, arrived: bool, asksMediaManagers: bool, wholeFolder: bool}> $moves */
        $moves = [];
        /** @var array<string, bool> $changes The title folders changed in place and not told, with whether Sonarr and Radarr are owed a rescan. */
        $changes = [];
        /** @var array<string, list<array{string, string}>> $plannedFiles The files of each move only {@see planned()} wrote down. */
        $plannedFiles = [];
        $planned = null;
        rewind($this->handle);
        while (($line = fgets($this->handle)) !== false) {
            // A line the process was stopped in the middle of says nothing.
            if (!str_ends_with($line, "\n")) {
                break;
            }
            $fields = array_map(rawurldecode(...), explode(' ', rtrim($line, "\n")));
            $kind = array_shift($fields);
            match ($kind) {
                self::REMOVED => $untold += array_fill_keys($fields, true),
                self::PUT_BACK => $untold = array_diff_key($untold, array_flip($fields)),
                self::TOLD => $told += array_fill_keys($fields, true),
                self::HELD => $held[self::requestKey($fields)] = $fields,
                self::SENT => $sent[self::requestKey($fields)] = true,
                default => null,
            };
            // The files of a planned move follow its line.
            if ($kind === self::PLANNED_FILE) {
                if ($planned !== null && count($fields) === 2) {
                    $plannedFiles[$planned][] = [$fields[0], $fields[1]];
                }
                continue;
            }
            $planned = null;
            if (($kind === self::MOVING && (count($fields) === 4 || count($fields) === 5)) || ($kind === self::PLANNED && count($fields) === 4)) {
                $move = ['from' => $fields[0], 'to' => $fields[1], 'arrived' => $fields[2] === self::YES, 'asksMediaManagers' => $fields[3] === self::YES, 'wholeFolder' => ($fields[4] ?? '0') === self::YES];
                $key = $fields[0] . "\0" . $fields[1];
                // A move written as it was made needs no file of it to have left.
                if ($kind === self::MOVING) {
                    unset($plannedFiles[$key]);
                } elseif (!isset($moves[$key]) || isset($plannedFiles[$key])) {
                    $plannedFiles[$key] ??= [];
                    $planned = $key;
                }
                // A file the run moved after it told Sonarr and Radarr of the title is owed to them again.
                if (isset($moves[$key])) {
                    $moves[$key]['asksMediaManagers'] = $moves[$key]['asksMediaManagers'] || $move['asksMediaManagers'];
                    $moves[$key]['wholeFolder'] = $moves[$key]['wholeFolder'] || $move['wholeFolder'];
                } else {
                    $moves[$key] = $move;
                }
            }
            if ($kind === self::CHANGED && count($fields) === 2) {
                $changes[$fields[0]] = ($changes[$fields[0]] ?? false) || $fields[1] === self::YES;
            }
            if ($kind === self::RECORDS_KEPT) {
                $rescannedElsewhere += array_fill_keys($fields, true);
            }
            if ($kind === self::MANAGERS_TOLD) {
                $toldFolders = array_flip($fields);
                foreach ($moves as $key => $move) {
                    if (isset($toldFolders[$move['from']]) || isset($toldFolders[$move['to']])) {
                        $moves[$key]['asksMediaManagers'] = false;
                    }
                }
                foreach (array_keys(array_intersect_key($changes, $toldFolders)) as $folder) {
                    $changes[$folder] = false;
                }
            }
            if ($kind === self::MOVES_TOLD) {
                $toldFolders = array_flip($fields);
                $moves = array_filter($moves, static fn(array $move): bool => !isset($toldFolders[$move['from']]) && !isset($toldFolders[$move['to']]));
                $changes = array_diff_key($changes, $toldFolders);
            }
            if ($kind === self::TOLD) {
                $untold = array_diff_key($untold, array_flip($fields));
                // The requests for those files are done with. A later file of the same folder
                // needs its own.
                $sent = [];
            }
        }
        fseek($this->handle, 0, SEEK_END);

        $requests = [];
        foreach (array_diff_key($held, $sent) as $fields) {
            if (count($fields) === 2) {
                $requests[] = ['connectionId' => $fields[0], 'key' => $fields[1]];
            }
        }

        $untoldChanges = [];
        foreach ($changes as $folder => $asksMediaManagers) {
            $untoldChanges[] = ['folder' => (string) $folder, 'asksMediaManagers' => $asksMediaManagers];
        }

        return new RemovalLedgerContents(self::names($untold), self::names($told), $requests, $sent, array_values($moves), $rescannedElsewhere, $plannedFiles, $untoldChanges);
    }

    /** Nothing is owed any more. The file goes, and one that cannot is empty. */
    public function finish(): void
    {
        ftruncate($this->handle, 0);
        $this->release();
        @unlink($this->path);
    }

    public function path(): string
    {
        return $this->path;
    }

    /** Gives the lock up and leaves the file, for a later look. */
    public function release(): void
    {
        @flock($this->handle, LOCK_UN);
        @fclose($this->handle);
    }

    /** @param list<string> $fields */
    private function append(string $kind, array $fields): void
    {
        $this->write(self::line($kind, $fields));
    }

    /** @param list<string> $fields */
    private static function line(string $kind, array $fields): string
    {
        return implode(' ', [$kind, ...array_map(rawurlencode(...), $fields)]) . "\n";
    }

    private function write(string $line): void
    {
        $end = ftell($this->handle);
        // A disk that takes nothing more costs the ledger, and never the run. Half a line would
        // take the next one with it.
        if (@fwrite($this->handle, $line) !== strlen($line) && $end !== false) {
            @ftruncate($this->handle, max(0, $end));
            @fseek($this->handle, $end);
        }
        @fflush($this->handle);
    }

    /** @param list<string> $fields */
    private static function requestKey(array $fields): string
    {
        return RemovalLedgerContents::requestKey($fields[0] ?? '', $fields[1] ?? '');
    }

    /**
     * @param array<array-key, true> $paths
     * @return list<string>
     */
    private static function names(array $paths): array
    {
        return array_map(strval(...), array_keys($paths));
    }
}
