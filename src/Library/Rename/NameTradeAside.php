<?php

declare(strict_types=1);

namespace App\Library\Rename;

/**
 * One file or folder that a trade of names put aside: the member it belongs to, the path it left, the
 * path it waits at, and the path of the member's video when it left, whose name it takes its own from.
 */
final readonly class NameTradeAside
{
    public function __construct(
        public int $member,
        public string $home,
        public string $aside,
        public string $videoHome,
        public bool $isFolder = false,
    ) {}

    public function isVideo(): bool
    {
        return $this->home === $this->videoHome;
    }
}
