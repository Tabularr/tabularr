<?php

declare(strict_types=1);

namespace App\MediaProcessing\Pipeline\Models;

use App\Core\Diagnostics\AppMemoryProbe;
use App\Streaming\MatroskaLayout;

/**
 * The bytes of a Matroska file that an edit of its header can change, as they were before the edit.
 *
 * They are held in memory up to {@see self::MEMORY_BYTES}, because most files have a few hundred
 * kilobytes of them. A file with large attachments, such as the fonts of an anime episode, has more,
 * and the rest goes to a temporary file. Where the disk of the temporary folder is full, the rest
 * stays in memory for as long as the process has room under its memory limit, which a task worker has
 * at 128 MB, so keeping them asks for no room on any disk and never ends the run.
 */
final class KeptMatroskaHeader
{
    public const int CHUNK_BYTES = 1024 * 1024;

    private const int MEMORY_BYTES = 16 * 1024 * 1024;

    /** The most that stays in memory where no temporary file can be written. */
    private const int MOST_MEMORY_BYTES = 256 * 1024 * 1024;

    /** The memory left to everything else under the process's memory limit. */
    private const int SPARED_MEMORY_BYTES = 32 * 1024 * 1024;

    /** @var list<array{offset: int, length: int, bytes: string|null, spooledAt: int}> */
    private array $chunks = [];

    private int $inMemory = 0;

    private int $spooled = 0;

    /** @var resource|null */
    private $spool = null;

    private bool $spoolFailed = false;

    /**
     * @param int $modifiedAt The modified time of the file before the edit.
     * @param array<int, string> $content What stands at {@see MatroskaLayout::contentPlaces()}, by the place.
     */
    public function __construct(
        public readonly MatroskaLayout $layout,
        public readonly int $modifiedAt,
        public readonly array $content,
    ) {}

    /** Keeps what stands at `$offset`, and says whether there was room for it. */
    public function add(int $offset, string $bytes): bool
    {
        $length = strlen($bytes);
        if ($this->inMemory + $length > self::MEMORY_BYTES && $this->spool($bytes)) {
            $this->chunks[] = ['offset' => $offset, 'length' => $length, 'bytes' => null, 'spooledAt' => $this->spooled];
            $this->spooled += $length;

            return true;
        }
        if ($this->inMemory + $length > self::MOST_MEMORY_BYTES || ($this->inMemory + $length > self::MEMORY_BYTES && !self::hasMemory())) {
            return false;
        }
        $this->chunks[] = ['offset' => $offset, 'length' => $length, 'bytes' => $bytes, 'spooledAt' => 0];
        $this->inMemory += $length;

        return true;
    }

    /**
     * Each kept piece in file order, as where it stands and what it holds, which is null when the
     * temporary file no longer gives it.
     *
     * @return \Generator<int, array{int, string|null}>
     */
    public function pieces(): \Generator
    {
        foreach ($this->chunks as $chunk) {
            yield [$chunk['offset'], $chunk['bytes'] ?? $this->fromSpool($chunk['spooledAt'], $chunk['length'])];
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
