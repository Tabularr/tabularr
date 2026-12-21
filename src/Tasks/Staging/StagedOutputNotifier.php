<?php

declare(strict_types=1);

namespace App\Tasks\Staging;

use App\Core\Utils\ResultHandler;
use App\Realtime\Mercure\Events\StagedOutputsChangedEvent;
use App\Realtime\Mercure\MercurePublisher;
use App\Realtime\Mercure\MercureTopics;

/**
 * Tells every open page that the number of files waiting in Staged Files changed, and an open
 * task monitor that a rejected file's row changed.
 *
 * The count goes on the tasks topic, which every page subscribes to, so the top bar badge
 * follows a run that stages files and a decision made in another tab. A row goes on its run's
 * files topic, which only that run's open monitor subscribes to.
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

    /**
     * Tells the open task monitor of each run of this task that staged the file and saw its output
     * rejected that the file's row changed, once the task's skip of the file is lifted or recorded
     * again, because that row offers Allow Again and says the file is skipped on later runs only
     * while the skip stands. `$alsoChanged` names the runs whose row changed with a lift but no
     * longer reads rejected, such as the run a returned output is staged under again, which the
     * lookup of rejected rows cannot find. Each run hears once.
     *
     * @param list<int> $alsoChanged
     */
    public function skipChanged(string $taskKey, int $mediaFileId, array $alsoChanged = []): void
    {
        $runs = $this->stagedOutputs->runsThatRejected($taskKey, $mediaFileId)->log($this->resultHandler, __METHOD__);
        $told = $runs->isSuccess() ? $runs->getValue() : [];
        foreach (array_values(array_unique([...$told, ...$alsoChanged])) as $jobId) {
            $this->publisher->publishMonitorRowChanged($jobId, $mediaFileId)->log($this->resultHandler, __METHOD__);
        }
    }

    /**
     * Tells every page the number of files waiting now, with the rows that were staged, changed, or
     * taken out when the caller names them, so an open Staged Files page reads only those rows and
     * its totals. A change that names no rows has the page read its whole list.
     *
     * @param list<int>|null $stagedIds the rows the change is about, or null when they are not known
     */
    public function changed(?array $stagedIds = null): void
    {
        $count = $this->stagedOutputs->countWaiting()->log($this->resultHandler, __METHOD__);
        if ($count->isFailure()) {
            return;
        }

        $ids = $stagedIds === null ? null : array_values(array_unique($stagedIds));
        $this->publisher->publishEvent(MercureTopics::tasks(), new StagedOutputsChangedEvent($count->getValue(), $ids))
            ->log($this->resultHandler, __METHOD__);
    }
}
