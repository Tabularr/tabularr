<?php

declare(strict_types=1);

namespace App\Tasks\Staging;

use App\Core\Utils\ResultHandler;
use App\Realtime\Mercure\Events\StagedOutputsChangedEvent;
use App\Realtime\Mercure\MercurePublisher;
use App\Realtime\Mercure\MercureTopics;

/**
 * Tells every open page that the number of files waiting in Staged Files changed.
 *
 * It publishes on the tasks topic, which every page subscribes to, so the top bar badge
 * follows a run that stages files and a decision made in another tab.
 */
class StagedOutputNotifier
{
    public function __construct(
        private readonly StagedOutputRepository $stagedOutputs,
        private readonly MercurePublisher       $publisher,
        private readonly ResultHandler          $resultHandler,
    ) {}

    public function changed(): void
    {
        $count = $this->stagedOutputs->countWaiting()->log($this->resultHandler, __METHOD__);
        if ($count->isFailure()) {
            return;
        }

        $this->publisher->publishEvent(MercureTopics::tasks(), new StagedOutputsChangedEvent($count->getValue()))
            ->log($this->resultHandler, __METHOD__);
    }
}
