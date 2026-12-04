<?php

declare(strict_types=1);

namespace App\Nfo\Reading;

/** One NFO file as it was read, with the size and modification time it had then. */
final readonly class NfoReading
{
    /**
     * @param string|null $hash the binary xxh128 of the bytes, or null for a file too large to read
     * @param bool $byTabularr whether this installation wrote the bytes and nobody changed them
     * @param string|null $bytes the bytes, where the reader was asked to keep them
     */
    public function __construct(
        public NfoDocument $document,
        public int $size,
        public int $mtime,
        public ?string $hash,
        public bool $byTabularr = false,
        public ?string $bytes = null,
    ) {}

    /** The reading without its bytes, so a batch holds no more than what was parsed. */
    public function withoutBytes(): self
    {
        return $this->bytes === null ? $this : new self($this->document, $this->size, $this->mtime, $this->hash, $this->byTabularr);
    }

    /**
     * The reading of a file where no NFO file is read: the episodes it is of, which tell whose values a
     * media server repeats, and nothing else. Its hash is none, so it is read whole once files are.
     */
    public function withoutValues(): self
    {
        $numbers = '';
        foreach ($this->document->blocks as $block) {
            if ($block->root === NfoRoot::Episode && $block->seasonNumber !== null && $block->episodeNumber !== null) {
                $numbers .= sprintf('<episodedetails><season>%d</season><episode>%d</episode></episodedetails>', $block->seasonNumber, $block->episodeNumber);
            }
        }

        return new self($numbers === '' ? NfoDocument::notNfo() : NfoParser::parse($numbers), $this->size, $this->mtime, self::unreadHash());
    }

    /** The hash of a file whose values were not read, which no file has. */
    public static function unreadHash(): string
    {
        return str_repeat("\0", 16);
    }
}
