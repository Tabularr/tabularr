<?php

declare(strict_types=1);

namespace App\Library\Scanner\Parallel;

use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;

/**
 * Builds one {@see LaneSupervisor} per scan.
 *
 * A supervisor holds live process handles, per-child read offsets and drain buffers, all state
 * that belongs to one scan and dies with it. The coordinator that uses it is a container
 * singleton and outlives every request under FrankenPHP worker mode, so injecting the
 * supervisor directly would carry one scan's children into the next scan's bookkeeping.
 */
class LaneSupervisorFactory
{
    public function __construct(
        private readonly \App\Core\Utils\MonotonicClock $monotonicClock,
        private readonly Config          $config,
        private readonly LoggerInterface $logger,
        private readonly ProviderLaneStateRepository $states,
        private readonly ResultHandler $resultHandler,
        private readonly ?\App\Connections\Registry\ConnectionRunWatch $runWatch = null,
    ) {}

    public function create(): LaneSupervisor
    {
        return new LaneSupervisor($this->monotonicClock, $this->config, $this->logger, $this->states, $this->resultHandler, $this->runWatch);
    }
}
