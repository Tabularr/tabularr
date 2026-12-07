<?php

declare(strict_types=1);

namespace App\Library\EpisodeGuard;

use App\Core\Database\SqlFragment;
use App\Core\Database\SqlPlaceholderAllocator;

/**
 * A set of series that narrows the files a media server shows wrong: only the files of these
 * series, or every file but theirs. Metadata Matches splits Media Server Matching this way by whether
 * a series still waits under Episode Matching, so the set is the few hundred series with files shown wrong
 * at most, and an empty set keeps nothing or leaves out nothing.
 */
final readonly class ShownEpisodeSeries
{
    /** @param list<int> $titleIds */
    private function __construct(public array $titleIds, public bool $except) {}

    /** @param list<int> $titleIds Only the files of these series. */
    public static function only(array $titleIds): self
    {
        return new self(array_values(array_unique($titleIds)), false);
    }

    /** @param list<int> $titleIds Every file but those of these series. */
    public static function except(array $titleIds): self
    {
        return new self(array_values(array_unique($titleIds)), true);
    }

    /** The condition on a column that holds a series' id, with its own placeholders. */
    public function condition(string $column): SqlFragment
    {
        if ($this->titleIds === []) {
            return SqlFragment::raw($this->except ? '1 = 1' : '1 = 0');
        }
        $in = SqlFragment::inList($column, $this->titleIds, new SqlPlaceholderAllocator('series'));

        return $this->except ? new SqlFragment('NOT ' . $in->sql, $in->bindings) : $in;
    }
}
