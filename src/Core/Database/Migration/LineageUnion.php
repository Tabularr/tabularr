<?php

declare(strict_types=1);

namespace App\Core\Database\Migration;

/**
 * The physical files {@see FileLineageSplit} joins rows into, as a union of row IDs in which a row
 * has at most one earlier and one later version.
 */
final class LineageUnion
{
    /** @var array<int, int> */
    private array $parent = [];

    /** @var array<int, true> */
    private array $successors = [];

    /** @var array<int, true> */
    private array $predecessors = [];

    /** @param list<int> $ids */
    public function __construct(array $ids)
    {
        foreach ($ids as $id) {
            $this->parent[$id] = $id;
        }
    }

    /**
     * Joins `$new` to `$old` as its next version, unless `$new` already has an earlier version or
     * `$old` a later one, and says whether it did.
     */
    public function join(int $old, int $new): bool
    {
        if (!isset($this->parent[$old], $this->parent[$new]) || isset($this->predecessors[$new]) || isset($this->successors[$old])) {
            return false;
        }
        $this->predecessors[$new] = true;
        $this->successors[$old] = true;
        $a = $this->find($old);
        $b = $this->find($new);
        if ($a !== $b) {
            $this->parent[max($a, $b)] = min($a, $b);
        }

        return true;
    }

    public function hasSuccessor(int $id): bool
    {
        return isset($this->successors[$id]);
    }

    public function hasPredecessor(int $id): bool
    {
        return isset($this->predecessors[$id]);
    }

    /**
     * Each physical file's rows in ID order, keyed by its lowest row ID.
     *
     * @return array<int, non-empty-list<int>>
     */
    public function components(): array
    {
        $components = [];
        foreach (array_keys($this->parent) as $id) {
            $components[$this->find($id)][] = $id;
        }
        foreach ($components as $root => $ids) {
            sort($ids);
            $components[$root] = $ids;
        }

        return $components;
    }

    private function find(int $id): int
    {
        $root = $id;
        while ($this->parent[$root] !== $root) {
            $root = $this->parent[$root];
        }
        while ($this->parent[$id] !== $root) {
            $next = $this->parent[$id];
            $this->parent[$id] = $root;
            $id = $next;
        }

        return $root;
    }
}
