<?php

declare(strict_types=1);

namespace App\Tasks\Execution;

use App\Connections\Registry\ConnectionCheckObserver;
use App\Connections\Registry\ConnectionHealthTransition;
use App\Connections\Registry\UnreadConnection;
use App\Core\Utils\ResultHandler;
use App\Realtime\Mercure\Events\HealthChangedEvent;
use App\Realtime\Mercure\MercurePublisher;
use App\Realtime\Mercure\MercureTopics;
use App\Tasks\Jobs\AwaitedOutageRepository;
use Override;

/**
 * Takes a run out of the failed tasks Settings → Status counts once the connection monitor holds
 * every connection the run could not read unavailable, for the outage the run met.
 *
 * The monitor holds a connection after two failed probes about five minutes apart, so a run can
 * end with errors before the monitor has found the outage. Such a run is kept here and judged when
 * it ends and again at each check of the monitor, and the open pages are told when a check changed
 * what Status shows, so nothing polls.
 */
readonly class AwaitedOutages implements ConnectionCheckObserver
{
    public function __construct(
        private AwaitedOutageRepository $awaited,
        private MercurePublisher $publisher,
        private ResultHandler $resultHandler,
    ) {}

    /**
     * Keeps the connections a run that ended waits for, and judges the run at once, because the
     * monitor can have found the outage, and seen its end, while the run still worked.
     *
     * @param list<UnreadConnection> $connections
     */
    public function keep(int $jobId, array $connections): void
    {
        if ($connections === []) {
            return;
        }
        if ($this->awaited->add($jobId, $connections)->log($this->resultHandler, __METHOD__)->isSuccess()) {
            $this->awaited->settle()->log($this->resultHandler, __METHOD__);
        }
    }

    #[Override]
    public function checked(ConnectionHealthTransition $change): void
    {
        $settled = $this->awaited->settle()->log($this->resultHandler, __METHOD__);
        if ($change !== ConnectionHealthTransition::None || ($settled->isSuccess() && $settled->getValue() > 0)) {
            $this->publisher->publishEvent(MercureTopics::tasks(), new HealthChangedEvent())->log($this->resultHandler, __METHOD__);
        }
    }
}
