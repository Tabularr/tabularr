<?php

declare(strict_types=1);

namespace App\Core\Database;

use App\Core\ScriptTaskApi;

/**
 * Generates named placeholders for one query build.
 *
 * {@see \App\Web\Query\MediaTableQueryBuilder} is a stateless singleton, so the counter that
 * hands out unique bind names such as `:v1` and `:v2` cannot live on it as a mutable
 * property without letting concurrent builds interfere. A fresh allocator is created at the
 * top of each public `build*` method and threaded through the private condition builders,
 * which keeps the builder re-entrant.
 *
 * A name is unique within one build, which is the scope a single prepared statement's
 * bindings occupy. Two allocators feeding one statement take different prefixes.
 */
#[ScriptTaskApi('Names the bound values of one search query so its parts never collide.')]
final class SqlPlaceholderAllocator
{
    private int $counter = 0;

    public function __construct(private readonly string $prefix = 'v') {}

    /**
     * Allocates the next unique placeholder name, such as `:v1`.
     */
    public function next(): string
    {
        $this->counter++;

        return ':' . $this->prefix . $this->counter;
    }
}
