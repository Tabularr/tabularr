<?php

declare(strict_types=1);

namespace App\MediaServer\Notify;

/**
 * What one run removed and still owes a media server, in a file that outlives the run's process.
 *
 * The process holds the file's lock for as long as it runs, and the operating system gives the
 * lock up when the process ends. A ledger whose lock is free was therefore left by a run that was
 * stopped, and {@see OwedScanDuty} sends what it still says. {@see RemovalLedgers} makes and finds
 * them.
 *
 * A path is owed from {@see removed()}, written before the file moves, until {@see told()} or
 * {@see putBack()}. A request is written down as sent once it left. What a run was stopped in the
 * middle of is therefore asked for again, because a scan asked for twice changes nothing and one
 * never asked for leaves what was removed listed.
 */
final class RemovalLedger
{
    private const string REMOVED = 'R';
    private const string PUT_BACK = 'B';
    private const string TOLD = 'T';
    private const string HELD = 'H';
    private const string SENT = 'S';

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

        return new RemovalLedgerContents(self::names($untold), self::names($told), $requests, $sent);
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
        $line = implode(' ', [$kind, ...array_map(rawurlencode(...), $fields)]) . "\n";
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
