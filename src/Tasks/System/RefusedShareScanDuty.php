<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Core\Background\BackgroundDuty;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Models\ResultStatus;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\Library\Scanner\RefusedShareScans;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use Override;

/**
 * Queues a scan of each folder a library scan refused while its share was marked as not
 * answering, once the share answers again, so a share that comes back is still scanned.
 *
 * {@see \App\Library\Scanner\LibraryRootWait} refuses such a folder at once and records it in
 * {@see RefusedShareScans}. Each pass asks {@see UnreachableRootGuard} about every share that is
 * owed a scan. A share whose mark still holds is not asked. One whose mark ended is asked about
 * its first owed folder, through a child that waits at most the guard's patience, so a share
 * still silent costs the pass that patience and is marked again. A share that answers gets one
 * scan of all the folders it is owed, and its record is settled.
 */
final class RefusedShareScanDuty implements BackgroundDuty
{
    /** How often the owed shares are asked about, which is how soon a scan follows a share's return. */
    private const int TICK_SECONDS = 30;

    private ?float $lastTick = null;

    public function __construct(
        private readonly RefusedShareScans $refused,
        private readonly UnreachableRootGuard $rootGuard,
        private readonly TaskHandler $taskHandler,
        private readonly TaskRegistry $taskRegistry,
        private readonly MonotonicClock $clock,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
    ) {}

    #[Override]
    public function name(): string
    {
        return 'refused-share-scans';
    }

    #[Override]
    public function secondsUntilNextTick(): int
    {
        return $this->lastTick === null ? 0
            : max(0, (int) ceil(self::TICK_SECONDS - ($this->clock->now() - $this->lastTick)));
    }

    /** @return Result<null> */
    #[Override]
    public function tick(): Result
    {
        if ($this->secondsUntilNextTick() > 0) {
            return Result::noOp();
        }
        $this->lastTick = $this->clock->now();

        $queued = false;
        foreach ($this->refused->all() as $root => $folders) {
            $root = (string) $root;
            if ($this->rootGuard->isMarked($root) || $this->rootGuard->directoryExists($folders[0]) === null) {
                continue;
            }
            if ($this->queueScan($root, $folders)) {
                $this->refused->settle($root, $folders);
                $queued = true;
            }
        }

        return $queued ? Result::success() : Result::noOp();
    }

    #[Override]
    public function shutdown(): void
    {
        // Nothing is held between passes. The records stay for the next runner.
    }

    /**
     * Queues one scan of the folders a share is owed. A scan already active for them covers
     * them, so the record is settled then too.
     *
     * @param list<string> $folders
     */
    private function queueScan(string $root, array $folders): bool
    {
        $launch = $this->taskHandler->launch([
            'task_key'       => $this->taskRegistry->scanKeyFor('scan'),
            'target_paths'   => $folders,
            'trigger_source' => 'auto',
            'scan_gates'     => 'scan',
        ])->log($this->resultHandler, __METHOD__);
        if ($launch->getStatus() === ResultStatus::Failure) {
            return false;
        }
        $this->logger->info(sprintf(
            'Storage root %s is answering again, so Tabularr queued a scan of the %s a scan left out while it did not answer: %s',
            $root,
            CountFormatter::noun(count($folders), 'folder', 'folders'),
            implode(', ', array_map(LogText::path(...), $folders)),
        ), LogCategory::forClass(self::class));

        return true;
    }
}
