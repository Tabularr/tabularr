<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Extraction\Matroska;

use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;

/**
 * The files one index read writes, each track's open with the writer of its track's format, the
 * failure that stopped the read, if one did, and why the read was left to mkvextract, if a writer
 * stopped it.
 */
final class IndexedFiles
{
    /** @var array<int, MkvExtractFormat> */
    private array $writers = [];

    /** @var array<int, resource> */
    private array $handles = [];

    /** @var array<int, list<string>> every file the read created for each track */
    private array $created = [];

    /** Why a writer stopped the read so mkvextract reads the whole file, null when none did. */
    public private(set) ?string $notByTheIndex = null;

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

    /**
     * @param resource $handle the file each block of the track is added to
     * @param list<string> $created every file the read creates for the track, deleted with it
     */
    public function opened(int $id, MkvExtractFormat $writer, $handle, array $created): void
    {
        $this->writers[$id] = $writer;
        $this->handles[$id] = $handle;
        $this->created[$id] = $created;
    }

    /** Keeps why a writer stopped the read, the first reason given. */
    public function leaveToTheWholeFile(string $reason): void
    {
        $this->notByTheIndex ??= $reason;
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
        foreach ($this->created as $files) {
            foreach ($files as $file) {
                @unlink(WindowsLongPath::forPhp($file));
            }
        }
        $this->writers = [];
        $this->created = [];
    }
}
