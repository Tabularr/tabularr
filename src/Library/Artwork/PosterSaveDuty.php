<?php

declare(strict_types=1);

namespace App\Library\Artwork;

use App\Core\Background\BackgroundDuty;
use App\Core\Background\DutyWithBacklog;
use App\Core\Models\Result;
use App\Core\Utils\MonotonicClock;
use Override;

/**
 * Saves the posters {@see PosterSavesOwed} names, newest title first, in the background runner, so
 * the first page that shows a title finds its poster saved, and no scan or Get Latest run waits for
 * a poster.
 *
 * A scan's final merge owes the posters of the titles it merged, which are the titles the scan or
 * the Get Latest run fetched. The duty looks for new files every {@see self::LOOK_SECONDS}, and
 * while posters are owed it saves them for about {@see self::PASS_SECONDS} at a time and comes back
 * at once, so the other duties wait no longer than that. A poster is fetched by one request at a
 * time, which takes no turn of {@see \App\ImageCache\PosterFetchLane}, so a page never waits for the
 * duty. The newest titles go first, because the Recently Added strip shows them.
 */
final class PosterSaveDuty implements BackgroundDuty, DutyWithBacklog
{
    /** How often the duty looks for posters to save while it has none in hand. */
    private const int LOOK_SECONDS = 15;

    /** How long a pass saves posters before it lets the other duties run. */
    private const float PASS_SECONDS = 2.0;

    /** How many titles' sources a pass reads at once, in a fixed number of queries. */
    private const int BATCH = 25;

    private ?float $lastLook = null;

    /** @var array<string, array<int, true>> the titles each file still owes, by its path */
    private array $files = [];

    /** @var array<int, true> every title still owed */
    private array $pending = [];

    public function __construct(
        private readonly PosterSavesOwed $owed,
        private readonly TitlePosterSaver $saver,
        private readonly MonotonicClock $clock,
    ) {}

    /** Whether posters are still owed, which the next passes save in this process. */
    #[Override]
    public function hasBacklog(): bool
    {
        return $this->pending !== [];
    }

    #[Override]
    public function name(): string
    {
        return 'poster-saves';
    }

    #[Override]
    public function secondsUntilNextTick(): int
    {
        if ($this->lastLook === null || $this->pending !== []) {
            return 0;
        }

        return max(0, (int) ceil(self::LOOK_SECONDS - ($this->clock->now() - $this->lastLook)));
    }

    /** @return Result<null> */
    #[Override]
    public function tick(): Result
    {
        if ($this->lastLook === null || $this->clock->now() - $this->lastLook >= self::LOOK_SECONDS) {
            $this->lastLook = $this->clock->now();
            $this->look();
        }
        if ($this->pending === []) {
            $this->settleFinished();

            return Result::noOp();
        }
        $titles = array_keys($this->pending);
        rsort($titles);
        $until = $this->clock->now() + self::PASS_SECONDS;
        $reached = $this->saver->save(array_slice($titles, 0, self::BATCH), fn(): bool => $this->clock->now() >= $until);
        foreach ($reached as $id) {
            unset($this->pending[$id]);
            foreach ($this->files as $path => $owed) {
                unset($this->files[$path][$id]);
            }
        }
        $this->settleFinished();

        return Result::success();
    }

    /** The files stay, so the next runner saves what this one did not. */
    #[Override]
    public function shutdown(): void
    {
        $this->files = [];
        $this->pending = [];
    }

    private function look(): void
    {
        foreach ($this->owed->owed(array_keys($this->files)) as $path => $titles) {
            $this->files[$path] = array_fill_keys($titles, true);
            $this->pending += $this->files[$path];
        }
    }

    /** Deletes each file whose every poster was saved. */
    private function settleFinished(): void
    {
        foreach ($this->files as $path => $owed) {
            if ($owed === []) {
                $this->owed->settle($path);
                unset($this->files[$path]);
            }
        }
    }
}
