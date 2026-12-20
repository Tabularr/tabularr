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

    /**
     * Tells the pages that these runs ended, when one of them left an output partly in place. The
     * row of that output counts as being installed until its run ends and waits for Accept from
     * then on, so the count changes although no row does. Every other run's end changes nothing
     * here and sends nothing. The end is written before this is called, because a page reads the
     * list as soon as it hears.
     *
     * @param list<int> $jobIds
     */
    public function runsEnded(array $jobIds): void
    {
        $left = $this->stagedOutputs->anyInstallLeftBy($jobIds)->log($this->resultHandler, __METHOD__);
        if ($left->isSuccess() && $left->getValue()) {
            $this->changed();
        }
    }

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
