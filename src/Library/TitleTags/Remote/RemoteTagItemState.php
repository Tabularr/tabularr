<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Remote;

/**
 * Every tag one remote item carries after a write, as the remote answered it.
 *
 * Each value in `tagKeys` is a `RemoteTagIdentity::$key`.
 */
final readonly class RemoteTagItemState
{
    /** @param list<string> $tagKeys */
    public function __construct(
        public int $mediaTitleId,
        public string $remoteId,
        public array $tagKeys,
    ) {}

    public function carries(string $tagKey): bool
    {
        return in_array($tagKey, $this->tagKeys, true);
    }
}
