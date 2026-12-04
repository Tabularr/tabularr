<?php

declare(strict_types=1);

namespace Tests\Support\Watch;

use App\Library\Watch\DirectoryChangeBinding;

/** Returns prepared completed reads per handle and records every call the backend makes. */
final class FakeDirectoryChangeBinding implements DirectoryChangeBinding
{
    /** @var array<int, list<array{bytes: string, error: int}>> The completed reads, per handle. */
    public array $reads = [];

    /** @var array<int, list<int>> The arm results, per handle, and 0 once none is left. */
    public array $armResults = [];

    /** @var list<array{int, bool}> */
    public array $arms = [];

    /** @var list<list<int>> */
    public array $waits = [];

    /** @var list<int> */
    public array $closed = [];

    /** @param array{bytes: string, error: int} $read */
    public function complete(int $directory, array $read): void
    {
        $this->reads[$directory][] = $read;
    }

    #[\Override]
    public function arm(int $directory, bool $extended): int
    {
        $this->arms[] = [$directory, $extended];
        if (($this->armResults[$directory] ?? []) === []) {
            return 0;
        }

        return array_shift($this->armResults[$directory]);
    }

    #[\Override]
    public function wait(array $directories, int $milliseconds): void
    {
        $this->waits[] = $directories;
    }

    #[\Override]
    public function collect(int $directory): ?array
    {
        if (($this->reads[$directory] ?? []) === []) {
            return null;
        }

        return array_shift($this->reads[$directory]);
    }

    #[\Override]
    public function close(int $directory): void
    {
        $this->closed[] = $directory;
    }

    /**
     * A notification buffer holding each entry, as `FILE_NOTIFY_INFORMATION` or, when
     * `$extended`, as `FILE_NOTIFY_EXTENDED_INFORMATION`.
     *
     * @param list<array{action: int, name: string, attributes?: int}> $entries
     */
    public static function buffer(array $entries, bool $extended): string
    {
        $records = [];
        foreach ($entries as $entry) {
            $name = mb_convert_encoding($entry['name'], 'UTF-16LE', 'UTF-8');
            $body = $extended
                ? str_repeat("\0", 48) . pack('V', $entry['attributes'] ?? 0) . str_repeat("\0", 20) . pack('V', strlen($name)) . $name
                : pack('V', strlen($name)) . $name;
            $record = pack('V', $entry['action']) . $body;
            // Each record is DWORD aligned after its 4-byte NextEntryOffset.
            $record .= str_repeat("\0", (4 - ((strlen($record) + 4) % 4)) % 4);
            $records[] = $record;
        }

        $buffer = '';
        foreach ($records as $index => $record) {
            $next = $index === count($records) - 1 ? 0 : strlen($record) + 4;
            $buffer .= pack('V', $next) . $record;
        }

        return $buffer;
    }
}
