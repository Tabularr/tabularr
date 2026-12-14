<?php

declare(strict_types=1);

namespace App\Library\TitleTags\State;

/**
 * One change asked of a tag on a title: turn it on or off, from a source.
 *
 * `$sinceRead` is the time of the connection's previous confirmed read of the pair, which a
 * change read from a connection carries, because a change another side made after it is a
 * conflict: both sides changed the tag between two syncs, and the addition wins.
 */
final readonly class TitleTagChange
{
    public function __construct(
        public int $mediaTitleId,
        public int $tagId,
        public bool $on,
        public TitleTagSource $source,
        public ?string $sinceRead = null,
    ) {}

    public static function add(int $mediaTitleId, int $tagId, TitleTagSource $source, ?string $sinceRead = null): self
    {
        return new self($mediaTitleId, $tagId, true, $source, $sinceRead);
    }

    public static function remove(int $mediaTitleId, int $tagId, TitleTagSource $source, ?string $sinceRead = null): self
    {
        return new self($mediaTitleId, $tagId, false, $source, $sinceRead);
    }
}
