<?php

declare(strict_types=1);

namespace App\MediaProcessing\Pipeline\Models;

use App\Core\Diagnostics\AppMemoryProbe;
use App\MediaProcessing\Pipeline\Services\KeptHeaderFile;
use App\Streaming\MatroskaLayout;

/**
 * The bytes of a Matroska file that an edit of its header can change, as they were before the edit.
 *
 * They are written to a {@see KeptHeaderFile} as they are read, which outlives the process, and held in memory up to
 * {@see self::MEMORY_BYTES}, because most files have a few hundred kilobytes of them. A file with large
 * attachments, such as the fonts of an anime episode, has more, and the rest is read from that file again.
 * Where its disk is full, the rest goes to a temporary file, and where that disk is full too, it
 * stays in memory for as long as the process has room under its memory limit, which a task worker has
 * at 128 MB, so an edit needs no room on any disk and never ends the run.
 */
final class KeptMatroskaHeader
{
    public const int CHUNK_BYTES = 1024 * 1024;

    private const int MEMORY_BYTES = 16 * 1024 * 1024;

    /** The most that stays in memory where no temporary file can be written. */
    private const int MOST_MEMORY_BYTES = 256 * 1024 * 1024;

    /** The memory left to everything else under the process's memory limit. */
    private const int SPARED_MEMORY_BYTES = 32 * 1024 * 1024;

    /** @var list<array{offset: int, length: int, bytes: string|null, spooledAt: int, isFiled: bool}> */
    private array $chunks = [];

    private int $inMemory = 0;

    private int $spooled = 0;

    /** @var resource|null */
    private $spool = null;

    private bool $spoolFailed = false;

    /**
     * @param int $modifiedAt The modified time of the file before the edit.
     * @param array<int, string> $content What stands at {@see MatroskaLayout::contentPlaces()}, by the place.
     * @param list<int> $writes The IDs of the parts the edit writes.
     * @param KeptHeaderFile|null $file The file the bytes are written to as well, or null where none could be made.
     */
    public function __construct(
        public readonly MatroskaLayout $layout,
        public readonly int $modifiedAt,
        public readonly array $content,
        public readonly array $writes,
        private readonly ?KeptHeaderFile $file = null,
    ) {}

    /** Keeps what stands at `$offset`, and says whether there was room for it. */
    public function add(int $offset, string $bytes): bool
    {
        $length = strlen($bytes);
        $filedAt = $this->file?->add($bytes);
        if ($filedAt !== null && $this->inMemory + $length > self::MEMORY_BYTES) {
            $this->chunks[] = ['offset' => $offset, 'length' => $length, 'bytes' => null, 'spooledAt' => $filedAt, 'isFiled' => true];

            return true;
        }
        if ($this->inMemory + $length > self::MEMORY_BYTES && $this->spool($bytes)) {
            $this->chunks[] = ['offset' => $offset, 'length' => $length, 'bytes' => null, 'spooledAt' => $this->spooled, 'isFiled' => false];
            $this->spooled += $length;

            return true;
        }
        if ($this->inMemory + $length > self::MOST_MEMORY_BYTES || ($this->inMemory + $length > self::MEMORY_BYTES && !self::hasMemory())) {
            return false;
        }
        $this->chunks[] = ['offset' => $offset, 'length' => $length, 'bytes' => $bytes, 'spooledAt' => 0, 'isFiled' => false];
        $this->inMemory += $length;

        return true;
    }

    /** Whether all of it is on the disk, where a later process finds it. */
    public function isOnTheDisk(): bool
    {
        return $this->file?->isFinished() === true;
    }

    /**
     * The header a {@see KeptHeaderFile} holds, whose pieces are read from the file, `$filedAt` bytes from its start on.
     *
     * @param array<int, string> $content
     * @param list<int> $writes
     */
    public static function ofFile(KeptHeaderFile $file, MatroskaLayout $layout, int $modifiedAt, array $content, array $writes, int $filedAt): self
    {
        $kept = new self($layout, $modifiedAt, $content, $writes, $file);
        foreach ($layout->spans as $span) {
            for ($at = $span['start']; $at < $span['end']; $at += self::CHUNK_BYTES) {
                $length = min(self::CHUNK_BYTES, $span['end'] - $at);
                $kept->chunks[] = ['offset' => $at, 'length' => $length, 'bytes' => null, 'spooledAt' => $filedAt, 'isFiled' => true];
                $filedAt += $length;
            }
        }

        return $kept;
    }

    /**
     * Each kept piece in file order, as where it stands and what it holds, which is null when the
     * file that holds it no longer gives it.
     *
     * @return \Generator<int, array{int, string|null}>
     */
    public function pieces(): \Generator
    {
        foreach ($this->chunks as $chunk) {
            yield [$chunk['offset'], $chunk['bytes'] ?? ($chunk['isFiled'] ? $this->file?->read($chunk['spooledAt'], $chunk['length']) : $this->fromSpool($chunk['spooledAt'], $chunk['length']))];
        }
    }

    /** Whether the process has memory left beyond what everything else needs. */
    private static function hasMemory(): bool
    {
        $limit = AppMemoryProbe::parseMemoryLimit((string) ini_get('memory_limit'));

        return $limit === null || memory_get_usage(true) + self::SPARED_MEMORY_BYTES < $limit;
    }

    private function spool(string $bytes): bool
    {
        if ($this->spoolFailed) {
            return false;
        }
        $this->spool ??= @tmpfile() ?: null;
        $written = $this->spool !== null
            && fseek($this->spool, $this->spooled) === 0
            && @fwrite($this->spool, $bytes) === strlen($bytes)
            && @fflush($this->spool);
        $this->spoolFailed = !$written;

        return $written;
    }

    private function fromSpool(int $at, int $length): ?string
    {
        if ($this->spool === null || $length < 1 || fseek($this->spool, $at) !== 0) {
            return null;
        }
        $bytes = stream_get_contents($this->spool, $length);

        return $bytes !== false && strlen($bytes) === $length ? $bytes : null;
    }
}
