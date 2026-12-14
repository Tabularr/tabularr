<?php

declare(strict_types=1);

namespace App\MetadataProvider\EpisodeOrders;

use App\Config\SettingsRegistry;
use App\Core\Background\BackgroundDuty;
use App\Core\Background\DutyWithBacklog;
use App\Core\Models\Result;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use Closure;
use Override;

/**
 * Stores the episode order group of each series a write marked as owed one, every few seconds,
 * in batches of {@see SettingsRegistry::EPISODE_ORDER_GROUPS_SETTLE_BATCH}, so a read of Metadata
 * Matches finds few owed series to work out itself. A pass stops after about
 * {@see SettingsRegistry::EPISODE_ORDER_GROUPS_PASS_MS} and comes back at once while series are
 * still owed, so a connection turned on or off, which owes every series, holds the other duties
 * for no longer than that at a time.
 *
 * Each batch is a write transaction, and a write that waits for the lock, such as a page's or a
 * scan's, tries again only after a sleep of its own, so it never finds the moment between two
 * batches that follow each other at once. After each batch that leaves series owed, the pass
 * therefore pauses as long as the batch took, and never longer than {@see self::MAX_PAUSE_US},
 * which lets a waiting write take the lock, as {@see \App\Connections\Registry\ConnectionDataClears}
 * does.
 */
final class EpisodeOrderGroupDuty implements BackgroundDuty, DutyWithBacklog
{
    private ?float $lastLook = null;

    /** The longest pause after a batch, which lets a waiting write take the lock. */
    private const int MAX_PAUSE_US = 100_000;

    private bool $more = false;

    /** @var Closure(int): void */
    private readonly Closure $pause;

    /** @param (Closure(int): void)|null $pause sleeps the given microseconds, which a test records instead */
    public function __construct(
        private readonly EpisodeOrderGroupStore $store,
        private readonly MonotonicClock $clock,
        private readonly ResultHandler $handler,
        ?Closure $pause = null,
    ) {
        $this->pause = $pause ?? static function (int $microseconds): void {
            usleep($microseconds);
        };
    }

    /** Whether the last pass left more series to read, which the next pass reads at once. */
    #[Override]
    public function hasBacklog(): bool
    {
        return $this->more;
    }

    #[Override]
    public function name(): string
    {
        return 'episode-order-groups';
    }

    #[Override]
    public function secondsUntilNextTick(): int
    {
        if ($this->lastLook === null || $this->more) {
            return 0;
        }

        return max(0, (int) ceil(SettingsRegistry::EPISODE_ORDER_GROUPS_LOOK_SECONDS - ($this->clock->now() - $this->lastLook)));
    }

    /** @return Result<null> */
    #[Override]
    public function tick(): Result
    {
        if ($this->secondsUntilNextTick() > 0) {
            return Result::noOp();
        }
        $this->lastLook = $this->clock->now();
        $this->more = false;
        $owed = $this->store->anyOwed()->log($this->handler, __METHOD__);
        if ($owed->isFailure() || !$owed->getValue()) {
            return Result::noOp();
        }
        $until = $this->clock->now() + SettingsRegistry::EPISODE_ORDER_GROUPS_PASS_MS / 1000;
        do {
            $started = $this->clock->now();
            $stored = $this->store->settle()->log($this->handler, __METHOD__);
            if ($stored->isFailure()) {
                return Result::noOp();
            }
            $this->more = $stored->getValue() >= SettingsRegistry::EPISODE_ORDER_GROUPS_SETTLE_BATCH;
            if ($this->more) {
                ($this->pause)((int) min(self::MAX_PAUSE_US, max(1.0, ($this->clock->now() - $started) * 1_000_000)));
            }
        } while ($this->more && $this->clock->now() < $until);

        return Result::success();
    }

    /** Nothing is held between passes, because the owed series are rows of the database. */
    #[Override]
    public function shutdown(): void {}
}
