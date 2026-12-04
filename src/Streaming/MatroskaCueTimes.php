<?php

declare(strict_types=1);

namespace App\Streaming;

/**
 * The cue times of a Matroska video track, ascending with one entry per time.
 *
 * The times are packed as 64-bit integers in one string, so a file with a cue on every
 * frame costs 8 bytes a cue rather than a PHP array each.
 */
final readonly class MatroskaCueTimes implements \Countable
{
    private const int BYTES_PER_TIME = 8;

    /** @param int<0, max> $count */
    private function __construct(
        private string $packed,
        private int $count,
    ) {}

    /**
     * Packs the times in the order given and sorts only when they are out of order.
     *
     * Cues are written in time order, so the usual file never builds a PHP array of its
     * times. Sorting one turns it into a hash table of about 60 bytes a time.
     *
     * @param iterable<int> $ticks
     */
    public static function collect(iterable $ticks): self
    {
        $packed = '';
        $count = 0;
        $previous = null;
        $ascending = true;
        foreach ($ticks as $tick) {
            if ($tick === $previous) {
                continue;
            }
            if ($previous !== null && $tick < $previous) {
                $ascending = false;
            }
            $packed .= pack('q', $tick);
            $count++;
            $previous = $tick;
        }
        if ($ascending) {
            return new self($packed, $count);
        }
        $sorted = (new self($packed, $count))->all();
        sort($sorted);

        return self::collect($sorted);
    }

    #[\Override]
    public function count(): int
    {
        return $this->count;
    }

    /** The tick of the cue at a position, counted from 0. */
    public function ticks(int $position): int
    {
        /** @var array{1: int} $value */
        $value = unpack('q', $this->packed, $position * self::BYTES_PER_TIME);

        return $value[1];
    }

    /**
     * Every tick in order.
     *
     * @return list<int>
     */
    public function all(): array
    {
        if ($this->packed === '') {
            return [];
        }
        /** @var array<int, int> $values */
        $values = unpack('q*', $this->packed);

        return array_values($values);
    }
}
