<?php

declare(strict_types=1);

namespace App\MediaServer\NfoReads;

/**
 * The titles one run wrote NFO files for, and the servers already asked about each, in a file that
 * outlives the run.
 *
 * The run holds the file's lock while it writes, and the operating system gives it up when the run's
 * process ends. A ledger whose lock is free is one {@see NfoReadDuty} works through. A line the process
 * was stopped in the middle of says nothing.
 */
final class NfoReadLedger
{
    private const string WROTE = 'W';
    private const string SETTLED = 'S';

    /** @param resource $handle open for reading and writing, and locked by this process */
    public function __construct(private $handle, private readonly string $path) {}

    /** The run wrote a file of the title. */
    public function wrote(int $titleId, string $kind, string $titlePath, string $folder, string $file): void
    {
        $this->append(self::WROTE, [(string) $titleId, $kind, $titlePath, $folder, $file]);
    }

    /** The server was asked about the title, or will not be. */
    public function settled(string $connectionId, string $titlePath): void
    {
        $this->append(self::SETTLED, [$connectionId, $titlePath]);
    }

    /**
     * @return array{titles: array<string, array{id: int, kind: string, folder: string, files: list<string>}>, settled: array<string, true>}
     *         The titles by their path, and what is settled by {@see key()}.
     */
    public function contents(): array
    {
        $titles = [];
        $settled = [];
        rewind($this->handle);
        while (($line = fgets($this->handle)) !== false) {
            if (!str_ends_with($line, "\n")) {
                break;
            }
            $fields = array_map(rawurldecode(...), explode(' ', rtrim($line, "\n")));
            $kind = array_shift($fields);
            if ($kind === self::WROTE && count($fields) === 5) {
                [$id, $mediaKind, $titlePath, $folder, $file] = $fields;
                $titles[$titlePath] ??= ['id' => (int) $id, 'kind' => $mediaKind, 'folder' => $folder, 'files' => []];
                if (!in_array($file, $titles[$titlePath]['files'], true)) {
                    $titles[$titlePath]['files'][] = $file;
                }
            } elseif ($kind === self::SETTLED && count($fields) === 2) {
                $settled[self::key($fields[0], $fields[1])] = true;
            }
        }
        fseek($this->handle, 0, SEEK_END);

        return ['titles' => $titles, 'settled' => $settled];
    }

    /** The key of a title and a server in {@see contents()}. */
    public static function key(string $connectionId, string $titlePath): string
    {
        return $connectionId . "\0" . $titlePath;
    }

    /** Nothing is owed any more. The file goes, and one that cannot is emptied. */
    public function finish(): void
    {
        @ftruncate($this->handle, 0);
        $this->release();
        @unlink($this->path);
    }

    public function path(): string
    {
        return $this->path;
    }

    /** Gives the lock up and leaves the file, for {@see NfoReadDuty}. */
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
        // A disk that takes nothing more costs the ledger, and never the run. Half a line would take the next one with it.
        if (@fwrite($this->handle, $line) !== strlen($line) && $end !== false) {
            @ftruncate($this->handle, max(0, $end));
            @fseek($this->handle, $end);
        }
        @fflush($this->handle);
    }
}
