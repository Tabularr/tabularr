<?php

declare(strict_types=1);

namespace App\Tools\Provisioning;

/**
 * Writes one answer of a download server into the file an earlier try began, and decides whether
 * that answer goes on where the file ends.
 *
 * A server goes on when it answers 206 with a range that starts at the file's end and names the
 * pinned size as the whole. Any other 2xx answer holds the file from its start, so the file is
 * emptied and written again in the same request. A 206 that starts elsewhere, or that is a part of
 * a file of another size, belongs to another file, so it is refused and the caller asks again
 * without a range. The file keeps its bytes until the first byte of an answer that replaces them
 * arrives, so a server that answers with an error costs nothing.
 */
final class DownloadedPart
{
    private bool $begun = false;

    private bool $isOfAnotherFile = false;

    /** @var array{int, ?int}|null The start of the answer's range and the size of the whole file, null where the server does not say it. */
    private ?array $range = null;

    /**
     * @param resource $file The file, open for reading and writing.
     * @param int $offset The bytes the file holds that the request asked to go on from, or 0.
     * @param int $bytes The pinned size of the whole file.
     */
    public function __construct(
        private readonly mixed $file,
        private int $offset,
        private readonly int $bytes,
    ) {}

    /** The header callback of cURL. The headers of a redirect are forgotten when the next answer starts. */
    public function header(string $line): int
    {
        if (str_starts_with($line, 'HTTP/')) {
            $this->range = null;
        } elseif (preg_match('~^content-range:\s*bytes\s+(\d+)-\d*/(\d+|\*)~i', $line, $found) === 1) {
            $this->range = [(int) $found[1], $found[2] === '*' ? null : (int) $found[2]];
        }

        return strlen($line);
    }

    /** The body callback of cURL, where any other count than the one it was given ends the transfer. */
    public function write(int $status, string $chunk): int
    {
        if (!$this->begun) {
            $this->begun = true;
            if ($this->offset > 0 && $status === 206) {
                $this->isOfAnotherFile = $this->range === null
                    || $this->range[0] !== $this->offset
                    || ($this->range[1] !== null && $this->range[1] !== $this->bytes);
                if ($this->isOfAnotherFile) {
                    return -1;
                }
            } else {
                $this->offset = 0;
                ftruncate($this->file, 0);
            }
            fseek($this->file, $this->offset);
        }

        return (int) @fwrite($this->file, $chunk);
    }

    /** The byte of the whole file that the answer's first byte is. */
    public function offset(): int
    {
        return $this->offset;
    }

    /** Whether the server offered a part that does not go on where the file ends. */
    public function isOfAnotherFile(): bool
    {
        return $this->isOfAnotherFile;
    }
}
