<?php

declare(strict_types=1);

namespace PresetSite\Fetch;

use Closure;
use PresetSite\Backup\Dump;
use PresetSite\Backup\Folders;
use PresetSite\Backup\Outcome;
use PresetSite\Backup\WeeklyExport;

/**
 * Fetches the newest backup and the newest export of the preset website over SSH, opens the backup, and
 * deletes the copies that are kept no longer.
 */
final readonly class Fetcher
{
    /** How old a copy gets. With a fetch each week none is older than 35 days, as the page about privacy says. */
    public const int DAYS = 28;

    /** How old the newest backup of the host may be. */
    private const int STALE_DAYS = 2;

    /** More than the names in a folder, than a dump, than the list of an export, and than one file of it take. */
    private const int NAMES_BYTES = 65_536;
    private const int DUMP_BYTES = 2_147_483_648;
    private const int LIST_BYTES = 67_108_864;
    private const int FILE_BYTES = 131_072;

    /** How many files of an export are asked for at once. A command line takes no more. */
    private const int FILES = 200;

    /** A file of an export, which is made here by this name. */
    private const string FILE = '~^(?:column|filter|style)/[0-9a-f]{8}-[a-z0-9-]{1,60}\.json$~D';

    private const string SITE = 'https://presets.tabularr.com';

    /**
     * @param string $host   The host, such as `u123456789@203.0.113.7`.
     * @param int    $port   The port of its SSH.
     * @param string $remote The website's `private` folder on the host, relative to the home folder.
     * @param string $local  The folder of the copies on this machine.
     * @param Closure(list<string>, int, string=): array{code: int, output: string} $run Runs a program, as `Program` does.
     */
    public function __construct(
        private string $host,
        private int $port,
        private string $remote,
        private string $local,
        private Closure $run,
        private int $now,
    ) {}

    /** Fetches and opens, and says what it found. It is bad when there is no backup that can be relied on. */
    public function run(): Outcome
    {
        // Both reach a command line of the host.
        if (preg_match('/^[a-z0-9_][a-z0-9._-]*@[a-z0-9][a-z0-9.-]*$/iD', $this->host) !== 1 || preg_match('~^[\w./]+$~D', $this->remote) !== 1) {
            return Outcome::bad('The host or its folder cannot be used as it is written.');
        }
        if (!Folders::make($this->local)) {
            return Outcome::bad("The folder {$this->local} could not be made.");
        }
        Folders::removeParts($this->local);
        $backup = $this->backup();
        $export = $this->export();
        $lines  = implode("\n", [$backup->says, $export->says, ...array_map(static fn(string $old): string => $old . ' was deleted, because it is ' . self::DAYS . ' days old.', $this->old())]);

        return $backup->isGood && $export->isGood ? Outcome::good($lines) : Outcome::bad($lines);
    }

    /** Fetches the newest backup and opens it. What cannot be opened is no backup and is not kept. */
    private function backup(): Outcome
    {
        $name = $this->newest('backup', Dump::NAME);
        if ($name === '') {
            return Outcome::bad('The host holds no backup, or it did not answer.');
        }
        $file = $this->local . '/' . $name;
        $part = $file . '.part';
        if ($this->ssh('cat ' . $this->remote . '/backup/' . $name, self::DUMP_BYTES, $part)['code'] !== 0) {
            Folders::remove($part);

            return Outcome::bad("{$name} could not be fetched, or is larger than a backup can be.");
        }
        $dump     = OpenedDump::open($part);
        $problems = $dump instanceof OpenedDump ? $dump->problems() : [$dump];
        if (!$dump instanceof OpenedDump || $problems !== []) {
            Folders::remove($part);

            return Outcome::bad("{$name} was fetched and cannot be relied on:\n  " . implode("\n  ", $problems));
        }
        Folders::remove($file);
        if (!rename($part, $file)) {
            return Outcome::bad("{$name} could not be kept.");
        }
        $says = sprintf(
            "%s, %s bytes, was fetched and opened.\nIt holds %s rows in %d tables of version %d. Public presets: %d. The latest preset was sent at %s.",
            $name,
            number_format((int) filesize($file)),
            number_format($dump->rows()),
            $dump->tables(),
            $dump->version(),
            $dump->public(),
            $dump->latest() === '' ? 'no time' : $dump->latest() . ' UTC',
        );
        $age = intdiv($this->now - (int) strtotime(Dump::day($name) . ' UTC'), 86_400);

        return $age > self::STALE_DAYS ? Outcome::bad($says . "\nIt is {$age} days old, so the host's nightly job does not run.") : Outcome::good($says);
    }

    /** Fetches the newest export: its list, and then the files the list names, each of which is made here and held to the list. */
    private function export(): Outcome
    {
        $name = $this->newest('export', WeeklyExport::NAME);
        if ($name === '') {
            return Outcome::good('The host holds no weekly export yet.');
        }
        $remote = 'cd ' . $this->remote . '/export/' . $name . ' && cat ';
        $list   = $this->ssh($remote . WeeklyExport::LIST, self::LIST_BYTES);
        $files  = $list['code'] === 0 ? self::files($list['output']) : null;
        if ($files === null) {
            return Outcome::bad("{$name} has no list that can be used.");
        }
        $folder = $this->local . '/' . $name;
        $part   = $folder . '.part';
        $isKept = Folders::put($part . '/' . WeeklyExport::LIST, $list['output']) && Folders::put($part . '/README.md', WeeklyExport::readme(self::SITE));
        foreach (array_chunk($files, self::FILES, true) as $some) {
            $isKept = $isKept && $this->fetchFiles($remote, $some, $part);
        }
        if (!$isKept) {
            Folders::remove($part);

            return Outcome::bad("{$name} lacks a file of its list, or holds another one.");
        }
        Folders::remove($folder);
        if (!rename($part, $folder)) {
            return Outcome::bad("{$name} could not be kept.");
        }

        return Outcome::good($name . ' was fetched. Presets: ' . count($files) . '.');
    }

    /**
     * The files of a list by their names, or null when it is no list of an export.
     *
     * @return array<string, array{bytes: int, sha256: string}>|null
     */
    private static function files(string $json): ?array
    {
        $list  = json_decode($json, true, 8);
        $rows  = is_array($list) && is_array($list['presets'] ?? null) ? $list['presets'] : null;
        $files = [];
        foreach ($rows ?? [] as $row) {
            $row   = is_array($row) ? $row : [];
            $file  = $row['file'] ?? null;
            $bytes = $row['bytes'] ?? null;
            $hash  = $row['sha256'] ?? null;
            if (!is_string($file) || preg_match(self::FILE, $file) !== 1 || isset($files[$file]) || !is_int($bytes) || $bytes < 1 || $bytes > self::FILE_BYTES || !is_string($hash)) {
                return null;
            }
            $files[$file] = ['bytes' => $bytes, 'sha256' => $hash];
        }

        return $rows === null ? null : $files;
    }

    /**
     * Fetches some files of an export one after the other, and answers whether each is the one of the list.
     *
     * @param array<string, array{bytes: int, sha256: string}> $files
     */
    private function fetchFiles(string $remote, array $files, string $folder): bool
    {
        $most   = array_sum(array_column($files, 'bytes'));
        $answer = $this->ssh($remote . implode(' ', array_keys($files)), $most);
        if ($answer['code'] !== 0 || strlen($answer['output']) !== $most) {
            return false;
        }
        $at = 0;
        foreach ($files as $name => $file) {
            $text = substr($answer['output'], $at, $file['bytes']);
            $at  += $file['bytes'];
            if (!hash_equals(hash('sha256', $text), $file['sha256']) || !Folders::put($folder . '/' . $name, $text)) {
                return false;
            }
        }

        return true;
    }

    /** The newest name in a folder of the host, or empty. A day that has not come yet is no name of the host's. */
    private function newest(string $folder, string $pattern): string
    {
        $answer = $this->ssh('ls -1 ' . $this->remote . '/' . $folder, self::NAMES_BYTES);
        $latest = gmdate('Y-m-d', $this->now + 86_400);
        $names  = array_values(array_filter(array_map(trim(...), explode("\n", $answer['output'])), static fn(string $line): bool => preg_match($pattern, $line) === 1 && Dump::day($line) <= $latest));
        sort($names);

        return $names === [] ? '' : $names[count($names) - 1];
    }

    /**
     * Runs a command on the host.
     *
     * @return array{code: int, output: string}
     */
    private function ssh(string $command, int $most, string $file = ''): array
    {
        return ($this->run)(['ssh', '-p', (string) $this->port, '-o', 'BatchMode=yes', $this->host, $command], $most, $file);
    }

    /**
     * Deletes the copies that are kept no longer, and answers their names. The newest stays until there is
     * a newer one, or a host that is gone would take the last copy with it.
     *
     * @return list<string>
     */
    private function old(): array
    {
        $limit = gmdate('Y-m-d', $this->now - self::DAYS * 86_400);
        $old   = array_values(array_filter([...array_slice(Dump::names($this->local), 0, -1), ...array_slice(WeeklyExport::names($this->local), 0, -1)], static fn(string $name): bool => Dump::day($name) <= $limit));
        foreach ($old as $name) {
            Folders::remove($this->local . '/' . $name);
        }

        return $old;
    }
}
