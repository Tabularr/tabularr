<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Extraction\Matroska;

use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;

/**
 * The files one index read writes, each open with the writer of its track's format, and the failure
 * that stopped the read, if one did.
 */
final class IndexedFiles
{
    /** @var array<int, MkvExtractFormat> */
    private array $writers = [];

    /** @var array<int, resource> */
    private array $handles = [];

    /** @var Result<null>|null */
    public private(set) ?Result $failure = null;

    /** @param array<int, string> $files each track's file, by mkvmerge's id of the track */
    public function __construct(private readonly array $files) {}

    public function file(int $id): string
    {
        return $this->files[$id] ?? '';
    }

    public function writer(int $id): ?MkvExtractFormat
    {
        return $this->writers[$id] ?? null;
    }

    /** @param resource $handle */
    public function opened(int $id, MkvExtractFormat $writer, $handle): void
    {
        $this->writers[$id] = $writer;
        $this->handles[$id] = $handle;
    }

    /** Whether every byte reached the track's file. */
    public function append(int $id, string $bytes): bool
    {
        $handle = $this->handles[$id] ?? null;

        return $handle !== null && @fwrite($handle, $bytes) === strlen($bytes);
    }

    /** @param Result<null> $failure */
    public function fail(Result $failure): void
    {
        $this->failure ??= $failure;
    }

    public function close(): void
    {
        foreach ($this->handles as $handle) {
            fclose($handle);
        }
        $this->handles = [];
    }

    /** Deletes every file the read created, which a read that did not finish leaves part written. */
    public function delete(): void
    {
        $this->close();
        foreach (array_keys($this->writers) as $id) {
            @unlink(WindowsLongPath::forPhp($this->files[$id]));
        }
        $this->writers = [];
    }
}
