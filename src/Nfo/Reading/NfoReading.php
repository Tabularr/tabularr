<?php

declare(strict_types=1);

namespace App\Nfo\Reading;

/** One NFO file as it was read, with the size and modification time it had then. */
final readonly class NfoReading
{
    /** The eight zero bytes that begin the stored hash of a file whose values were not read. */
    private const string UNREAD_PREFIX = "\0\0\0\0\0\0\0\0";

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
     * media server repeats, and nothing else. Its hash is the unread hash of the bytes, so it is read
     * whole once files are, and Deep Scan & Update leaves it unwritten while its bytes stay the same.
     */
    public function withoutValues(): self
    {
        $numbers = '';
        foreach ($this->document->blocks as $block) {
            if ($block->root === NfoRoot::Episode && $block->seasonNumber !== null && $block->episodeNumber !== null) {
                $numbers .= sprintf('<episodedetails><season>%d</season><episode>%d</episode></episodedetails>', $block->seasonNumber, $block->episodeNumber);
            }
        }

        return new self($numbers === '' ? NfoDocument::notNfo() : NfoParser::parse($numbers), $this->size, $this->mtime, self::unreadHash($this->hash));
    }

    /**
     * The hash stored for a file whose values were not read: eight zero bytes, which begin no file's
     * own hash, followed by the last eight bytes of the file's hash, so a file read again with the
     * same bytes gives the same stored hash. Without a hash of the bytes it is sixteen zero bytes,
     * the hash a file somebody changed is given until its next read.
     */
    public static function unreadHash(?string $hash = null): string
    {
        return self::UNREAD_PREFIX . ($hash === null || strlen($hash) !== 16 ? self::UNREAD_PREFIX : substr($hash, 8));
    }

    /** Whether a stored hash says the file's values were not read. */
    public static function isUnreadHash(?string $hash): bool
    {
        return $hash !== null && strlen($hash) === 16 && str_starts_with($hash, self::UNREAD_PREFIX);
    }
}
