<?php

declare(strict_types=1);

namespace App\Streaming;

/**
 * Serves small reads from an open file out of one read-ahead buffer.
 *
 * A walk over block headers asks for a few bytes at a time at rising positions. Each miss
 * costs one seek and one read of the read-ahead size, and the headers that follow it are
 * then served from memory.
 */
final class MediaFileWindow
{
    private string $bytes = '';

    private int $start = 0;

    private int $bytesRead = 0;

    /**
     * @param resource $handle
     * @param positive-int $readAheadBytes
     */
    public function __construct(
        private $handle,
        private readonly int $readAheadBytes,
    ) {}

    /**
     * Up to $length bytes from a position, fewer at the end of the file, null on a failed read.
     *
     * The last PHP error is cleared before a read, so after a null it names that read's reason.
     */
    public function read(int $position, int $length): ?string
    {
        $offset = $position - $this->start;
        if ($offset >= 0 && $offset + $length <= strlen($this->bytes)) {
            return substr($this->bytes, $offset, $length);
        }
        error_clear_last();
        if (fseek($this->handle, $position) !== 0) {
            return null;
        }
        // The caller words a failed read through PhpErrorMessage, so PHP's warning is not raised.
        $data = @fread($this->handle, max($length, $this->readAheadBytes));
        if ($data === false) {
            return null;
        }
        $this->bytes = $data;
        $this->start = $position;
        $this->bytesRead += strlen($data);

        return substr($data, 0, $length);
    }

    /** How many bytes the reads from the file brought in so far, the read-ahead included. */
    public function bytesRead(): int
    {
        return $this->bytesRead;
    }
}
