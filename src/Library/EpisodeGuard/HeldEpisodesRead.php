<?php

declare(strict_types=1);

namespace App\Library\EpisodeGuard;

use App\Core\Models\Result;

/**
 * The episodes the files of each series hold, as {@see HeldEpisodeRepository::ofTitle()} read them
 * for one request, so an Episode Matching card that counts several media servers, or a server that
 * shows the series in several libraries, reads each series once. The caller makes one for the
 * request and drops it with the request, because the files and their matches change between
 * requests and a long-lived service may never keep them.
 */
final class HeldEpisodesRead
{
    /** @var array<int, Result<array<string, list<HeldEpisode>>>> by title id */
    private array $ofTitle = [];

    /**
     * The episodes of a series' files, read with `$read` the first time and kept for the rest of the
     * request. A failed read is not kept, so a later ask reads again.
     *
     * @param \Closure(int): Result<array<string, list<HeldEpisode>>> $read
     * @return Result<array<string, list<HeldEpisode>>> by path
     */
    public function ofTitle(int $titleId, \Closure $read): Result
    {
        if (isset($this->ofTitle[$titleId])) {
            return $this->ofTitle[$titleId];
        }
        $held = $read($titleId);
        if ($held->isSuccess()) {
            $this->ofTitle[$titleId] = $held;
        }

        return $held;
    }
}
