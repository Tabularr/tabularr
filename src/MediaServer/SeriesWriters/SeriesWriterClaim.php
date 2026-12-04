<?php

declare(strict_types=1);

namespace App\MediaServer\SeriesWriters;

/** The series one run changes, held until it releases them or its process ends. {@see SeriesWriters} makes it. */
final class SeriesWriterClaim
{
    private bool $held = true;

    /**
     * @param resource $handle open for writing
     * @param resource $lock locked by this process
     */
    public function __construct(private $handle, private $lock, public readonly string $path) {}

    public function __destruct()
    {
        $this->release();
    }

    /** Writes a line down. Only {@see SeriesWriters} calls it, once it knows that nobody has the series. */
    public function write(string $line): bool
    {
        return $this->held && @fwrite($this->handle, $line . "\n") === strlen($line) + 1 && @fflush($this->handle);
    }

    public function release(): void
    {
        if (!$this->held) {
            return;
        }
        $this->held = false;
        @fclose($this->handle);
        @unlink($this->path);
        @flock($this->lock, LOCK_UN);
        @fclose($this->lock);
        @unlink($this->path . SeriesWriters::LOCK);
    }
}
