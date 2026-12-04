<?php

declare(strict_types=1);

namespace App\Library\Access;

use App\Core\Files\LinkAtEnd;
use App\Core\Utils\PathGuard;

/**
 * The library and work folders as one request or one walk read them, and the rule for a file that
 * is itself a symbolic link: it could name any file on the host, the app's own configuration
 * included, so it must also land inside one of them. A file behind a linked folder is no such link.
 */
final class LinkedFileRoots
{
    /** @var list<string>|null */
    private ?array $landed = null;

    /**
     * @param list<string> $roots
     * @param \Closure(list<string>): array<int, mixed> $landings where each folder lands, by index,
     *        asked once and only for a file that is a link
     */
    public function __construct(
        private readonly array $roots,
        private readonly \Closure $landings,
    ) {}

    /**
     * Whether the file may be opened: its path lies inside a root, and a link at its end also lands
     * inside one.
     *
     * @param string $path the path with traversal collapsed
     * @param string $realPath where the path lands
     * @param mixed $realFolder where its folder lands
     */
    public function allows(string $path, string $realPath, mixed $realFolder): bool
    {
        return PathGuard::isAllowed($path, $this->roots)
            && (!LinkAtEnd::of($path, $realPath, $realFolder) || $this->hold($realPath));
    }

    /** Whether the real path lies inside the real path of a root. */
    public function hold(string $realPath): bool
    {
        $this->landed ??= array_values(array_filter(($this->landings)($this->roots), static fn(mixed $root): bool => is_string($root) && $root !== ''));

        return PathGuard::isAllowed($realPath, $this->landed);
    }
}
