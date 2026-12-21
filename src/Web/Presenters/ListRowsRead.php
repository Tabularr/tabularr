<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Web\Http\Request;

/**
 * Which rows of a list a live region's read draws in full, for a list the server draws and the
 * page patches in place, as Staged Files is.
 *
 * A read for a message that named the rows it is about sends `shown`, the IDs of the rows the page
 * holds, and `changed`, the IDs the messages named. The answer then draws in full only a row the page
 * does not hold or a message named, and stands in for every other row, which `app/dom-morph` keeps
 * as it is in the place the answer gives it, so a read of one new row among 500 costs the page one
 * row. A read without `shown`, for a filter, a page, a page that was hidden, or a message that named
 * no rows, draws every row. A read that names more rows than {@see MAX_IDS} is read whole too.
 */
final readonly class ListRowsRead
{
    /** The most IDs either list may hold, which is more than a page of the longest list shows. */
    public const int MAX_IDS = 2_000;

    /**
     * @param array<int, true> $shown
     * @param array<int, true> $changed
     */
    private function __construct(public bool $partial, private array $shown = [], private array $changed = []) {}

    /** A read that draws every row. */
    public static function whole(): self
    {
        return new self(false);
    }

    /** The read the request asks for, from its `shown` and `changed` IDs. */
    public static function fromRequest(Request $request): self
    {
        $shown = self::ids($request->getStringQueryOrNull('shown'));
        $changed = self::ids($request->getStringQuery('changed'));
        if ($shown === null || $changed === null) {
            return self::whole();
        }

        return new self(true, $shown, $changed);
    }

    /** Whether the row is drawn in full: on a whole read, and on a partial one when the page does not hold it or a message named it. */
    public function drawsInFull(int $id): bool
    {
        return !$this->partial || isset($this->changed[$id]) || !isset($this->shown[$id]);
    }

    /**
     * The IDs a comma-separated list names, as a set, or null when it is missing or too long.
     *
     * @return array<int, true>|null
     */
    private static function ids(?string $list): ?array
    {
        if ($list === null) {
            return null;
        }
        $ids = [];
        foreach (explode(',', $list) as $part) {
            $id = (int) trim($part);
            if ($id > 0) {
                $ids[$id] = true;
            }
        }

        return count($ids) > self::MAX_IDS ? null : $ids;
    }
}
