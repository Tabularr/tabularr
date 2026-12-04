<?php

declare(strict_types=1);

namespace App\Library\Identity;

/**
 * The file ids already handed over, kept as one bit for each id.
 *
 * A merge of a whole library changes rows that show most of its files, and a file can sit under
 * a changed title, a changed season, and a changed episode at once. An array keyed by id takes
 * tens of bytes for each file it remembers, while one bit for each id up to the largest takes an
 * eighth of a byte, so {@see ChangedRows::eachLiveFilePage()} hands each file over once in this
 * much.
 */
final class SeenFileIds
{
    /** One bit for each id, the id's byte at `id >> 3` and its bit at `id & 7`. */
    private string $bits = '';

    /**
     * Marks the ids as seen.
     *
     * @param list<int> $ids
     * @return list<int> the ids that were not seen before, in the order given, each once
     */
    public function addNew(array $ids): array
    {
        $new = [];
        foreach ($ids as $id) {
            if ($id < 1) {
                continue;
            }
            $byte = $id >> 3;
            if ($byte >= strlen($this->bits)) {
                // It grows by a margin, because ids arrive in rising runs and a byte at a time
                // would copy the string for each one.
                $this->bits .= str_repeat("\0", $byte - strlen($this->bits) + 4096);
            }
            $bit = 1 << ($id & 7);
            $current = ord($this->bits[$byte]);
            if (($current & $bit) !== 0) {
                continue;
            }
            $this->bits[$byte] = chr(($current | $bit) & 0xFF);
            $new[] = $id;
        }

        return $new;
    }
}
