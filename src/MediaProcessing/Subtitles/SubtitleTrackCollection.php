<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles;

use Countable;
use IteratorAggregate;
use Traversable;

/**
 * @implements IteratorAggregate<int, SubtitleTrack>
 */
class SubtitleTrackCollection implements IteratorAggregate, Countable
{
    /** @var SubtitleTrack[] */
    private array $tracks;

    /**
     * @param SubtitleTrack[] $tracks
     */
    public function __construct(array $tracks = [])
    {
        $valid = [];
        foreach ($tracks as $track) {
            if ($track instanceof SubtitleTrack) {
                $valid[] = $track;
            }
        }

        $this->tracks = $valid;
    }

    public function add(SubtitleTrack $track): void
    {
        $this->tracks[] = $track;
    }

    public function isEmpty(): bool
    {
        return $this->tracks === [];
    }

    /**
     * @return SubtitleTrack[]
     */
    public function toArray(): array
    {
        return $this->tracks;
    }

    /**
     * @param callable(SubtitleTrack):bool $predicate
     */
    public function filter(callable $predicate): self
    {
        return new self(array_values(array_filter($this->tracks, $predicate)));
    }

    /**
     * @return Traversable<int, SubtitleTrack>
     */
    #[\Override]
    public function getIterator(): Traversable
    {
        return new \ArrayIterator($this->tracks);
    }

    #[\Override]
    public function count(): int
    {
        return count($this->tracks);
    }
}
